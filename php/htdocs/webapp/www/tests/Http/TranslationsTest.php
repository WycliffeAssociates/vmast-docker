<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ZipArchive;

/**
 * The published translations: the pages where members read a translated book and the files they download.
 * Every chunk can hold several versions of its text (the translator's, the checker's, the revision of level 2
 * and the review of level 3); what is published must be the most checked one. Books here are Jude in Indonesian.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class TranslationsTest extends HttpTestCase
{
    private int $tom;
    /** The raw bytes of the last download. */
    private string $downloaded = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->language('en', 'English');
        $this->language('id', 'Indonesian');
        $this->book('jud', 'Jude', 1, 65);
        $this->tom = $this->member(['firstName' => 'Tom', 'lastName' => 'Smith']);
        $reader = $this->member();
        $this->profile($reader, [], ['complete' => 1]);
        $this->loginAs($reader);
    }

    /** An event of $bookProject for Jude into Indonesian in $state, translated by Tom; returns his trID. */
    private function translated(string $bookProject, string $state, array $project = [], string $bookCode = 'jud'): int
    {
        $eventID = $this->event($this->project(['bookProject' => $bookProject, 'targetLang' => 'id'] + $project), ['bookCode' => $bookCode, 'state' => $state]);
        return $this->translator($this->tom, $eventID, ['step' => 'none']);
    }

    /** A finished chunk holding the given versions of its text, e.g. ['translator' => ..., 'checker' => ...]. */
    private function chunk(int $trID, int $chapter, int $chunk, int $firstVerse, array $versions): void
    {
        $this->translation($trID, $chapter, $chunk, [], ['translateDone' => 1, 'firstvs' => $firstVerse,
            'translatedVerses' => json_encode(array_map(fn($verses) => ['verses' => $verses], $versions))]);
    }

    /**
     * Jude as scripture: book title, chapter title and two chunks of verses. The first chunk of verses
     * has been changed at level 2 and again at level 3, as far as $level says; the second one never.
     */
    private function scripture(string $state, int $level, string $bookProject = 'ulb'): void
    {
        $trID = $this->translated($bookProject, $state);
        $this->chapter($trID, 1, ['chunks' => '[[0],[0],[1,2],[3,4]]', 'done' => 1, 'checked' => 1, 'l2checked' => (int)($level > 1), 'l3checked' => (int)($level > 2)]);
        $copy = fn(array $verses, int $from) => $level >= $from ? $verses : [];

        $this->chunk($trID, 1, 0, 0, ['translator' => ['Yudas'], 'checker_l2' => $copy(['Yudas'], 2), 'checker_l3' => $copy(['Surat Yudas'], 3)]);
        $this->chunk($trID, 1, 1, 0, ['translator' => ['Pasal 1'], 'checker_l2' => $copy(['Pasal 1'], 2), 'checker_l3' => $copy(['Pasal 1'], 3)]);
        $this->chunk($trID, 1, 2, 1, [
            'translator' => [1 => 'Ayat satu.', 2 => 'Ayat dua.'],
            'checker_l2' => $copy([1 => 'Ayat satu, direvisi.', 2 => 'Ayat dua.'], 2),
            'checker_l3' => $copy([1 => 'Ayat satu, ditinjau.', 2 => 'Ayat dua.'], 3),
        ]);
        $second = [3 => 'Ayat tiga.', 4 => 'Ayat empat.\f + \ft Catatan kaki. \f*'];
        $this->chunk($trID, 1, 3, 3, ['translator' => $second, 'checker_l2' => $copy($second, 2), 'checker_l3' => $copy($second, 3)]);
    }

    /** The files of a downloaded zip: name => content. */
    private function download(string $uri): array
    {
        $content = $this->downloaded = (string)$this->get($uri)->getContent();
        file_put_contents($path = tempnam(sys_get_temp_dir(), 'zip'), $content);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path), 'Not a zip file: ' . substr($content, 0, 80));

        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);
        return $files;
    }

    // --- Browsing

    public function testMembersBrowseFromLanguagesDownToABook(): void
    {
        $this->scripture('translated', 1);

        $this->assertSee('Indonesian', $this->get('/translations'));
        $this->assertSee('/translations/id/ulb/ulb', $this->get('/translations/id'));
        $this->assertSee('Jude', $this->get('/translations/id/ulb/ulb'));
        $this->assertSee('Ayat satu.', $this->get('/translations/id/ulb/ulb/jud'));

        // What has no finished translation is simply not there
        $this->book('3jn', '3 John', 1, 64);
        $this->assertStatus(200, $this->get('/translations/id/ulb/ulb/3jn'));
        $this->assertStatus(200, $this->get('/translations/id/udb/udb'));
    }

    public function testBookPageOfAnUnknownBookGoesBackToTheBooks(): void
    {
        $this->assertRedirectedTo('translations/id/ulb/ulb', $this->get('/translations/id/ulb/ulb/xyz'));
    }

    // --- Scripture

    public static function levels(): array
    {
        return [
            'translated' => ['translated', 1, 'Yudas', 'Ayat satu.', 'L1'],
            'revised' => ['l2_checked', 2, 'Yudas', 'Ayat satu, direvisi.', 'L2'],
            'reviewed' => ['complete', 3, 'Surat Yudas', 'Ayat satu, ditinjau.', 'L3'],
        ];
    }

    #[DataProvider('levels')]
    public function testBookPageShowsTheMostCheckedVersion(string $state, int $level, string $title, string $firstVerse, string $label): void
    {
        $this->scripture($state, $level);
        $page = (string)$this->get('/translations/id/ulb/ulb/jud')->getContent();

        $this->assertStringContainsString("<h2 class=\"chapter_title\">Pasal 1 - $label</h2>", $page);
        $this->assertStringContainsString($title, $page);
        $this->assertStringContainsString("<strong><sup>1</sup></strong> $firstVerse", $page);
        $this->assertStringContainsString('<strong><sup>3</sup></strong> Ayat tiga.', $page);
        foreach (array_diff(['Ayat satu.', 'Ayat satu, direvisi.', 'Ayat satu, ditinjau.'], [$firstVerse]) as $older) {
            $this->assertStringNotContainsString("</strong> $older", $page);
        }

        // Titles are not verses, and a footnote becomes a tooltip
        $this->assertStringNotContainsString('<sup>0</sup>', $page);
        $this->assertStringContainsString('title="Catatan kaki. "', $page);
        $this->assertStringNotContainsString('\f', $page);
    }

    #[DataProvider('levels')]
    public function testUsfmDownloadHasTheMostCheckedVersion(string $state, int $level, string $title, string $firstVerse, string $label): void
    {
        $this->scripture($state, $level);
        $files = $this->download('/translations/id/ulb/ulb/jud/usfm');

        $this->assertSame(['65-JUD.usfm', 'manifest.yaml'], array_keys($files));
        $usfm = $files['65-JUD.usfm'];
        $this->assertStringStartsWith("\\id JUD ", $usfm);
        foreach (["\\h $title\n", '\mt ' . mb_strtoupper($title), "\\c 1 \n\\cl Pasal 1 \n", "\\v 1 $firstVerse\n\\v 2 Ayat dua.\n",
                     "\\v 3 Ayat tiga.\n\\v 4 Ayat empat.\\f + \\ft Catatan kaki. \\f*\n"] as $part) {
            $this->assertStringContainsString($part, $usfm);
        }
        $this->assertSame(4, substr_count($usfm, '\v '), 'Every verse once, titles not among them');

        $this->assertStringContainsString("checking_level: \"$level\"", $files['manifest.yaml']);
        $this->assertStringContainsString('title: ' . $title, $files['manifest.yaml']);
    }

    public function testDownloadOfAnUnknownBookSaysSo(): void
    {
        $this->assertSee('There is no such book translation.', $this->get('/translations/id/ulb/ulb/jud/usfm'));
        $this->assertSee('There is no such book translation.', $this->get('/translations/id/ulb/ulb/jud/json'));
    }

    // --- Notes, questions and words

    public function testNotesArePublishedAsMarkdownFilesByChunk(): void
    {
        $trID = $this->translated('tn', 'translated', ['resLangID' => 'en']);
        $this->chapter($trID, 0, ['chunks' => '[[0]]', 'done' => 1, 'checked' => 1]);
        $this->chapter($trID, 1, ['chunks' => '[[1,2],[3,4]]', 'done' => 1, 'checked' => 1]);
        $this->chunk($trID, 0, 0, 0, ['translator' => '# Pengantar', 'checker' => '', 'checker_l3' => '']);
        $this->chunk($trID, 1, 0, 1, ['translator' => '# Yudas', 'checker' => '# Yudas, diperiksa', 'checker_l3' => '']);
        $this->chunk($trID, 1, 1, 3, ['translator' => '# Kekasih', 'checker' => '# Kekasih, diperiksa', 'checker_l3' => '# Kekasih, ditinjau']);

        $files = $this->download('/translations/id/tn/ulb/jud/md');
        $this->assertSame(['# Pengantar', '# Yudas, diperiksa', '# Kekasih, ditinjau'],
            [$files['id_tn/jud/front/intro.md'], $files['id_tn/jud/01/01.md'], $files['id_tn/jud/01/03.md']]);
        $this->assertArrayHasKey('id_tn/manifest.yaml', $files);
        $this->assertStringEndsNotWith('administrator.', $this->downloaded, 'Nothing follows the zip file');

        $page = (string)$this->get('/translations/id/tn/ulb/jud')->getContent();
        foreach (['<h1>Pengantar</h1>', '<h1>Yudas, diperiksa</h1>', '<h1>Kekasih, ditinjau</h1>'] as $note) {
            $this->assertStringContainsString($note, $page);
        }
    }

    public function testWordsArePublishedInTheCheckedVersion(): void
    {
        $this->book('wkt', 'kt', 1, 68);
        $trID = $this->translated('tw', 'translated', ['resLangID' => 'en'], 'wkt');
        $translator = self::db()->table('translators')->where('trID', $trID)->first();
        $group = $this->wordGroup($translator->eventID, ['grace', 'faith']);
        $this->chapter($trID, $group, ['chunks' => '[[0],[1]]', 'done' => 1, 'checked' => 1]);
        $this->chunk($trID, $group, 0, 0, ['translator' => '# kasih karunia', 'checker' => '# kasih karunia, diperiksa', 'checker_l3' => '']);
        $this->chunk($trID, $group, 1, 1, ['translator' => '# iman', 'checker' => '', 'checker_l3' => '']);

        $page = (string)$this->get('/translations/id/tw/ulb/wkt')->getContent();
        $this->assertStringContainsString('<h1>kasih karunia, diperiksa</h1>', $page);
        $this->assertLessThan(strpos($page, 'kasih karunia'), strpos($page, '<h1>iman</h1>'), 'Words are in alphabetical order');

        $files = $this->download('/translations/id/tw/ulb/wkt/md');
        $this->assertSame(['# kasih karunia, diperiksa', '# iman'], [$files['id_tw/bible/kt/grace.md'], $files['id_tw/bible/kt/faith.md']]);
        $this->assertStringEndsNotWith('administrator.', $this->downloaded, 'Nothing follows the zip file');
    }

    // --- Stories, radio and devotions

    public function testStoriesArePublishedByChapterWithTheirPictures(): void
    {
        $this->book('obs', 'Open Bible Stories', 50, 67);
        $trID = $this->translated('obs', 'translated', ['resLangID' => 'en'], 'obs');
        $this->chapter($trID, 1, ['chunks' => '[[0],[1]]', 'done' => 1, 'checked' => 1]);
        $picture = 'https://example.org/obs-01-01.jpg';
        $this->chunk($trID, 1, 0, 0, ['translator' => ['type' => 'heading_1', 'text' => 'Penciptaan', 'meta' => '# {}'], 'checker' => []]);
        $this->chunk($trID, 1, 1, 1, [
            'translator' => ['type' => 'img', 'text' => 'Inilah awal.', 'meta' => $picture],
            'checker' => ['type' => 'img', 'text' => 'Inilah awalnya.', 'meta' => $picture],
        ]);

        $files = $this->download('/translations/id/obs/ulb/obs/md');
        $this->assertSame("# Penciptaan\n\n![OBS Image]($picture)\n\nInilah awalnya.\n\n", $files['id_obs/content/01.md']);
        $this->assertArrayHasKey('id_obs/manifest.yaml', $files);
        $this->assertStringEndsNotWith('administrator.', $this->downloaded, 'Nothing follows the zip file');

        $page = (string)$this->get('/translations/id/obs/ulb/obs')->getContent();
        $this->assertStringContainsString('<h1>Penciptaan</h1>', $page);
        $this->assertStringContainsString("<img src=\"$picture\" /><div class=\"resource_chunk\">Inilah awalnya.</div>", $page);
    }

    public function testRadioScriptsArePublishedAsJsonInTheCheckedVersion(): void
    {
        $this->book('b01', 'Radio B01', 1, 300);
        $trID = $this->translated('rad', 'translated', ['sourceBible' => 'rad'], 'b01');
        $this->chapter($trID, 1, ['chunks' => '[[1],[2],[3]]', 'done' => 1, 'checked' => 1]);
        $this->chunk($trID, 1, 0, 1, ['translator' => 'Bagian 1', 'checker' => '']);
        $this->chunk($trID, 1, 1, 2, ['translator' => 'Kabar Baik', 'checker' => '']);
        $this->chunk($trID, 1, 2, 3, [
            'translator' => ['name' => 'Pembawa acara', 'text' => 'Selamat datang.'],
            'checker' => ['name' => 'Penyiar', 'text' => 'Selamat datang.'],
        ]);

        $files = $this->download('/translations/id/rad/rad/b01/json');
        $this->assertSame(['root' => [['entry' => 'Bagian 1', 'title' => 'Kabar Baik', 'speakers' => [['name' => 'Penyiar', 'text' => 'Selamat datang.']]]]],
            json_decode($files['B01.json'], true));

        $page = (string)$this->get('/translations/id/rad/rad/b01')->getContent();
        $this->assertStringContainsString('<h2 class="chapter_title">Bagian 1</h2>', $page);
        $this->assertStringContainsString('<div class="radio_section"><p><strong>Penyiar</strong></p><p>Selamat datang.</p></div>', $page);
    }

    public function testDevotionsArePublishedBySection(): void
    {
        $this->book('a01', 'ODB A01', 1, 200);
        $trID = $this->translated('sun', 'translated', ['sourceBible' => 'odb'], 'a01');
        $this->chapter($trID, 1, ['chunks' => '[[1],[2],[3],[5],[8],[9]]', 'done' => 1, 'checked' => 1]);
        // Sections by number: 1 title, 2 author, 3 passage, 5 verse, 8 and up content. Sections empty in the source are not translated
        $chunk = 0;
        foreach ([1 => 'Kasih Karunia', 2 => 'Oleh Tom', 3 => 'Yudas 1:1-4', 5 => 'Yudas 1:2', 8 => 'Paragraf satu.', 9 => 'Paragraf dua.'] as $section => $text) {
            $this->chunk($trID, 1, $chunk++, $section, ['translator' => [$section => $text]]);
        }

        $files = $this->download('/translations/id/sun/odb/a01/json');
        $this->assertSame(['root' => [['title' => 'Kasih Karunia', 'author' => 'Oleh Tom', 'passage' => 'Yudas 1:1-4', 'verse' => 'Yudas 1:2',
            'content' => ['Paragraf satu.', 'Paragraf dua.']]]], json_decode($files['A01.json'], true));

        $page = $this->get('/translations/id/sun/odb/a01');
        $this->assertStatus(200, $page);
        foreach (['Kasih Karunia', 'Oleh Tom', 'Yudas 1:1-4', 'Yudas 1:2', 'Paragraf dua.'] as $text) {
            $this->assertSee('>' . $text . '</p>', $page);
        }
        $this->assertSee(__('devotion_number', ['devotion' => 1]), $page);
    }

    public function testSunBooksArePublishedLikeScripture(): void
    {
        $this->scripture('complete', 3, 'sun');

        $this->assertSee('<strong><sup>1</sup></strong> Ayat satu, ditinjau.', $this->get('/translations/id/sun/ulb/jud'));
        $this->assertStringContainsString('\v 1 Ayat satu, ditinjau.', $this->download('/translations/id/sun/ulb/jud/usfm')['65-JUD.usfm']);
    }
}
