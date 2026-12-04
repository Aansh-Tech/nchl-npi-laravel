<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Tests\Feature;

use Aansh\NchlNpi\Client\TokenProvider;
use Aansh\NchlNpi\Config\ConnectionConfig;
use Aansh\NchlNpi\Exceptions\AuthenticationException;
use Aansh\NchlNpi\Exceptions\ConfigurationException;
use Aansh\NchlNpi\Exceptions\MalformedResponseException;
use Aansh\NchlNpi\NchlNpiManager;
use Aansh\NchlNpi\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

/**
 * The two-step NPI auth flow is the part most likely to be implemented as the
 * "normal" OAuth pattern and then be wrong, so it is pinned down precisely.
 */
final class AuthenticationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->configureConnection();
    }

    #[Test]
    public function it_performs_the_documented_password_then_refresh_sequence(): void
    {
        Http::fake([
            'npi.test/oauth/token' => Http::sequence()
              // 1. password grant: seeds the refresh token. This access token
              //    is deliberately discarded per the specification.
                ->push(['access_token' => 'seeded-access', 'refresh_token' => 'refresh-1', 'expires_in' => 300, 'token_type' => 'bearer'])
              // 2. refresh grant: the token actually used.
                ->push(['access_token' => 'usable-access', 'refresh_token' => 'refresh-1', 'expires_in' => 300, 'token_type' => 'bearer']),
        ]);

        $token = $this->tokens()->token($this->config());

        // The seeded token must never be the one used for API calls.
        self::assertSame('usable-access', $token->accessToken);

        Http::assertSentCount(2);
    }

    #[Test]
    public function the_password_grant_sends_basic_auth_and_form_encoded_credentials(): void
    {
        Http::fake([
            'npi.test/oauth/token' => Http::sequence()
                ->push(['access_token' => 'a1', 'refresh_token' => 'r1', 'expires_in' => 300])
                ->push(['access_token' => 'a2', 'refresh_token' => 'r1', 'expires_in' => 300]),
        ]);

        $this->tokens()->token($this->config());

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), 'oauth/token')) {
                return false;
            }

            if ($request['grant_type'] !== 'password') {
                return false;
            }

            $authorization = $request->header('Authorization')[0] ?? '';

            return $authorization === 'Basic '.base64_encode('test-client:test-secret')
              && $request['username'] === 'test-user'
              && $request['password'] === 'test-password';
        });
    }

    #[Test]
    public function the_refresh_grant_uses_the_stored_refresh_token(): void
    {
        Http::fake([
            'npi.test/oauth/token' => Http::sequence()
                ->push(['access_token' => 'a1', 'refresh_token' => 'r1', 'expires_in' => 300])
                ->push(['access_token' => 'a2', 'refresh_token' => 'r1', 'expires_in' => 300]),
        ]);

        $this->tokens()->token($this->config());

        Http::assertSent(fn (Request $request): bool => $request['grant_type'] === 'refresh_token'
          && $request['refresh_token'] === 'r1');
    }

    #[Test]
    public function it_reuses_a_cached_access_token(): void
    {
        Http::fake([
            'npi.test/oauth/token' => Http::sequence()
                ->push(['access_token' => 'a1', 'refresh_token' => 'r1', 'expires_in' => 300])
                ->push(['access_token' => 'a2', 'refresh_token' => 'r1', 'expires_in' => 300]),
        ]);

        $provider = $this->tokens();

        $first = $provider->token($this->config());
        $second = $provider->token($this->config());

        self::assertSame($first->accessToken, $second->accessToken);

        // Two calls for the initial sequence, none for the second lookup.
        Http::assertSentCount(2);
    }

    #[Test]
    public function an_expired_refresh_token_falls_back_to_a_full_password_grant(): void
    {
        Http::fake([
            'npi.test/oauth/token' => Http::sequence()
              // Seed, then mint the usable token.
                ->push(['access_token' => 'a1', 'refresh_token' => 'r1', 'expires_in' => 300])
                ->push(['access_token' => 'a2', 'refresh_token' => 'r1', 'expires_in' => 300])
              // The forced refresh discovers the refresh token is dead.
                ->push(['error' => 'invalid_grant'], 400)
              // So re-seed and mint again.
                ->push(['access_token' => 'a3', 'refresh_token' => 'r2', 'expires_in' => 300])
                ->push(['access_token' => 'a4', 'refresh_token' => 'r2', 'expires_in' => 300]),
        ]);

        $provider = $this->tokens();

        $provider->token($this->config());
        $token = $provider->refresh($this->config());

        self::assertSame('a4', $token->accessToken);
    }

    #[Test]
    public function bad_credentials_raise_authentication_exception(): void
    {
        Http::fake([
            'npi.test/oauth/token' => Http::response(['error' => 'invalid_credentials'], 401),
        ]);

        $this->expectException(AuthenticationException::class);

        $this->tokens()->token($this->config());
    }

    #[Test]
    public function a_password_grant_without_a_refresh_token_is_a_malformed_response(): void
    {
        // Without a refresh token there is no way to mint the usable access
        // token the spec requires, so this must not silently succeed.
        Http::fake([
            'npi.test/oauth/token' => Http::response(['access_token' => 'only-access', 'expires_in' => 300]),
        ]);

        $this->expectException(MalformedResponseException::class);

        $this->tokens()->token($this->config());
    }

    #[Test]
    public function it_sends_the_bearer_header_on_api_calls(): void
    {
        Http::fake([
            'npi.test/oauth/token' => Http::sequence()
                ->push(['access_token' => 'a1', 'refresh_token' => 'r1', 'expires_in' => 300])
                ->push(['access_token' => 'usable', 'refresh_token' => 'r1', 'expires_in' => 300]),
            'npi.test/api/getcipsbanklist' => Http::response([
                'responseCode' => '000',
                'data' => [['bankId' => '0401', 'bankName' => 'Nabil Bank Ltd.']],
            ]),
        ]);

        $banks = $this->manager()->directory()->banks(realTime: true);

        self::assertCount(1, $banks);
        self::assertSame('0401', $banks[0]->bankId);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://npi.test/api/getcipsbanklist'
          && ($request->header('Authorization')[0] ?? '') === 'Bearer usable');
    }

    #[Test]
    public function a_401_on_an_api_call_re_mints_once_and_retries(): void
    {
        Http::fake([
            'npi.test/oauth/token' => Http::sequence()
                ->push(['access_token' => 'a1', 'refresh_token' => 'r1', 'expires_in' => 300])
                ->push(['access_token' => 'stale', 'refresh_token' => 'r1', 'expires_in' => 300])
                ->push(['access_token' => 'fresh', 'refresh_token' => 'r1', 'expires_in' => 300]),
            'npi.test/api/getcipsbanklist' => Http::sequence()
                ->push(['error' => 'expired'], 401)
                ->push(['responseCode' => '000', 'data' => [['bankId' => '0401', 'bankName' => 'Nabil']]]),
        ]);

        $banks = $this->manager()->directory()->banks(realTime: true);

        self::assertCount(1, $banks);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://npi.test/api/getcipsbanklist'
          && ($request->header('Authorization')[0] ?? '') === 'Bearer fresh');
    }

    #[Test]
    public function configuration_without_a_client_id_fails_before_any_network_call(): void
    {
        $this->configureConnection(['client_id' => null]);

        Http::fake();

        $this->expectException(ConfigurationException::class);

        $this->tokens()->token($this->config());
    }

    private function manager(): NchlNpiManager
    {
        return app(NchlNpiManager::class);
    }

    private function tokens(): TokenProvider
    {
        return $this->manager()->client()->tokens;
    }

    private function config(): ConnectionConfig
    {
        return $this->manager()->resolveConfig('default');
    }
}
