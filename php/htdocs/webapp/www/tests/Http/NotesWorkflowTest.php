<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The translation notes (TN) workflow through the real pages: Tom translates the notes of Jude,
 * Carl checks them and Mary is Carl's peer. A notes book also has an introduction (chapter 0),
 * which has no scripture beside it. The English scripture and notes are seeded into the cache.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class NotesWorkflowTest extends WorkflowTestCase
{
    private string $translatorPage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->book('jud', 'Jude', 1, 65);
        $this->app['cache']->put('en_ulb_jud', json_encode(['h' => 'Jude', 1 => [
            'text' => [1 => 'Verse one.', 2 => 'Verse two.', 3 => 'Verse three.', 4 => 'Verse four.'], 'totalVerses' => 4,
        ]]), 60);
        // Notes by chapter and the verse they belong to
        $this->app['cache']->put('en_tn_jud_html', json_encode([
            0 => [0 => ['<h1>Introduction to Jude</h1><p>Jude wrote it.</p>']],
            1 => [
                1 => ['<h1>Jude</h1><p>The author.</p>'],
                3 => ['<h1>Beloved</h1><p>The readers.</p>'],
            ],
        ]), 60);
    }

    private function start(array $chapters): void
    {
        $this->startEvent('tn', 'jud', $chapters, ['resLangID' => 'en']);
        $this->translatorPage = "/events/translator-tn/$this->eventID";
    }

    private function checkerPage(int $chapter): string
    {
        return "/events/checker-tn/$this->eventID/$this->tom/$chapter";
    }

    /** Tom confirms the current step of his page. */
    private function confirm(array $data = [])
    {
        return $this->as($this->tom)->post($this->translatorPage, $data + ['confirm_step' => 1]);
    }

    /** Tom takes his next chapter from "pray" to a finished self-check, one draft per chunk. */
    private function draftChapter(array $drafts): void
    {
        $this->confirm();                                    // pray → consume, or read-chunk for the introduction
        if ($this->tom()->step === 'consume') {
            $this->confirm();                                // consume → read-chunk
        }
        foreach ($drafts as $draft) {
            $this->confirm();                                // read-chunk → blind-draft
            $this->as($this->tom)->post('/events/rpc/autosave_chunk', ['eventID' => $this->eventID, 'draft' => $draft], true);
            $this->confirm(['draft' => $draft]);             // blind-draft → next chunk or self-check
        }
        $this->confirm();                                    // self-check → waiting for a checker
    }

    /** Carl checks Tom's drafted chapter, with Mary as his peer. */
    private function checkChapter(int $chapter): void
    {
        $page = $this->checkerPage($chapter);
        $this->as($this->carl)->get("/events/checker-tn/$this->eventID/$this->tom/other/$chapter/apply");
        while ($this->tom()->otherCheck[$chapter]['done'] < 5) {
            $this->post($page, ['confirm_step' => 1]);       // pray → ... → peer review
        }
        $this->as($this->mary)->get("/events/checker-tn/$this->eventID/$this->tom/peer-review/$chapter/apply");
        $this->post($page, ['confirm_step' => 1], true);
        $this->as($this->carl)->post($page, ['confirm_step' => 1]);
    }

    public function testTranslatorDraftsTheNotesChunkByChunk(): void
    {
        $this->start([1]);
        $page = $this->as($this->tom)->get($this->translatorPage);
        $this->assertStatus(200, $page);
        $this->assertSee('Jude', $page);

        $this->confirm();
        $this->assertSame(['consume', 1], [$this->tom()->step, (int)$this->tom()->currentChapter]);
        $this->assertSame('[[1,2],[3,4]]', $this->chapterRow()->chunks, 'A chunk runs from one verse with notes to the next');
        $this->assertSee('Verse one.', $this->get($this->translatorPage));

        // Tom reads the scripture first, then the notes of each chunk
        $this->confirm();
        $this->assertSame('read-chunk', $this->tom()->step);
        $this->assertSee('The author.', $this->get($this->translatorPage));
        $this->confirm();
        $this->assertSame('blind-draft', $this->tom()->step);
        $this->assertStatus(200, $this->get($this->translatorPage));

        // A chunk needs a draft before Tom can go on
        $this->assertSee(__('empty_draft_verses_error'), $this->confirm(['draft' => ' ']));
        $saved = $this->json($this->post('/events/rpc/autosave_chunk', ['eventID' => $this->eventID, 'draft' => 'Yudas: penulisnya.'], true));
        $this->assertTrue($saved['success']);
        $this->confirm(['draft' => 'Yudas: penulisnya.']);
        $this->assertSame(['read-chunk', 1], [$this->tom()->step, (int)$this->tom()->currentChunk]);

        $this->confirm();
        $this->post('/events/rpc/autosave_chunk', ['eventID' => $this->eventID, 'draft' => 'Kekasih: pembacanya.'], true);
        $this->confirm(['draft' => 'Kekasih: pembacanya.']);
        $this->assertSame('self-check', $this->tom()->step);
        $this->assertSee('Yudas: penulisnya.', $this->get($this->translatorPage));

        $this->confirm();
        $tom = $this->tom();
        $this->assertSame(['none', [1 => ['memberID' => 0, 'done' => 0]]], [$tom->step, $tom->otherCheck]);
        $this->assertSame(1, (int)$this->chapterRow()->done);
        $this->assertSame(['Yudas: penulisnya.', 'Kekasih: pembacanya.'], array_column($this->translations(), 'verses'));
    }

    public function testCheckerAndPeerFinishTheChapter(): void
    {
        $this->start([1]);
        $this->draftChapter(['Yudas: penulisnya.', 'Kekasih: pembacanya.']);
        $page = $this->checkerPage(1);

        // Carl takes the check: pray → consume → highlight → self-check
        $this->assertRedirectedTo(ltrim($page, '/'),
            $this->as($this->carl)->get("/events/checker-tn/$this->eventID/$this->tom/other/1/apply"));
        foreach ([1, 2, 3] as $done) {
            $this->assertStatus(200, $this->get($page));
            $this->post($page, ['confirm_step' => 1]);
            $this->assertSame([1 => ['memberID' => $this->carl, 'done' => $done]], $this->tom()->otherCheck);
        }

        // Carl corrects a note; his version is kept beside Tom's
        $this->assertSee('Yudas: penulisnya.', $this->get($page));
        $checked = ['Yudas: penulis surat ini.', 'Kekasih: pembacanya.'];
        $this->assertSame(['success' => true], $this->json($this->post('/events/rpc/autosave_chunk',
            ['eventID' => $this->eventID, 'chunks' => $checked, 'level' => 'tnContinue', 'memberID' => $this->tom, 'chapter' => 1], true)));
        $this->post($page, ['confirm_step' => 1]);           // self-check → keyword check
        $this->assertStatus(200, $this->get($page));
        $this->post($page, ['confirm_step' => 1]);           // keyword check → peer review
        $tom = $this->tom();
        $this->assertSame([5, [1 => ['memberID' => 0, 'done' => 0]]], [$tom->otherCheck[1]['done'], $tom->peerCheck]);
        $this->assertSame($checked, array_column($this->translations('checker'), 'verses'));
        $this->assertSame('Yudas: penulisnya.', $this->translations()[0]['verses']);

        // Carl cannot finish before a peer has reviewed with him
        $this->assertSee(__('checker_not_ready_error'), $this->post($page, ['confirm_step' => 1]));
        $this->assertRedirectedTo(ltrim($page, '/'),
            $this->as($this->mary)->get("/events/checker-tn/$this->eventID/$this->tom/peer-review/1/apply"));
        $this->assertStatus(200, $this->get($page));
        $this->assertTrue($this->json($this->post($page, ['confirm_step' => 1], true))['success']);
        $this->assertSame([1 => ['memberID' => $this->mary, 'done' => 1]], $this->tom()->peerCheck);

        $this->assertRedirectedTo('events', $this->as($this->carl)->post($page, ['confirm_step' => 1]));
        $this->assertSame(6, $this->tom()->otherCheck[1]['done']);
        $this->assertSame(1, (int)$this->chapterRow()->checked);
        $this->assertSame('translating', $this->eventState(), 'The introduction has not been translated');
    }

    public function testEventIsTranslatedOnceIntroductionAndChapterAreChecked(): void
    {
        $this->start([0, 1]);

        // The introduction comes first; with no scripture to read it skips "consume"
        $this->assertStatus(200, $this->as($this->tom)->get($this->translatorPage));
        $this->confirm();
        $this->assertSame(['read-chunk', 0], [$this->tom()->step, (int)$this->tom()->currentChapter]);
        $this->assertSame('[[0]]', $this->chapterRow(0)->chunks);
        $this->confirm();
        $this->assertStatus(200, $this->get($this->translatorPage));
        $this->post('/events/rpc/autosave_chunk', ['eventID' => $this->eventID, 'draft' => 'Pengantar Yudas.'], true);
        $this->confirm(['draft' => 'Pengantar Yudas.']);
        $this->assertStatus(200, $this->get($this->translatorPage));
        $this->confirm();
        $this->assertSame(['pray', [0]], [$this->tom()->step, array_keys($this->tom()->otherCheck)]);

        $this->draftChapter(['Yudas: penulisnya.', 'Kekasih: pembacanya.']);
        $this->assertSame([0, 1], array_keys($this->tom()->otherCheck));

        // Checking the introduction also skips the steps that need scripture
        $this->as($this->carl)->get("/events/checker-tn/$this->eventID/$this->tom/other/0/apply");
        $this->assertStatus(200, $this->get($this->checkerPage(0)));
        $this->post($this->checkerPage(0), ['confirm_step' => 1]);
        $this->assertSame(3, $this->tom()->otherCheck[0]['done']);
        $this->assertStatus(200, $this->get($this->checkerPage(0)));
        $this->post($this->checkerPage(0), ['confirm_step' => 1]);
        $this->assertSame(5, $this->tom()->otherCheck[0]['done']);
        $this->as($this->mary)->get("/events/checker-tn/$this->eventID/$this->tom/peer-review/0/apply");
        $this->assertStatus(200, $this->get($this->checkerPage(0)));
        $this->post($this->checkerPage(0), ['confirm_step' => 1], true);
        $this->as($this->carl)->post($this->checkerPage(0), ['confirm_step' => 1]);
        $this->assertSame(6, $this->tom()->otherCheck[0]['done']);
        $this->assertSame('translating', $this->eventState(), 'Chapter 1 has not been checked yet');

        $this->checkChapter(1);
        $this->assertSame('translated', $this->eventState());
        $this->assertEqualsWithDelta(100, $this->progress('information-tn'), 0.01);
    }
}
