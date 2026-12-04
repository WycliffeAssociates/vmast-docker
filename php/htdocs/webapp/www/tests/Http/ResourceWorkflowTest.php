<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The workflows of translation words (TW), Open Bible Stories (OBS), Bible commentary (BC) and its articles (BCA),
 * through the real pages. They share the checking stage of translation questions (QuestionsWorkflowTest):
 * Tom translates one chapter, Carl checks it and Mary is Carl's peer. Sources are seeded into the cache.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ResourceWorkflowTest extends WorkflowTestCase
{
    /** The chapter Tom translates: a chapter number, a word group (TW) or a word (BCA). */
    private int $chapter = 1;

    /** A source "chapter" of two chunks, in the cached form of OBS, BC and BCA sources. */
    private static function source(int|string $chapter): array
    {
        return [['chapter' => $chapter, 'chunks' => [
            ['type' => 'heading_1', 'text' => 'The Title', 'meta' => ''],
            ['type' => 'text', 'text' => 'The story.', 'meta' => ''],
        ]]];
    }

    /** What Tom writes for the two chunks. */
    private static function draft(string $type): array
    {
        return $type === 'tw' ? ['Allah', 'Kasih'] : [
            ['text' => 'Judul', 'meta' => '', 'type' => 'heading_1'],
            ['text' => 'Ceritanya.', 'meta' => '', 'type' => 'text'],
        ];
    }

    private function words(): void
    {
        $this->book('wkt', 'kt', 1, 68);
        $this->app['cache']->put('en_tw_kt_html', json_encode([
            ['word' => 'god', 'text' => '<h1>God</h1><p>The creator.</p>'],
            ['word' => 'love', 'text' => '<h1>Love</h1><p>To care.</p>'],
        ]), 60);
        $this->startEvent('tw', 'wkt', [], ['resLangID' => 'en']);
        $this->chapter = $this->wordGroup($this->eventID, ['god', 'love']);
        $this->chapter($this->trID, $this->chapter);
    }

    private function stories(): void
    {
        $this->book('obs', 'Open Bible Stories', 1, 101);
        $this->app['cache']->put('en_obs_obs', json_encode(self::source(1)), 60);
        $this->startEvent('obs', 'obs', [1], ['resLangID' => 'en']);
    }

    private function commentary(): void
    {
        $this->book('jud', 'Jude', 1, 65);
        $this->app['cache']->put('en_bc_jud_tr', json_encode([...self::source(0), ...self::source(1)]), 60);
        $this->startEvent('bc', 'jud', [1], ['resLangID' => 'en']);
    }

    private function articles(): void
    {
        $this->book('jud', 'Jude', 1, 65);
        $this->app['cache']->put('en_bca_tr', json_encode(self::source('abraham')), 60);
        $this->startEvent('bca', 'jud', [], ['resLangID' => 'en']);
        $this->chapter = $this->word($this->eventID, 'abraham');
        $this->chapter($this->trID, $this->chapter);
    }

    public static function resources(): array
    {
        return ['tw' => ['tw', 'words'], 'obs' => ['obs', 'stories'], 'bc' => ['bc', 'commentary'], 'bca' => ['bca', 'articles']];
    }

    private function autosave(int $memberID, array $data): array
    {
        return $this->json($this->as($memberID)->post('/events/rpc/autosave_chunk', ['eventID' => $this->eventID] + $data, true));
    }

    /** Tom confirms the current step of his page. */
    private function confirm(string $type, array $data = [])
    {
        return $this->as($this->tom)->post("/events/translator-$type/$this->eventID", $data + ['confirm_step' => 1]);
    }

    /** Tom takes his chapter from "pray" to a finished self-check. */
    private function draftChapter(string $type): void
    {
        $draft = self::draft($type);
        $this->confirm($type);                                                   // pray → first drafting step
        if ($type === 'obs') {
            $this->confirm($type);                                               // consume → blind draft, chunk by chunk
            foreach ($draft as $chunk) {
                $this->assertTrue($this->autosave($this->tom, ['draft' => $chunk['text']] + $chunk)['success']);
                $this->confirm($type, ['draft' => $chunk['text']]);
            }
        } else {
            $this->assertSame(['success' => true], $this->autosave($this->tom, ['chunks' => $draft]));
            $this->confirm($type, ['chunks' => $draft]);                         // multi-draft → self-check
        }
        $this->assertSame('self-check', $this->tom()->step);
        $this->assertStatus(200, $this->get("/events/translator-$type/$this->eventID"));
        $this->confirm($type, ['chunks' => $draft]);                             // self-check → waiting for a checker
    }

    #[DataProvider('resources')]
    public function testChapterGoesFromDraftThroughChecksToTranslated(string $type, string $scenario): void
    {
        $this->$scenario();
        $draft = self::draft($type);
        $checkerPage = "/events/checker-$type/$this->eventID/$this->tom/$this->chapter";

        // Tom drafts
        $this->assertStatus(200, $this->as($this->tom)->get("/events/translator-$type/$this->eventID"));
        $this->draftChapter($type);
        $tom = $this->tom();
        $this->assertSame(['none', [$this->chapter => ['memberID' => 0, 'done' => 0]]], [$tom->step, $tom->otherCheck]);
        $this->assertSame($draft, array_column($this->translations(), 'verses'));
        $this->assertSame(1, (int)$this->chapterRow($this->chapter)->done);

        // Carl checks: pray → keyword check → peer review
        $this->assertRedirectedTo(ltrim($checkerPage, '/'),
            $this->as($this->carl)->get("/events/checker-$type/$this->eventID/$this->tom/other/$this->chapter/apply"));
        $this->assertStatus(200, $this->get($checkerPage));
        $this->post($checkerPage, ['confirm_step' => 1]);
        $this->assertStatus(200, $this->get($checkerPage));
        $this->post($checkerPage, ['confirm_step' => 1, 'chunks' => $draft]);
        $this->assertSame(2, $this->tom()->otherCheck[$this->chapter]['done']);
        $this->assertSame($draft, array_column($this->translations('checker'), 'verses'), 'The checker starts from the draft');

        // Carl needs a peer before he can finish
        $this->assertSee(__('checker_not_ready_error'), $this->post($checkerPage, ['confirm_step' => 1]));
        $this->assertRedirectedTo(ltrim($checkerPage, '/'),
            $this->as($this->mary)->get("/events/checker-$type/$this->eventID/$this->tom/peer-review/$this->chapter/apply"));
        $this->assertStatus(200, $this->get($checkerPage));
        $this->assertTrue($this->json($this->post($checkerPage, ['confirm_step' => 1], true))['success']);

        $this->assertRedirectedTo('events', $this->as($this->carl)->post($checkerPage, ['confirm_step' => 1]));
        $this->assertSame(3, $this->tom()->otherCheck[$this->chapter]['done']);
        $this->assertSame(1, (int)$this->chapterRow($this->chapter)->checked);
    }

    /** Carl checks Tom's drafted chapter, with Mary as his peer. */
    private function checkChapter(string $type, int $chapter): void
    {
        $checkerPage = "/events/checker-$type/$this->eventID/$this->tom/$chapter";
        $this->as($this->carl)->get("/events/checker-$type/$this->eventID/$this->tom/other/$chapter/apply");
        $this->post($checkerPage, ['confirm_step' => 1]);
        $this->post($checkerPage, ['confirm_step' => 1, 'chunks' => self::draft($type)]);
        $this->as($this->mary)->get("/events/checker-$type/$this->eventID/$this->tom/peer-review/$chapter/apply");
        $this->post($checkerPage, ['confirm_step' => 1], true);
        $this->as($this->carl)->post($checkerPage, ['confirm_step' => 1]);
    }

    #[DataProvider('resources')]
    public function testEventIsTranslatedWhenItsOnlyChapterIsChecked(string $type, string $scenario): void
    {
        $this->$scenario();
        $this->draftChapter($type);
        $this->checkChapter($type, $this->chapter);

        // BC also has a book introduction (chapter 0), which nobody has translated here.
        // A words event is never closed by the last check: more word groups can be added to it.
        $this->assertSame(in_array($type, ['bc', 'tw']) ? 'translating' : 'translated', $this->eventState());
        $this->assertEqualsWithDelta($type === 'bc' ? 50 : 100, $this->progress("information-$type"), 0.01);
    }

    public function testCommentaryIsTranslatedOnceItsIntroductionIsCheckedToo(): void
    {
        $this->commentary();
        $this->chapter($this->trID, 0);

        // Tom starts with the introduction (chapter 0), then chapter 1
        $this->draftChapter('bc');
        $this->assertSame([0], array_keys($this->tom()->otherCheck));
        $this->draftChapter('bc');
        $this->assertSame([0, 1], array_keys($this->tom()->otherCheck));

        $this->checkChapter('bc', 0);
        $this->assertSame('translating', $this->eventState(), 'Chapter 1 has not been checked yet');
        $this->checkChapter('bc', 1);
        $this->assertSame('translated', $this->eventState());
        $this->assertEqualsWithDelta(100, $this->progress('information-bc'), 0.01);
    }
}
