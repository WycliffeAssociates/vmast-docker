<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The revision (level 2) check of a translated SUN book through the real pages. Carl revises the chapters
 * Tom translated; Mary, another reviser of the event, does the theological check, which is the only check
 * a SUN revision has. The English source is seeded into the cache.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class SunRevisionWorkflowTest extends WorkflowTestCase
{
    /** Book title, chapter title and the two chunks of verses. */
    private const DRAFT = [[0 => 'JD'], [0 => 'C1'], [1 => 'jd sv js.', 2 => 'mc 2 u.'], [3 => 'bl, i wr.', 4 => 'ft 4 fa.']];

    private int $carlL2;
    private string $page;

    /** A translated book of $chapters chapters, all of them given to Carl to revise. */
    private function start(int $chapters = 1): void
    {
        $this->book('jud', 'Jude', $chapters, 65);
        $chapter = ['text' => [1 => 'Verse one.', 2 => 'Verse two.', 3 => 'Verse three.', 4 => 'Verse four.'], 'totalVerses' => 4];
        $this->app['cache']->put('en_ulb_jud', json_encode(['h' => 'Jude'] + array_fill(1, $chapters, $chapter)), 60);

        $this->startEvent('sun', 'jud', [], [], ['step' => 'none']);
        self::db()->table('events')->where('eventID', $this->eventID)->update(['state' => 'l2_check']);
        $this->carlL2 = $this->checkerL2($this->carl, $this->eventID);
        $this->checkerL2($this->mary, $this->eventID, ['step' => 'none']);

        for ($n = 1; $n <= $chapters; $n++) {
            $this->chapter($this->trID, $n, ['chunks' => '[[0],[0],[1,2],[3,4]]', 'done' => 1, 'checked' => 1,
                'l2memberID' => $this->carl, 'l2chID' => $this->carlL2]);
            foreach (self::DRAFT as $chunk => $verses) {
                $this->translation($this->trID, $n, $chunk, [], ['translateDone' => 1, 'translatedVerses' => json_encode([
                    'translator' => ['verses' => $verses], 'checker_l2' => ['verses' => []], 'checker_l3' => ['verses' => []],
                ])]);
            }
        }
        $this->page = "/events/checker-sun-revision/$this->eventID";
    }

    /** Carl's reviser row, with the theological check decoded. */
    private function carl(): object
    {
        $row = self::db()->table('checkers_l2')->where('l2chID', $this->carlL2)->first();
        $row->peerCheck = $row->peerCheck ? json_decode($row->peerCheck, true) : [];
        return $row;
    }

    /** Carl confirms the current step of his page. */
    private function confirm()
    {
        return $this->as($this->carl)->post($this->page, ['confirm_step' => 1]);
    }

    /** Carl takes his next chapter from "pray" to a finished self-check. */
    private function reviseChapter(): void
    {
        $this->confirm();                                    // pray → consume
        $this->confirm();                                    // consume → self-check
        $this->confirm();                                    // self-check → waiting for the theological check
    }

    /** Mary takes the theological check of Carl's chapter and confirms it. */
    private function theoCheck(int $chapter): void
    {
        $this->assertRedirectedTo("events/checker-sun-revision/$this->eventID/$this->carl/$chapter",
            $this->as($this->mary)->get("/events/checker/$this->eventID/$this->carl/peer-review/$chapter/apply"));
        $this->assertStatus(200, $this->get("$this->page/$this->carl/$chapter"));
        $this->assertRedirectedTo('events', $this->post("$this->page/$this->carl/$chapter", ['confirm_step' => 1]));
    }

    public function testReviserAndTheologicalCheckFinishTheRevision(): void
    {
        $this->start();
        $this->assertStatus(200, $this->as($this->carl)->get($this->page));
        $this->confirm();
        $this->assertSame(['consume', 1], [$this->carl()->step, (int)$this->carl()->currentChapter]);
        $this->assertSee('jd sv js.', $this->get($this->page));
        $this->confirm();
        $this->assertSame('self-check', $this->carl()->step);
        $this->assertSee('jd sv js.', $this->get($this->page));

        // Carl's revision is kept beside Tom's translation; chunks he did not touch start from Tom's
        $revised = [1 => 'jd sv JS.', 2 => 'mc 2 u.'];
        $this->assertSame(['success' => true], $this->json($this->post('/events/rpc/autosave_chunk',
            ['eventID' => $this->eventID, 'level' => 'l2', 'chunks' => [2 => $revised]], true)));
        $this->confirm();
        $this->assertSame([self::DRAFT[0], self::DRAFT[1], $revised, self::DRAFT[3]], array_column($this->translations('checker_l2'), 'verses'));
        $this->assertSame(self::DRAFT, array_column($this->translations(), 'verses'));
        $carl = $this->carl();
        $this->assertSame(['none', [1 => ['memberID' => 0, 'done' => 0]]], [$carl->step, $carl->peerCheck]);
        $this->assertSame(1, (int)$this->chapterRow()->l2checked);
        $this->assertSame('l2_check', $this->eventState());

        // Carl cannot take the check of his own chapter; Mary can
        $this->assertSee(__('cannot_apply_checker'),
            $this->as($this->carl)->get("/events/checker/$this->eventID/$this->carl/peer-review/1/apply"));
        $this->theoCheck(1);
        $this->assertSame([1 => ['memberID' => $this->mary, 'done' => 1]], $this->carl()->peerCheck);
        $this->assertSame('l2_checked', $this->eventState());
        $this->assertEqualsWithDelta(100, $this->progress('information-sun-revision'), 0.01);
    }

    public function testBookIsRevisedOnlyWhenEveryChapterIsChecked(): void
    {
        $this->start(2);
        $this->reviseChapter();
        $this->assertSame(['pray', 2], [$this->carl()->step, (int)$this->carl()->currentChapter], 'Carl goes on to his next chapter');

        // Chapter 1 is checked while chapter 2 is still being revised
        $this->theoCheck(1);
        $this->assertSame('l2_check', $this->eventState());

        $this->reviseChapter();
        $this->assertSame('l2_check', $this->eventState(), 'Chapter 2 waits for its theological check');
        $this->theoCheck(2);
        $this->assertSame('l2_checked', $this->eventState());
    }
}
