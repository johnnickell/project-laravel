<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Action\Api\V1\Me\CurrentPrincipalAction;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

/**
 * Exercises owned account adapters with an in-memory cache and package repository doubles.
 */
final class AccountHttpTest extends TestCase
{
    private const string HOST = 'https://workspace.example.test';

    private const string EMAIL = 'account@example.test';

    private const string PASSWORD = 'Synthetic password 723!';

    private const string CREDENTIAL = '0a98c7bf20dc67ce20fe168c935e1c85aa557df27155c1666afbe3d5685b1a3a';

    private DateTimeImmutable $now;

    private User $user;

    private ActivationGrant $grant;

    private ?RefreshSession $session = null;

    private bool $storageFault = false;

    /** @var array<string, string> */
    private array $cookies = [];

    private string $proof;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['config']->set([
            'app.url'                        => self::HOST,
            'cache.default'                  => 'array',
            'fight.security.csrf'            => bin2hex(random_bytes(32)),
            'fight.security.access.issuer'   => self::HOST,
            'fight.security.access.audience' => 'test-workspace',
            'fight.security.access.active'   => bin2hex(random_bytes(32))
        ]);
        $this->now = new DateTimeImmutable('2026-10-24T12:00:00.123456+00:00');
        $clock = self::createStub(Clock::class);
        $clock->method('now')->willReturnCallback(fn (): DateTimeImmutable => $this->now);
        $this->app->instance(Clock::class, $clock);
        $roleId = RoleId::generate();
        $permission = Permission::defineManaged(PermissionId::generate(), PermissionName::fromString('READ_SESSIONS'), PermissionTier::SUPER_ADMIN_ONLY, $this->now);
        $role = Role::defineManaged($roleId, RoleName::fromString(Role::SUPER_ADMIN_NAME), [$permission->getId()], $this->now);
        $this->user = User::invite(UserId::generate(), EmailAddress::fromString(self::EMAIL), $this->now);
        $this->user->replaceRoleAssignments([$roleId], $this->now);
        $this->grant = ActivationGrant::issue(
            ActivationOrigin::PRIVATE_INVITATION,
            $this->user->getId(),
            ActivationCredential::fromString(self::CREDENTIAL),
            $this->now,
            $this->now->modify('+1 day'),
            $this->user->getEmail(),
            'test-material'
        );

