<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The SUN (Symbolic Universal Notation) workflow through the real pages: Tom rearranges the words of Jude 1,
 * drafts them in symbols and back-translates; Carl does the theological check and Mary the verse-by-verse check.
 * The English source of Jude (4 verses here) is seeded into the cache.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class SunWorkflowTest extends WorkflowTestCase
{
    /** Book title, chapter title and the two chunks of verses. */
    private const WORDS = ['Jude', 'Chapter 1', 'Jude servant Jesus. Mercy to you.', 'Beloved, I write. Fight for faith.'];
    private const SYMBOLS = ['JD', 'C1', 'jd sv js. mc 2 u.', 'bl, i wr. ft 4 fa.'];
    private const VERSES = ['JD', 'C1', '|1|jd sv js. |2|mc 2 u.', '|3|bl, i wr. |4|ft 4 fa.'];

    private string $translatorPage;
    private string $checkerPage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->book('jud', 'Jude', 1, 65);
        $this->app['cache']->put('en_ulb_jud', json_encode(['h' => 'Jude', 1 => [
            'text' => [1 => 'Verse one.', 2 => 'Verse two.', 3 => 'Verse three.', 4 => 'Verse four.'], 'totalVerses' => 4,
        ]]), 60);
        $this->startEvent('sun', 'jud');
        $this->translatorPage = "/events/translator-sun/$this->eventID";
        $this->checkerPage = "/events/checker-sun/$this->eventID/$this->tom/1";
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

    /** Tom takes chapter 1 from "pray" to a finished self-check. */
    private function draftChapter(): void
    {
        $this->confirm();                                        // pray → consume
        $this->confirm();                                        // consume → chunking
        $this->confirm(['chunks_array' => '[[1,2],[3,4]]']);     // chunking → rearrange
        foreach (self::WORDS as $words) {
            $this->autosave(['draft' => $words]);
            $this->confirm(['draft' => $words]);                 // rearrange → next chunk or symbol draft
        }
        foreach (self::SYMBOLS as $symbols) {
            $this->autosave(['symbols' => $symbols]);
            $this->confirm(['symbols' => $symbols]);             // symbol draft → next chunk or self-check
        }
        $this->confirm();                                        // self-check → waiting for a theological check
    }

    public function testTranslatorDraftsWordsThenSymbols(): void
    {
        $this->assertStatus(200, $this->as($this->tom)->get($this->translatorPage));
        $this->confirm();
        $this->assertSame('consume', $this->tom()->step);
        $this->assertSee('Verse one.', $this->get($this->translatorPage));
        $this->confirm();
        $this->assertSame('chunking', $this->tom()->step);
        $this->assertStatus(200, $this->get($this->translatorPage));

        // Chunks must cover every verse; the book and chapter titles are added as chunks of their own
        $this->assertSee(__('wrong_chunks_error'), $this->confirm(['chunks_array' => '[[1,2],[4]]']));
        $this->confirm(['chunks_array' => '[[1,2],[3,4]]']);
        $this->assertSame('[[0],[0],[1,2],[3,4]]', $this->chapterRow()->chunks);

        // Words of every chunk in the order SUN needs
        $this->assertSee(__('empty_words_error'), $this->confirm(['draft' => ' ']));
        foreach (self::WORDS as $chunk => $words) {
            $this->assertSame(['rearrange', $chunk], [$this->tom()->step, (int)$this->tom()->currentChunk]);
            $this->assertStatus(200, $this->get($this->translatorPage));
            $this->assertTrue($this->autosave(['draft' => $words])['success']);
            $this->confirm(['draft' => $words]);
        }

        // Then the symbols of every chunk
        foreach (self::SYMBOLS as $chunk => $symbols) {
            $this->assertSame(['symbol-draft', $chunk], [$this->tom()->step, (int)$this->tom()->currentChunk]);
            $this->assertSee(self::WORDS[$chunk], $this->get($this->translatorPage));
            $this->assertTrue($this->autosave(['symbols' => $symbols])['success']);
            $this->confirm(['symbols' => $symbols]);
        }
        $this->assertSame('self-check', $this->tom()->step);
        $this->assertSame(self::WORDS, array_column($this->translations(), 'words'));
        $this->assertSame(self::SYMBOLS, array_column($this->translations(), 'symbols'));

        // Self-check: Tom writes a back translation of his symbols
        $this->assertStatus(200, $this->get($this->translatorPage));
        $this->assertSame(['success' => true], $this->autosave(['chunks' => self::WORDS]));
        $this->assertSame(self::WORDS, array_column($this->translations(), 'bt'));
        $this->confirm();
        $tom = $this->tom();
        $this->assertSame(['none', [1 => ['memberID' => 0, 'done' => 0]]], [$tom->step, $tom->kwCheck]);
        $this->assertSame(1, (int)$this->chapterRow()->done);
        $this->assertSame('translating', $this->eventState());
    }

    public function testTheologicalAndVerseByVerseChecksFinishTheBook(): void
    {
        $this->draftChapter();

        // Carl takes the theological check; he has to mark at least one keyword
        $this->assertRedirectedTo(ltrim($this->checkerPage, '/'),
            $this->as($this->carl)->get("/events/checker-sun/$this->eventID/$this->tom/theo-check/1/apply"));
        $this->assertStatus(200, $this->get($this->checkerPage));
        $this->assertSee(__('keywords_empty_error'), $this->post($this->checkerPage, ['confirm_step' => 1]));
        $this->assertTrue($this->json($this->post('/events/rpc/save_keyword',
            ['eventID' => $this->eventID, 'chapter' => 1, 'chunk' => 2, 'index' => 0, 'verse' => '1', 'text' => 'js'], true))['success']);
        $this->assertRedirectedTo('events/', $this->post($this->checkerPage, ['confirm_step' => 1]));
        $tom = $this->tom();
        $this->assertSame([[1 => ['memberID' => $this->carl, 'done' => 1]], [1 => ['memberID' => 0, 'done' => 0]]], [$tom->kwCheck, $tom->crCheck]);

        // Members of the event read its keywords; other members do not
        $keywords = ['eventID' => $this->eventID, 'chapter' => 1];
        $this->assertSame('js', $this->json($this->as($this->mary)->post('/events/rpc/get_keywords', $keywords, true))['text'][0]['text']);
        $outsider = $this->member();
        $this->profile($outsider, ['en' => [5, 4]], ['complete' => 1]);
        $this->assertSame(['success' => false], $this->json($this->as($outsider)->post('/events/rpc/get_keywords', $keywords, true)));

        // Mary takes the verse-by-verse check, then puts verse markers in the final review
        $this->assertRedirectedTo(ltrim($this->checkerPage, '/'),
            $this->as($this->mary)->get("/events/checker-sun/$this->eventID/$this->tom/content-review/1/apply"));
        $this->assertStatus(200, $this->get($this->checkerPage));
        $this->post($this->checkerPage, ['confirm_step' => 1]);
        $this->assertSame([1 => ['memberID' => $this->mary, 'done' => 1]], $this->tom()->crCheck);
        $this->assertStatus(200, $this->get($this->checkerPage));

        $this->assertSee(__('not_equal_verse_markers'),
            $this->post($this->checkerPage, ['confirm_step' => 1, 'chunks' => ['JD', 'C1', '|1|jd sv js. mc 2 u.', self::VERSES[3]]]));
        $this->assertSame('translating', $this->eventState());
        $this->assertRedirectedTo('events/', $this->post($this->checkerPage, ['confirm_step' => 1, 'chunks' => self::VERSES]));

        $this->assertSame(2, $this->tom()->crCheck[1]['done']);
        $this->assertSame([[0 => 'JD'], [0 => 'C1'], [1 => 'jd sv js.', 2 => 'mc 2 u.'], [3 => 'bl, i wr.', 4 => 'ft 4 fa.']],
            array_column($this->translations(), 'verses'));
        $this->assertSame(1, (int)$this->chapterRow()->checked);
        $this->assertSame('translated', $this->eventState());
        $this->assertEqualsWithDelta(100, $this->progress('information-sun'), 0.01);
    }
}
