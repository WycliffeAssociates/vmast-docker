<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The review (level 3) check of a revised book through the real pages, for scripture and for SUN, which have
 * pages of their own. Carl reviews the chapters with Mary, another reviewer of the event, as his peer:
 * they read it together, then Carl edits and Mary agrees. The English source is seeded into the cache.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ReviewWorkflowTest extends WorkflowTestCase
{
    private const TRANSLATED = [[1 => 'Ayat satu.', 2 => 'Ayat dua.'], [3 => 'Ayat tiga.', 4 => 'Ayat empat.']];
    /** The revision (level 2) changed the last verse. */
    private const REVISED = [[1 => 'Ayat satu.', 2 => 'Ayat dua.'], [3 => 'Ayat tiga.', 4 => 'Ayat keempat.']];

    private int $carlL3;
    private string $pageName;
    private string $page;

    /** Book project and the name its review pages go by. */
    public static function books(): array
    {
        return ['scripture' => ['ulb', 'review'], 'sun' => ['sun', 'sun-review']];
    }

    /** A revised book of $chapters chapters, all of them given to Carl to review. */
    private function start(string $bookProject, string $pageName, int $chapters = 1): void
    {
        $this->book('jud', 'Jude', $chapters, 65);
        $chapter = ['text' => [1 => 'Verse one.', 2 => 'Verse two.', 3 => 'Verse three.', 4 => 'Verse four.'], 'totalVerses' => 4];
        $this->app['cache']->put('en_ulb_jud', json_encode(['h' => 'Jude'] + array_fill(1, $chapters, $chapter)), 60);

        $this->startEvent($bookProject, 'jud', [], [], ['step' => 'none']);
        self::db()->table('events')->where('eventID', $this->eventID)->update(['state' => 'l3_check']);
        $this->carlL3 = $this->checkerL3($this->carl, $this->eventID);
        $this->checkerL3($this->mary, $this->eventID, ['step' => 'none']);

        for ($n = 1; $n <= $chapters; $n++) {
            $this->chapter($this->trID, $n, ['chunks' => '[[1,2],[3,4]]', 'done' => 1, 'checked' => 1, 'l2checked' => 1,
                'l3memberID' => $this->carl, 'l3chID' => $this->carlL3]);
            foreach (self::TRANSLATED as $chunk => $verses) {
                $this->translation($this->trID, $n, $chunk, [], ['translateDone' => 1, 'translatedVerses' => json_encode([
                    'translator' => ['blind' => '', 'verses' => $verses], 'checker_l2' => ['verses' => self::REVISED[$chunk]], 'checker_l3' => ['verses' => []],
                ])]);
            }
        }
        $this->pageName = $pageName;
        $this->page = "/events/checker-$pageName/$this->eventID";
    }

    /** Carl's reviewer row, with the peer check decoded. */
    private function carl(): object
    {
        $row = self::db()->table('checkers_l3')->where('l3chID', $this->carlL3)->first();
        $row->peerCheck = $row->peerCheck ? json_decode($row->peerCheck, true) : [];
        return $row;
    }

    /** Carl confirms the current step of his page. */
    private function confirm()
    {
        return $this->as($this->carl)->post($this->page, ['confirm_step' => 1]);
    }

    /** Mary confirms her side of the current step of Carl's chapter. */
    private function peerConfirm(int $chapter): array
    {
        return $this->json($this->as($this->mary)->post("$this->page/$this->carl/$chapter", ['confirm_step' => 1], true));
    }

    /** Carl and Mary take Carl's next chapter from "pray" to the end. */
    private function reviewChapter(int $chapter): void
    {
        $this->confirm();                                    // pray → peer review
        $this->as($this->mary)->get("/events/checker/$this->eventID/$this->carl/peer-review-l3/$chapter/apply");
        $this->peerConfirm($chapter);
        $this->confirm();                                    // peer review → peer edit
        $this->peerConfirm($chapter);
        $this->confirm();                                    // peer edit → finished
    }

    #[DataProvider('books')]
    public function testReviewerAndPeerCompleteTheBook(string $bookProject, string $pageName): void
    {
        $this->start($bookProject, $pageName);
        $this->assertStatus(200, $this->as($this->carl)->get($this->page));
        $this->confirm();
        $carl = $this->carl();
        $this->assertSame(['peer-review-l3', 1, [1 => ['memberID' => 0, 'done' => 0]]], [$carl->step, (int)$carl->currentChapter, $carl->peerCheck]);
        $this->assertSee('Ayat keempat.', $this->get($this->page));

        // Carl needs a peer who has read the chapter with him
        $this->assertSee(__('checker_not_ready_error'), $this->confirm());
        $this->assertRedirectedTo("events/checker-$pageName/$this->eventID/$this->carl/1",
            $this->as($this->mary)->get("/events/checker/$this->eventID/$this->carl/peer-review-l3/1/apply"));
        $this->assertStatus(200, $this->get("$this->page/$this->carl/1"));
        $this->assertTrue($this->peerConfirm(1)['success']);
        $this->assertSame([1 => ['memberID' => $this->mary, 'done' => 1]], $this->carl()->peerCheck);

        // Mary cannot agree to the edits before Carl has started them
        $this->assertSame([__('peer_checker_not_ready_error')], $this->peerConfirm(1)['errors']);
        $this->confirm();
        $this->assertSame('peer-edit-l3', $this->carl()->step);
        $this->assertStatus(200, $this->get($this->page));

        // Carl's edit is kept beside the revision; chunks he did not touch start from the revision
        $reviewed = [1 => 'Ayat pertama.', 2 => 'Ayat dua.'];
        $this->assertSame(['success' => true], $this->json($this->post('/events/rpc/autosave_chunk',
            ['eventID' => $this->eventID, 'level' => 'l3', 'chunks' => [$reviewed]], true)));
        $this->assertSee(__('checker_not_ready_error'), $this->confirm());
        $this->assertStatus(200, $this->as($this->mary)->get("$this->page/$this->carl/1"));
        $this->assertTrue($this->peerConfirm(1)['success']);
        $this->assertRedirectedTo('events/', $this->confirm());

        $this->assertSame([$reviewed, self::REVISED[1]], array_column($this->translations('checker_l3'), 'verses'));
        $this->assertSame(self::REVISED, array_column($this->translations('checker_l2'), 'verses'));
        $carl = $this->carl();
        $this->assertSame(['none', [1 => ['memberID' => $this->mary, 'done' => 2]]], [$carl->step, $carl->peerCheck]);
        $this->assertSame(1, (int)$this->chapterRow()->l3checked);
        $this->assertSame('complete', $this->eventState());
        $this->assertEqualsWithDelta(100, $this->progress("information-$pageName"), 0.01);
    }

    #[DataProvider('books')]
    public function testBookIsCompleteOnlyWhenEveryChapterIsReviewed(string $bookProject, string $pageName): void
    {
        $this->start($bookProject, $pageName, 2);

        $this->reviewChapter(1);
        $carl = $this->carl();
        $this->assertSame(['pray', 2], [$carl->step, (int)$carl->currentChapter], 'Carl goes on to his next chapter');
        $this->assertSame('l3_check', $this->eventState());

        $this->reviewChapter(2);
        $this->assertSame([1, 1], [(int)$this->chapterRow(1)->l3checked, (int)$this->chapterRow(2)->l3checked]);
        $this->assertSame('complete', $this->eventState());
    }
}
