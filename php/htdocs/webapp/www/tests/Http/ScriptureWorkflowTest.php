<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The scripture (ULB) translation workflow, step by step through the real pages.
 * Jude into Indonesian: Tom translates chapter 1; Carl and Mary are in the same event and check his work.
 * The English source of Jude (4 verses here) is seeded into the cache, where the app keeps downloaded sources.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ScriptureWorkflowTest extends HttpTestCase
{
    private int $eventID;
    private int $tom;
    private int $carl;
    private int $mary;
    private int $trID;

    protected function setUp(): void
    {
        parent::setUp();
        $this->language('en', 'English');
        $this->language('id', 'Indonesian');
        $this->book('jud', 'Jude', 1, 65);
        $this->app['cache']->put('en_ulb_jud', json_encode(['h' => 'Jude', 1 => [
            'text' => [1 => 'Verse one.', 2 => 'Verse two.', 3 => 'Verse three.', 4 => 'Verse four.'], 'totalVerses' => 4,
        ]]), 60);

        $this->eventID = $this->event($this->project(['targetLang' => 'id']), ['bookCode' => 'jud']);
        foreach (['tom' => 'Tom', 'carl' => 'Carl', 'mary' => 'Mary'] as $who => $name) {
            $this->$who = $this->member(['firstName' => $name, 'lastName' => 'Smith']);
            $this->profile($this->$who, ['en' => [5, 4]], ['complete' => 1]);
            $trID = $this->translator($this->$who, $this->eventID, ['step' => $who === 'tom' ? 'pray' : 'none']);
            if ($who === 'tom') {
                $this->trID = $trID;
                $this->chapter($trID, 1);
            }
        }
    }

    private function as(int $memberID): static
    {
        $_SESSION = [];
        $this->loginAs($memberID);
        return $this;
    }

    /** Tom's translator row, with the check columns decoded. */
    private function tom(): object
    {
        $row = self::db()->table('translators')->where('trID', $this->trID)->first();
        foreach (['verbCheck', 'peerCheck', 'kwCheck', 'crCheck', 'otherCheck'] as $check) {
            $row->$check = $row->$check ? json_decode($row->$check, true) : [];
        }
        return $row;
    }

    /** Tom confirms the current step of his page. */
    private function confirm(array $data = [], string $chapter = '')
    {
        return $this->as($this->tom)->post("/events/translator/$this->eventID$chapter", $data + ['confirm_step' => 1]);
    }

    /** A checker picks up Tom's chapter from the notifications and confirms the check. */
    private function check(int $checker, string $step, int $number = 1, int $chapter = 1): void
    {
        $this->assertRedirectedTo("events/checker/$this->eventID/$this->tom/$chapter",
            $this->as($checker)->get("/events/checker/$this->eventID/$this->tom/$chapter/$step/v$number/apply"));
        $this->assertStatus(200, $this->get("/events/checker/$this->eventID/$this->tom/$chapter"));
        $this->assertSame(['success' => true, 'errors' => ''],
            $this->json($this->post("/events/checker/$this->eventID/$this->tom/$chapter", ['confirm_step' => 1], true)));
    }

    /** Takes Tom's drafted chapter through peer review, keyword check, content review and final review. */
    private function checkChapter(int $chapter = 1): void
    {
        $this->check($this->carl, 'peer-review', 1, $chapter);
        $this->confirm([], "/$chapter");
        $this->check($this->carl, 'keyword-check', 1, $chapter);
        $this->confirm([], "/$chapter");
        $this->check($this->carl, 'content-review', 1, $chapter);
        $this->check($this->mary, 'content-review', 2, $chapter);
        $this->confirm([], "/$chapter");
        $titles = $chapter == 1 ? ['Yudas', 'Pasal 1'] : ["Pasal $chapter"];
        $this->confirm(['chunks' => [...$titles, '|1|Ayat satu. |2|Ayat dua.', '|3|Ayat tiga. |4|Ayat empat.']], "/$chapter");
    }

    private function eventState(): string
    {
        return self::db()->table('events')->where('eventID', $this->eventID)->pluck('state');
    }

    private function translations(): array
    {
        return array_map(fn($t) => json_decode($t->translatedVerses, true)['translator'],
            self::db()->table('translations')->where('eventID', $this->eventID)->orderBy('chunk')->get());
    }

    /** Takes Tom from "pray" to a finished self-check of his next chapter, in chunks [1,2] and [3,4]. */
    private function draftChapter(int $chapter = 1): void
    {
        $this->confirm();                                                           // pray → consume
        $this->confirm();                                                           // consume → verbalize
        $this->as($this->tom)->post('/events/rpc/apply_verb_checker', ['eventID' => $this->eventID, 'chkName' => 'Paul'], true);
        $this->confirm();                                                           // verbalize → chunking
        $this->confirm(['chunks_array' => '[[1,2],[3,4]]']);                        // chunking → read-chunk
        $titles = $chapter == 1 ? ['Yudas', 'Pasal 1'] : ["Pasal $chapter"];
        foreach ([...$titles, 'Ayat satu. Ayat dua.', 'Ayat tiga. Ayat empat.'] as $draft) {
            $this->confirm();                                                       // read-chunk → blind-draft
            $this->confirm(['draft' => $draft]);                                    // blind-draft → next chunk or self-check
        }
        $this->confirm();                                                           // self-check → peer review
    }

    // --- Drafting

    public function testTranslatorGoesFromPrayToChunking(): void
    {
        $page = $this->as($this->tom)->get("/events/translator/$this->eventID");
        $this->assertStatus(200, $page);
        $this->assertSee('Jude', $page);

        $this->assertRedirectedTo("events/translator/$this->eventID", $this->confirm());
        $this->assertSame(['consume', 1], [$this->tom()->step, (int)$this->tom()->currentChapter]);
        $this->assertSee('Verse four.', $this->get("/events/translator/$this->eventID"));

        $this->confirm();
        $this->assertSame('verbalize', $this->tom()->step);

        // Verbalizing needs a partner
        $this->assertSee(__('verb_checker_not_ready_error'), $this->confirm());
        $this->assertSame('verbalize', $this->tom()->step);
        $this->assertSame(['success' => true, 'chkName' => 'Paul'], $this->json(
            $this->post('/events/rpc/apply_verb_checker', ['eventID' => $this->eventID, 'chkName' => 'Paul'], true)));
        $this->confirm();
        $this->assertSame('chunking', $this->tom()->step);
        $this->assertSame([1 => ['memberID' => 'Paul', 'done' => 1]], $this->tom()->verbCheck);
    }

    public function testChunksMustCoverEveryVerseInOrder(): void
    {
        self::db()->table('translators')->where('trID', $this->trID)->update(['step' => 'chunking', 'currentChapter' => 1]);

        foreach (['[[1,2],[4]]', '[[2,3,4]]', '[]', 'nonsense'] as $chunks) {
            $this->assertSee(__('wrong_chunks_error'), $this->confirm(['chunks_array' => $chunks]));
        }
        $this->assertSame('chunking', $this->tom()->step);

        $this->confirm(['chunks_array' => '[[1,2],[3,4]]']);
        $this->assertSame('read-chunk', $this->tom()->step);
        // Chapter 1 also gets a chunk for the book title and one for the chapter title
        $this->assertSame('[[0],[0],[1,2],[3,4]]', self::db()->table('chapters')->where('eventID', $this->eventID)->pluck('chunks'));
    }

    public function testBlindDraftGoesChunkByChunkToSelfCheck(): void
    {
        self::db()->table('translators')->where('trID', $this->trID)->update(['step' => 'read-chunk', 'currentChapter' => 1]);
        self::db()->table('chapters')->where('eventID', $this->eventID)->update(['chunks' => '[[0],[0],[1,2],[3,4]]']);

        $this->confirm();
        $this->assertSame('blind-draft', $this->tom()->step);
        $this->assertSee(__('empty_draft_verses_error'), $this->confirm(['draft' => '  ']));
        $this->assertSame([], $this->translations());

        $this->confirm(['draft' => 'Yudas']);
        $this->assertSame(['read-chunk', 1], [$this->tom()->step, (int)$this->tom()->currentChunk]);

        foreach (['Pasal 1', 'Ayat satu. Ayat dua.', 'Ayat tiga. Ayat empat.'] as $draft) {
            $this->confirm();
            $this->confirm(['draft' => $draft]);
        }
        $this->assertSame('self-check', $this->tom()->step);
        $this->assertSame(['Yudas', 'Pasal 1', 'Ayat satu. Ayat dua.', 'Ayat tiga. Ayat empat.'],
            array_column($this->translations(), 'blind'));
        $this->assertStatus(200, $this->get("/events/translator/$this->eventID"));
    }

    public function testSelfCheckFinishesTheDraftAndAsksForAPeer(): void
    {
        $this->draftChapter();

        $tom = $this->tom();
        $this->assertSame(['none', 0], [$tom->step, (int)$tom->currentChapter]);
        $this->assertSame([1 => ['memberID' => 0, 'done' => 0]], $tom->peerCheck);
        $this->assertSame(1, (int)self::db()->table('chapters')->where('eventID', $this->eventID)->pluck('done'));
        $this->assertSame('translating', self::db()->table('events')->where('eventID', $this->eventID)->pluck('state'));
    }

    // --- Checks

    public function testChapterGoesThroughAllChecksToTranslated(): void
    {
        $this->draftChapter();
        $page = "/$this->eventID/1";

        // Peer review: Tom cannot go on before the checker is done
        $this->assertStatus(200, $this->as($this->tom)->get("/events/translator$page"));
        $this->assertSee(__('checker_not_ready_error'), $this->confirm([], '/1'));
        $this->check($this->carl, 'peer-review');
        $this->confirm([], '/1');
        $this->assertSame([1 => ['memberID' => $this->carl, 'done' => 2]], $this->tom()->peerCheck);

        // Keyword check
        $this->assertSee(__('checker_not_ready_error'), $this->confirm([], '/1'));
        $this->check($this->carl, 'keyword-check');
        $this->confirm([], '/1');
        $this->assertSame([1 => ['memberID' => $this->carl, 'done' => 2]], $this->tom()->kwCheck);

        // Content review needs two checkers
        $this->check($this->carl, 'content-review', 1);
        $this->assertSee(__('checker_not_ready_error'), $this->confirm([], '/1'));
        $this->check($this->mary, 'content-review', 2);
        $this->confirm([], '/1');
        $this->assertSame([1 => ['memberID' => $this->carl, 'memberID2' => $this->mary, 'done' => 2, 'done2' => 1]], $this->tom()->crCheck);

        // Final review: Tom places the verse markers
        $this->assertStatus(200, $this->as($this->tom)->get("/events/translator$page"));
        $this->assertSee(__('not_equal_verse_markers'), $this->confirm(['chunks' => ['Yudas', 'Pasal 1', 'Ayat satu. Ayat dua.', '|3|Ayat tiga. |4|Ayat empat.']], '/1'));
        $this->confirm(['chunks' => ['Yudas', 'Pasal 1', '|1|Ayat satu. |2|Ayat dua.', '|3|Ayat tiga. |4|Ayat empat.']], '/1');

        $this->assertSame([[0 => 'Yudas'], [0 => 'Pasal 1'], [1 => 'Ayat satu.', 2 => 'Ayat dua.'], [3 => 'Ayat tiga.', 4 => 'Ayat empat.']],
            array_column($this->translations(), 'verses'));
        $tom = $this->tom();
        $this->assertSame(['none', [1 => ['memberID' => 0, 'done' => 1]]], [$tom->step, $tom->otherCheck]);
        $this->assertSame('translated', self::db()->table('events')->where('eventID', $this->eventID)->pluck('state'));

        // The information page now shows the book as complete
        $this->eventAdmin($this->mary, $this->eventID);
        $info = $this->json($this->as($this->mary)->get("/events/information/$this->eventID", true));
        $this->assertEqualsWithDelta(100, $info['progress'], 0.01);
    }

    public function testCheckersMustBeInTheEventAndCannotCheckTheirOwnChapter(): void
    {
        $this->draftChapter();
        $outsider = $this->member();
        $this->profile($outsider, ['en' => [5, 4]], ['complete' => 1]);

        foreach ([$outsider, $this->tom] as $memberID) {
            $this->assertSee(__('cannot_apply_checker'),
                $this->as($memberID)->get("/events/checker/$this->eventID/$this->tom/1/peer-review/v1/apply"));
        }
        $this->assertSame([1 => ['memberID' => 0, 'done' => 0]], $this->tom()->peerCheck);

        // A check that is taken cannot be taken again
        $this->check($this->carl, 'peer-review');
        $this->assertSee(__('cannot_apply_checker'),
            $this->as($this->mary)->get("/events/checker/$this->eventID/$this->tom/1/peer-review/v1/apply"));
        $this->assertSee(__('checker_event_error'), $this->get("/events/checker/$this->eventID/$this->tom/1"));
    }

    // --- More than one chapter

    public function testBookIsTranslatedOnlyWhenEveryChapterIsChecked(): void
    {
        // Titus, cut to two chapters of 4 verses; Tom translates both
        $this->book('tit', 'Titus', 2, 57);
        $chapter = ['text' => [1 => 'Verse one.', 2 => 'Verse two.', 3 => 'Verse three.', 4 => 'Verse four.'], 'totalVerses' => 4];
        $this->app['cache']->put('en_ulb_tit', json_encode(['h' => 'Titus', 1 => $chapter, 2 => $chapter]), 60);
        $this->eventID = $this->event($this->project(['targetLang' => 'id', 'bookProject' => 'udb']), ['bookCode' => 'tit']);
        $this->trID = $this->translator($this->tom, $this->eventID, ['step' => 'pray']);
        $this->translator($this->carl, $this->eventID, ['step' => 'none']);
        $this->translator($this->mary, $this->eventID, ['step' => 'none']);
        $this->chapter($this->trID, 1);
        $this->chapter($this->trID, 2);

        $this->draftChapter(1);
        $this->assertSame('pray', $this->tom()->step, 'Tom goes on to his next chapter');
        $this->draftChapter(2);
        $this->assertSame([1, 2], array_keys($this->tom()->peerCheck));

        $this->checkChapter(1);
        $this->assertSame('translating', $this->eventState(), 'Chapter 2 has not been checked yet');

        $this->checkChapter(2);
        $this->assertSame('translated', $this->eventState());
    }

    // --- Scripture input mode: verses are typed in directly, without checks

    public function testScriptureInputGoesFromTypingStraightToTranslated(): void
    {
        self::db()->table('events')->where('eventID', $this->eventID)->update(['inputMode' => 'scripture-input']);
        $save = fn(array $verses) => $this->json($this->as($this->tom)->post('/events/rpc/autosave_im_verse',
            ['eventID' => $this->eventID, 'verses' => $verses], true));

        $this->confirm();
        $this->assertSame('multi-draft', $this->tom()->step);
        $this->assertStatus(200, $this->get("/events/translator/$this->eventID"));

        // Chunks 0 and 1 are kept for the book and chapter titles; each verse is its own chunk
        $this->assertTrue($save(['2:1' => 'Ayat satu.', '3:2' => 'Ayat dua.'])['success']);
        $this->assertSee(__('not_equal_verse_markers'), $this->confirm());
        $this->assertTrue($save(['2:1' => 'Ayat satu.', '3:2' => 'Ayat dua.', '4:3' => 'Ayat tiga.', '5:4' => 'Ayat empat.'])['success']);

        $this->confirm();
        $this->assertSame('self-check', $this->tom()->step);
        $this->assertSame('[[0],[0],[1],[2],[3],[4]]', self::db()->table('chapters')->where('eventID', $this->eventID)->pluck('chunks'));
        $this->assertSame([[0 => 'Jude'], [0 => 'Chapter 1'], [1 => 'Ayat satu.'], [2 => 'Ayat dua.'], [3 => 'Ayat tiga.'], [4 => 'Ayat empat.']],
            array_column($this->translations(), 'verses'));
        $this->assertStatus(200, $this->get("/events/translator/$this->eventID"));

        $this->confirm();
        $this->assertSame('translated', $this->eventState());
        $this->assertSame('none', $this->tom()->step);
    }
}
