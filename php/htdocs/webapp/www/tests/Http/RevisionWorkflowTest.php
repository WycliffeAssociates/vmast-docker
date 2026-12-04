<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The revision (level 2) check of a translated scripture book through the real pages. Carl revises the chapters
 * Tom translated; Mary, another reviser of the event, takes the peer review, keyword check and
 * verse-by-verse check with him. The English source is seeded into the cache.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class RevisionWorkflowTest extends WorkflowTestCase
{
    private const DRAFT = [[1 => 'Ayat satu.', 2 => 'Ayat dua.'], [3 => 'Ayat tiga.', 4 => 'Ayat empat.']];

    private int $carlL2;
    private string $page;

    /** A translated book of $chapters chapters, all of them given to Carl to revise. */
    private function start(int $chapters = 1, string $mode = 'major'): void
    {
        $this->book('jud', 'Jude', $chapters, 65);
        $chapter = ['text' => [1 => 'Verse one.', 2 => 'Verse two.', 3 => 'Verse three.', 4 => 'Verse four.'], 'totalVerses' => 4];
        $this->app['cache']->put('en_ulb_jud', json_encode(['h' => 'Jude'] + array_fill(1, $chapters, $chapter)), 60);

        $this->startEvent('ulb', 'jud', [], [], ['step' => 'none']);
        self::db()->table('events')->where('eventID', $this->eventID)->update(['state' => 'l2_check', 'revisionMode' => $mode]);
        $this->carlL2 = $this->checkerL2($this->carl, $this->eventID);
        $this->checkerL2($this->mary, $this->eventID, ['step' => 'none']);

        for ($n = 1; $n <= $chapters; $n++) {
            $this->chapter($this->trID, $n, ['chunks' => '[[1,2],[3,4]]', 'done' => 1, 'checked' => 1,
                'l2memberID' => $this->carl, 'l2chID' => $this->carlL2]);
            foreach (self::DRAFT as $chunk => $verses) {
                $this->translation($this->trID, $n, $chunk, [], ['translateDone' => 1, 'translatedVerses' => json_encode([
                    'translator' => ['blind' => '', 'verses' => $verses], 'checker_l2' => ['verses' => []], 'checker_l3' => ['verses' => []],
                ])]);
            }
        }
        $this->page = "/events/checker-revision/$this->eventID";
    }

    /** Carl's reviser row, with the check columns decoded. */
    private function carl(): object
    {
        $row = self::db()->table('checkers_l2')->where('l2chID', $this->carlL2)->first();
        foreach (['peerCheck', 'kwCheck', 'crCheck'] as $check) {
            $row->$check = $row->$check ? json_decode($row->$check, true) : [];
        }
        return $row;
    }

    /** Carl confirms the current step of his page. */
    private function confirm(string $chapter = '', array $data = [])
    {
        return $this->as($this->carl)->post($this->page . $chapter, $data + ['confirm_step' => 1]);
    }

    /** Carl takes his next chapter from "pray" to a finished self-check. */
    private function reviseChapter(): void
    {
        $this->confirm();                                    // pray → consume
        $this->confirm();                                    // consume → self-check
        $this->confirm();                                    // self-check → waiting for the first check
    }

    /** Mary takes the open check of Carl's chapter and approves it. */
    private function approve(string $step, int $chapter = 1): void
    {
        $this->assertRedirectedTo("events/checker-revision/$this->eventID/$this->carl/$chapter",
            $this->as($this->mary)->get("/events/checker/$this->eventID/$this->carl/$step/$chapter/apply"));
        $this->assertStatus(200, $this->get("$this->page/$this->carl/$chapter"));
        $this->assertTrue($this->json($this->post("$this->page/$this->carl/$chapter", ['confirm_step' => 1], true))['success']);
    }

    public function testReviserGoesFromPrayToSelfCheck(): void
    {
        $this->start();
        $this->assertStatus(200, $this->as($this->carl)->get($this->page));
        $this->confirm();
        $this->assertSame(['consume', 1], [$this->carl()->step, (int)$this->carl()->currentChapter]);
        $this->assertSee('Verse one.', $this->get($this->page));
        $this->confirm();
        $this->assertSame('self-check', $this->carl()->step);
        $this->assertSee('Ayat satu.', $this->get($this->page));

        // Carl's revision is kept beside Tom's translation; chunks he did not touch start from Tom's
        $revised = [1 => 'Ayat pertama.', 2 => 'Ayat dua.'];
        $this->assertSame(['success' => true], $this->json($this->post('/events/rpc/autosave_chunk',
            ['eventID' => $this->eventID, 'level' => 'l2', 'chunks' => [$revised]], true)));
        $this->confirm();
        $this->assertSame([$revised, self::DRAFT[1]], array_column($this->translations('checker_l2'), 'verses'));
        $this->assertSame(self::DRAFT, array_column($this->translations(), 'verses'));

        $carl = $this->carl();
        $this->assertSame(['none', [1 => ['memberID' => 0, 'done' => 0]], []], [$carl->step, $carl->peerCheck, $carl->kwCheck]);
        $this->assertSame(1, (int)$this->chapterRow()->l2checked);
        $this->assertSame('l2_check', $this->eventState());
    }

    public function testMinorRevisionSkipsThePeerReview(): void
    {
        $this->start(1, 'minor');
        $this->reviseChapter();

        $carl = $this->carl();
        $this->assertSame([[], [1 => ['memberID' => 0, 'done' => 0]]], [$carl->peerCheck, $carl->kwCheck]);
    }

    public function testThreeChecksFinishTheRevision(): void
    {
        $this->start();
        $this->reviseChapter();

        // Each check needs another reviser before Carl can go on
        $this->assertStatus(200, $this->as($this->carl)->get("$this->page/1"));
        $this->assertSee(__('checker_not_ready_error'), $this->confirm('/1'));
        $this->approve('peer-review');
        $this->assertSame([1 => ['memberID' => $this->mary, 'done' => 1]], $this->carl()->peerCheck);
        $this->assertRedirectedTo("events/checker-revision/$this->eventID/1", $this->confirm('/1'));
        $carl = $this->carl();
        $this->assertSame([2, [1 => ['memberID' => 0, 'done' => 0]]], [$carl->peerCheck[1]['done'], $carl->kwCheck]);

        $this->assertStatus(200, $this->get("$this->page/1"));
        $this->assertSee(__('checker_not_ready_error'), $this->confirm('/1'));
        $this->approve('keyword-check');
        $this->confirm('/1');
        $carl = $this->carl();
        $this->assertSame([2, [1 => ['memberID' => 0, 'done' => 0]]], [$carl->kwCheck[1]['done'], $carl->crCheck]);

        $this->assertStatus(200, $this->get("$this->page/1"));
        $this->assertSee(__('checker_not_ready_error'), $this->confirm('/1'));
        $this->assertSame('l2_check', $this->eventState());
        $this->approve('content-review');
        $this->confirm('/1');

        $this->assertSame([1 => ['memberID' => $this->mary, 'done' => 2]], $this->carl()->crCheck);
        $this->assertSame('l2_checked', $this->eventState());
        $this->assertEqualsWithDelta(100, $this->progress('information-revision'), 0.01);
    }

    public function testBookIsNotRevisedWhileAChapterIsStillInItsLastCheck(): void
    {
        $this->start(2);
        $this->reviseChapter();
        $this->reviseChapter();
        $this->assertSame([1, 1], [(int)$this->chapterRow(1)->l2checked, (int)$this->chapterRow(2)->l2checked]);

        // Chapter 1 stops in the last check: Mary has approved it, Carl has not finished it
        foreach (['peer-review', 'keyword-check'] as $step) {
            $this->approve($step, 1);
            $this->confirm('/1');
        }
        $this->approve('content-review', 1);
        $this->assertSame(1, $this->carl()->crCheck[1]['done']);

        // Chapter 2 goes all the way
        foreach (['peer-review', 'keyword-check', 'content-review'] as $step) {
            $this->approve($step, 2);
            $this->confirm('/2');
        }
        $this->assertSame(2, $this->carl()->crCheck[2]['done']);
        $this->assertSame('l2_check', $this->eventState(), 'Chapter 1 is not finished');

        $this->confirm('/1');
        $this->assertSame('l2_checked', $this->eventState());
    }
}
