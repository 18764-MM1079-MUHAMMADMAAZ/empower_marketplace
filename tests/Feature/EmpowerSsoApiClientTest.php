<?php

namespace Tests\Feature;

use App\Services\EmpowerSsoApiClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmpowerSsoApiClientTest extends TestCase
{
    private function base(): string
    {
        return config('services.empower_sso_api.providers.talkehr');
    }

    /** The talkEHR API that needs Marketplace's JWT (POST /api/Auth/token, then Bearer on login). */
    private function useTokenApi(): void
    {
        Cache::forget(EmpowerSsoApiClient::TALKEHR_TOKEN_CACHE_KEY);
        config([
            'services.empower_sso_api.talkehr_secret_key' => 'test-secret-key',
            'services.empower_sso_api.talkehr_client_username' => 'empower_test',
            'services.empower_sso_api.talkehr_client_password' => 'Plain@Service1',
        ]);
    }

    private function tokenReply(string $token = 'jwt-1'): array
    {
        return ['success' => true, 'message' => 'Token generated successfully.', 'data' => [
            'token' => $token, 'tokenType' => 'Bearer', 'expiresAtUtc' => now()->addHour()->toIso8601String(),
        ]];
    }

    private function loginReply(): array
    {
        return ['success' => true, 'data' => ['external_user_id' => '1', 'email' => 'jane@practice.com', 'first_name' => 'Jane', 'last_name' => 'P']];
    }

    public function test_the_login_carries_marketplaces_token_from_the_token_endpoint(): void
    {
        $this->useTokenApi();
        Http::fake([
            $this->base().'/api/Auth/token' => Http::response($this->tokenReply()),
            $this->base().'/api/Auth/Login' => Http::response($this->loginReply()),
        ]);

        $result = app(EmpowerSsoApiClient::class)->login('1163testing', 'secret');

        $this->assertTrue($result->success);
        Http::assertSent(fn ($request) => $request->url() === $this->base().'/api/Auth/token'
            && $request->header('X-Secret-Key') === ['test-secret-key']
            && $request['username'] === 'empower_test'
            && $request['password'] === hash('sha256', 'Plain@Service1'));
        Http::assertSent(fn ($request) => $request->url() === $this->base().'/api/Auth/Login'
            && $request->header('Authorization') === ['Bearer jwt-1']
            && $request['Password'] === hash('sha512', 'secret'));
    }

    public function test_an_already_hashed_service_password_is_sent_as_it_is(): void
    {
        $this->useTokenApi();
        config(['services.empower_sso_api.talkehr_client_password' => strtoupper(hash('sha256', 'x'))]);
        Http::fake([
            $this->base().'/api/Auth/token' => Http::response($this->tokenReply()),
            $this->base().'/api/Auth/Login' => Http::response($this->loginReply()),
        ]);

        app(EmpowerSsoApiClient::class)->login('a', 'b');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/Auth/token') && $request['password'] === hash('sha256', 'x'));
    }

    public function test_the_token_is_reused_until_it_expires(): void
    {
        $this->useTokenApi();
        Http::fake([
            $this->base().'/api/Auth/token' => Http::response($this->tokenReply()),
            $this->base().'/api/Auth/Login' => Http::response($this->loginReply()),
        ]);
        $client = app(EmpowerSsoApiClient::class);

        $client->login('a', 'x');
        $client->login('b', 'y');
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/api/Auth/token')));

        // A minute before it expires (an hour), a new one is fetched.
        $this->travel(60)->minutes();
        $client->login('c', 'z');
        $this->assertCount(2, Http::recorded(fn ($request) => str_ends_with($request->url(), '/api/Auth/token')));
    }

    public function test_a_token_talkehr_no_longer_accepts_is_replaced_and_the_login_retried(): void
    {
        $this->useTokenApi();
        Cache::put(EmpowerSsoApiClient::TALKEHR_TOKEN_CACHE_KEY, 'revoked', 3600);
        Http::fake([
            $this->base().'/api/Auth/token' => Http::response($this->tokenReply('jwt-2')),
            $this->base().'/api/Auth/Login' => fn ($request) => $request->header('Authorization') === ['Bearer jwt-2']
                ? Http::response($this->loginReply())
                : Http::response('', 401, ['WWW-Authenticate' => 'Bearer error="invalid_token"']),
        ]);

        $this->assertTrue(app(EmpowerSsoApiClient::class)->login('1163testing', 'secret')->success);
        $this->assertSame('jwt-2', Cache::get(EmpowerSsoApiClient::TALKEHR_TOKEN_CACHE_KEY));
    }

    public function test_a_wrong_password_is_declined_without_fetching_another_token(): void
    {
        $this->useTokenApi();
        Http::fake([
            $this->base().'/api/Auth/token' => Http::response($this->tokenReply()),
            $this->base().'/api/Auth/Login' => Http::response(['success' => false, 'message' => 'Invalid username or password.', 'data' => null], 401),
        ]);

        $result = app(EmpowerSsoApiClient::class)->login('1163testing', 'wrong');

        $this->assertSame('Invalid username or password.', $result->declineMessage);
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/api/Auth/token')));
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/api/Auth/Login')));
    }

    public function test_a_refused_token_says_the_service_is_having_trouble_and_skips_the_login(): void
    {
        $this->useTokenApi();
        Http::fake([
            $this->base().'/api/Auth/token' => Http::response(['success' => false, 'message' => 'Invalid secret key.'], 401),
            $this->base().'/api/Auth/Login' => Http::response($this->loginReply()),
        ]);

        $result = app(EmpowerSsoApiClient::class)->login('1163testing', 'secret');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('having trouble', $result->declineMessage);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/api/Auth/Login'));
    }

    public function test_talkehrs_rate_limit_asks_the_user_to_wait_a_minute(): void
    {
        Http::fake([$this->base().'/api/Auth/Login' => Http::response(['success' => false, 'message' => 'Too many requests. Limit is 5 per 1 minute(s); please try again later.', 'data' => null], 429)]);

        $result = app(EmpowerSsoApiClient::class)->login('1163testing', 'secret');

        $this->assertFalse($result->success);
        $this->assertSame('Too many sign-in attempts right now. Please wait a minute and try again.', $result->declineMessage);
    }

    public function test_without_the_service_login_settings_no_token_is_used(): void
    {
        Http::fake([$this->base().'/api/Auth/Login' => Http::response($this->loginReply())]);

        app(EmpowerSsoApiClient::class)->login('1163testing', 'secret');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/api/Auth/token'));
        Http::assertSent(fn ($request) => $request->header('Authorization') === []);
    }

    public function test_login_sends_the_password_as_a_sha512_hash(): void
    {
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => Http::response([
                'success' => true,
                'message' => 'Login successful.',
                'data' => ['external_user_id' => '544109', 'email' => 'jane@practice.com', 'first_name' => 'Jane', 'last_name' => 'Provider'],
            ]),
        ]);

        app(EmpowerSsoApiClient::class)->login('1163testing', 't@lkTest@1234');

        Http::assertSent(function ($request) {
            return $request->url() === config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login'
                && $request['UserName'] === '1163testing'
                && $request['Password'] === hash('sha512', 't@lkTest@1234')
                && $request['Password'] !== 't@lkTest@1234';
        });
    }

    public function test_successful_login_returns_the_identity_fields(): void
    {
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => Http::response([
                'success' => true,
                'message' => 'Login successful.',
                'data' => [
                    'external_user_id' => '544109',
                    'email' => 'jane@practice.com',
                    'first_name' => 'Jane',
                    'last_name' => 'Provider',
                    'specialization' => 'Exercise Physiology',
                    'is_practice_admin' => true,
                    'practices' => [
                        ['id' => '1011163', 'name' => 'Riverside Family Medicine', 'user_name' => 'JANE'],
                        ['id' => '1011164', 'name' => 'Riverside Pediatrics', 'user_name' => 'JANE'],
                    ],
                    'selected_practice_id' => '1011163',
                    'practice' => [
                        'id' => '1011163',
                        'name' => 'Riverside Family Medicine',
                        'phone' => '5555551010',
                        'address' => ['street' => '742 Evergreen Terrace', 'city' => 'Springfield', 'state' => 'IL', 'zip' => '62704'],
                        'admin_count' => 1,
                        'admins' => [['user_name' => 'owner', 'first_name' => 'Olive', 'last_name' => 'Owner', 'email' => 'olive@practice.com']],
                    ],
                ],
            ]),
        ]);

        $result = app(EmpowerSsoApiClient::class)->login('1163testing', 't@lkTest@1234');

        $this->assertTrue($result->success);
        $this->assertSame('544109', $result->externalUserId);
        $this->assertSame('jane@practice.com', $result->email);
        $this->assertSame('Jane', $result->firstName);
        $this->assertSame('Provider', $result->lastName);
        $this->assertSame('Riverside Family Medicine', $result->practiceName);
        $this->assertSame('742 Evergreen Terrace', $result->practiceAddress);
        $this->assertSame('Springfield', $result->practiceCity);
        $this->assertSame('IL', $result->practiceState);
        $this->assertSame('62704', $result->practiceZip);
        $this->assertSame('5555551010', $result->practicePhone);
        $this->assertTrue($result->isPracticeAdmin);
        $this->assertSame('Exercise Physiology', $result->specialization);
        $this->assertCount(2, $result->practices);
        $this->assertSame('1011163', $result->selectedPracticeId);
        $this->assertSame('olive@practice.com', $result->practiceAdmins[0]['email']);
    }

    /** Keys as returned by the live UAT talkEHR API (checked 2026-12-01). */
    public function test_successful_login_returns_the_profile_and_practice_details(): void
    {
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => Http::response([
                'success' => true,
                'data' => [
                    'external_user_id' => '544109',
                    'email' => 'jane@practice.com',
                    'first_name' => 'Jane',
                    'middle_name' => ' Marie ',
                    'last_name' => 'Provider',
                    'npi' => '6563426454',
                    'title' => 'MD',
                    'practice_phone' => '7676766767',
                    'practice' => [
                        'id' => '1011163',
                        'phone' => '5555551010',
                        'email' => 'office@riverside.test',
                        'plan_description' => 'TALK ULTIMATE',
                        'billable_provider_count' => 15,
                        'fax' => '5555551011',
                        'dba' => 'Riverside Clinic',
                        'practice_type' => 'Individual',
                        'group_npi' => '1234567893',
                        'tax_id' => '223549493',
                    ],
                ],
            ]),
        ]);

        $result = app(EmpowerSsoApiClient::class)->login('1163testing', 'secret');

        $this->assertSame('Marie', $result->middleName);
        $this->assertSame('6563426454', $result->npi);
        $this->assertSame('MD', $result->title);
        $this->assertSame('7676766767', $result->practicePhone);
        $this->assertSame('office@riverside.test', $result->practiceEmail);
        $this->assertSame('TALK ULTIMATE', $result->practicePlanDescription);
        $this->assertSame(15, $result->practiceBillableProviderCount);
        $this->assertSame('5555551011', $result->practiceFax);
        $this->assertSame('Riverside Clinic', $result->practiceDba);
        $this->assertSame('Individual', $result->practiceType);
        $this->assertSame('1234567893', $result->practiceGroupNpi);
        $this->assertSame('223549493', $result->practiceTaxId);
    }

    public function test_talkehr_practice_phone_falls_back_to_the_nested_practice_phone(): void
    {
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => Http::response([
                'success' => true,
                'data' => [
                    'email' => 'jane@practice.com',
                    'practice_phone' => ' ',
                    'practice' => ['phone' => '5555551010'],
                ],
            ]),
        ]);

        $result = app(EmpowerSsoApiClient::class)->login('1163testing', 'secret');

        $this->assertSame('5555551010', $result->practicePhone);
    }

    /** UAT's test practice has "John Doe" as its Group NPI: never store that as an NPI. */
    public function test_empty_or_placeholder_values_come_back_as_null(): void
    {
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => Http::response([
                'success' => true,
                'data' => [
                    'email' => 'jane@practice.com',
                    'middle_name' => null,
                    'npi' => '12345',
                    'title' => '  ',
                    'practice_phone' => ' ',
                    'practice' => ['phone' => null, 'email' => ' ', 'plan_description' => null, 'billable_provider_count' => ' ', 'fax' => null, 'dba' => '', 'group_npi' => 'John Doe'],
                ],
            ]),
        ]);

        $result = app(EmpowerSsoApiClient::class)->login('1163testing', 'secret');

        $this->assertNull($result->middleName);
        $this->assertNull($result->npi);
        $this->assertNull($result->title);
        $this->assertNull($result->practicePhone);
        $this->assertNull($result->practiceEmail);
        $this->assertNull($result->practicePlanDescription);
        $this->assertNull($result->practiceBillableProviderCount);
        $this->assertNull($result->practiceFax);
        $this->assertNull($result->practiceDba);
        $this->assertNull($result->practiceGroupNpi);
    }

    public function test_invalid_credentials_are_treated_as_a_decline(): void
    {
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => Http::response([
                'success' => false,
                'message' => 'Invalid username or password.',
                'data' => null,
            ], 401),
        ]);

        $result = app(EmpowerSsoApiClient::class)->login('1163testing', 'wrong-password');

        $this->assertFalse($result->success);
        $this->assertSame('Invalid username or password.', $result->declineMessage);
    }

    public function test_network_failure_is_treated_as_a_decline_not_an_exception(): void
    {
        Http::fake(function () {
            throw new ConnectionException('Connection timed out');
        });

        $result = app(EmpowerSsoApiClient::class)->login('1163testing', 't@lkTest@1234');

        $this->assertFalse($result->success);
        $this->assertNotNull($result->declineMessage);
    }

    public function test_missing_base_url_configuration_fails_gracefully(): void
    {
        Http::fake();
        config(['services.empower_sso_api.providers.talkehr' => null]);

        $result = app(EmpowerSsoApiClient::class)->login('1163testing', 't@lkTest@1234');

        $this->assertFalse($result->success);
        Http::assertNothingSent();
    }

    public function test_a_missing_carecloud_aes_key_is_reported_as_not_configured_without_calling_out(): void
    {
        Http::fake();
        config([
            'services.empower_sso_api.providers.carecloud' => 'https://cch.example.test/empower-marketplace/login',
            'services.empower_sso_api.cch_aes_key' => null,
        ]);

        $result = app(EmpowerSsoApiClient::class)->login('jane@practice.com', 'secret', 'carecloud');

        $this->assertFalse($result->success);
        $this->assertSame('This sign-in option is not configured.', $result->declineMessage);
        Http::assertNothingSent();
    }

    public function test_a_carecloud_network_failure_is_still_reported_as_unreachable(): void
    {
        config([
            'services.empower_sso_api.providers.carecloud' => 'https://cch.example.test/empower-marketplace/login',
            'services.empower_sso_api.cch_aes_key' => '6810369413101191',
        ]);
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Connection timed out');
        });

        $result = app(EmpowerSsoApiClient::class)->login('jane@practice.com', 'secret', 'carecloud');

        $this->assertFalse($result->success);
        $this->assertSame('Could not reach the sign-in service. Please try again.', $result->declineMessage);
    }
}
