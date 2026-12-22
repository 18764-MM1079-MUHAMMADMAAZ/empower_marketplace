<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Credential-verification clients for the "Sign in with talkEHR" and "Sign in with CareCloud" buttons
 * (sso.md §1a). The two are different platforms with different endpoints and password schemes, but
 * answer with the same JSON shape, which is normalised into one EmpowerSsoLoginResult:
 *
 * - talkEHR (MTBC's EmpowerSSOAPI): POST {base}/api/Auth/Login with a username and a password
 *   hashed as an unsalted SHA-512 hex digest.
 * - CareCloud (CCH): POST to the full login URL with an email and a password encrypted with
 *   AES-128-CBC (zero IV, base64) under CCH's shared key — the same scheme as MtbcCardCipher,
 *   confirmed live against CCH's staging service.
 */
class EmpowerSsoApiClient
{
    /** @return array<int, string> the providers whose endpoint is configured, e.g. ['talkehr'] */
    public function enabledProviders(): array
    {
        return array_keys(array_filter(config('services.empower_sso_api.providers', [])));
    }

    public function login(string $username, string $password, string $provider = 'talkehr'): EmpowerSsoLoginResult
    {
        $endpoint = config("services.empower_sso_api.providers.{$provider}");

        if (! $endpoint) {
            return new EmpowerSsoLoginResult(success: false, declineMessage: 'This sign-in option is not configured.');
        }

        // A missing or malformed key is a deployment mistake, not a network problem: say so in the log
        // and don't blame the sign-in service.
        if ($provider === 'carecloud' && strlen((string) config('services.empower_sso_api.cch_aes_key')) !== 16) {
            Log::error('CareCloud SSO is misconfigured: EMPOWER_SSO_CCH_AES_KEY must be set to the 16-character AES key (run php artisan config:clear if it was just added).');

            return new EmpowerSsoLoginResult(success: false, declineMessage: 'This sign-in option is not configured.');
        }

        try {
            $response = $provider === 'carecloud'
                ? $this->carecloudRequest($endpoint, $username, $password)
                : $this->talkehrRequest($endpoint, $username, $password);
        } catch (TalkehrTokenUnavailable $e) {
            return new EmpowerSsoLoginResult(success: false, declineMessage: 'The sign-in service is having trouble right now. Please try again shortly.');
        } catch (\Throwable $e) {
            Log::error('SSO login request failed to send', ['provider' => $provider, 'endpoint' => $endpoint, 'exception' => $e::class, 'error' => $e->getMessage()]);

            return new EmpowerSsoLoginResult(success: false, declineMessage: 'Could not reach the sign-in service. Please try again.');
        }

        $json = $response->json();

        if (! $response->successful() || ! ($json['success'] ?? false)) {
            if ($response->status() !== 401) {
                Log::warning('SSO login declined or failed', [
                    'provider' => $provider,
                    'http_status' => $response->status(),
                    // The partner's message only: a full reply can carry a person's details.
                    'message' => Str::limit(is_array($json) ? (string) json_encode($json['message'] ?? $json['error'] ?? null) : (string) $response->body(), 300),
                ]);
            }

            return new EmpowerSsoLoginResult(success: false, declineMessage: match (true) {
                $response->serverError() => 'The sign-in service is having trouble right now. Please try again shortly.',
                // talkEHR allows 5 sign-ins a minute (EmpowerSSOAPI rate limit).
                $response->status() === 429 => 'Too many sign-in attempts right now. Please wait a minute and try again.',
                // Never echo the partner's own message: it can reveal whether the account exists.
                default => 'Invalid username or password.',
            });
        }

        $data = $json['data'] ?? null;

        if (! is_array($data) || ! isset($data['email'])) {
            // Field names only: the reply itself holds the person's name and practice.
            Log::warning('SSO login succeeded but returned no usable data', ['provider' => $provider, 'keys' => array_keys($json ?? []), 'data_keys' => is_array($data) ? array_keys($data) : null]);

            return new EmpowerSsoLoginResult(success: false, declineMessage: 'Invalid username or password.');
        }

        $practice = $data['practice'] ?? [];
        $address = $practice['address'] ?? [];
        // talkEHR nests the specialty under "practice"; CareCloud sends it at the top level of "data".
        $specialty = trim((string) (($practice['specialty'] ?? null) ?: ($data['specialty'] ?? null) ?: ($data['specialization'] ?? null) ?: ''));

        // Diagnostic, written only when LOG_LEVEL=debug: whether the partner sent the practice's phone
        // and address, and whether the practices list carries any details. Presence flags, counts
        // and IDs only, no personal data.
        Log::debug('SSO login practice details', [
            'provider' => $provider,
            'selected_practice_id' => $data['selected_practice_id'] ?? null,
            'practice_object_id' => $practice['id'] ?? null,
            'practice_keys' => array_keys($practice),
            'has_phone' => filled($practice['phone'] ?? null),
            'has_address' => filled($address['street'] ?? null),
            // The plan's shape only (never its text), so a plan that does not arrive as plain text can be seen.
            'plan_description_type' => gettype($practice['plan_description'] ?? null),
            'data_keys' => array_keys($data),
            // The role is a job title, not personal data; is_admin is logged as its type only.
            'role' => $data['role'] ?? null,
            'is_admin_type' => gettype($data['is_admin'] ?? null),
            'practices_count' => count($data['practices'] ?? []),
            'practices_item_keys' => array_keys($data['practices'][0] ?? []),
        ]);

        return new EmpowerSsoLoginResult(
            success: true,
            externalUserId: isset($data['external_user_id']) ? (string) $data['external_user_id'] : null,
            email: $data['email'] ?: null,
            firstName: $data['first_name'] ?? null,
            lastName: $data['last_name'] ?? null,
            practiceName: $practice['name'] ?? null,
            practiceAddress: $address['street'] ?? null,
            practiceCity: $address['city'] ?? null,
            practiceState: $address['state'] ?? null,
            practiceZip: $address['zip'] ?? null,
            practicePhone: $provider === 'talkehr'
                ? ($this->text($data['practice_phone'] ?? null) ?? $this->text($practice['phone'] ?? null))
                : $this->text($practice['phone'] ?? null),
            isPracticeAdmin: (bool) ($data['is_practice_admin'] ?? false),
            practices: $data['practices'] ?? [],
            selectedPracticeId: isset($data['selected_practice_id']) ? (string) $data['selected_practice_id'] : null,
            practiceAdmins: $practice['admins'] ?? [],
            specialization: $specialty !== '' ? $specialty : null,
            accountStatus: isset($practice['account_status']) ? (bool) $practice['account_status'] : null,
            subscriptionAccountId: isset($practice['subscription_account_id']) ? (string) $practice['subscription_account_id'] : null,
            preferredBillingOption: isset($practice['preferred_billing_option']) ? (string) $practice['preferred_billing_option'] : null,
            middleName: $this->text($data['middle_name'] ?? null),
            npi: $this->npi($data['npi'] ?? null),
            title: $this->text($data['title'] ?? null),
            // talkEHR nests these under "practice"; CareCloud sends them at the top level of "data"
            // (fax, doing_business_as, practice_type, group_npi, tax_id).
            practiceFax: $this->text($practice['fax'] ?? $data['fax'] ?? null),
            practiceDba: $this->text($practice['dba'] ?? $data['doing_business_as'] ?? null),
            practiceType: $this->text($practice['practice_type'] ?? $data['practice_type'] ?? null),
            practiceGroupNpi: $this->npi($practice['group_npi'] ?? $data['group_npi'] ?? null),
            practiceTaxId: $this->text($practice['tax_id'] ?? $data['tax_id'] ?? null),
            practiceEmail: $provider === 'talkehr' ? $this->text($practice['email'] ?? null) : null,
            // talkEHR sends "role"; CareCloud sends its roles as "provider_role" (a list, joined with commas here).
            role: $provider === 'carecloud' ? $this->roleList($data['provider_role'] ?? null) : $this->text($data['role'] ?? null),
            isAdmin: isset($data['is_admin']) ? filter_var($data['is_admin'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null,
            practicePlanDescription: $provider === 'talkehr' ? $this->planName($practice, $data) : null,
            // talkEHR: practice.billable_provider_count. CareCloud: data.billable_providers.
            practiceBillableProviderCount: $provider === 'talkehr'
                ? $this->providerCount($practice['billable_provider_count'] ?? null)
                : $this->providerCount($data['billable_providers'] ?? null),
            // Business entity details exist only on CareCloud's response; talkEHR always gets null.
            beId: $provider === 'carecloud' ? $this->wholeNumber($data['be_id'] ?? null) : null,
            beParentId: $provider === 'carecloud' ? $this->wholeNumber($data['parent_id'] ?? null) : null,
            beIsChild: $provider === 'carecloud' ? $this->flag($data['is_child'] ?? null) : null,
            beHasChild: $provider === 'carecloud' ? $this->flag($data['has_child'] ?? null) : null,
            // CareCloud: data.practice_billing_address (object). talkEHR: practice.billing_address (one text line).
            practiceBillingAddress: $this->billingAddress($provider === 'carecloud'
                ? ($data['practice_billing_address'] ?? null)
                : ($practice['billing_address'] ?? null)),
            // talkEHR's provider code, kept on the practice.
            practiceProviderCode: $provider === 'talkehr' ? $this->text($data['provider_code'] ?? null) : null,
        );
    }

    /**
     * A partner's billing address as the {address1, city, state, zip} shape orders store. Accepts
     * CareCloud's object {street, city, state, zip}, or talkEHR's single text line. A line that reads
     * "street, city, ST 12345" is split into those parts; anything else is kept whole as the first
     * address line with the other parts empty, so it is never rejected. Null when there is nothing.
     *
     * @return array{address1: string, city: string, state: string, zip: string}|null
     */
    private function billingAddress(mixed $value): ?array
    {
        if (is_array($value)) {
            $street = $this->text($value['street'] ?? null);

            return $street === null ? null : $this->billingParts(
                $street,
                $this->text($value['city'] ?? null) ?? '',
                $this->text($value['state'] ?? null) ?? '',
                $this->text($value['zip'] ?? null) ?? '',
            );
        }

        $line = preg_replace('/\s+/', ' ', (string) $this->text($value));

        if ($line === '') {
            return null;
        }

        if (preg_match('/^(.+?),\s*([^,]+?),\s*([A-Za-z]{2})\.?[,\s]+(\d{5}(?:-?\d{4})?)$/', $line, $m)) {
            return $this->billingParts(trim($m[1]), trim($m[2]), strtoupper($m[3]), $m[4]);
        }

        return $this->billingParts($line, '', '', '');
    }

    /** @return array{address1: string, city: string, state: string, zip: string} */
    private function billingParts(string $address1, string $city, string $state, string $zip): array
    {
        // A 9-digit zip reads better as ZIP+4.
        if (preg_match('/^\d{9}$/', $zip)) {
            $zip = substr($zip, 0, 5).'-'.substr($zip, 5);
        } elseif (preg_match('/^(\d{5})(\d{4})$/', str_replace('-', '', $zip), $z)) {
            $zip = $z[1].'-'.$z[2];
        }

        return ['address1' => $address1, 'city' => $city, 'state' => $state, 'zip' => $zip];
    }

    private function wholeNumber(mixed $value): ?int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT);

        return $number === false || $number < 0 ? null : $number;
    }

    private function flag(mixed $value): ?bool
    {
        return $value === null || $value === '' ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    /** A trimmed string, or null when the partner sent nothing (or only whitespace). */
    /**
     * The talkEHR plan (Talk Ultimate / Talk CSP / Talk Basic) as text. It is sent as practice.plan_description;
     * it is also accepted from the other places and shapes a partner reply may carry it in (an object with
     * a description or name, or a plan field next to the practice), so the plan is never lost to a format.
     */
    private function planName(array $practice, array $data): ?string
    {
        foreach ([$practice['plan_description'] ?? null, $practice['plan'] ?? null, $practice['plan_name'] ?? null, $data['plan_description'] ?? null, $data['plan'] ?? null, $data['plan_name'] ?? null] as $candidate) {
            if (is_array($candidate)) {
                $candidate = $candidate['description'] ?? $candidate['plan_description'] ?? $candidate['name'] ?? $candidate['plan_name'] ?? $candidate['title'] ?? $candidate['label'] ?? $candidate['value'] ?? (array_is_list($candidate) ? ($candidate[0] ?? null) : null);

                if (is_array($candidate)) {
                    $candidate = $candidate['description'] ?? $candidate['name'] ?? null;
                }
            }

            if (($plan = $this->text($candidate)) !== null) {
                return $plan;
            }
        }

        return null;
    }

    private function text(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value !== '' ? $value : null;
    }

    /** CareCloud's provider_role: plain text, a list of names, or a list of objects carrying a name. */
    private function roleList(mixed $value): ?string
    {
        $names = [];

        foreach (is_array($value) ? $value : [$value] as $item) {
            if (is_array($item)) {
                $item = $item['name'] ?? $item['role'] ?? $item['title'] ?? $item['description'] ?? null;
            }

            if (($name = $this->text($item)) !== null) {
                $names[] = $name;
            }
        }

        return $names === [] ? null : implode(', ', $names);
    }

    private function providerCount(mixed $value): ?int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        $count = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => 9999],
        ]);

        if ($count === false) {
            Log::warning('talkEHR returned an invalid billable provider count', [
                'value_type' => get_debug_type($value),
            ]);

            return null;
        }

        return $count;
    }

    /**
     * An NPI is always 10 digits. The partner's test data has placeholders such as "John Doe" in
     * the Group NPI field, so anything else is dropped rather than shown as an NPI.
     */
    private function npi(mixed $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $this->text($value));

        return strlen($digits) === 10 ? $digits : null;
    }

    /** Cache key for Marketplace's talkEHR service token (shared by every sign-in until it expires). */
    public const TALKEHR_TOKEN_CACHE_KEY = 'empower-sso:talkehr-token';

    /**
     * talkEHR sign-in: POST {base}/api/Auth/login with the user's username and SHA-512 password.
     * When the service login is configured, the call carries Marketplace's JWT as a Bearer token;
     * if talkEHR no longer accepts it (401), a fresh one is fetched and the call tried once more.
     */
    private function talkehrRequest(string $endpoint, string $username, string $password): Response
    {
        $send = fn (?string $token) => Http::asJson()->timeout(30)
            ->when($token !== null, fn ($http) => $http->withToken($token))
            ->post("{$endpoint}/api/Auth/Login", [
                'UserName' => $username,
                'Password' => hash('sha512', $password),
            ]);

        if (! $this->talkehrUsesToken()) {
            return $send(null);
        }

        $response = $send($this->talkehrToken($endpoint));

        // Token refused: 401 with "WWW-Authenticate: Bearer …" and no body. A wrong user password is
        // also a 401, but with a JSON body and no such header, and must not cost another call
        // (talkEHR allows 5 sign-ins a minute).
        if ($response->status() === 401 && str_starts_with((string) $response->header('WWW-Authenticate'), 'Bearer')) {
            Cache::forget(self::TALKEHR_TOKEN_CACHE_KEY);
            $response = $send($this->talkehrToken($endpoint));
        }

        return $response;
    }

    /** The token endpoint takes the service password as a SHA-256 hex digest (64 characters).
     *  The .env holds the plain password MTBC issued; an already-hashed value is sent as it is. */
    private function talkehrServicePasswordHash(): string
    {
        $password = (string) config('services.empower_sso_api.talkehr_client_password');

        return preg_match('/^[a-f0-9]{64}$/i', $password) === 1 ? strtolower($password) : hash('sha256', $password);
    }

    private function talkehrUsesToken(): bool
    {
        return filled(config('services.empower_sso_api.talkehr_secret_key'))
            && filled(config('services.empower_sso_api.talkehr_client_username'))
            && filled(config('services.empower_sso_api.talkehr_client_password'));
    }

    /**
     * Marketplace's JWT from POST {base}/api/Auth/token (X-Secret-Key header + service login).
     * Kept in the cache until a minute before it expires (talkEHR issues them for an hour).
     *
     * @throws TalkehrTokenUnavailable
     */
    private function talkehrToken(string $endpoint): string
    {
        if (is_string($cached = Cache::get(self::TALKEHR_TOKEN_CACHE_KEY))) {
            return $cached;
        }

        try {
            $response = Http::asJson()->acceptJson()->timeout(30)
                ->withHeaders(['X-Secret-Key' => (string) config('services.empower_sso_api.talkehr_secret_key')])
                ->post("{$endpoint}/api/Auth/token", [
                    'username' => (string) config('services.empower_sso_api.talkehr_client_username'),
                    'password' => $this->talkehrServicePasswordHash(),
                ]);
        } catch (\Throwable $e) {
            Log::error('talkEHR SSO token request failed to send', ['endpoint' => $endpoint, 'exception' => $e::class, 'error' => $e->getMessage()]);

            throw new TalkehrTokenUnavailable($e->getMessage(), previous: $e);
        }

        $token = $response->json('data.token');

        if (! $response->successful() || ! $response->json('success') || ! is_string($token) || $token === '') {
            // Never log the request (it holds the secret key and service password).
            Log::error('talkEHR SSO token refused: check EMPOWER_SSO_API_SECRET_KEY, EMPOWER_SSO_API_CLIENT_USERNAME and EMPOWER_SSO_API_CLIENT_PASSWORD', [
                'http_status' => $response->status(),
                'message' => $response->json('message'),
            ]);

            throw new TalkehrTokenUnavailable('talkEHR did not issue a token (HTTP '.$response->status().')');
        }

        $expiresAt = rescue(fn () => Carbon::parse((string) $response->json('data.expiresAtUtc')), null, report: false);
        $seconds = $expiresAt ? (int) now()->diffInSeconds($expiresAt, false) - 60 : 0;
        // No usable expiry: keep it briefly; a 401 fetches a new one anyway.
        Cache::put(self::TALKEHR_TOKEN_CACHE_KEY, $token, max($seconds, 300));

        return $token;
    }

    private function carecloudRequest(string $loginUrl, string $email, string $password): Response
    {
        $cipher = new MtbcCardCipher((string) config('services.empower_sso_api.cch_aes_key'));

        return Http::asJson()->acceptJson()->timeout(30)->post($loginUrl, [
            'email' => $email,
            'password' => $cipher->encrypt($password),
        ]);
    }
}
