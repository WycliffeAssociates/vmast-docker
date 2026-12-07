<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The radio scripts workflow through the real pages: Tom translates a script (a chapter: its entry, title and
 * what each speaker says) and Carl peer-reviews it. The source is seeded into the cache.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class RadioWorkflowTest extends WorkflowTestCase
{
    private const DRAFT = ['Bagian 1', 'Kabar Baik', ['name' => 'Pembawa acara', 'text' => 'Selamat datang.']];

    private string $translatorPage;
    private string $checkerPage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->book('b01', 'Radio B01', 1, 300);
        $this->app['cache']->put('en_rad_b01', json_encode(['chapters' => [
            1 => [1 => 'Entry 1', 2 => 'The Good News', 3 => ['name' => 'Host', 'text' => 'Welcome.']],
        ]]), 60);
        $this->startEvent('rad', 'b01', [1], ['sourceBible' => 'rad']);
        $this->translatorPage = "/events/translator-rad/$this->eventID";
        $this->checkerPage = "/events/checker-rad/$this->eventID/$this->tom/1";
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

    /** Tom takes the script from "pray" to a finished self-check. */
    private function draftChapter(): void
    {
        $this->confirm();                                        // pray → consume
        $this->confirm();                                        // consume → multi-draft
        $this->autosave(['chunks' => self::DRAFT]);
        $this->confirm(['chunks' => self::DRAFT]);               // multi-draft → self-check
        $this->confirm();                                        // self-check → waiting for a peer
    }

    public function testTranslatorDraftsTheScript(): void
    {
        $this->assertStatus(200, $this->as($this->tom)->get($this->translatorPage));
        $this->confirm();
        $this->assertSame('consume', $this->tom()->step);
        $this->assertSame('[[1],[2],[3]]', $this->chapterRow()->chunks, 'One chunk per part of the script');
        $this->assertSee('The Good News', $this->get($this->translatorPage));
        $this->confirm();
        $this->assertSame('multi-draft', $this->tom()->step);
        $this->assertSee('Welcome.', $this->get($this->translatorPage));

        // Every part needs a translation
        $this->assertSame(['success' => true], $this->autosave(['chunks' => self::DRAFT]));
        $this->assertSee(__('wrong_chunks_error'), $this->confirm(['chunks' => [self::DRAFT[0], self::DRAFT[1]]]));
        $this->confirm(['chunks' => self::DRAFT]);
        $this->assertSame('self-check', $this->tom()->step);
        $this->assertSee('Selamat datang.', $this->get($this->translatorPage));

        $this->confirm();
        $tom = $this->tom();
        $this->assertSame(['none', [1 => ['memberID' => 0, 'done' => 0]]], [$tom->step, $tom->peerCheck]);
        $this->assertSame(1, (int)$this->chapterRow()->done);
        $this->assertSame(self::DRAFT, array_column($this->translations(), 'verses'));
        $this->assertSame('translating', $this->eventState());
    }

    public function testTranslatorLeftWithoutAChapterStaysOnTheRadioPages(): void
    {
        $this->confirm();                                        // pray → consume

        // The facilitator takes the chapter away while Tom is reading it
        self::db()->table('chapters')->where('eventID', $this->eventID)->delete();
        self::db()->table('translators')->where('trID', $this->trID)->update(['currentChapter' => 0]);

        $this->assertRedirectedTo("events/translator-rad/$this->eventID", $this->as($this->tom)->get($this->translatorPage));
        $this->assertSame('none', $this->tom()->step);
        $this->assertRedirectedTo("events/information-rad/$this->eventID", $this->get($this->translatorPage));
    }

    public function testPeerReviewFinishesTheBook(): void
    {
        $this->draftChapter();

        $this->assertRedirectedTo(ltrim($this->checkerPage, '/'),
            $this->as($this->carl)->get("/events/checker-rad/$this->eventID/$this->tom/peer-review/1/apply"));
        $this->assertSee('Selamat datang.', $this->get($this->checkerPage));

        // Carl corrects a part; his version is kept beside Tom's
        $checked = ['Bagian 1', 'Kabar Baik', ['name' => 'Penyiar', 'text' => 'Selamat datang.']];
        $this->assertSame(['success' => true], $this->autosave(
            ['chunks' => $checked, 'level' => 'radContinue', 'memberID' => $this->tom, 'chapter' => 1]));
        $this->assertRedirectedTo('events', $this->post($this->checkerPage, ['confirm_step' => 1]));

        $this->assertSame([1 => ['memberID' => $this->carl, 'done' => 1]], $this->tom()->peerCheck);
        $this->assertSame($checked, array_column($this->translations('checker'), 'verses'));
        $this->assertSame(self::DRAFT, array_column($this->translations(), 'verses'));
        $this->assertSame(1, (int)$this->chapterRow()->checked);
        $this->assertEqualsWithDelta(100, $this->progress('information-rad'), 0.01);
        $this->assertSame('translated', $this->eventState());
    }
}
