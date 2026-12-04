<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The SUN workflow for Our Daily Bread (ODB) devotions through the real pages. A devotion is a chapter and its
 * sections (title, author, ..., date) are the chunks. Tom drafts a devotion in words, then symbols;
 * Carl does the theological check and Mary the verse-by-verse check. The source is seeded into the cache.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class OdbSunWorkflowTest extends WorkflowTestCase
{
    private const WORDS = ['Walk with God', 'John Smith'];
    private const SYMBOLS = ['wk w gd', 'jn sm'];

    private string $translatorPage;
    private string $checkerPage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->book('a01', 'ODB A01', 1, 200);
        // Sections by number: 1 is the title, 2 the author and 7 the date, which is not translated
        $this->app['cache']->put('en_odb_a01', json_encode(['chapters' => [
            1 => [1 => 'Walking with God', 2 => 'John Smith', 7 => 'January 1'],
        ]]), 60);
        $this->startEvent('sun', 'a01', [1], ['sourceBible' => 'odb']);
        $this->translatorPage = "/events/translator-odb-sun/$this->eventID";
        $this->checkerPage = "/events/checker-odb-sun/$this->eventID/$this->tom/1";
    }

    /** Tom confirms the current step of his page. */
    private function confirm(array $data = [])
    {
        return $this->as($this->tom)->post($this->translatorPage, $data + ['confirm_step' => 1]);
    }

    private function autosave(array $data): array
    {
        return $this->json($this->post('/events/rpc/autosave_chunk', ['eventID' => $this->eventID] + $data, true));
    }

    /** Tom takes the devotion from "pray" to a finished self-check. */
    private function draftChapter(): void
    {
        $this->confirm();                                        // pray → consume
        $this->confirm();                                        // consume → rearrange
        foreach (self::WORDS as $words) {
            $this->autosave(['draft' => $words]);
            $this->confirm(['draft' => $words]);
        }
        $this->get($this->translatorPage);                       // the date is skipped → symbol draft
        foreach (self::SYMBOLS as $symbols) {
            $this->autosave(['symbols' => $symbols]);
            $this->confirm(['symbols' => $symbols]);
        }
        $this->get($this->translatorPage);                       // the date is skipped → self-check
        $this->confirm();                                        // self-check → waiting for a theological check
    }

    public function testTranslatorDraftsEverySectionButTheDate(): void
    {
        $this->assertStatus(200, $this->as($this->tom)->get($this->translatorPage));
        $this->confirm();
        $this->assertSame('consume', $this->tom()->step);
        $this->assertSame('[[1],[2],[7]]', $this->chapterRow()->chunks, 'One chunk per section');
        $this->assertSee('Walking with God', $this->get($this->translatorPage));
        $this->confirm();

        foreach (self::WORDS as $chunk => $words) {
            $this->assertSame(['rearrange', $chunk], [$this->tom()->step, (int)$this->tom()->currentChunk]);
            $this->assertStatus(200, $this->get($this->translatorPage));
            $this->assertTrue($this->autosave(['draft' => $words])['success']);
            $this->confirm(['draft' => $words]);
        }
        // Opening the date section copies it as it is and moves on
        $this->assertSame(['rearrange', 2], [$this->tom()->step, (int)$this->tom()->currentChunk]);
        $this->assertRedirectedTo(ltrim($this->translatorPage, '/'), $this->get($this->translatorPage));
        $this->assertSame([7 => 'January 1'], $this->translations()[2]['verses']);

        foreach (self::SYMBOLS as $chunk => $symbols) {
            $this->assertSame(['symbol-draft', $chunk], [$this->tom()->step, (int)$this->tom()->currentChunk]);
            $this->assertSee(self::WORDS[$chunk], $this->get($this->translatorPage));
            $this->assertTrue($this->autosave(['symbols' => $symbols])['success']);
            $this->confirm(['symbols' => $symbols]);
        }
        $this->assertRedirectedTo(ltrim($this->translatorPage, '/'), $this->get($this->translatorPage));
        $this->assertSame('self-check', $this->tom()->step);
        $this->assertSame([...self::SYMBOLS, ''], array_column($this->translations(), 'symbols'));

        $this->assertStatus(200, $this->get($this->translatorPage));
        $this->confirm();
        $tom = $this->tom();
        $this->assertSame(['none', [1 => ['memberID' => 0, 'done' => 0]]], [$tom->step, $tom->kwCheck]);
        $this->assertSame(1, (int)$this->chapterRow()->done);
    }

    public function testTheologicalAndVerseByVerseChecksFinishTheBook(): void
    {
        $this->draftChapter();

        // Carl does the theological check
        $this->assertRedirectedTo(ltrim($this->checkerPage, '/'),
            $this->as($this->carl)->get("/events/checker-sun/$this->eventID/$this->tom/theo-check/1/apply"));
        $this->assertStatus(200, $this->get($this->checkerPage));
        $this->assertRedirectedTo('events/', $this->post($this->checkerPage, ['confirm_step' => 1]));
        $tom = $this->tom();
        $this->assertSame([[1 => ['memberID' => $this->carl, 'done' => 1]], [1 => ['memberID' => 0, 'done' => 0]]], [$tom->kwCheck, $tom->crCheck]);

        // Mary does the verse-by-verse check, which is the last step: the symbols become the final text
        $this->assertRedirectedTo(ltrim($this->checkerPage, '/'),
            $this->as($this->mary)->get("/events/checker-sun/$this->eventID/$this->tom/content-review/1/apply"));
        $this->assertStatus(200, $this->get($this->checkerPage));
        $this->assertRedirectedTo('events/', $this->post($this->checkerPage, ['confirm_step' => 1]));

        $this->assertSame([1 => ['memberID' => $this->mary, 'done' => 1]], $this->tom()->crCheck);
        $this->assertSame([[1 => 'wk w gd'], [2 => 'jn sm'], [3 => '']], array_column($this->translations(), 'verses'));
        $this->assertSame(1, (int)$this->chapterRow()->checked);
        $this->assertEqualsWithDelta(100, $this->progress('information-odb-sun'), 0.01);
        $this->assertSame('translated', $this->eventState());
    }
}
