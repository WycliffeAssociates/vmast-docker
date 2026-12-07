<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What a facilitator does on the manage pages of an event: start it, give chapters to members and take them
 * away, move a member a step back, and look after the members themselves. Fay is the facilitator (an admin of
 * the event); Tom, Carl and Mary are its members. The book is Jude with two chapters.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ManageTest extends WorkflowTestCase
{
    private const VERSES = [[1 => 'Ayat satu.', 2 => 'Ayat dua.'], [3 => 'Ayat tiga.', 4 => 'Ayat empat.']];

    private int $fay;

    protected function setUp(): void
    {
        parent::setUp();
        $this->book('jud', 'Jude', 2, 65);
        $this->fay = $this->member(['firstName' => 'Fay', 'lastName' => 'Smith']);
        $this->profile($this->fay, ['en' => [5, 4]], ['complete' => 1]);
    }

    /** An event of $bookProject in $state with Fay as its facilitator; Tom has $chapters. */
    private function start(string $bookProject = 'ulb', array $chapters = [], string $state = 'translating', array $tom = []): void
    {
        $this->startEvent($bookProject, 'jud', $chapters, [], $tom + ['step' => $chapters ? 'pray' : 'none']);
        $this->eventAdmin($this->fay, $this->eventID);
        $this->setState($state);
    }

    private function setState(string $state): void
    {
        self::db()->table('events')->where('eventID', $this->eventID)->update(['state' => $state]);
    }

    /** Fay (or $as) sends a manage action; the event is added to $data. */
    private function act(string $action, array $data, ?int $as = null): array
    {
        return $this->json($this->as($as ?? $this->fay)->post("/events/rpc/$action", $data + ['eventID' => $this->eventID], true));
    }

    private function assign(string $action, int $memberID, int $chapter, array $data = []): array
    {
        return $this->act('assign_chapter', $data + ['action' => $action, 'memberID' => $memberID, 'chapter' => $chapter]);
    }

    private function moveBack(int $chapter, array $data = [], ?int $memberID = null): array
    {
        return $this->act('move_step_back', $data + ['memberID' => $memberID ?? $this->tom, 'chapter' => $chapter]);
    }

    /** Tom's draft of $chapter: its two chunks, translated. */
    private function draft(int $chapter): void
    {
        self::db()->table('chapters')->where(['eventID' => $this->eventID, 'chapter' => $chapter])->update(['chunks' => '[[1,2],[3,4]]']);
        foreach (self::VERSES as $chunk => $verses) {
            $this->translation($this->trID, $chapter, $chunk, $verses);
        }
    }

    private function updateTom(array $row): void
    {
        self::db()->table('translators')->where('trID', $this->trID)->update(array_map(
            fn($value) => is_array($value) ? json_encode($value) : $value, $row));
    }

    private function translationsOf(int $chapter): int
    {
        return self::db()->table('translations')->where(['eventID' => $this->eventID, 'chapter' => $chapter])->count();
    }

    // --- Pages

    public function testManagePagesAreForTheFacilitator(): void
    {
        $this->start('ulb', [1]);

        $page = $this->as($this->fay)->get("/events/manage/$this->eventID");
        $this->assertStatus(200, $page);
        $this->assertSee('Tom', $page);
        $this->assertRedirectedTo('events', $this->as($this->tom)->get("/events/manage/$this->eventID"));
        $this->assertStatus(200, $this->as($this->fay)->get("/events/manage-revision/$this->eventID"));

        // The review page is only there once the event is in level 3
        $this->assertRedirectedTo('events', $this->get("/events/manage-review/$this->eventID"));
        $this->setState('l3_check');
        $this->assertStatus(200, $this->get("/events/manage-review/$this->eventID"));
    }

    public function testManagePageOfAnUnknownEventSaysSo(): void
    {
        $this->start();

        $this->assertSee(__('empty_or_not_permitted_event_error'), $this->as($this->fay)->get('/events/manage/999999'));
    }

    // --- Starting the event

    public function testEventStartsOnceAChapterIsAssigned(): void
    {
        $this->start('ulb', [], 'started');
        $page = "/events/manage/$this->eventID";

        $this->assertSee(__('event_chapters_error'), $this->as($this->fay)->post($page, ['submit' => 1]));
        $this->assertSame('started', $this->eventState());

        // Assigning and taking away chapters is preparation: it does not start the event
        $this->assertTrue($this->assign('add', $this->tom, 1)['success']);
        $this->assertTrue($this->assign('add', $this->tom, 2)['success']);
        $this->assertTrue($this->assign('delete', $this->tom, 2)['success']);
        $this->assertSame('started', $this->eventState());

        $this->assertRedirectedTo("events/manage/$this->eventID", $this->as($this->fay)->post($page, ['submit' => 1]));
        $this->assertSame('translating', $this->eventState());
    }

    // --- Chapters

    public function testChaptersAreGivenToTranslatorsOneEach(): void
    {
        $this->start();

        $this->assertSame(__('not_enough_rights_error'), $this->act('assign_chapter', ['action' => 'add', 'memberID' => $this->tom, 'chapter' => 1], $this->carl)['error']);
        $this->assertTrue($this->assign('add', $this->tom, 1)['success']);
        $this->assertSame(['pray', $this->tom], [$this->tom()->step, (int)$this->chapterRow(1)->memberID], 'A member without work gets to work');

        $this->assertSame(__('chapter_already_assigned_error'), $this->assign('add', $this->carl, 1)['error']);
        $this->assertFalse($this->assign('add', $this->tom, 3)['success'], 'Jude has two chapters');

        // Only from the member who has it
        $this->assertFalse($this->assign('delete', $this->carl, 1)['success']);
        $this->assertSame($this->tom, (int)$this->chapterRow(1)->memberID);

        $this->assertTrue($this->assign('delete', $this->tom, 1)['success']);
        $this->assertSame(0, self::db()->table('chapters')->where('eventID', $this->eventID)->count());
        $this->assertSame('none', $this->tom()->step, 'A member with no chapters left has no work');
    }

    public function testTakingAwayAChapterWithATranslationAsksFirstThenRemovesTheWork(): void
    {
        $this->start('ulb', [1, 2]);
        $this->draft(1);
        $this->updateTom(['step' => 'self-check', 'currentChapter' => 1, 'verbCheck' => [1 => ['memberID' => $this->carl, 'done' => 1]]]);

        $asked = $this->assign('delete', $this->tom, 1);
        $this->assertSame([false, 2, __('event_translating_exit_error')], [$asked['success'], $asked['confirm'], $asked['message']]);
        $this->assertSame(2, $this->translationsOf(1), 'Nothing is removed before the facilitator confirms');

        $this->assertTrue($this->assign('delete', $this->tom, 1, ['confirm' => 2])['success']);
        $this->assertSame(0, $this->translationsOf(1));
        $tom = $this->tom();
        $this->assertSame(['pray', 0, []], [$tom->step, (int)$tom->currentChapter, $tom->verbCheck], 'Tom starts over with his other chapter');
        $this->assertSame([2], array_map('intval', self::db()->table('chapters')->where('eventID', $this->eventID)->lists('chapter')));
    }

    public function testTakingAChapterFromAFinishedBookReopensItOnlyWhenConfirmed(): void
    {
        $this->start('ulb', [1, 2], 'translated', ['step' => 'none']);
        self::db()->table('chapters')->where('eventID', $this->eventID)->update(['done' => 1]);
        $this->draft(1);

        $asked = $this->assign('delete', $this->tom, 1);
        $this->assertSame([1, __('event_finished_error')], [$asked['confirm'], $asked['message']]);
        $asked = $this->assign('delete', $this->tom, 1, ['confirm' => 1]);
        $this->assertSame(2, $asked['confirm'], 'Then it asks about the translation');
        $this->assertSame('translated', $this->eventState(), 'Asking changes nothing');

        $this->assertTrue($this->assign('delete', $this->tom, 1, ['confirm' => 2])['success']);
        $this->assertSame('translating', $this->eventState());

        // Once the next level has begun, level 1 is closed
        $this->setState('l2_check');
        $this->assertSame(__('event_finished_not_possible_error'), $this->assign('delete', $this->tom, 2, ['confirm' => 2])['error']);
        $this->assertSame($this->tom, (int)$this->chapterRow(2)->memberID);
    }

    // --- Moving a step back

    public function testFacilitatorMovesATranslatorOneStepBack(): void
    {
        $this->start('ulb', [1]);
        $this->draft(1);
        $this->updateTom(['step' => 'self-check', 'currentChapter' => 1, 'currentChunk' => 1]);

        $this->assertSame(__('not_enough_rights_error'), $this->act('move_step_back', ['memberID' => $this->tom, 'chapter' => 1], $this->carl)['error']);

        // The facilitator is asked first, with the member and the step named
        $asked = $this->moveBack(1);
        $this->assertSame([false, 2], [$asked['success'], $asked['confirm']]);
        $this->assertStringContainsString('Tom S.', $asked['message']);
        $this->assertSame('self-check', $this->tom()->step);

        // Self-check → blind draft, from the first chunk
        $this->assertTrue($this->moveBack(1, ['confirm' => 2])['success']);
        $this->assertSame(['read-chunk', 0], [$this->tom()->step, (int)$this->tom()->currentChunk]);
        $this->assertSame(2, $this->translationsOf(1), 'The draft stays');

        // Back once more, to chunking: that would lose the draft, so it is asked too
        $asked = $this->moveBack(1, ['confirm' => 2]);
        $this->assertSame([3, __('chapter_has_translation')], [$asked['confirm'], $asked['message']]);
        $this->assertSame(2, $this->translationsOf(1));
        $this->assertTrue($this->moveBack(1, ['confirm' => 3])['success']);
        $this->assertSame(['chunking', 0, '[]'], [$this->tom()->step, $this->translationsOf(1), $this->chapterRow(1)->chunks]);
    }

    public function testChapterInACheckGoesBackToTheStepBefore(): void
    {
        $this->start('ulb', [1], 'translating', ['step' => 'none']);
        $this->draft(1);
        self::db()->table('chapters')->where('eventID', $this->eventID)->update(['done' => 1]);
        $open = ['memberID' => 0, 'done' => 0];
        $this->updateTom(['peerCheck' => [1 => ['memberID' => $this->carl, 'done' => 2]], 'kwCheck' => [1 => ['memberID' => $this->carl, 'done' => 1]]]);

        // Keyword check → peer review: the keyword check is dropped, the peer review is open again
        $this->assertTrue($this->moveBack(1, ['confirm' => 2])['success']);
        $tom = $this->tom();
        $this->assertSame([[1 => $open], []], [$tom->peerCheck, $tom->kwCheck]);

        // Peer review → self-check: the chapter is Tom's again and not done
        $this->assertTrue($this->moveBack(1, ['confirm' => 2])['success']);
        $tom = $this->tom();
        $this->assertSame(['self-check', 1, [], 0], [$tom->step, (int)$tom->currentChapter, $tom->peerCheck, (int)$this->chapterRow(1)->done]);
    }

    public function testMovingBackInAFinishedBookReopensItOnlyWhenConfirmed(): void
    {
        $this->start('ulb', [1], 'translated', ['step' => 'none']);
        $this->draft(1);
        self::db()->table('chapters')->where('eventID', $this->eventID)->update(['done' => 1]);
        $done = fn(int $n) => [1 => ['memberID' => $this->carl, 'done' => $n]];
        $this->updateTom(['verbCheck' => $done(1), 'peerCheck' => $done(2), 'kwCheck' => $done(2),
            'crCheck' => [1 => ['memberID' => $this->carl, 'done' => 2, 'memberID2' => $this->mary, 'done2' => 1]], 'otherCheck' => $done(1)]);

        $asked = $this->moveBack(1);
        $this->assertSame([1, __('event_finished_error')], [$asked['confirm'], $asked['message']]);
        $asked = $this->moveBack(1, ['confirm' => 1]);
        $this->assertSame(2, $asked['confirm'], 'Then it asks about the step');
        $this->assertSame('translated', $this->eventState(), 'Asking changes nothing');

        // Finished → final review
        $this->assertTrue($this->moveBack(1, ['confirm' => 2])['success']);
        $this->assertSame(['translating', [1 => ['memberID' => 0, 'done' => 0]]], [$this->eventState(), $this->tom()->otherCheck]);
    }

    // --- Revision and review

    /** The book is translated; Carl is a reviser (level 2) or reviewer (level 3) of it with nothing to do yet. */
    private function checking(int $level): int
    {
        $this->start('ulb', [1, 2], $level == 2 ? 'l2_recruit' : 'l3_recruit', ['step' => 'none']);
        self::db()->table('chapters')->where('eventID', $this->eventID)->update(['done' => 1, 'checked' => 1, 'l2checked' => (int)($level == 3)]);
        foreach ([1, 2] as $chapter) {
            foreach (self::VERSES as $chunk => $verses) {
                $this->translation($this->trID, $chapter, $chunk, [], ['translateDone' => 1, 'translatedVerses' => json_encode([
                    'translator' => ['verses' => $verses], 'checker_l2' => ['verses' => $level == 3 ? $verses : []], 'checker_l3' => ['verses' => []],
                ])]);
            }
        }
        return $level == 2 ? $this->checkerL2($this->carl, $this->eventID, ['step' => 'none']) : $this->checkerL3($this->carl, $this->eventID, ['step' => 'none']);
    }

    private function checker(string $table, int $id): object
    {
        $row = self::db()->table($table)->where($table == 'checkers_l2' ? 'l2chID' : 'l3chID', $id)->first();
        foreach (['peerCheck', 'kwCheck', 'crCheck'] as $check) {
            $row->$check = !empty($row->$check) ? json_decode($row->$check, true) : [];
        }
        return $row;
    }

    public function testRevisionStartsOnceAChapterIsGivenToAReviser(): void
    {
        $l2chID = $this->checking(2);
        $page = "/events/manage-revision/$this->eventID";

        $this->assertSee(__('event_chapters_error'), $this->as($this->fay)->post($page, ['submit' => 1]));
        $this->assertTrue($this->assign('add', $this->carl, 1, ['manageMode' => 'l2'])['success']);
        $chapter = $this->chapterRow(1);
        $this->assertSame([$this->carl, $l2chID, 'pray'], [(int)$chapter->l2memberID, (int)$chapter->l2chID, $this->checker('checkers_l2', $l2chID)->step]);
        $this->assertSame(__('chapter_already_assigned_error'), $this->assign('add', $this->mary, 1, ['manageMode' => 'l2'])['error']);
        $this->assertSame('l2_recruit', $this->eventState());

        $this->assertRedirectedTo("events/manage-revision/$this->eventID", $this->as($this->fay)->post($page, ['submit' => 1]));
        $this->assertSame('l2_check', $this->eventState());
    }

    public function testTakingAwayARevisedChapterRemovesTheRevisionNotTheTranslation(): void
    {
        $l2chID = $this->checking(2);
        $this->setState('l2_check');
        $this->assign('add', $this->carl, 1, ['manageMode' => 'l2']);
        $translation = self::db()->table('translations')->where(['eventID' => $this->eventID, 'chapter' => 1, 'chunk' => 0]);
        $translation->update(['translatedVerses' => json_encode(['translator' => ['verses' => self::VERSES[0]],
            'checker_l2' => ['verses' => [1 => 'Ayat pertama.', 2 => 'Ayat dua.']], 'checker_l3' => ['verses' => []]])]);
        self::db()->table('checkers_l2')->where('l2chID', $l2chID)->update(['step' => 'self-check', 'currentChapter' => 1]);

        $asked = $this->assign('delete', $this->carl, 1, ['manageMode' => 'l2']);
        $this->assertSame(2, $asked['confirm']);
        $this->assertTrue($this->assign('delete', $this->carl, 1, ['manageMode' => 'l2', 'confirm' => 2])['success']);

        $verses = json_decode($translation->pluck('translatedVerses'), true);
        $this->assertSame([self::VERSES[0], []], [$verses['translator']['verses'], $verses['checker_l2']['verses']]);
        $chapter = $this->chapterRow(1);
        $this->assertSame([0, 0, 'none'], [(int)$chapter->l2memberID, (int)$chapter->l2chID, $this->checker('checkers_l2', $l2chID)->step]);
        $this->assertSame($this->tom, (int)$chapter->memberID, 'The chapter is still Tom\'s translation');
    }

    public function testReviserIsMovedBackFromACheckToTheSelfCheck(): void
    {
        $l2chID = $this->checking(2);
        $this->setState('l2_check');
        $this->assign('add', $this->carl, 1, ['manageMode' => 'l2']);
        self::db()->table('chapters')->where(['eventID' => $this->eventID, 'chapter' => 1])->update(['l2checked' => 1]);
        self::db()->table('checkers_l2')->where('l2chID', $l2chID)->update(['step' => 'none', 'currentChapter' => 0,
            'peerCheck' => json_encode([1 => ['memberID' => $this->mary, 'done' => 1]])]);

        $this->assertSame(2, $this->moveBack(1, ['manageMode' => 'l2'], $this->carl)['confirm']);
        $this->assertTrue($this->moveBack(1, ['manageMode' => 'l2', 'confirm' => 2], $this->carl)['success']);

        $carl = $this->checker('checkers_l2', $l2chID);
        $this->assertSame(['self-check', 1, [], 0], [$carl->step, (int)$carl->currentChapter, $carl->peerCheck, (int)$this->chapterRow(1)->l2checked]);
    }

    public function testReviewChaptersAreGivenAndTakenAway(): void
    {
        $l3chID = $this->checking(3);

        $this->assertTrue($this->assign('add', $this->carl, 2, ['manageMode' => 'l3'])['success']);
        $chapter = $this->chapterRow(2);
        $this->assertSame([$this->carl, $l3chID, 'pray'], [(int)$chapter->l3memberID, (int)$chapter->l3chID, $this->checker('checkers_l3', $l3chID)->step]);

        $this->assertRedirectedTo("events/manage-review/$this->eventID", $this->as($this->fay)->post("/events/manage-review/$this->eventID", ['submit' => 1]));
        $this->assertSame('l3_check', $this->eventState());

        $this->assertTrue($this->assign('delete', $this->carl, 2, ['manageMode' => 'l3'])['success']);
        $this->assertSame([0, 'none'], [(int)$this->chapterRow(2)->l3memberID, $this->checker('checkers_l3', $l3chID)->step]);
    }

    public function testReviewerIsMovedBackFromTheEditToTheReading(): void
    {
        $l3chID = $this->checking(3);
        $this->setState('l3_check');
        $this->assign('add', $this->carl, 1, ['manageMode' => 'l3']);
        self::db()->table('checkers_l3')->where('l3chID', $l3chID)->update(['step' => 'peer-edit-l3', 'currentChapter' => 1,
            'peerCheck' => json_encode([1 => ['memberID' => $this->mary, 'done' => 1]])]);

        $this->assertTrue($this->moveBack(1, ['manageMode' => 'l3', 'confirm' => 2], $this->carl)['success']);

        $carl = $this->checker('checkers_l3', $l3chID);
        $this->assertSame(['peer-review-l3', [1 => ['memberID' => $this->mary, 'done' => 0]]], [$carl->step, $carl->peerCheck]);
        $this->assertSame('l3_check', $this->eventState());
    }

    // --- Members

    public function testAMemberHasOneRoleInAnEventAndLeavesOnlyWithoutChapters(): void
    {
        $this->start('ulb', [1]);
        $nina = $this->member(['firstName' => 'Nina']);
        $add = fn(int $memberID, string $type) => $this->act('add_event_member', ['memberID' => $memberID, 'userType' => $type]);

        $this->assertArrayHasKey('success', $add($nina, 'checker_l2'));
        $this->assertSame([__('error_member_in_event')], $add($nina, 'translator')['error']);
        $this->assertSame([__('error_member_in_event')], $add($this->tom, 'checker_l3')['error']);
        $this->assertSame([__('wrong_event_parameters')], $add($nina, 'admin')['error']);

        // Members are listed by the level they work at
        $names = fn(array $answer) => array_column($answer['members'], 'firstName');
        $this->assertEqualsCanonicalizing(['Carl', 'Mary'], $names($this->act('get_event_members', ['memberIDs' => [$this->tom]])));
        $this->assertSame(['Nina'], $names($this->act('get_event_members', ['manageMode' => 'l2'])));
        $this->assertSame(__('not_enough_rights_error'), $this->act('get_event_members', [], $this->tom)['error']);

        $this->assertSame(__('translator_has_chapter'), $this->act('delete_event_member', ['memberID' => $this->tom])['error']);
        $this->assertTrue($this->act('delete_event_member', ['memberID' => $nina, 'manageMode' => 'l2'])['success']);
        $this->assertSame(0, self::db()->table('checkers_l2')->where('eventID', $this->eventID)->count());
    }

    public function testFacilitatorChoosesWhoMayCheckInAResourceEvent(): void
    {
        $this->start('tn', [1]);
        $isChecker = fn() => (int)self::db()->table('translators')->where('trID', $this->trID)->pluck('isChecker');

        $this->assertSame(__('not_enough_rights_error'), $this->act('set_tn_checker', ['memberID' => $this->tom], $this->carl)['error']);
        $this->assertSame(0, $isChecker());
        $this->assertTrue($this->act('set_tn_checker', ['memberID' => $this->tom])['success']);
        $this->assertSame(1, $isChecker());
        $this->assertTrue($this->act('set_tn_checker', ['memberID' => $this->tom])['success']);
        $this->assertSame(0, $isChecker());

        $outsider = $this->member();
        $this->assertSame(__('wrong_parameters'), $this->act('set_tn_checker', ['memberID' => $outsider])['error']);
    }

    public function testFacilitatorSendsAssignmentEmails(): void
    {
        $this->start('ulb', [1]);

        $this->assertSame(__('not_enough_rights_error'), $this->act('send_user_email', ['memberID' => $this->tom], $this->carl)['error']);
        $this->assertSame(['success' => true], $this->act('send_user_email', ['memberID' => $this->tom]));
        $this->assertSame(['success' => true], $this->act('send_user_email', ['memberID' => $this->tom, 'chapter' => 1]));
        $this->assertSame(['success' => false], $this->act('send_user_email', ['memberID' => 999999]));
    }

    // --- Word groups

    public function testWordsAreSplitIntoGroupsThatDoNotOverlap(): void
    {
        $this->start('tw');
        $groups = fn() => array_map(fn($words) => json_decode($words, true), self::db()->table('word_groups')->where('eventID', $this->eventID)->lists('words'));

        $this->assertSame(__('not_enough_rights_error'), $this->act('create_words_group', ['group' => ['grace']], $this->tom)['error']);
        $this->assertFalse($this->act('create_words_group', ['group' => ['']])['success']);
        $this->assertTrue($this->act('create_words_group', ['group' => ['grace', 'faith']])['success']);
        $this->assertSame(__('words_present_in_group_error'), $this->act('create_words_group', ['group' => ['faith', 'hope']])['error']);
        $this->assertSame([['grace', 'faith']], $groups());

        // A group somebody translates cannot be removed
        $groupID = (int)self::db()->table('word_groups')->where('eventID', $this->eventID)->pluck('groupID');
        $this->assertTrue($this->assign('add', $this->tom, $groupID)['success']);
        $this->assertSame(__('user_has_group_error'), $this->act('delete_words_group', ['groupID' => $groupID])['error']);
        $this->assign('delete', $this->tom, $groupID);
        $this->assertTrue($this->act('delete_words_group', ['groupID' => $groupID])['success']);
        $this->assertSame([], $groups());
    }
}
