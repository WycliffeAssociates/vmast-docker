<?php

namespace Tests\Http;

use Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The admin tools: SUN dictionary and fonts, FAQ, news, bulk member creation, caches and sources.
 * Most of them are for super admins; sources are for admins of a gateway language (here English).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class AdminToolsTest extends HttpTestCase
{
    /** @var array<string, int> */
    private array $members = [];
    /** Files the tests made, removed again afterwards. */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->language('en', 'English');
        foreach (['superAdmin', 'glAdmin', 'member'] as $role) {
            $this->members[$role] = $this->member(['firstName' => ucfirst($role), 'lastName' => 'Smith']);
            $this->profile($this->members[$role], [], ['complete' => 1]);
        }
        $this->insert('super_admins', ['memberID' => $this->members['superAdmin']]);
        self::db()->table('member_gl')->insert(['memberID' => $this->members['glAdmin'], 'glID' => $this->insert('gateway_languages', ['gwLang' => 'en'])]);
    }

    protected function tearDown(): void
    {
        array_map(fn($file) => @unlink($file), $this->files);
        parent::tearDown();
    }

    private function as(string $role, string $endpoint, array $data = []): array
    {
        $_SESSION = [];
        $this->loginAs($this->members[$role]);
        $content = (string)$this->post($endpoint, $data, true)->getContent();
        return $content === '' ? [] : json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }

    /** Posts a file named $name with $content as the field $field; without a name no file is sent. */
    private function upload(string $role, string $endpoint, string $field, ?string $name = null, string $content = ''): array
    {
        $files = [];
        if ($name !== null) {
            $this->files[] = $path = tempnam(sys_get_temp_dir(), 'upload');
            file_put_contents($path, $content);
            $files[$field] = new UploadedFile($path, $name, null, null, true);
        }
        $_SESSION = [];
        $this->loginAs($this->members[$role]);
        $_SERVER['REQUEST_URI'] = $endpoint;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $response = $this->app->handle(Request::create($endpoint, 'POST', [], [], $files, ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']));
        return json_decode((string)$response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function rows(string $table, array $where = []): int
    {
        $query = self::db()->table($table);
        return $where ? $query->where($where)->count() : $query->count();
    }

    // --- Who may use the tools

    public function testToolPagesAreForSuperAdminsAndSourcesForGatewayLanguageAdmins(): void
    {
        $this->insert('preferences', ['prefKey' => 'langNamesUrl', 'prefValue' => 'https://example.org/langnames.json']);
        $this->insert('preferences', ['prefKey' => 'catalogUrl', 'prefValue' => 'https://example.org/catalog.json']);

        foreach (['/admin/tools/common', '/admin/tools/vsun', '/admin/tools/faq', '/admin/tools/news'] as $page) {
            $this->loginAs($this->members['superAdmin']);
            $this->assertStatus(200, $this->get($page));
            $this->loginAs($this->members['glAdmin']);
            $this->assertRedirectedTo('admin', $this->get($page));
        }

        $this->assertStatus(200, $this->get('/admin/tools'));
        $this->loginAs($this->members['superAdmin']);
        $this->assertRedirectedTo('admin/tools/common', $this->get('/admin/tools'));
    }

    public static function superAdminActions(): array
    {
        return array_map(fn($endpoint) => [$endpoint], ['create_sail_word', 'delete_sail_word', 'upload_sun_font', 'upload_sun_dict',
            'upload_image', 'create_faq', 'delete_faq', 'create_news', 'create_multiple_users', 'clear_all_cache',
            'update_languages', 'update_catalog']);
    }

    #[DataProvider('superAdminActions')]
    public function testOnlySuperAdminsUseTheCommonTools(string $endpoint): void
    {
        foreach (['glAdmin', 'member'] as $role) {
            $this->assertSame(['success' => false, 'error' => __('not_enough_rights_error')], $this->as($role, "/admin/rpc/$endpoint"));
        }
    }

    public function testOnlyGatewayLanguageAdminsChangeSources(): void
    {
        foreach (['upload_source', 'update_source'] as $endpoint) {
            $this->assertSame(['success' => false, 'error' => __('not_enough_rights_error')], $this->as('superAdmin', "/admin/rpc/$endpoint"));
            $this->assertSame(['success' => false, 'error' => __('wrong_parameters')], $this->as('glAdmin', "/admin/rpc/$endpoint"));
        }

        // A source is "language|type"; the language must be the admin's gateway language or a target language
        $this->assertSame(['success' => false, 'error' => __('wrong_parameters')], $this->as('glAdmin', '/admin/rpc/update_source', ['src' => 'en']));
        $this->language('fr', 'French');
        self::db()->table('languages')->where('langID', 'fr')->update(['isGW' => 1]);
        $this->assertSame(['success' => false, 'error' => __('not_enough_lang_rights_error')],
            $this->as('glAdmin', '/admin/rpc/update_source', ['src' => 'fr|ulb']));
    }

    public function testGatewayLanguageAdminsAddSourceTypes(): void
    {
        $create = fn(string $lang, string $type) => $this->as('glAdmin', '/admin/rpc/create_custom_src', ['lang' => $lang, 'type' => $type]);

        $this->assertSame(['success' => false, 'error' => __('not_enough_rights_error')],
            $this->as('superAdmin', '/admin/rpc/create_custom_src', ['lang' => 'en', 'type' => 'xyz|My Bible']));
        $this->assertSame(['success' => false, 'error' => __('wrong_parameters')], $create('en', ''));
        $this->assertSame(['success' => false, 'error' => __('wrong_parameters')], $create('en', 'xyz'));

        // A type is "slug|name"; adding it twice changes nothing
        $this->assertSame(['success' => true, 'message' => __('successfully_created')], $create('en', 'xyz|My Bible'));
        $this->assertSame(['success' => true], $create('en', 'xyz|Another name'));
        $this->assertSame(['My Bible'], self::db()->table('sources')->where(['langID' => 'en', 'slug' => 'xyz'])->lists('name'));

        // Not in a gateway language of another admin
        $this->language('fr', 'French');
        self::db()->table('languages')->where('langID', 'fr')->update(['isGW' => 1]);
        $this->assertSame(['success' => false, 'error' => __('not_enough_lang_rights_error')], $create('fr', 'xyz|My Bible'));
    }

    public function testBookSourceCacheIsClearedByProjectAndGatewayLanguageAdminsOnly(): void
    {
        $this->assertStringContainsString(__('not_enough_rights_error'), $this->as('member', '/admin/rpc/clear_cache')['error']);
        $this->assertStringContainsString(__('not_enough_rights_error'), $this->as('superAdmin', '/admin/rpc/clear_cache')['error']);
    }

    // --- SUN dictionary and fonts

    public function testSuperAdminsAddAndDeleteDictionaryWords(): void
    {
        $this->assertSame(['success' => false], $this->as('superAdmin', '/admin/rpc/create_sail_word', ['word' => 'god', 'symbol' => ' ']));

        $created = $this->as('superAdmin', '/admin/rpc/create_sail_word', ['word' => 'god', 'symbol' => 'G']);
        $this->assertTrue($created['success']);
        $this->assertStringContainsString('<div class="sail_word">god</div>', $created['li']);
        $this->assertSame(['success' => false, 'error' => __('sail_word_exists')],
            $this->as('superAdmin', '/admin/rpc/create_sail_word', ['word' => 'god', 'symbol' => 'X']));
        $this->assertSame(1, $this->rows('sail_dict', ['word' => 'god', 'symbol' => 'G']));

        $this->loginAs($this->members['superAdmin']);
        $this->assertSee('god', $this->get('/admin/tools/vsun'));

        $this->assertSame(['success' => false], $this->as('superAdmin', '/admin/rpc/delete_sail_word', ['word' => 'nothing']));
        $this->assertSame(['success' => true], $this->as('superAdmin', '/admin/rpc/delete_sail_word', ['word' => 'god']));
        $this->assertSame(0, $this->rows('sail_dict'));
    }

    public function testUploadedDictionaryReplacesTheOldOne(): void
    {
        $this->insert('sail_dict', ['word' => 'old', 'symbol' => 'O']);

        $this->assertSame(['success' => false, 'error' => __('error_occurred', 'Empty input!')], $this->upload('superAdmin', '/admin/rpc/upload_sun_dict', 'file'));
        $this->assertSame(['success' => false, 'error' => __('not_csv_format_error')],
            $this->upload('superAdmin', '/admin/rpc/upload_sun_dict', 'file', 'dict.txt', "G,god\n"));
        $this->assertSame(['success' => false, 'error' => __('empty_dictionary')],
            $this->upload('superAdmin', '/admin/rpc/upload_sun_dict', 'file', 'dict.csv', "G\n,\n"));
        $this->assertSame(1, $this->rows('sail_dict', ['word' => 'old']), 'A bad file leaves the dictionary alone');

        // Each line is "symbol,word"
        $this->assertSame(['success' => true, 'message' => __('dictionary_updated')],
            $this->upload('superAdmin', '/admin/rpc/upload_sun_dict', 'file', 'dict.csv', "G,god\nJ,jesus\n"));
        $this->assertSame(['god' => 'G', 'jesus' => 'J'], self::db()->table('sail_dict')->orderBy('word')->lists('symbol', 'word'));
    }

    public function testFontsMustBeWoffFilesNamedAfterTheirFont(): void
    {
        $upload = fn(?string $name) => $this->upload('superAdmin', '/admin/rpc/upload_sun_font', 'file', $name, 'font');

        $this->assertSame(['success' => false, 'error' => __('error_occurred', 'Empty input!')], $upload(null));
        $this->assertSame(['success' => false, 'error' => __('font_format_error')], $upload('SUN.ttf'));
        $this->assertSame(['success' => false, 'error' => __('font_name_error')], $upload('Other.woff'));

        // The file name decides which of the two fonts is replaced
        foreach (['my-backsun-v2.woff' => 'BackSUN.woff', 'Sun-new.woff' => 'SUN.woff'] as $name => $font) {
            $this->files[] = "../app/Templates/Default/Assets/fonts/uploads/$font";
            $this->assertSame(['success' => true, 'message' => __('font_uploaded', ['name' => $font])], $upload($name));
        }
    }

    // --- FAQ and news

    public function testSuperAdminsAddAndDeleteQuestions(): void
    {
        $faq = ['question' => 'How do I start?', 'answer' => 'Ask your facilitator.', 'category' => 'tn'];
        $this->assertSame(['success' => false], $this->as('superAdmin', '/admin/rpc/create_faq', ['category' => 'unknown'] + $faq));
        $this->assertSame(['success' => false], $this->as('superAdmin', '/admin/rpc/create_faq', ['answer' => ' '] + $faq));

        $created = $this->as('superAdmin', '/admin/rpc/create_faq', $faq);
        $this->assertTrue($created['success']);
        $this->assertStringContainsString('How do I start?', $created['li']);
        $row = self::db()->table('news')->first();
        $this->assertSame(['faq', 'tn', 'How do I start?', 'Ask your facilitator.'], [$row->type, $row->category, $row->title, $row->text]);

        $this->loginAs($this->members['superAdmin']);
        $this->assertSee('How do I start?', $this->get('/admin/tools/faq'));

        $this->assertSame(['success' => false], $this->as('superAdmin', '/admin/rpc/delete_faq'));
        $this->assertSame(['success' => true], $this->as('superAdmin', '/admin/rpc/delete_faq', ['id' => $row->id]));
        $this->assertSame(0, $this->rows('news'));
    }

    public function testSuperAdminsPublishNews(): void
    {
        $news = ['title' => 'New version', 'text' => 'It is out.'];
        $this->assertSame(['success' => false, 'error' => __('wrong_parameters')], $this->as('superAdmin', '/admin/rpc/create_news', ['text' => ''] + $news));
        $this->assertSame(['success' => false, 'error' => __('wrong_parameters')],
            $this->as('superAdmin', '/admin/rpc/create_news', ['category' => 'unknown'] + $news));

        $this->assertSame(['success' => true, 'msg' => __('successfully_created')], $this->as('superAdmin', '/admin/rpc/create_news', $news));
        $row = self::db()->table('news')->first();
        $this->assertSame(['news', 'common', 'New version', 'It is out.'], [$row->type, $row->category, $row->title, $row->text]);
    }

    public function testImagesForQuestionsMustBePicturesOrPdf(): void
    {
        $this->assertSame(['success' => false, 'error' => __('wrong_image_format_error')],
            $this->upload('superAdmin', '/admin/rpc/upload_image', 'image', 'note.png', 'plain text'));

        $uploaded = $this->upload('superAdmin', '/admin/rpc/upload_image', 'image', 'dot.gif',
            base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
        $this->files[] = '../app/Templates/Default/Assets/faq/' . basename($uploaded['url'] ?? '');
        $this->assertSame([true, 'gif'], [$uploaded['success'], $uploaded['ext']]);

        $this->assertSame(['success' => false, 'error' => __('error_occurred')], $this->upload('superAdmin', '/admin/rpc/upload_image', 'image'));
    }

    // --- Members and caches

    public function testSuperAdminsCreateManyMembersAtOnce(): void
    {
        $_ENV['MAIN_HOST'] = 'example.org';
        $before = $this->rows('members');

        $this->assertSame(['success' => false, 'error' => __('password_short_error')],
            $this->as('superAdmin', '/admin/rpc/create_multiple_users', ['amount' => 2, 'password' => '12345']));
        $this->assertSame($before, $this->rows('members'));

        $created = $this->as('superAdmin', '/admin/rpc/create_multiple_users', ['amount' => 2, 'langs' => 'en, fr', 'password' => 'secret1']);
        $this->assertTrue($created['success']);
        $this->assertSame($before + 2, $this->rows('members'));

        // They can log in at once and speak the given languages
        $member = self::db()->table('members')->orderBy('memberID', 'desc')->first();
        $this->assertSame([1, 1], [(int)$member->active, (int)$member->verified]);
        $this->assertStringContainsString($member->userName, $created['msg']);
        $this->assertNotSame('secret1', $member->password);
        $this->assertSame(['en' => [3, 3], 'fr' => [3, 3]],
            json_decode(self::db()->table('profile')->where('mID', $member->memberID)->pluck('languages'), true));
    }

    public function testSuperAdminsClearTheWholeCache(): void
    {
        $this->app['cache']->put('en_ulb_jud', 'source', 60);

        $this->assertSame(['success' => true], $this->as('superAdmin', '/admin/rpc/clear_all_cache'));
        $this->assertFalse($this->app['cache']->has('en_ulb_jud'));
    }
}
