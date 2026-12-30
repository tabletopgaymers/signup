<?php

namespace Tests\Feature;

use App\Http\Middleware\MicrosoftTestSession;
use App\Models\User;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use phpseclib4\Crypt\RSA;
use phpseclib4\Crypt\RSA\PrivateKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MicrosoftStaffSignInTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '8a7006ba-3d1e-4f62-9a70-1a43f9713306';

    private const CLIENT = '7fc214b7-fddd-4ccd-a1b3-7274c03150de';

    private const OBJECT = 'daf0bd84-f56e-432d-ac0e-58bb958ee334';

    private static ?PrivateKey $signingKey = null;

    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config(['services.microsoft' => [
            'tenant' => self::TENANT,
            'client_id' => self::CLIENT,
            'client_secret' => 'synthetic-fixture',
            'redirect' => 'http://localhost/auth/microsoft/callback',
            'post_logout_redirect' => route('signed-out'),
            'bootstrap_tenant_id' => self::TENANT,
            'bootstrap_object_id' => self::OBJECT,
        ]]);
        $this->withSession([])->withCookie(config('session.cookie'), session()->getId());
    }

    public function test_signed_member_redeems_pkce_and_regenerates_session_without_linking_email(): void
    {
        config(['services.microsoft.test_mode' => true]);
        $this->withSession([MicrosoftTestSession::DISPLAY_NAME => 'TEST fixture']);
        $legacy = User::factory()->create(['email' => 'same@example.test']);
        $otherOfficer = User::factory()->create([
            'email' => 'same@example.test',
            'microsoft_tenant_id' => self::TENANT,
            'microsoft_object_id' => '1637bbf1-c85c-4dd0-be9e-adfcca724d86',
        ]);
        $before = session()->getId();
        $authorization = $this->startSignIn();
        $this->assertSame('S256', $authorization['code_challenge_method']);
        $this->assertArrayNotHasKey('code_verifier', $authorization);

        $this->mockMicrosoft($authorization['nonce']);
        $this->get(route('microsoft.callback', ['code' => 'test-code', 'state' => $authorization['state']]))
            ->assertRedirectToRoute('admin.home')->assertSessionMissing(MicrosoftTestSession::DISPLAY_NAME);

        $saved = User::where('microsoft_object_id', self::OBJECT)->sole();
        $this->assertAuthenticatedAs($saved);
        $this->assertNotSame($legacy->id, $saved->id);
        $this->assertNotSame($otherOfficer->id, $saved->id);
        $this->assertSame('same@example.test', $saved->email);
        $this->assertNull($saved->password);
        $this->assertTrue($saved->isFixedAdministrator());
        $this->assertNotSame($before, session()->getId());

        $tokenRequest = $this->requests[0]['request'];
        parse_str((string) $tokenRequest->getBody(), $tokenFields);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $tokenFields['code_verifier'], true)), '+/', '-_'), '=');
        $this->assertSame($authorization['code_challenge'], $challenge);
        $this->assertSame('test-code', $tokenFields['code']);
        $this->assertCount(3, $this->requests);
        $this->assertFalse(session()->exists('code_verifier'));
    }

    public function test_sign_in_updates_the_existing_role_identity_when_profile_changes(): void
    {
        $officer = User::factory()->create([
            'email' => 'previous@example.test',
            'name' => 'Previous Name',
            'microsoft_tenant_id' => self::TENANT,
            'microsoft_object_id' => self::OBJECT,
        ]);
        $officer->forceFill(['is_convention_manager' => true])->save();
        $authorization = $this->startSignIn();
        $this->mockMicrosoft($authorization['nonce']);

        $this->get(route('microsoft.callback', ['code' => 'test-code', 'state' => $authorization['state']]))
            ->assertRedirectToRoute('admin.home');

        $this->assertAuthenticatedAs($officer);
        $this->assertSame('Test Officer', $officer->fresh()->name);
        $this->assertSame('same@example.test', $officer->fresh()->email);
        $this->assertTrue($officer->fresh()->is_convention_manager);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_sign_out_invalidates_the_local_session_and_uses_the_configured_return_path(): void
    {
        $officer = User::factory()->create([
            'microsoft_tenant_id' => self::TENANT,
            'microsoft_object_id' => self::OBJECT,
        ]);
        $this->actingAs($officer);
        $sessionId = session()->getId();

        $response = $this->post('/sign-out')->assertRedirect();
        $logout = parse_url($response->headers->get('Location'));
        parse_str($logout['query'], $parameters);
        $this->assertSame('login.microsoftonline.com', $logout['host']);
        $this->assertSame('/'.self::TENANT.'/oauth2/v2.0/logout', $logout['path']);
        $this->assertSame(route('signed-out'), $parameters['post_logout_redirect_uri']);
        $this->assertGuest();
        $this->assertNotSame($sessionId, session()->getId());

        $this->get('/signed-out')->assertOk()->assertSee('Return to staff sign-in');
    }

    public function test_callback_requires_the_session_state_before_contacting_microsoft(): void
    {
        $authorization = $this->startSignIn();
        $this->mockMicrosoft($authorization['nonce']);
        $this->get(route('microsoft.callback', ['code' => 'test-code', 'state' => 'different-state']))
            ->assertRedirectToRoute('login')->assertSessionHasErrors('microsoft');
        $this->assertSame([], $this->requests);
        $this->assertGuest();
    }

    public function test_stale_callback_leaves_the_newer_sign_in_attempt_intact(): void
    {
        $older = $this->startSignIn();
        $newer = $this->startSignIn();
        $verifier = session()->get('code_verifier');
        $this->mockMicrosoft($newer['nonce']);

        $this->get(route('microsoft.callback', ['error' => 'access_denied', 'state' => $older['state']]))
            ->assertRedirectToRoute('login')
            ->assertSessionHas([
                'state' => $newer['state'],
                'microsoft_sign_in_nonce' => $newer['nonce'],
                'code_verifier' => $verifier,
            ]);
        $this->assertSame([], $this->requests);

        $this->get(route('microsoft.callback', ['code' => 'test-code', 'state' => $newer['state']]))
            ->assertRedirectToRoute('admin.home');
        $this->assertAuthenticated();
        $this->assertCount(3, $this->requests);
    }

    #[DataProvider('keyRotation')]
    public function test_unknown_key_refreshes_once_and_requires_a_match(string $refreshedKid): void
    {
        $authorization = $this->startSignIn();
        $this->mockMicrosoft($authorization['nonce'], keyIds: ['old-key', $refreshedKid]);
        $response = $this->get(route('microsoft.callback', ['code' => 'test-code', 'state' => $authorization['state']]));

        $this->assertCount(4, $this->requests);
        $this->assertSame('no-cache', $this->requests[3]['request']->getHeaderLine('Cache-Control'));
        if ($refreshedKid === 'test-key') {
            $response->assertRedirectToRoute('admin.home');
            $this->assertAuthenticated();
        } else {
            $response->assertRedirectToRoute('login')->assertSessionHasErrors('microsoft');
            $this->assertGuest();
            $this->assertDatabaseCount('users', 0);
        }
    }

    public static function keyRotation(): array
    {
        return ['rotated' => ['test-key'], 'still unknown' => ['old-key']];
    }

    #[DataProvider('invalidClaims')]
    public function test_invalid_signed_claims_and_signatures_do_not_create_an_officer(array $changes, bool $validSignature = true): void
    {
        $authorization = $this->startSignIn();
        $this->mockMicrosoft($authorization['nonce'], $changes, $validSignature);
        $this->get(route('microsoft.callback', ['code' => 'test-code', 'state' => $authorization['state']]))
            ->assertRedirectToRoute('login')->assertSessionHasErrors('microsoft');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public static function invalidClaims(): array
    {
        return [
            'guest' => [['acct' => 1]],
            'missing account status' => [['acct' => null]],
            'boolean account status' => [['acct' => false]],
            'malformed account status' => [['acct' => '00']],
            'unknown account status' => [['acct' => 2]],
            'wrong audience' => [['aud' => 'prefix-'.self::CLIENT]],
            'wrong tenant' => [['tid' => 'd615915d-9e6e-4ad2-9594-29479466f9d3']],
            'missing object id' => [['oid' => null]],
            'malformed object id' => [['oid' => 'not-an-id']],
            'wrong nonce' => [['nonce' => 'different-nonce']],
            'invalid signature' => [[], false],
        ];
    }

    private function startSignIn(): array
    {
        $redirect = $this->get(route('microsoft.redirect'))->assertRedirect();
        parse_str(parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $parameters);

        return $parameters;
    }

    private function mockMicrosoft(string $nonce, array $changes = [], bool $validSignature = true, array $keyIds = ['test-key']): void
    {
        $key = self::$signingKey ??= RSA::createKey();
        $signer = $validSignature ? $key : RSA::createKey();
        $issuer = 'https://login.microsoftonline.com/'.self::TENANT.'/v2.0';
        $jwt = JWT::encode(array_filter([
            ...[
                'iss' => $issuer, 'aud' => self::CLIENT, 'tid' => self::TENANT, 'oid' => self::OBJECT,
                'exp' => time() + 300, 'nonce' => $nonce, 'acct' => 0,
                'name' => 'Test Officer', 'preferred_username' => 'same@example.test',
            ],
            ...$changes,
        ], static fn (mixed $value): bool => $value !== null), $signer->toString('PKCS8'), 'RS256', 'test-key');

        $mock = new MockHandler([
            new Response(body: json_encode(['id_token' => $jwt])),
            new Response(body: json_encode(['issuer' => $issuer, 'jwks_uri' => $issuer.'/keys'])),
        ]);
        foreach ($keyIds as $kid) {
            $mock->append(new Response(body: $key->getPublicKey()->toString('JWK', ['alg' => 'RS256', 'kid' => $kid])));
        }
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->requests));
        $this->app->bind(Client::class, fn () => new Client(['handler' => $stack]));
    }
}
