<?php

namespace Tests\Feature;

use App\Services\EmpowerSsoApiClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /** Keys as returned by CCH's staging login (checked 2026-12-12): practice details sit at the top level of "data". */
    public function test_carecloud_practice_details_are_read_from_the_top_level_of_the_response(): void
    {
        config([
            'services.empower_sso_api.providers.carecloud' => 'https://cch.test/empower-marketplace/login',
            'services.empower_sso_api.cch_aes_key' => '6810369413101191',
        ]);

        Http::fake([
            'https://cch.test/empower-marketplace/login' => Http::response([
                'success' => true,
                'data' => [
                    'external_user_id' => 'ac78dd0a',
                    'email' => 'adnan@practice.test',
                    'first_name' => 'ADNAN',
                    'last_name' => 'ALI',
                    'middle_name' => null,
                    'npi' => '1811384175',
                    'fax' => '5555550100',
                    'doing_business_as' => 'My Breeze Clinic',
                    'practice_type' => 'Batch',
                    'group_npi' => '1861495814',
                    'tax_id' => '462391111',
                    'be_id' => 4080,
                    'parent_id' => 7,
                    'billable_providers' => 28,
                    'practice_billing_address' => ['street' => '1701 EAST SOUTH BOULEVARD', 'city' => 'MIAMI BEACH', 'state' => 'FL', 'zip' => '331390005'],
                    'practice' => ['id' => 'ac6e00ee', 'name' => 'My Breeze Clinic', 'phone' => '3453453561'],
                ],
            ]),
        ]);

        $result = app(EmpowerSsoApiClient::class)->login('adnan@practice.test', 'secret', 'carecloud');

        $this->assertTrue($result->success);
        $this->assertSame('1811384175', $result->npi);
        $this->assertSame('5555550100', $result->practiceFax);
        $this->assertSame('My Breeze Clinic', $result->practiceDba);
        $this->assertSame('Batch', $result->practiceType);
        $this->assertSame('1861495814', $result->practiceGroupNpi);
        $this->assertSame('462391111', $result->practiceTaxId);
        $this->assertSame(28, $result->practiceBillableProviderCount);
        $this->assertSame([4080, 7], [$result->beId, $result->beParentId]);
        $this->assertSame(
            ['address1' => '1701 EAST SOUTH BOULEVARD', 'city' => 'MIAMI BEACH', 'state' => 'FL', 'zip' => '33139-0005'],
            $result->practiceBillingAddress,
        );
    }

    /** Keys as returned by the live UAT talkEHR API (checked 2026-12-12): the billing address is one text line. */
    #[DataProvider('talkehrBillingAddresses')]
    public function test_talkehr_billing_address_line_is_split_when_it_reads_like_an_address_and_kept_whole_otherwise(mixed $line, ?array $expected): void
    {
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => Http::response([
                'success' => true,
                'data' => [
                    'email' => 'jane@practice.com',
                    'provider_code' => ' 56512402 ',
                    'practice' => ['id' => '5110642', 'billing_address' => $line],
                ],
            ]),
        ]);

        $result = app(EmpowerSsoApiClient::class)->login('ZEESHAN_5653756', 'secret');

        $this->assertSame($expected, $result->practiceBillingAddress);
        $this->assertSame('56512402', $result->practiceProviderCode);
    }

    /** @return array<string, array{0: mixed, 1: array<string, string>|null}> */
    public static function talkehrBillingAddresses(): array
    {
        return [
            'text that is not an address' => ['test', ['address1' => 'test', 'city' => '', 'state' => '', 'zip' => '']],
            'street, city, state zip' => ['8 Clyde Road, SOMERSET, NJ 08873', ['address1' => '8 Clyde Road', 'city' => 'SOMERSET', 'state' => 'NJ', 'zip' => '08873']],
            'state and zip separated by a comma' => ['8 Clyde Road, Suite 4, Somerset, nj, 088730001', ['address1' => '8 Clyde Road, Suite 4', 'city' => 'Somerset', 'state' => 'NJ', 'zip' => '08873-0001']],
            'extra spaces' => ['  8  Clyde Road ,  SOMERSET ,  NJ   08873 ', ['address1' => '8 Clyde Road', 'city' => 'SOMERSET', 'state' => 'NJ', 'zip' => '08873']],
            'no zip' => ['8 Clyde Road, SOMERSET, NJ', ['address1' => '8 Clyde Road, SOMERSET, NJ', 'city' => '', 'state' => '', 'zip' => '']],
            'blank' => ['   ', null],
            'missing' => [null, null],
        ];
    }

    /** A CCH provider login (checked 2026-12-12): a title, an empty NPI, a fax, and a parent business entity. */
    public function test_carecloud_provider_login_with_a_title_an_empty_npi_and_a_parent_entity(): void
    {
        config([
            'services.empower_sso_api.providers.carecloud' => 'https://cch.test/empower-marketplace/login',
            'services.empower_sso_api.cch_aes_key' => '6810369413101191',
        ]);
        Http::fake(['https://cch.test/*' => Http::response(['success' => true, 'message' => 'Login successful', 'data' => [
            'external_user_id' => '9c935ac5',
            'first_name' => 'EHSAN',
            'last_name' => 'KAMAL',
            'middle_name' => null,
            'email' => 'ehsankamal@carecloud.com',
            'title' => 'DR',
            'provider_id' => 26388,
            'npi' => '',
            'fax' => '8888888888',
            'doing_business_as' => 'CareCloud Clinic',
            'practice_type' => 'SaaS Plus',
            'group_npi' => '1093715302',
            'tax_id' => '650053280',
            'be_id' => 64,
            'has_child' => true,
            'is_child' => false,
            'parent_id' => 7,
            'billable_providers' => 21,
            'practice_billing_address' => ['street' => '5200 BLUE LAGOON TEST 4565, 9000', 'city' => 'ST PETERSBURG', 'state' => 'FL', 'zip' => '337014314'],
            'provider_role' => ['CARECLOUD SYSTEM ADMIN', 'PRACTICE SYSTEM ADMIN'],
        ]])]);

        $result = app(EmpowerSsoApiClient::class)->login('ehsankamal@carecloud.com', 'secret', 'carecloud');

        $this->assertTrue($result->success);
        $this->assertSame('DR', $result->title);
        $this->assertNull($result->npi);
        $this->assertNull($result->middleName);
        $this->assertSame('8888888888', $result->practiceFax);
        $this->assertSame('CareCloud Clinic', $result->practiceDba);
        $this->assertSame('SaaS Plus', $result->practiceType);
        $this->assertSame('1093715302', $result->practiceGroupNpi);
        $this->assertSame('650053280', $result->practiceTaxId);
        $this->assertSame(21, $result->practiceBillableProviderCount);
        $this->assertSame([64, 7, false, true], [$result->beId, $result->beParentId, $result->beIsChild, $result->beHasChild]);
        $this->assertSame(
            ['address1' => '5200 BLUE LAGOON TEST 4565, 9000', 'city' => 'ST PETERSBURG', 'state' => 'FL', 'zip' => '33701-4314'],
            $result->practiceBillingAddress,
        );
    }

    public function test_carecloud_never_picks_up_the_talkehr_provider_code_or_billing_line(): void
    {
        config([
            'services.empower_sso_api.providers.carecloud' => 'https://cch.test/empower-marketplace/login',
            'services.empower_sso_api.cch_aes_key' => '6810369413101191',
        ]);
        Http::fake(['https://cch.test/*' => Http::response(['success' => true, 'data' => [
            'email' => 'adnan@practice.test',
            'provider_code' => '999',
            'practice' => ['billing_address' => '1 Main St, Miami, FL 33139'],
        ]])]);

        $result = app(EmpowerSsoApiClient::class)->login('adnan@practice.test', 'secret', 'carecloud');

        $this->assertNull($result->practiceProviderCode);
        $this->assertNull($result->practiceBillingAddress);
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

    #[DataProvider('planShapes')]
    public function test_the_plan_is_found_whichever_shape_or_place_talkehr_sends_it_in(array $extra, array $practice, ?string $expected): void
    {
        Http::fake([config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => Http::response([
            'success' => true,
            'data' => ['external_user_id' => '1', 'email' => 'jane@practice.com', 'first_name' => 'Jane', 'last_name' => 'P', 'practice' => ['id' => '9', ...$practice], ...$extra],
        ])]);

        $this->assertSame($expected, app(EmpowerSsoApiClient::class)->login('user', 'secret')->practicePlanDescription);
    }

    /** @return array<string, array{0: array, 1: array, 2: ?string}> */
    public static function planShapes(): array
    {
        return [
            'plain text' => [[], ['plan_description' => 'TALK ULTIMATE'], 'TALK ULTIMATE'],
            'an object with a description' => [[], ['plan_description' => ['id' => 3, 'description' => 'TALK ULTIMATE']], 'TALK ULTIMATE'],
            'an object with a name' => [[], ['plan_description' => ['name' => 'Talk CSP']], 'Talk CSP'],
            'a list' => [[], ['plan_description' => ['Talk Basic']], 'Talk Basic'],
            'a plan field on the practice' => [[], ['plan_description' => null, 'plan' => 'Talk Basic'], 'Talk Basic'],
            'next to the practice' => [['plan_description' => 'TALK ULTIMATE'], ['plan_description' => ' '], 'TALK ULTIMATE'],
            'nothing sent' => [[], ['plan_description' => null], null],
        ];
    }
}
