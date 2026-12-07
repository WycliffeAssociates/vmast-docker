<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The translation questions (TQ) workflow through the real pages: Tom translates the questions of Jude 1,
 * Carl checks them and Mary is Carl's peer. The English questions are seeded into the cache.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class QuestionsWorkflowTest extends WorkflowTestCase
{
    private const DRAFT = ['Siapa yang menulis? Yudas.', 'Mengapa ia menulis? Untuk menasihati.'];

    private string $translatorPage;
    private string $checkerPage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->book('jud', 'Jude', 1, 65);
        // Questions by the verse they belong to
        $this->app['cache']->put('en_tq_jud_html', json_encode([1 => [
            1 => ['<h1>Who wrote this letter?</h1><p>Jude.</p>'],
            3 => ['<h1>Why did he write?</h1><p>To urge them.</p>'],
        ]]), 60);
        $this->startEvent('tq', 'jud', [1], ['resLangID' => 'en']);
        $this->translatorPage = "/events/translator-tq/$this->eventID";
        $this->checkerPage = "/events/checker-tq/$this->eventID/$this->tom/1";
    }

    private function autosave(int $memberID, array $chunks, array $more = []): array
    {
        return $this->json($this->as($memberID)->post('/events/rpc/autosave_chunk',
            ['eventID' => $this->eventID, 'chunks' => $chunks] + $more, true));
    }

    /** Tom drafts and self-checks chapter 1. */
    private function draft(): void
    {
        $this->as($this->tom)->post($this->translatorPage, ['confirm_step' => 1]);                          // pray → multi-draft
        $this->autosave($this->tom, self::DRAFT);
        $this->as($this->tom)->post($this->translatorPage, ['confirm_step' => 1, 'chunks' => self::DRAFT]); // → self-check
        $this->post($this->translatorPage, ['confirm_step' => 1, 'chunks' => self::DRAFT]);                 // → done
    }

    public function testTranslatorDraftsTheQuestions(): void
    {
        $page = $this->as($this->tom)->get($this->translatorPage);
        $this->assertStatus(200, $page);
        $this->assertSee('Jude', $page);

        $this->assertRedirectedTo("events/translator-tq/$this->eventID", $this->post($this->translatorPage, ['confirm_step' => 1]));
        $this->assertSame(['multi-draft', 1], [$this->tom()->step, (int)$this->tom()->currentChapter]);
        $this->assertSame('[[1],[3]]', $this->chapterRow()->chunks, 'One chunk per verse that has questions');
        $this->assertSee('Who wrote this letter?', $this->get($this->translatorPage));

        // Every question needs a translation
        $this->assertSame(['success' => true], $this->autosave($this->tom, self::DRAFT));
        $this->assertSee(__('wrong_chunks_error'), $this->as($this->tom)->post($this->translatorPage,
            ['confirm_step' => 1, 'chunks' => [self::DRAFT[0], '  ']]));
        $this->post($this->translatorPage, ['confirm_step' => 1, 'chunks' => self::DRAFT]);
        $this->assertSame('self-check', $this->tom()->step);
        $this->assertStatus(200, $this->get($this->translatorPage));

        $this->post($this->translatorPage, ['confirm_step' => 1, 'chunks' => self::DRAFT]);
        $tom = $this->tom();
        $this->assertSame(['none', [1 => ['memberID' => 0, 'done' => 0]]], [$tom->step, $tom->otherCheck]);
        $this->assertSame(1, (int)$this->chapterRow()->done);
        $this->assertSame(self::DRAFT, array_column($this->translations(), 'verses'));
        $this->assertSame('translating', $this->eventState());
    }

    public function testCheckerAndPeerFinishTheChapter(): void
    {
        $this->draft();

        // Carl takes the check: pray → keyword check
        $this->assertRedirectedTo(ltrim($this->checkerPage, '/'),
            $this->as($this->carl)->get("/events/checker-tq/$this->eventID/$this->tom/other/1/apply"));
        $this->assertStatus(200, $this->get($this->checkerPage));
        $this->post($this->checkerPage, ['confirm_step' => 1]);
        $this->assertSame([1 => ['memberID' => $this->carl, 'done' => 1]], $this->tom()->otherCheck);

        // Carl corrects a question; his version is kept beside Tom's
        $this->assertStatus(200, $this->get($this->checkerPage));
        $checked = ['Siapa penulisnya? Yudas.', self::DRAFT[1]];
        $this->assertSame(['success' => true], $this->autosave($this->carl, $checked,
            ['level' => 'tqContinue', 'memberID' => $this->tom, 'chapter' => 1]));
        $this->as($this->carl)->post($this->checkerPage, ['confirm_step' => 1, 'chunks' => $checked]);
        $tom = $this->tom();
        $this->assertSame([2, [1 => ['memberID' => 0, 'done' => 0]]], [$tom->otherCheck[1]['done'], $tom->peerCheck]);
        $this->assertSame($checked, array_column($this->translations('checker'), 'verses'));
        $this->assertSame(self::DRAFT, array_column($this->translations(), 'verses'));

        // Carl cannot finish before a peer has reviewed with him
        $this->assertSee(__('checker_not_ready_error'), $this->post($this->checkerPage, ['confirm_step' => 1]));
        $this->assertRedirectedTo(ltrim($this->checkerPage, '/'),
            $this->as($this->mary)->get("/events/checker-tq/$this->eventID/$this->tom/peer-review/1/apply"));
        $this->assertStatus(200, $this->get($this->checkerPage));
        $this->assertTrue($this->json($this->post($this->checkerPage, ['confirm_step' => 1], true))['success']);
        $this->assertSame([1 => ['memberID' => $this->mary, 'done' => 1]], $this->tom()->peerCheck);

        $this->assertRedirectedTo('events', $this->as($this->carl)->post($this->checkerPage, ['confirm_step' => 1]));
        $this->assertSame(3, $this->tom()->otherCheck[1]['done']);
        $this->assertSame(1, (int)$this->chapterRow()->checked);
        $this->assertSame('translated', $this->eventState());
        $this->assertEqualsWithDelta(100, $this->progress('information-tq'), 0.01);
    }

    public function testOnlyEventMembersOtherThanTheTranslatorCanCheck(): void
    {
        $this->draft();
        $outsider = $this->member();
        $this->profile($outsider, ['en' => [5, 4]], ['complete' => 1]);

        foreach ([$outsider, $this->tom] as $memberID) {
            $this->assertSee(__('cannot_apply_checker'),
                $this->as($memberID)->get("/events/checker-tq/$this->eventID/$this->tom/other/1/apply"));
            $this->assertSee(__('checker_event_error'), $this->get($this->checkerPage));
        }
        $this->assertSame([1 => ['memberID' => 0, 'done' => 0]], $this->tom()->otherCheck);
    }

    /** Intended: a translator may not check their own chapter, but may be the checker's peer on it. */
    public function testTranslatorCanBeThePeerOnTheirOwnChapter(): void
    {
        $this->draft();
        self::db()->table('translators')->where('trID', $this->trID)->update(['isChecker' => 1]);
        $this->as($this->carl)->get("/events/checker-tq/$this->eventID/$this->tom/other/1/apply");
        $this->post($this->checkerPage, ['confirm_step' => 1]);
        $this->post($this->checkerPage, ['confirm_step' => 1, 'chunks' => self::DRAFT]);

        $this->assertRedirectedTo(ltrim($this->checkerPage, '/'),
            $this->as($this->tom)->get("/events/checker-tq/$this->eventID/$this->tom/peer-review/1/apply"));
        $this->assertSame($this->tom, $this->tom()->peerCheck[1]['memberID']);
    }
}
