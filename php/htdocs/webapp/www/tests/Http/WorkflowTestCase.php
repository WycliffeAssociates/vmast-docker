<?php

namespace Tests\Http;

/**
 * Shared setup for the translation workflow tests: an event into Indonesian in which Tom translates and
 * Carl and Mary (members of the same event) check his work.
 */
abstract class WorkflowTestCase extends HttpTestCase
{
    protected int $eventID;
    protected int $trID;
    protected int $tom;
    protected int $carl;
    protected int $mary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->language('en', 'English');
        $this->language('id', 'Indonesian');
        foreach (['tom' => 'Tom', 'carl' => 'Carl', 'mary' => 'Mary'] as $who => $name) {
            $this->$who = $this->member(['firstName' => $name, 'lastName' => 'Smith']);
            $this->profile($this->$who, ['en' => [5, 4]], ['complete' => 1]);
        }
    }

    /**
     * Starts an event of $bookProject for $bookCode with all three in it; Tom is assigned $chapters.
     * $project and $tom override columns of the project and of Tom's translator row.
     */
    protected function startEvent(string $bookProject, string $bookCode, array $chapters = [1], array $project = [], array $tom = []): void
    {
        $projectID = $this->project(['bookProject' => $bookProject, 'targetLang' => 'id'] + $project);
        $this->eventID = $this->event($projectID, ['bookCode' => $bookCode]);
        $this->trID = $this->translator($this->tom, $this->eventID, $tom + ['step' => 'pray']);
        // Resource events (notes, questions, words, ...) offer checks only to members marked as checkers
        $this->translator($this->carl, $this->eventID, ['step' => 'none', 'isChecker' => 1]);
        $this->translator($this->mary, $this->eventID, ['step' => 'none', 'isChecker' => 1]);
        foreach ($chapters as $chapter) {
            $this->chapter($this->trID, $chapter);
        }
    }

    protected function as(int $memberID): static
    {
        $_SESSION = [];
        $this->loginAs($memberID);
        return $this;
    }

    /** Tom's translator row, with the check columns decoded. */
    protected function tom(): object
    {
        $row = self::db()->table('translators')->where('trID', $this->trID)->first();
        foreach (['verbCheck', 'peerCheck', 'kwCheck', 'crCheck', 'otherCheck'] as $check) {
            $row->$check = $row->$check ? json_decode($row->$check, true) : [];
        }
        return $row;
    }

    protected function eventState(): string
    {
        return self::db()->table('events')->where('eventID', $this->eventID)->pluck('state');
    }

    /** The chapter row of the event's chapter $chapter. */
    protected function chapterRow(int $chapter = 1): object
    {
        return self::db()->table('chapters')->where(['eventID' => $this->eventID, 'chapter' => $chapter])->first();
    }

    /** What $by ("translator", "checker", ...) wrote in each chunk of the event, in chunk order. */
    protected function translations(string $by = 'translator'): array
    {
        return array_map(fn($t) => json_decode($t->translatedVerses, true)[$by] ?? null,
            self::db()->table('translations')->where('eventID', $this->eventID)->orderBy('chapter')->orderBy('chunk')->get());
    }

    /** Overall progress shown on the event's information page (seen by Mary as event admin). */
    protected function progress(string $informationPage): float
    {
        if (!self::db()->table('member_event')->where(['eventID' => $this->eventID, 'memberID' => $this->mary])->count()) {
            $this->eventAdmin($this->mary, $this->eventID);
        }
        return (float)$this->json($this->as($this->mary)->get("/events/$informationPage/$this->eventID", true))['progress'];
    }
}
