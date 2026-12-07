<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The review (level 3) check of translated notes (TN) through the real pages. Carl reviews the introduction
 * (chapter 0) and chapter 1 of Jude with Mary as his peer. The notes are read beside the reviewed scripture
 * of the same language, so the review needs a completed ULB event for the book.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class NotesReviewWorkflowTest extends WorkflowTestCase
{
    /** Chapter => the notes of its chunks as Tom translated them; the checker changed the last one. */
    private const TRANSLATED = [0 => ['Pengantar Yudas.'], 1 => ['Yudas: penulisnya.', 'Kekasih: pembaca']];
    private const CHECKED = [0 => ['Pengantar Yudas.'], 1 => ['Yudas: penulisnya.', 'Kekasih: pembacanya.']];

    private int $carlL3;
    private string $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->book('jud', 'Jude', 1, 65);
        $this->startEvent('tn', 'jud', [], ['resLangID' => 'en'], ['step' => 'none']);
        self::db()->table('events')->where('eventID', $this->eventID)->update(['state' => 'l3_check']);
        $this->carlL3 = $this->checkerL3($this->carl, $this->eventID, ['currentChapter' => -1]);
        $this->checkerL3($this->mary, $this->eventID, ['step' => 'none', 'currentChapter' => -1]);

        foreach (self::TRANSLATED as $chapter => $notes) {
            $this->chapter($this->trID, $chapter, ['chunks' => $chapter ? '[[1,2],[3,4]]' : '[[0]]', 'done' => 1, 'checked' => 1,
                'l3memberID' => $this->carl, 'l3chID' => $this->carlL3]);
            foreach ($notes as $chunk => $note) {
                $this->translation($this->trID, $chapter, $chunk, [], ['translateDone' => 1, 'translatedVerses' => json_encode([
                    'translator' => ['verses' => $note], 'checker' => ['verses' => self::CHECKED[$chapter][$chunk]], 'checker_l3' => ['verses' => ''],
                ])]);
            }
        }
        $this->page = "/events/checker-tn-review/$this->eventID";
    }

    /** The reviewed scripture of the same book and language, in an event of its own. */
    private function completeScripture(): void
    {
        $glID = self::db()->table('projects')->join('events', 'events.projectID', '=', 'projects.projectID')
            ->where('eventID', $this->eventID)->pluck('glID');
        $eventID = $this->event($this->project(['glID' => $glID, 'targetLang' => 'id']), ['bookCode' => 'jud', 'state' => 'complete']);
        $trID = $this->translator($this->tom, $eventID, ['step' => 'none']);
        foreach ([[1 => 'Ayat satu.', 2 => 'Ayat dua.'], [3 => 'Ayat tiga.', 4 => 'Ayat empat.']] as $chunk => $verses) {
            $this->translation($trID, 1, $chunk, [], ['translateDone' => 1, 'translatedVerses' => json_encode([
                'translator' => ['blind' => '', 'verses' => $verses], 'checker_l2' => ['verses' => $verses], 'checker_l3' => ['verses' => $verses],
            ])]);
        }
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

    public function testReviewNeedsTheReviewedScriptureOfTheBook(): void
    {
        $this->confirm();
        $this->assertSee(__('l2_l3_event_notexist_error'), $this->as($this->carl)->get($this->page));
    }

    public function testReviewerAndPeerCompleteTheBook(): void
    {
        $this->completeScripture();

        // The introduction comes first
        $this->assertStatus(200, $this->as($this->carl)->get($this->page));
        $this->confirm();
        $carl = $this->carl();
        $this->assertSame(['peer-review-l3', 0, [0 => ['memberID' => 0, 'done' => 0]]], [$carl->step, (int)$carl->currentChapter, $carl->peerCheck]);
        $this->assertSee('Pengantar Yudas.', $this->get($this->page));

        // Carl needs a peer who has read the chapter with him
        $this->assertSee(__('checker_not_ready_error'), $this->confirm());
        $this->assertRedirectedTo("events/checker-tn-review/$this->eventID/$this->carl/0",
            $this->as($this->mary)->get("/events/checker/$this->eventID/$this->carl/peer-review-l3/0/apply"));
        $this->assertStatus(200, $this->get("$this->page/$this->carl/0"));
        $this->assertTrue($this->peerConfirm(0)['success']);
        $this->confirm();
        $this->assertSame('peer-edit-l3', $this->carl()->step);
        $this->assertStatus(200, $this->get($this->page));
        $this->assertTrue($this->peerConfirm(0)['success']);
        $this->confirm();

        $carl = $this->carl();
        $this->assertSame(['pray', 1, 2], [$carl->step, (int)$carl->currentChapter, $carl->peerCheck[0]['done']]);
        $this->assertSame(1, (int)$this->chapterRow(0)->l3checked);
        $this->assertSame('l3_check', $this->eventState(), 'Chapter 1 has not been reviewed');

        // Chapter 1 is read beside the reviewed scripture
        $this->confirm();
        $page = $this->as($this->carl)->get($this->page);
        $this->assertSee('Ayat satu.', $page);
        $this->assertSee('Kekasih: pembacanya.', $page);
        $this->as($this->mary)->get("/events/checker/$this->eventID/$this->carl/peer-review-l3/1/apply");
        $this->peerConfirm(1);
        $this->confirm();

        // Carl's edit is kept beside the checked notes; chunks he did not touch start from the checked notes
        $this->assertSame(['success' => true], $this->json($this->as($this->carl)->post('/events/rpc/autosave_chunk',
            ['eventID' => $this->eventID, 'level' => 'l3', 'chunks' => ['Yudas: penulis surat ini.']], true)));
        $this->peerConfirm(1);
        $this->assertRedirectedTo('events/', $this->confirm());

        $this->assertSame(['Pengantar Yudas.', 'Yudas: penulis surat ini.', 'Kekasih: pembacanya.'], array_column($this->translations('checker_l3'), 'verses'));
        $this->assertSame(array_merge(...self::CHECKED), array_column($this->translations('checker'), 'verses'));
        $this->assertSame('none', $this->carl()->step);
        $this->assertSame(1, (int)$this->chapterRow(1)->l3checked);
        $this->assertSame('complete', $this->eventState());
        $this->assertEqualsWithDelta(100, $this->progress('information-tn-review'), 0.01);
    }
}
