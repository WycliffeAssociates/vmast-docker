<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Admin actions: gateway languages, projects, events, members, and event membership.
 * English gateway language with its admin; project P (English → Indonesian) with its admin and a Jude event;
 * project Q (English → Russian) with another admin; a super admin and a member without any role.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class AdminTest extends HttpTestCase
{
    private int $glID;
    private int $projectP;
    private int $projectQ;
    private int $eventP;
    /** @var array<string, int> */
    private array $members = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['en' => 'English', 'id' => 'Indonesian', 'ru' => 'Russian', 'fr' => 'French'] as $code => $name) {
            $this->language($code, $name);
        }
        $this->book('jud', 'Jude', 1, 65);
        $this->book('3jn', '3 John', 1, 64);

        foreach (['superAdmin', 'glAdmin', 'projectAdmin', 'otherAdmin', 'member'] as $role) {
            $this->members[$role] = $this->member(['firstName' => ucfirst($role), 'lastName' => 'Smith']);
            $this->profile($this->members[$role], [], ['complete' => 1]);
        }
        $this->insert('super_admins', ['memberID' => $this->members['superAdmin']]);

        $this->glID = $this->insert('gateway_languages', ['gwLang' => 'en']);
        self::db()->table('member_gl')->insert(['memberID' => $this->members['glAdmin'], 'glID' => $this->glID]);
        $this->projectP = $this->project(['glID' => $this->glID, 'targetLang' => 'id']);
        $this->projectQ = $this->project(['glID' => $this->glID, 'targetLang' => 'ru']);
        self::db()->table('member_project')->insert([
            ['memberID' => $this->members['projectAdmin'], 'projectID' => $this->projectP],
            ['memberID' => $this->members['otherAdmin'], 'projectID' => $this->projectQ],
        ]);
        $this->eventP = $this->event($this->projectP, ['bookCode' => 'jud']);
        $this->eventAdmin($this->members['projectAdmin'], $this->eventP);
    }

    private function as(string $role, string $endpoint, array $data): array
    {
        $_SESSION = [];
        $this->loginAs($this->members[$role]);
        $content = (string)$this->post($endpoint, $data, true)->getContent();
        return $content === '' ? [] : json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }

    private function rows(string $table, array $where = []): int
    {
        return self::db()->table($table)->where($where)->count();
    }

    // --- Gateway languages and projects

    public function testOnlySuperAdminsCreateGatewayLanguages(): void
    {
        $this->assertSame([], $this->as('glAdmin', '/admin/rpc/create_gateway_language', ['gwLang' => 'ru']));
        $this->assertSame(0, $this->rows('gateway_languages', ['gwLang' => 'ru']));

        $this->assertArrayHasKey('success', $this->as('superAdmin', '/admin/rpc/create_gateway_language', ['gwLang' => 'ru']));
        $this->assertStringContainsString('alert', $this->as('superAdmin', '/admin/rpc/create_gateway_language', ['gwLang' => 'ru'])['error']);
        $this->assertSame(1, $this->rows('gateway_languages', ['gwLang' => 'ru']));
    }

    private function createProject(string $role, int $glID, string $targetLang): array
    {
        return $this->as($role, '/admin/rpc/create_project', ['projectMode' => 'bible', 'subGwLangs' => "en|$glID",
            'targetLangs' => $targetLang, 'sourceTranslation' => 'ulb|en', 'projectType' => 'udb',
            'project_admins' => [$this->members['otherAdmin']]]);
    }

    public function testGatewayLanguageAdminsCreateProjectsInTheirLanguage(): void
    {
        $this->assertArrayHasKey('success', $this->createProject('glAdmin', $this->glID, 'fr'));

        $project = self::db()->table('projects')->where(['targetLang' => 'fr', 'bookProject' => 'udb'])->first();
        $this->assertSame([$this->members['otherAdmin']], array_map('intval',
            self::db()->table('member_project')->where('projectID', $project->projectID)->lists('memberID')));

        $this->assertStringContainsString('Project exists', $this->createProject('glAdmin', $this->glID, 'fr')['error']);
    }

    public function testGatewayLanguageAdminsCannotCreateProjectsInAnotherLanguage(): void
    {
        $frGlID = $this->insert('gateway_languages', ['gwLang' => 'fr']);
        $frAdmin = $this->member();
        self::db()->table('member_gl')->insert(['memberID' => $frAdmin, 'glID' => $frGlID]);
        $this->members['frAdmin'] = $frAdmin;

        $this->assertStringContainsString('Not enough rights', $this->createProject('frAdmin', $this->glID, 'fr')['error']);
        $this->assertSame(['login' => true], $this->createProject('member', $this->glID, 'fr'));
        $this->assertSame(0, $this->rows('projects', ['targetLang' => 'fr']));
    }

    public function testSuperAdminsReadAndReplaceTheAdminsOfAGatewayLanguage(): void
    {
        $glAdmins = fn() => array_map('intval', self::db()->table('member_gl')->where('glID', $this->glID)->lists('memberID'));

        $this->assertSame([], $this->as('glAdmin', '/admin/rpc/get_gl_admins', ['glID' => $this->glID]));
        $answer = $this->as('superAdmin', '/admin/rpc/get_gl_admins', ['glID' => $this->glID]);
        $this->assertSame([true, [$this->members['glAdmin']]], [$answer['success'], array_keys($answer['admins'])]);
        $this->assertStringStartsWith('GlAdmin S. (', $answer['admins'][$this->members['glAdmin']]);
        $this->assertSame(['success' => false, 'error' => __('gateway_language_not_exist')],
            $this->as('superAdmin', '/admin/rpc/get_gl_admins', ['glID' => 999]));

        // The new list replaces the old one; anything that is not a member ID is dropped
        $edit = ['glID' => $this->glID, 'gl_admins' => [$this->members['otherAdmin'], 'someone']];
        $this->assertSame([], $this->as('glAdmin', '/admin/rpc/edit_gl_admins', $edit));
        $this->assertSame([$this->members['glAdmin']], $glAdmins());
        $this->assertSame(['success' => true], $this->as('superAdmin', '/admin/rpc/edit_gl_admins', $edit));
        $this->assertSame([$this->members['otherAdmin']], $glAdmins());

        $this->assertSame(['success' => false, 'error' => __('gateway_language_not_exist')],
            $this->as('superAdmin', '/admin/rpc/edit_gl_admins', ['glID' => 999, 'gl_admins' => [$this->members['member']]]));
    }

    public function testProjectDetailsAreForAdminsOfItsGatewayLanguage(): void
    {
        $answer = $this->as('glAdmin', '/admin/rpc/get_project', ['projectID' => $this->projectP]);
        $this->assertSame([true, $this->projectP, [$this->members['projectAdmin']]],
            [$answer['success'], (int)$answer['project']['projectID'], array_map('intval', array_column($answer['project']['admins'], 'memberID'))]);

        // A project admin edits events, not the project itself
        $this->assertSame(['login' => true], $this->as('projectAdmin', '/admin/rpc/get_project', ['projectID' => $this->projectP]));

        $this->members['frAdmin'] = $this->member();
        self::db()->table('member_gl')->insert(['memberID' => $this->members['frAdmin'], 'glID' => $this->insert('gateway_languages', ['gwLang' => 'fr'])]);
        foreach (['frAdmin' => $this->projectP, 'glAdmin' => 999] as $role => $projectID) {
            $this->assertSame(['success' => false, 'error' => __('wrong_parameters_error')],
                $this->as($role, '/admin/rpc/get_project', ['projectID' => $projectID]));
        }
    }

    public function testProjectContributorsAreForSuperAdmins(): void
    {
        $this->assertSame(['success' => false, 'error' => 'admin'],
            $this->as('glAdmin', '/admin/rpc/get_project_contributors', ['projectID' => $this->projectP]));
        $this->assertSame(['success' => false, 'error' => __('wrong_parameters_error')],
            $this->as('superAdmin', '/admin/rpc/get_project_contributors', []));

        $answer = $this->as('superAdmin', '/admin/rpc/get_project_contributors', ['projectID' => $this->projectP]);
        $this->assertTrue($answer['success']);
        $this->assertArrayHasKey('contributors', $answer);
    }

    public function testUnknownGatewayLanguagePageGoesBackToTheAdminPage(): void
    {
        $this->loginAs($this->members['glAdmin']);
        $this->assertStatus(200, $this->get("/admin/gateway_language/$this->glID"));
        $this->assertRedirectedTo('admin', $this->get('/admin/gateway_language/999'));
    }

    public function testAllLanguagesAreListedForAdminsOnly(): void
    {
        foreach (['glAdmin', 'projectAdmin'] as $role) {
            $this->assertEqualsCanonicalizing(['en', 'fr', 'id', 'ru'],
                array_column($this->as($role, '/admin/rpc/get_all_languages', []), 'langID'));
        }
        $this->assertSame([], $this->as('member', '/admin/rpc/get_all_languages', []));
    }

    // --- Events

    public function testEventDetailsAreForAdminsOfItsProjectOrGatewayLanguage(): void
    {
        foreach (['projectAdmin', 'glAdmin'] as $role) {
            $answer = $this->as($role, '/admin/rpc/get_event', ['eventID' => $this->eventP]);
            $this->assertSame([true, $this->eventP, [$this->members['projectAdmin']]],
                [$answer['success'], (int)$answer['event']['eventID'], array_keys($answer['admins'])]);
            $this->assertArrayNotHasKey('ulb', $answer);
        }
        foreach (['otherAdmin', 'member'] as $role) {
            $this->assertSame(['success' => false, 'error' => 'admin'], $this->as($role, '/admin/rpc/get_event', ['eventID' => $this->eventP]));
        }
        $this->assertSame(['success' => false, 'error' => __('wrong_parameters_error')],
            $this->as('glAdmin', '/admin/rpc/get_event', ['eventID' => 999]));

        // An event of notes, questions or words comes with the scripture event of the same book and language
        $notes = $this->event($this->project(['glID' => $this->glID, 'targetLang' => 'id', 'bookProject' => 'tn']), ['bookCode' => 'jud']);
        $answer = $this->as('glAdmin', '/admin/rpc/get_event', ['eventID' => $notes]);
        $this->assertSame($this->eventP, (int)$answer['ulb']['eventID']);
    }

    private function eventAction(string $role, int $projectID, string $bookCode, string $act): array
    {
        return $this->as($role, '/admin/rpc/create_event', ['projectID' => $projectID, 'book_code' => $bookCode,
            'act' => $act, 'admins' => [$this->members[$role]]]);
    }

    public function testProjectAdminsCreateAndDeleteEventsOfTheirProject(): void
    {
        // The book's source text must be available; it is normally downloaded and cached
        $this->app['cache']->put('en_ulb_3jn', 'usfm', 60);

        $this->assertArrayHasKey('success', $this->eventAction('projectAdmin', $this->projectP, '3jn', 'create'));
        $eventID = self::db()->table('events')->where(['projectID' => $this->projectP, 'bookCode' => '3jn'])->pluck('eventID');
        $this->assertSame(1, $this->rows('member_event', ['eventID' => $eventID, 'memberID' => $this->members['projectAdmin']]));

        $this->assertStringContainsString('already', $this->eventAction('projectAdmin', $this->projectP, '3jn', 'create')['error']);

        $this->assertArrayHasKey('success', $this->eventAction('projectAdmin', $this->projectP, '3jn', 'delete'));
        $this->assertSame(0, $this->rows('events', ['eventID' => $eventID]));
    }

    public function testAdminsCannotChangeEventsOfAnotherProject(): void
    {
        $this->app['cache']->put('en_ulb_3jn', 'usfm', 60);

        $allowed = [];
        foreach (['create' => '3jn', 'edit' => 'jud', 'delete' => 'jud'] as $act => $book) {
            if (!isset($this->eventAction('otherAdmin', $this->projectP, $book, $act)['error'])) {
                $allowed[] = $act;
            }
        }
        $this->assertSame([], $allowed, 'Actions allowed to an admin of another project');
        $this->assertSame(1, $this->rows('events', ['projectID' => $this->projectP]));
        $this->assertSame([$this->members['projectAdmin']], array_map('intval',
            self::db()->table('member_event')->where('eventID', $this->eventP)->lists('memberID')));
    }

    public function testProjectAdminsCreateEditAndDeleteWordsEvents(): void
    {
        $words = $this->project(['glID' => $this->glID, 'targetLang' => 'id', 'bookProject' => 'tw']);
        self::db()->table('member_project')->insert(['memberID' => $this->members['projectAdmin'], 'projectID' => $words]);
        $act = fn(string $role, string $act, array $admins, int $level = 1) => $this->as($role, '/admin/rpc/create_words_event',
            ['projectID' => $words, 'book_code' => 'wkt', 'act' => $act, 'admins' => $admins, 'eventLevel' => $level]);
        $admins = fn() => array_map('intval', self::db()->table('member_event')
            ->join('events', 'events.eventID', '=', 'member_event.eventID')->where('projectID', $words)->lists('memberID'));

        $this->assertStringContainsString(__('not_enough_rights_error'), $act('otherAdmin', 'create', [$this->members['otherAdmin']])['error']);
        $this->assertStringContainsString(__('enter_admins'), $act('projectAdmin', 'create', [])['error']);
        $this->assertStringContainsString(__('event_not_exists_error'), $act('projectAdmin', 'edit', [$this->members['member']])['error']);
        $this->assertSame(0, $this->rows('events', ['projectID' => $words]));

        $this->assertSame(['success' => __('successfully_created')], $act('projectAdmin', 'create', [$this->members['projectAdmin']]));
        $this->assertSame([$this->members['projectAdmin']], $admins());
        $this->assertStringContainsString(__('event_already_exists'), $act('projectAdmin', 'create', [$this->members['member']], 2)['error']);
        $this->assertStringContainsString(__('l2_l3_create_event_error'), $act('projectAdmin', 'create', [$this->members['member']], 3)['error']);

        $this->assertSame(['success' => __('successfully_updated')], $act('projectAdmin', 'edit', [$this->members['member']]));
        $this->assertSame([$this->members['member']], $admins());

        $this->assertSame(['success' => __('successfully_deleted')], $act('projectAdmin', 'delete', []));
        $this->assertSame([0, 0], [$this->rows('events', ['projectID' => $words]), count($admins())]);
    }

    // --- Import

    /** Imports a USFM file of Jude into the Jude event of project P as the text of $level. */
    private function importUsfm(string $role, int $level, string $usfm, string $name = 'jud.usfm', ?int $eventID = null): array
    {
        $path = tempnam(sys_get_temp_dir(), 'usfm');
        file_put_contents($path, $usfm);
        $_FILES = ['import' => ['name' => $name, 'tmp_name' => $path]];
        try {
            return $this->as($role, '/admin/rpc/import', ['type' => 'usfm', 'projectID' => $this->projectP, 'eventID' => $eventID ?? $this->eventP,
                'bookCode' => 'jud', 'bookProject' => 'ulb', 'importProject' => 'ulb', 'importLevel' => $level]);
        } finally {
            $_FILES = [];
            unlink($path);
        }
    }

    private function usfm(string $firstVerse, int $chapters = 1): string
    {
        $usfm = "\\id JUD\n\\h Yudas\n";
        for ($chapter = 1; $chapter <= $chapters; $chapter++) {
            $usfm .= "\\c $chapter\n\\p\n\\v 1 $firstVerse\n\\v 2 Ayat dua.\n";
        }
        return $usfm;
    }

    /** What $by wrote in the verses chunk of Jude 1, without the spaces the import leaves at the end. */
    private function importedVerses(string $by): array
    {
        $chunk = self::db()->table('translations')->where('eventID', $this->eventP)->orderBy('chunk', 'desc')->first();
        return array_map('trim', json_decode($chunk->translatedVerses, true)[$by]['verses']);
    }

    public function testImportedScriptureMovesTheBookThroughTheLevels(): void
    {
        $state = fn() => self::db()->table('events')->where('eventID', $this->eventP)->pluck('state');

        // An empty event takes a whole book for level 1 or 2
        $this->assertSame(__('not_allowed_action'), $this->importUsfm('projectAdmin', 3, $this->usfm('Ayat satu.'))['error']);
        $this->assertSame(__('usfm_not_valid_error'), $this->importUsfm('projectAdmin', 1, $this->usfm('Ayat satu.'), 'jud.doc')['error']);
        $this->assertSame(__('usfm_not_valid_error'), $this->importUsfm('projectAdmin', 1, $this->usfm('Ayat satu.', 2))['error'], 'Jude has one chapter');
        $this->assertSame(0, $this->rows('translations', ['eventID' => $this->eventP]));

        $this->assertSame(['success' => true, 'message' => __('import_successful_message')], $this->importUsfm('projectAdmin', 1, $this->usfm('Ayat satu.')));
        $this->assertSame('translated', $state());
        $this->assertSame([1 => 'Ayat satu.', 2 => 'Ayat dua.'], $this->importedVerses('translator'));
        $chapter = self::db()->table('chapters')->where('eventID', $this->eventP)->first();
        $this->assertSame(['[[0],[0],[1,2]]', 1], [$chapter->chunks, (int)$chapter->done], 'Book title, chapter title, verses');
        // The work belongs to a special member made for imports
        $this->assertSame((int)self::db()->table('members')->where('userName', 'spec')->pluck('memberID'), (int)$chapter->memberID);

        // Importing again replaces the text of that level
        $this->assertTrue($this->importUsfm('projectAdmin', 1, $this->usfm('Ayat pertama.'))['success']);
        $this->assertSame('Ayat pertama.', $this->importedVerses('translator')[1]);

        $this->assertTrue($this->importUsfm('projectAdmin', 2, $this->usfm('Ayat pertama, direvisi.'))['success']);
        $this->assertSame(['l2_checked', 'Ayat pertama, direvisi.', 'Ayat pertama.'],
            [$state(), $this->importedVerses('checker_l2')[1], $this->importedVerses('translator')[1]]);
        $this->assertSame(1, (int)self::db()->table('chapters')->where('eventID', $this->eventP)->pluck('l2checked'));
        $this->assertSame(__('not_allowed_action'), $this->importUsfm('projectAdmin', 1, $this->usfm('Ayat satu.'))['error']);

        $this->assertTrue($this->importUsfm('projectAdmin', 3, $this->usfm('Ayat pertama, ditinjau.'))['success']);
        $this->assertSame(['complete', 'Ayat pertama, ditinjau.'], [$state(), $this->importedVerses('checker_l3')[1]]);
        $this->assertSame(1, (int)self::db()->table('chapters')->where('eventID', $this->eventP)->pluck('l3checked'));
    }

    public function testAdminsCannotImportIntoEventsOfAnotherProject(): void
    {
        $answer = $this->importUsfm('otherAdmin', 1, $this->usfm('Ayat satu.'));

        $this->assertSame([false, __('not_enough_rights_error')], [$answer['success'], $answer['error'] ?? null]);
        $this->assertSame(0, $this->rows('translations', ['eventID' => $this->eventP]));

        // Nor by naming their own project together with an event of another one
        $eventQ = $this->event($this->projectQ, ['bookCode' => 'jud']);
        $this->assertSame(__('not_enough_rights_error'), $this->importUsfm('projectAdmin', 1, $this->usfm('Ayat satu.'), 'jud.usfm', $eventQ)['error']);
        $this->assertSame(0, $this->rows('translations', ['eventID' => $eventQ]));
    }

    public function testEventContributorsAreOnlyForAdminsOfTheEvent(): void
    {
        $this->assertTrue($this->as('projectAdmin', '/admin/rpc/get_event_contributors', ['eventID' => $this->eventP])['success']);

        $answer = $this->as('otherAdmin', '/admin/rpc/get_event_contributors', ['eventID' => $this->eventP]);
        $this->assertFalse($answer['success']);
        $this->assertArrayNotHasKey('admins', $answer, 'Contributor names and emails');
    }

    public function testProjectPageAndProgressAreOnlyForAdminsOfTheProject(): void
    {
        foreach (['projectAdmin', 'glAdmin'] as $role) {
            $this->loginAs($this->members[$role]);
            $this->assertStatus(200, $this->get("/admin/project/$this->projectP"));
            $this->assertTrue($this->as($role, "/admin/rpc/get_event_progress/$this->eventP", [])['success']);
        }

        $this->loginAs($this->members['otherAdmin']);
        $this->assertRedirectedTo('', $this->get("/admin/project/$this->projectP"));
        $this->assertFalse($this->as('otherAdmin', "/admin/rpc/get_event_progress/$this->eventP", [])['success']);
    }

    // --- Members

    public function testOnlySuperAdminsVerifyAndBlockMembers(): void
    {
        $memberID = $this->members['member'];
        foreach (['glAdmin', 'projectAdmin'] as $role) {
            $this->assertSame(['success' => false, 'error' => 'not_allowed'], $this->as($role, '/admin/rpc/block_member', ['memberID' => $memberID]));
            $this->assertSame(['success' => false, 'error' => 'not_allowed'], $this->as($role, '/admin/rpc/verify_member', ['memberID' => $memberID]));
        }

        $this->assertSame(['success' => true, 'blocked' => true], $this->as('superAdmin', '/admin/rpc/block_member', ['memberID' => $memberID]));
        $this->assertSame(['success' => true, 'blocked' => false], $this->as('superAdmin', '/admin/rpc/block_member', ['memberID' => $memberID]));
        $this->assertSame(['success' => true], $this->as('superAdmin', '/admin/rpc/verify_member', ['memberID' => $memberID]));
        $this->assertSame([1, 1], array_map('intval', array_values((array)self::db()->table('members')
            ->where('memberID', $memberID)->first(['verified', 'active']))));
    }

    public function testAdminsFindVerifiedMembersByName(): void
    {
        $unverified = $this->member(['firstName' => 'Memberly', 'verified' => 0]);

        $found = $this->as('projectAdmin', '/admin/rpc/get_members', ['search' => 'Member']);
        $this->assertSame([$this->members['member']], array_map('intval', array_column($found, 'value')), "Not unverified member $unverified");
        $this->assertStringStartsWith('Member S. (', $found[0]['text']);

        $this->assertSame([], $this->as('projectAdmin', '/admin/rpc/get_members', ['search' => '']));
        $this->assertSame([], $this->as('member', '/admin/rpc/get_members', ['search' => 'Member']));
    }

    public function testSuperAdminsSearchMembersByNameRoleAndLanguage(): void
    {
        self::db()->table('profile')->where('mID', $this->members['member'])->update(['languages' => json_encode(['fr' => [5, 4]])]);
        $search = fn(array $filter) => $this->as('superAdmin', '/admin/rpc/search_members', $filter);
        $ids = fn(array $answer) => array_map('intval', array_column($answer['members'], 'memberID'));

        $this->assertSame([], $this->as('glAdmin', '/admin/rpc/search_members', ['name' => 'Member']));

        $byName = $search(['name' => 'Member']);
        $this->assertSame([true, 1, [$this->members['member']]], [$byName['success'], (int)$byName['count'], $ids($byName)]);
        $this->assertArrayHasKey('email', $byName['members'][0]);

        // Facilitators are admins of events; with a language, of events in that language
        $this->assertSame([$this->members['projectAdmin']], $ids($search(['role' => 'facilitators'])));
        $this->assertSame([$this->members['projectAdmin']], $ids($search(['role' => 'facilitators', 'language' => 'id'])));
        $this->assertSame(0, (int)$search(['role' => 'facilitators', 'language' => 'ru'])['count']);

        // Translators are found by the languages of their profile
        $this->assertSame([$this->members['member']], $ids($search(['role' => 'translators', 'language' => 'fr'])));
        $this->assertSame(5, (int)$search([])['count'], 'Without a filter everyone is listed');
    }

    // --- Event membership

    public function testEventAdminsAddAndRemoveTranslators(): void
    {
        $add = ['eventID' => $this->eventP, 'userType' => 'translator', 'memberID' => $this->members['member']];
        $remove = ['eventID' => $this->eventP, 'memberID' => $this->members['member']];

        $this->assertStringContainsString('Not enough rights', $this->as('otherAdmin', '/events/rpc/add_event_member', $add)['error'][0]);
        $this->assertArrayHasKey('success', $this->as('projectAdmin', '/events/rpc/add_event_member', $add));
        $this->assertSame(1, $this->rows('translators', ['eventID' => $this->eventP, 'memberID' => $this->members['member']]));

        $this->assertFalse($this->as('otherAdmin', '/events/rpc/delete_event_member', $remove)['success']);
        $this->assertTrue($this->as('projectAdmin', '/events/rpc/delete_event_member', $remove)['success']);
        $this->assertSame(0, $this->rows('translators', ['eventID' => $this->eventP]));
    }
}