        $users = self::createStub(UserRepository::class);
        $users->method('getById')->willReturnCallback(fn (UserId $id): ?User => $id->equals($this->user->getId()) ? $this->user : null);
        $users->method('getByEmail')->willReturnCallback(fn (EmailAddress $email): ?User => $email->canonical() === self::EMAIL ? $this->user : null);
        $users->method('replaceAuthenticationAuthorityAndAddRefreshSession')->willReturnCallback(
            function (User $before, User $after, RefreshSession $session): bool {
                self::assertSame($this->user, $before);
                $this->user = $after;
                $this->session = $session;

                return true;
            }
        );
        $this->app->instance(UserRepository::class, $users);
        $grants = self::createStub(ActivationGrantRepository::class);
        $grants->method('getLatestByUserId')->willReturnCallback(fn (UserId $id): ?ActivationGrant => $id->equals($this->user->getId()) ? $this->grant : null);
        $grants->method('replace')->willReturnCallback(function (ActivationGrant $expected, ActivationGrant $next): bool {
            self::assertSame($this->grant, $expected);
            $this->grant = $next;

            return true;
        });
        $this->app->instance(ActivationGrantRepository::class, $grants);
        $sessions = self::createStub(RefreshSessionRepository::class);
        $sessions->method('getByCredential')->willReturnCallback(function (RefreshCredential $candidate): ?RefreshSession {
            if ($this->storageFault) {
                throw new RuntimeException('private repository context');
            }

            return $this->session?->matchesCredential($candidate) ? $this->session : null;
        });
        $sessions->method('getByUsedCredential')->willReturnCallback(fn (RefreshCredential $candidate): ?RefreshSession => $this->session?->matchesUsedCredential($candidate) ? $this->session : null);
        $sessions->method('getById')->willReturnCallback(fn (RefreshSessionId $id): ?RefreshSession => $this->session?->getId()->equals($id) ? $this->session : null);
        $sessions->method('replace')->willReturnCallback(function (RefreshSession $before, RefreshSession $after): bool {
            self::assertSame($this->session, $before);
            $this->session = $after;

            return true;
        });
        $this->app->instance(RefreshSessionRepository::class, $sessions);
        $roles = self::createStub(RoleRepository::class);
        $roles->method('getByName')->willReturn($role);
        $roles->method('getByIds')->willReturn([$role]);
        $this->app->instance(RoleRepository::class, $roles);
        $permissions = self::createStub(PermissionRepository::class);
        $permissions->method('getByIds')->willReturn([$permission]);
        $this->app->instance(PermissionRepository::class, $permissions);
        $this->app->instance(AuditEvidenceRepository::class, self::createStub(AuditEvidenceRepository::class));
        $this->app->instance(EventDispatcher::class, self::createStub(EventDispatcher::class));
        $transaction = self::createStub(TransactionalUnitOfWork::class);
        $transaction->method('commitTransactional')->willReturnCallback(static fn (callable $write): mixed => $write());
        $this->app->instance(TransactionalUnitOfWork::class, $transaction);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        // Repository unit tests have no HTTP request; do not leave Laravel's test app in the static resolver.
        Paginator::currentPathResolver(static fn (): string => '/');
    }

    public function test_refresh_without_a_credential_is_unauthenticated(): void
    {
        $this->bootstrapProof();
        $failure = $this->mutate('refresh', [])->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
        self::assertTrue($this->refreshCookie($failure)->isCleared());
    }

    public function test_me_cannot_be_called_without_an_admitted_identity(): void
    {
        $this->expectException(AuthenticationRequired::class);
        $this->app->make(CurrentPrincipalAction::class)->handle(Request::create(self::HOST.'/api/v1/me'));
    }

    public function test_activation_requires_explicit_possession_and_returns_only_access_and_scoped_cookies(): void
    {
        $body = ['user_id' => $this->user->getId()->toString(), 'credential' => self::CREDENTIAL, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
        $this->send('POST', '/auth/activate', $body)->assertForbidden()->assertHeaderMissing('Set-Cookie');
        self::assertFalse($this->grant->isConsumed());
        $this->bootstrapProof();
        $response = $this->mutate('activate', $body)->assertOk()->assertHeader('Cache-Control', 'no-store');
        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $response->headers->get('X-Correlation-ID'));
        $response->assertExactJson(['status' => 'success', 'data' => [
            'access_token' => $response->json('data.access_token'),
            'issued_at'    => $this->now->getTimestamp(),
            'expires_at'   => $this->now->getTimestamp() + 900
        ]]);
        self::assertTrue($this->grant->isConsumed());
        self::assertSame(0, $this->refreshCookie($response)->getExpiresTime());
        $this->takeCookies($response);
        $this->bootstrapProof();
        $this->mutate('activate', $body)->assertConflict()->assertHeaderMissing('Set-Cookie');
    }

    public function test_remembered_login_me_reload_rotation_conflict_and_logout(): void
    {
        $login = $this->login(true);
        $token = $login->json('data.access_token');
        self::assertSame($this->now->modify('+1 year')->getTimestamp(), $this->refreshCookie($login)->getExpiresTime());
        $this->send('GET', '/me', bearer: $token)->assertOk()->assertExactJson(['status' => 'success', 'data' => [
            'user_id'     => $this->user->getId()->toString(),
            'email'       => self::EMAIL,
            'roles'       => [Role::SUPER_ADMIN_NAME],
            'permissions' => ['READ_SESSIONS']
        ]]);
        $this->takeCookies($login);
        $this->bootstrapProof();
        $oldCookies = $this->cookies;
        $rotated = $this->mutate('refresh', [])->assertOk();
        self::assertNotSame($this->refreshCookie($login)->getValue(), $this->refreshCookie($rotated)->getValue());
        $this->mutate('refresh', [])->assertConflict()->assertHeaderMissing('Set-Cookie');
        $this->takeCookies($rotated);
        $this->mutate('logout', [])->assertOk()->assertExactJson(['status' => 'success', 'data' => null]);
        $this->send('GET', '/me', bearer: $rotated->json('data.access_token'))->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
        $this->cookies = $oldCookies;
        $this->mutate('refresh', [])->assertUnauthorized()->assertHeader('Cache-Control', 'no-store');
    }

    public function test_terminal_old_credential_retires_the_session_without_disclosing_why(): void
    {
        $this->takeCookies($this->login());
        $this->bootstrapProof();
        $rotated = $this->mutate('refresh', [])->assertOk();
        $this->now = $this->now->modify('+6 seconds');
        $terminal = $this->mutate('refresh', [])->assertUnauthorized();
        self::assertTrue($this->refreshCookie($terminal)->isCleared());
        $this->send('GET', '/me', bearer: $rotated->json('data.access_token'))->assertUnauthorized();
    }

    public function test_logout_with_no_refresh_cookie_clears_browser_state(): void
    {
        $this->bootstrapProof();
        $absent = $this->mutate('logout', [])->assertOk();
        self::assertTrue($this->refreshCookie($absent)->isCleared());
    }

    public function test_logout_refusal_does_not_confirm_retirement_or_disclose_credential_history(): void
    {
        $this->takeCookies($this->login());
        $oldCookies = $this->cookies;
        $this->bootstrapProof();
        $rotated = $this->mutate('refresh', [])->assertOk();
        $this->takeCookies($rotated);
        $currentCookies = $this->cookies;

        $this->cookies = $oldCookies;
        $this->bootstrapProof();
        $stale = $this->mutate('logout', [])->assertUnauthorized()->assertHeader('Cache-Control', 'no-store');
        self::assertTrue($this->refreshCookie($stale)->isCleared());

        $this->cookies['__Secure-fight_laravel_refresh'] = str_repeat('ab', 32);
        $unknown = $this->mutate('logout', [])->assertUnauthorized();
        self::assertSame($stale->json(), $unknown->json());
        self::assertTrue($this->refreshCookie($unknown)->isCleared());

        $this->cookies = $currentCookies;
        $this->bootstrapProof();
        $this->mutate('logout', [])->assertOk();
        $this->send('GET', '/me', bearer: $rotated->json('data.access_token'))->assertUnauthorized();
    }

    public function test_logout_reports_unconfirmed_storage_outcome_without_customer_data(): void
    {
        $this->takeCookies($this->login());
        $this->bootstrapProof();
        $this->storageFault = true;
        $failure = $this->mutate('logout', [])->assertInternalServerError()->assertDontSee('private repository context');
        self::assertTrue($this->refreshCookie($failure)->isCleared());
    }

    public function test_public_schema_is_versioned_without_publishing_identity_or_private_operations(): void
    {
        $login = $this->send('GET', '/validations/login')->assertOk()->assertJsonPath('data.form_name', 'login');
        self::assertSame(['email', 'password'], array_keys($login->json('data.fields')));
        self::assertSame(1, $login->json('data.schema_version'));
        self::assertSame(['254'], array_column($login->json('data.fields.email.rules'), 'args', 'type')['MaxLength']);
        $result = $this->send('GET', '/validations/invitation_activation')->assertOk()->assertJsonPath('data.schema_version', 1);
        self::assertSame(['password', 'password_confirmation'], array_keys($result->json('data.fields')));
        $confirmation = array_column($result->json('data.fields.password_confirmation.rules'), null, 'type')['Same'];
        self::assertSame(['password'], $confirmation['depends_on']);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $result->json('data.revision'));
        self::assertSame($login->json('data.revision'), $result->json('data.revision'));
        foreach (['password_change', 'Login', 'admin_session_list', 'admin_session_revoke', 'internal'] as $form) {
            $this->send('GET', '/validations/'.$form)->assertNotFound()->assertHeader('Cache-Control', 'no-store');
        }
        $this->send('GET', '/auth/login')->assertStatus(405)->assertHeader('Allow', 'POST');
    }

    public function test_activation_password_mismatch_returns_the_published_error_without_consuming_the_grant(): void
    {
        $this->bootstrapProof();
        $response = $this->mutate('activate', [
            'user_id'               => $this->user->getId()->toString(),
            'credential'            => self::CREDENTIAL,
            'password'              => self::PASSWORD,
            'password_confirmation' => 'Different password'
        ])->assertStatus(400)->assertHeaderMissing('Set-Cookie');
        self::assertSame([
            'status' => 'fail',
            'data'   => ['fields' => ['body.password_confirmation' => ['The passwords must match.']]]
        ], $response->json());
        self::assertFalse($this->grant->isConsumed());
    }

    #[TestWith(['login', ['email' => 'not-an-email', 'password' => 'anything', 'remember' => false]])]
    #[TestWith(['login', ['email' => 'MixedCase@example.test', 'password' => 'anything', 'remember' => false]])]
    #[TestWith(['login', ['email' => 'account@example.test', 'password' => 'anything', 'remember' => 'true']])]
    #[TestWith(['activate', ['user_id' => 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD, 'credential' => self::CREDENTIAL]])]
    #[TestWith(['activate', ['delivery' => 'unsupported', 'password' => self::PASSWORD, 'password_confirmation' => 'different', 'credential' => self::CREDENTIAL]])]
    #[TestWith(['refresh', ['user_id' => 'unexpected']])]
    public function test_declined_input_does_not_change_cookie_authority(string $operation, array $fields): void
    {
        $this->bootstrapProof();
        $this->mutate($operation, $fields)->assertStatus(400)->assertHeaderMissing('Set-Cookie')->assertExactJson([
            'status' => 'fail',
            'data'   => ['message' => 'Invalid input.']
        ]);
    }

    public function test_throttled_endpoint_reports_a_safe_retry_after_without_testing_passwords(): void
    {
        $this->app->make(RateLimiter::class)->increment('account:login:'.hash('sha256', '127.0.0.1'), 900, 30);
        $this->bootstrapProof();
        $reply = $this->mutate('login', [])->assertStatus(429)->assertHeaderMissing('Set-Cookie');
        self::assertMatchesRegularExpression('/\A[1-9][0-9]{0,2}\z/', $reply->headers->get('Retry-After'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_me_refuses_a_missing_or_inactive_user_after_admission(bool $missing): void
    {
        $login = $this->login();
        $queries = self::createStub(QueryBus::class);
        if ($missing) {
            $queries->method('fetch')->willThrowException(new ResourceNotFound());
        } else {
            $queries->method('fetch')->willReturn(UserView::fromUser(User::invite($this->user->getId(), $this->user->getEmail(), $this->now)));
        }
        $this->app->instance(QueryBus::class, $queries);
        $this->send('GET', '/me', bearer: $login->json('data.access_token'))->assertUnauthorized();
    }

    private function login(bool $remember = false): TestResponse
    {
        $password = PasswordHash::fromString(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
        $this->user->activate($password, $this->now);
        $this->bootstrapProof();

        return $this->mutate('login', ['email' => self::EMAIL, 'password' => self::PASSWORD, 'remember' => $remember])->assertOk();
    }

    private function bootstrapProof(): void
    {
        $response = $this->send('GET', '/auth/csrf')->assertOk()->assertHeader('Cache-Control', 'no-store');
        $this->proof = $response->json('data.proof');
        $this->takeCookies($response);
    }

    private function takeCookies(TestResponse $response): void
    {
        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$cookie->getName()] = $cookie->getValue();
        }
    }

    private function refreshCookie(TestResponse $response): Cookie
    {
        $cookie = $response->getCookie('__Secure-fight_laravel_refresh', decrypt: false);
        self::assertInstanceOf(Cookie::class, $cookie);

        return $cookie;
    }

    private function mutate(string $operation, array $fields): TestResponse
    {
        return $this->send('POST', '/auth/'.$operation, $fields, $this->proof);
    }

    private function send(string $method, string $path, ?array $fields = null, ?string $proof = null, ?string $bearer = null): TestResponse
    {
        $server = ['HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'];
        if ($this->cookies !== []) {
            $pairs = [];
            foreach ($this->cookies as $name => $value) {
                $pairs[] = $name.'='.$value;
            }
            $server['HTTP_COOKIE'] = implode('; ', $pairs);
        }
        if ($bearer !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$bearer;
        }
        if ($fields !== null) {
            $server['HTTP_ORIGIN'] = self::HOST;
            $server['CONTENT_TYPE'] = 'application/json';
        }
        if ($proof !== null) {
            $server['HTTP_X_CSRF_PROOF'] = $proof;
        }

        return $this->call(
            $method,
            self::HOST.'/api/v1'.$path,
            server: $server,
            content: $fields === null ? null : json_encode((object) $fields, JSON_THROW_ON_ERROR)
        );
    }
}
