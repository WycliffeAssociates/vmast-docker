<?php

namespace Tests\Http;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\FakeMailer;

/**
 * Accounts: login, sign-up, activation, password reset, profile and email change, chat auth, messages to facilitators.
 * The app runs as on the server ("remote": emails are sent, captcha is possible); the captcha is off unless a test turns it on.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class MembersTest extends HttpTestCase
{
    private const PASSWORD = 'correct horse';

    private FakeMailer $mailer;
    private int $anna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['config']->set('app.type', 'remote');
        $this->app['config']->set('recaptcha.active', false);
        $this->mailer = $this->fakeMailer();

        $this->language('en', 'English');
        $this->anna = $this->member(['userName' => 'annasmith', 'firstName' => 'Anna', 'lastName' => 'Smith',
            'email' => 'anna@example.org', 'password' => password_hash(self::PASSWORD, PASSWORD_DEFAULT)]);
        $this->profile($this->anna, ['en' => [5, 4]], ['complete' => 1]);
    }

    private function row(int $memberID): object
    {
        return self::db()->table('members')->where('memberID', $memberID)->first();
    }

    private function signedIn(): ?int
    {
        return $_SESSION[PREFIX . 'memberID'] ?? null;
    }

    /** Opens the form (which issues the CSRF token) and submits it. */
    private function submit(string $page, array $data)
    {
        $this->get($page);
        return $this->post($page, $data + ['csrfToken' => $_SESSION[PREFIX . 'csrfToken']]);
    }

    private function login(string $name, string $password)
    {
        return $this->submit('/members/login', ['email' => $name, 'password' => $password]);
    }

    // --- Login

    public function testLoginByEmailOrUserName(): void
    {
        foreach (['anna@example.org', 'annasmith'] as $name) {
            $_SESSION = [];
            $this->assertRedirectedTo('members', $this->login($name, self::PASSWORD));
            $this->assertSame($this->anna, $this->signedIn());
        }
        $anna = $this->row($this->anna);
        $this->assertSame(2, (int)$anna->logins);
        $this->assertSame($anna->authToken, $_SESSION[PREFIX . 'authToken']);
    }

    public function testWrongPasswordOrUnknownMemberGetTheSameAnswer(): void
    {
        foreach ([['anna@example.org', 'wrong'], ['nobody@example.org', self::PASSWORD]] as [$name, $password]) {
            $page = $this->login($name, $password);
            $this->assertStatus(200, $page);
            $this->assertSee(__('wrong_credentials_error'), $page);
            $this->assertNull($this->signedIn());
        }
    }

    public function testBlockedMemberCannotLogin(): void
    {
        self::db()->table('members')->where('memberID', $this->anna)->update(['blocked' => 1]);

        $this->assertRedirectedTo('members/login', $this->login('anna@example.org', self::PASSWORD));
        $this->assertNull($this->signedIn());
    }

    public function testMemberWhoHasNotActivatedCannotLogin(): void
    {
        self::db()->table('members')->where('memberID', $this->anna)->update(['active' => 0]);

        $page = $this->login('anna@example.org', self::PASSWORD);
        $this->assertSee("/members/activate/resend/$this->anna", $page);
        $this->assertNull($this->signedIn());
    }

    public function testLoginNeedsTheFormToken(): void
    {
        $credentials = ['email' => 'anna@example.org', 'password' => self::PASSWORD];

        // Without ever opening the form
        $this->assertRedirectedTo('members/login', $this->post('/members/login', $credentials));
        $this->assertNull($this->signedIn());

        $this->get('/members/login');
        $this->assertRedirectedTo('members/login', $this->post('/members/login', $credentials + ['csrfToken' => 'forged']));
        $this->assertNull($this->signedIn());
    }

    public function testCaptchaIsRequiredAfterThreeTries(): void
    {
        $this->app['config']->set('recaptcha.active', true);
        for ($try = 1; $try <= 3; $try++) {
            $this->assertSee(__('wrong_credentials_error'), $this->login('anna@example.org', 'wrong'));
        }

        // No captcha answer is sent, so even the right password is refused
        $this->assertSee(__('captcha_wrong'), $this->login('anna@example.org', self::PASSWORD));
        $this->assertNull($this->signedIn());
    }

    public function testLocalInstallsLoginWithoutPasswordExceptSuperAdmins(): void
    {
        $this->app['config']->set('app.type', 'local');

        $this->assertRedirectedTo('members', $this->login('annasmith', 'anything'));

        $_SESSION = [];
        $this->insert('super_admins', ['memberID' => $this->anna]);
        $this->assertSee(__('wrong_credentials_error'), $this->login('annasmith', 'anything'));
        $this->assertNull($this->signedIn());
    }

    // --- Sign-up and activation

    private function signup(array $changes = [])
    {
        return $this->submit('/members/signup', $changes + ['userName' => 'tomjones', 'firstName' => 'Tom',
            'lastName' => 'Jones', 'email' => 'tom@example.org', 'password' => 'secret12', 'passwordConfirm' => 'secret12',
            'tou' => 1, 'sof' => 1, 'projects' => 'tn', 'proj_lang' => 'en']);
    }

    public function testSignupCreatesAnInactiveMemberAndSendsTheActivationLink(): void
    {
        $this->assertRedirectedTo('members/success', $this->signup());

        $tom = self::db()->table('members')->where('email', 'tom@example.org')->first();
        $this->assertSame(['tomjones', 0, 0], [$tom->userName, (int)$tom->active, (int)$tom->verified]);
        $this->assertTrue(password_verify('secret12', $tom->password));
        $this->assertSame(1, self::db()->table('profile')->where('mID', $tom->memberID)->count());

        [$activation, $notice] = $this->mailer->sent;
        $this->assertSame(['tom@example.org'], $activation['to']);
        $this->assertStringContainsString("members/activate/$tom->memberID/$tom->token", $activation['html']);
        $this->assertSame(['app@example.org'], $notice['to']);
        $this->assertStringContainsString('tomjones', $notice['html']);

        $this->assertNull($this->signedIn(), 'The account must be activated first');
    }

    public function testSignupNeedsTheFormToken(): void
    {
        $this->get('/members/signup');
        $form = ['userName' => 'tomjones', 'firstName' => 'Tom', 'lastName' => 'Jones', 'email' => 'tom@example.org',
            'password' => 'secret12', 'passwordConfirm' => 'secret12', 'tou' => 1, 'sof' => 1, 'projects' => 'tn', 'proj_lang' => 'en'];

        $this->assertRedirectedTo('members/signup', $this->post('/members/signup', $form));
        $this->assertSame(1, self::db()->table('members')->count());
    }

    public function testSignupRefusesBadInput(): void
    {
        foreach ([
            'userName_length_error' => ['userName' => 'tom'],
            'userName_characters_error' => ['userName' => 'tom jones'],
            'username_taken_error' => ['userName' => 'annasmith'],
            'email_taken_error' => ['email' => 'anna@example.org'],
            'enter_valid_email_error' => ['email' => 'tom@'],
            'password_short_error' => ['password' => '12345', 'passwordConfirm' => '12345'],
            'passwords_notmatch_error' => ['passwordConfirm' => 'secret13'],
            'tou_accept_error' => ['tou' => 0],
            'projects_empty_error' => ['projects' => 'unknown'],
        ] as $error => $changes) {
            $this->assertSee(__($error), $this->signup($changes));
        }
        $this->assertSame(1, self::db()->table('members')->count());
        $this->assertSame([], $this->mailer->sent);
    }

    public function testLocalSignupIsActiveAtOnceWithoutEmail(): void
    {
        $this->app['config']->set('app.type', 'local');

        $this->assertRedirectedTo('members/login', $this->signup());

        $tom = self::db()->table('members')->where('userName', 'tomjones')->first();
        $this->assertSame([1, 1], [(int)$tom->active, (int)$tom->verified]);
        $this->assertSame(1, (int)self::db()->table('profile')->where('mID', $tom->memberID)->pluck('complete'));
        $this->assertSame([], $this->mailer->sent);
    }

    public function testActivationNeedsTheTokenFromTheEmail(): void
    {
        $token = str_repeat('a', 32);
        $tom = $this->member(['active' => 0, 'verified' => 0, 'token' => $token]);

        $this->assertSee(__('no_account_error'), $this->get("/members/activate/$tom/" . str_repeat('b', 32)));
        $this->assertSee(__('invalid_link_error'), $this->get("/members/activate/$tom/short"));
        $this->assertSame(0, (int)$this->row($tom)->active);

        $this->assertRedirectedTo('members/success', $this->get("/members/activate/$tom/$token"));
        $row = $this->row($tom);
        $this->assertSame([1, 1, null], [(int)$row->active, (int)$row->verified, $row->token]);

        $this->assertSee(__('no_account_error'), $this->get("/members/activate/$tom/$token"), 'The link works once');
    }

    public function testActivationEmailIsResentOnlyToTheVisitorWhoOwnsTheAccount(): void
    {
        $tom = $this->member(['email' => 'tom@example.org', 'active' => 0, 'verified' => 0, 'token' => str_repeat('a', 32),
            'password' => password_hash(self::PASSWORD, PASSWORD_DEFAULT)]);

        // A visitor who only knows (or guesses) the member's number
        $this->assertSee(__('wrong_activation_member'), $this->get("/members/activate/resend/$tom"));
        $this->login('tom@example.org', 'wrong');
        $this->assertSee(__('wrong_activation_member'), $this->get("/members/activate/resend/$tom"));
        $this->assertSame([], $this->mailer->sent);

        // The member, after giving the right password at login
        $this->login('tom@example.org', self::PASSWORD);
        $this->assertStatus(200, $this->get("/members/activate/resend/$tom"));
        $this->assertSame(['tom@example.org'], $this->mailer->sent[0]['to']);
        $this->assertStringContainsString("members/activate/$tom/" . str_repeat('a', 32), $this->mailer->sent[0]['html']);
    }

    public function testActivationEmailCanBeResentRightAfterSignup(): void
    {
        $this->signup();
        $tom = self::db()->table('members')->where('email', 'tom@example.org')->pluck('memberID');

        $this->get("/members/activate/resend/$tom");

        $this->assertSame(['tom@example.org'], end($this->mailer->sent)['to']);
        $this->assertCount(3, $this->mailer->sent);
    }

    // --- Password reset

    public function testPasswordResetSendsALinkThatSetsANewPasswordOnce(): void
    {
        $this->assertRedirectedTo('members/success', $this->submit('/members/passwordreset', ['email' => 'anna@example.org']));

        $token = $this->row($this->anna)->token;
        $link = "/members/resetpassword/$this->anna/$token";
        $this->assertSame(['anna@example.org'], $this->mailer->sent[0]['to']);
        $this->assertStringContainsString(ltrim($link, '/'), $this->mailer->sent[0]['html']);

        $new = ['password' => 'new password', 'passwordConfirm' => 'new password', 'submit' => 1];
        $this->assertSee(__('passwords_notmatch_error'), $this->submit($link, ['passwordConfirm' => 'other'] + $new));
        $this->assertSee(__('password_short_error'), $this->submit($link, ['password' => '12345', 'passwordConfirm' => '12345'] + $new));
        $this->assertRedirectedTo('members/success', $this->submit($link, $new));

        $anna = $this->row($this->anna);
        $this->assertTrue(password_verify('new password', $anna->password));
        $this->assertNull($anna->token);
        $this->assertSee(__('no_account_error'), $this->get($link), 'The link works once');
    }

    public function testPasswordResetDoesNotTellWhetherAnEmailIsRegistered(): void
    {
        $this->assertRedirectedTo('members/success', $this->submit('/members/passwordreset', ['email' => 'nobody@example.org']));
        $this->assertSame(__('pwresettoken_send_success'), $_SESSION[PREFIX . 'success']);
        $this->assertSame([], $this->mailer->sent);

        $this->submit('/members/passwordreset', ['email' => 'anna@example.org']);
        $this->assertSame(__('pwresettoken_send_success'), $_SESSION[PREFIX . 'success']);
        $this->assertCount(1, $this->mailer->sent);
    }

    public function testLocalInstallsShowTheResetLinkOnlyForRegisteredEmails(): void
    {
        $this->app['config']->set('app.type', 'local');

        $this->assertSee(__('enter_valid_email_error'), $this->submit('/members/passwordreset', ['email' => 'nobody@example.org']));

        $this->assertRedirectedTo('members/success', $this->submit('/members/passwordreset', ['email' => 'anna@example.org']));
        $this->assertStringContainsString("members/resetpassword/$this->anna/" . $this->row($this->anna)->token, $_SESSION[PREFIX . 'success']);
        $this->assertSame([], $this->mailer->sent);
    }

    public function testPasswordResetLinkExpiresAfterThreeDays(): void
    {
        $token = str_repeat('c', 32);
        self::db()->table('members')->where('memberID', $this->anna)
            ->update(['token' => $token, 'tokenDate' => date('Y-m-d H:i:s', time() - 4 * 86400)]);

        $this->assertSee(__('token_expired_error'), $this->get("/members/resetpassword/$this->anna/$token"));
        $this->assertNull($this->row($this->anna)->token);

        $this->assertSee(__('no_account_error'), $this->get("/members/resetpassword/$this->anna/" . str_repeat('d', 32)));
        $this->assertTrue(password_verify(self::PASSWORD, $this->row($this->anna)->password));
    }

    // --- Profile and email change

    private function profileForm(array $changes = []): array
    {
        return $changes + ['userName' => 'annasmith', 'firstName' => 'Anna', 'lastName' => 'Smith',
            'email' => 'anna@example.org', 'prefered_roles' => ['translator'], 'langs' => ['en:5:4'],
            'bbl_trans_yrs' => 2, 'othr_trans_yrs' => 1, 'bbl_knwlg_degr' => 3, 'mast_evnts' => 1, 'teamwork' => 4];
    }

    public function testMemberSavesTheirProfile(): void
    {
        self::db()->table('profile')->where('mID', $this->anna)->update(['complete' => 0]);
        $this->loginAs($this->anna);

        $this->assertSee(__('required_fields_empty_error'), $this->submit('/members/profile', $this->profileForm(['teamwork' => 9])));
        $this->assertRedirectedTo('members/profile', $this->submit('/members/profile', $this->profileForm(['firstName' => 'Annie'])));

        $profile = self::db()->table('profile')->where('mID', $this->anna)->first();
        $this->assertSame([1, 2, '{"en":[5,4]}'], [(int)$profile->complete, (int)$profile->bbl_trans_yrs, $profile->languages]);
        $this->assertSame('Annie', $this->row($this->anna)->firstName);
        $this->assertSame('Annie', $_SESSION[PREFIX . 'firstName']);
    }

    public function testNewEmailTakesEffectOnlyAfterConfirmation(): void
    {
        $this->loginAs($this->anna);
        $this->submit('/members/profile', $this->profileForm(['email' => 'new@example.org']));

        $anna = $this->row($this->anna);
        $this->assertSame(['anna@example.org', 'new@example.org'], [$anna->email, $anna->tempEmail]);
        $this->assertSame(['new@example.org'], $this->mailer->sent[0]['to']);
        $this->assertStringContainsString("members/confirm_email/$this->anna/$anna->token", $this->mailer->sent[0]['html']);

        $this->assertSee(__('no_account_error'), $this->get("/members/confirm_email/$this->anna/" . str_repeat('e', 32)));
        $this->assertRedirectedTo('members/profile', $this->get("/members/confirm_email/$this->anna/$anna->token"));
        $this->assertSame('new@example.org', $this->row($this->anna)->email);
    }

    public function testProfileIsNotSavedWithoutTheFormToken(): void
    {
        $this->loginAs($this->anna);
        $this->get('/members/profile');

        // What a page on another site could submit for a signed-in member
        $this->post('/members/profile', $this->profileForm(['email' => 'attacker@example.org']));

        $this->assertSame('', (string)$this->row($this->anna)->tempEmail);
        $this->assertSame([], $this->mailer->sent);
    }

    public function testProfileCannotTakeAnotherMembersUserNameOrEmail(): void
    {
        $tom = $this->member(['userName' => 'tomjones', 'email' => 'tom@example.org']);
        $this->profile($tom, ['en' => [5, 4]], ['complete' => 1]);
        $this->loginAs($tom);

        $this->assertSee(__('email_taken_error'), $this->submit('/members/profile',
            $this->profileForm(['userName' => 'tomjones', 'email' => 'anna@example.org'])));
        $this->assertSee(__('username_taken_error'), $this->submit('/members/profile',
            $this->profileForm(['userName' => 'annasmith', 'email' => 'tom@example.org'])));
        $this->assertSame('tomjones', $this->row($tom)->userName);
    }

    // --- Chat auth (called by the socket server)

    public function testChatAuthAnswersOnlyForEventPeopleWithTheirToken(): void
    {
        $this->book('jud', 'Jude', 1, 65);
        $eventID = $this->event($projectID = $this->project(), ['bookCode' => 'jud']);
        $token = str_repeat('f', 32);
        $admin = $this->member(['authToken' => $token, 'firstName' => 'Ed', 'lastName' => 'Admin']);
        $outsider = $this->member(['authToken' => $token]);
        self::db()->table('members')->where('memberID', $this->anna)->update(['authToken' => $token]);
        $this->translator($this->anna, $eventID);
        $this->eventAdmin($admin, $eventID);

        $auth = fn(int $memberID, string $token) => $this->json($this->get("/members/rpc/auth/$memberID/$eventID/$token"));

        $this->assertSame(['memberID' => $this->anna, 'userName' => 'annasmith', 'firstName' => 'Anna', 'lastName' => 'S.',
            'isAdmin' => false, 'projectID' => $projectID], $auth($this->anna, $token));
        $this->assertTrue($auth($admin, $token)['isAdmin']);
        $this->assertSame([], $auth($this->anna, str_repeat('0', 32)));
        $this->assertSame([], $auth($outsider, $token));
    }

    // --- Messages to facilitators

    public function testMemberMessagesAFacilitatorByEmail(): void
    {
        $this->book('jud', 'Jude', 1, 65);
        $facilitator = $this->member(['email' => 'facilitator@example.org']);
        $this->eventAdmin($facilitator, $this->event($this->project(), ['bookCode' => 'jud']));
        $message = fn(int $to) => $this->json($this->post('/members/rpc/send_message',
            ['adminID' => $to, 'subject' => 'Question', 'message' => 'When do we start?'], true));

        $this->loginAs($this->anna);
        $this->assertSame('data', $message($this->anna)['errorType'], 'Anna is not a facilitator');
        $this->assertSame([], $this->mailer->sent);

        $this->assertTrue($message($facilitator)['success']);
        $mail = $this->mailer->sent[0];
        $this->assertSame([['facilitator@example.org'], 'anna@example.org'], [$mail['to'], $mail['replyTo']]);
        $this->assertStringContainsString('When do we start?', $mail['html']);
    }

    public function testSignedOutVisitorsCannotMessageFacilitators(): void
    {
        $this->book('jud', 'Jude', 1, 65);
        $facilitator = $this->member();
        $this->eventAdmin($facilitator, $this->event($this->project(), ['bookCode' => 'jud']));

        $answer = $this->json($this->post('/members/rpc/send_message',
            ['adminID' => $facilitator, 'subject' => 'Spam', 'message' => 'Spam'], true));

        $this->assertFalse($answer['success']);
        $this->assertSame([], $this->mailer->sent);
    }
}
