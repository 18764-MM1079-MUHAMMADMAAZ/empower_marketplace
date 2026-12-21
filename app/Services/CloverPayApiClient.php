<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\User;
use App\Notifications\ClientNotification;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * MTBC's CloverPayAPI (clover-payments-plan.md). Card data never reaches this app: the client
 * types it into Clover's secure fields (iframe SDK), which give us a one-time token ("clv_…").
 *
 * - charge(): a one-off charge with a token.
 * - saveCard(): keeps the card at Clover as a customer (customerId) for renewals and trials.
 *   A token works once, so checkout saves the card first and charges the saved card.
 * - chargeSavedCard(): charges a saved customer.
 *
 * Replies (verified on UAT, 2026-12-03): success is 200 {status: true, data: {...}}; a failure is
 * 400 {status: false, message}, where a card error's message is Clover's own error as a JSON
 * string. A rejected JWT is 401 with "WWW-Authenticate: Bearer …" and no body.
 */
class CloverPayApiClient
{
    public const TOKEN_CACHE_KEY = 'clover-pay-api:token';

    /** Whether everything the API and the browser fields need is configured. */
    public static function enabled(): bool
    {
        $config = config('services.clover_pay');

        foreach (['base_url', 'secret_key', 'username', 'password', 'public_key', 'merchant_id'] as $key) {
            if (blank($config[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array{name: string, address1: string, city: string, state: string, zip: string}  $billing
     */
    public function charge(array $billing, string $productName, float $amount, string $cloverToken): ChargeResult
    {
        return $this->toChargeResult($this->send('/api/iframe-payment/charge', [
            ...$this->billingFields($billing, $productName, $amount),
            'cloverToken' => $cloverToken,
            'application_Name' => (string) config('services.clover_pay.application_name'),
        ]), 'charge', $amount, $productName);
    }

    /**
     * @param  array{name: string, address1: string, city: string, state: string, zip: string}  $billing
     */
    public function chargeSavedCard(array $billing, string $productName, float $amount, string $customerId): ChargeResult
    {
        return $this->toChargeResult($this->send('/api/iframe-payment/charge-saved-card', [
            ...$this->billingFields($billing, $productName, $amount),
            'customerId' => $customerId,
            'application_Name' => (string) config('services.clover_pay.application_name'),
        ]), 'saved-card charge', $amount, $productName);
    }

    public function saveCard(string $cardholderName, string $email, string $cloverToken): SavedCardResult
    {
        [$firstName, $lastName] = $this->splitName($cardholderName);

        $response = $this->send('/api/iframe-payment/save-card', [
            'business_Name' => $this->businessName(),
            'firstName' => $firstName,
            'lastName' => $lastName,
            'email' => $email,
            'cloverToken' => $cloverToken,
        ]);

        if ($response === null) {
            return new SavedCardResult(success: false, declineMessage: 'Could not reach the payment processor. Please try again.');
        }

        $json = $response->json();
        $customerId = $json['data']['customerId'] ?? null;

        if ($response->successful() && ($json['status'] ?? false) === true && is_string($customerId) && $customerId !== '') {
            return new SavedCardResult(success: true, customerId: $customerId, cardId: $json['data']['cardId'] ?? null);
        }

        Log::warning('CloverPayAPI save-card declined or failed', ['http_status' => $response->status(), 'body' => $this->redact($json ?? $response->body())]);

        return new SavedCardResult(success: false, declineMessage: $this->errorMessage($json));
    }

    /** Why the last send() returned null: could not be sent, or sent with no answer (outcome unknown). */
    private ?ChargeResult $lastSendFailure = null;

    /** null when the request couldn't be sent at all (network, no token) or was sent and never answered. */
    private function send(string $path, array $body): ?Response
    {
        $url = rtrim((string) config('services.clover_pay.base_url'), '/').$path;

        $this->lastSendFailure = null;
        // True only while the request itself is on the wire (not while fetching the service token).
        $posted = false;

        try {
            $post = function () use ($url, $body, &$posted) {
                $token = $this->token();
                $posted = true;

                return Http::asJson()->acceptJson()->timeout(45)->withToken($token)->post($url, $body);
            };
            $response = $post();

            // A rejected JWT (expired early, revoked) is the only 401 with this header; a payment
            // problem is a 400 with a message. Fetch a new token and try once more.
            if ($response->status() === 401 && str_starts_with((string) $response->header('WWW-Authenticate'), 'Bearer')) {
                Cache::forget(self::TOKEN_CACHE_KEY);
                $posted = false;
                $response = $post();
            }

            return $response;
        } catch (\Throwable $e) {
            $this->lastSendFailure = ChargeResult::fromSendFailure($e, $posted);
            Log::error('CloverPayAPI request failed to send', ['path' => $path, 'exception' => $e::class, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** The service JWT from POST /api/Auth/login, cached until a minute before it expires (1 hour). */
    private function token(): string
    {
        if (is_string($cached = Cache::get(self::TOKEN_CACHE_KEY))) {
            return $cached;
        }

        $response = Http::asJson()->acceptJson()->timeout(30)
            ->withHeaders(['X-Secret-Key' => (string) config('services.clover_pay.secret_key')])
            ->post(rtrim((string) config('services.clover_pay.base_url'), '/').'/api/Auth/login', [
                'username' => (string) config('services.clover_pay.username'),
                'password' => $this->passwordHash(),
            ]);

        $token = $response->json('token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            // Never log the request: it holds the secret key and the password hash.
            Log::error('CloverPayAPI login refused: check CLOVER_PAY_API_SECRET_KEY, CLOVER_PAY_API_USERNAME and CLOVER_PAY_API_PASSWORD', ['http_status' => $response->status()]);

            throw new \RuntimeException('CloverPayAPI did not issue a token (HTTP '.$response->status().')');
        }

        $expiresAt = rescue(fn () => Carbon::parse((string) $response->json('expiresAtUtc')), null, report: false);
        $seconds = $expiresAt ? (int) now()->diffInSeconds($expiresAt, false) - 60 : 0;
        Cache::put(self::TOKEN_CACHE_KEY, $token, max($seconds, 300));

        return $token;
    }

    /** The API takes the password as its lowercase SHA-256 hex (MTBC's ComputeSha256Hash). */
    private function passwordHash(): string
    {
        $password = (string) config('services.clover_pay.password');

        return preg_match('/^[a-f0-9]{64}$/i', $password) === 1 ? strtolower($password) : hash('sha256', $password);
    }

    private function toChargeResult(?Response $response, string $what, float $amount, string $productName): ChargeResult
    {
        if ($response === null) {
            return $this->lastSendFailure ?? new ChargeResult(success: false, declineMessage: 'Could not reach the payment processor. Please try again.');
        }

        $json = $response->json();

        if ($response->successful() && ($json['status'] ?? false) === true) {
            $transactionId = $json['data']['id'] ?? null;
            $this->checkChargedAmount($amount, $json['data']['amount'] ?? null, $transactionId, $productName);

            return new ChargeResult(success: true, transactionId: $transactionId);
        }

        Log::warning("CloverPayAPI {$what} declined or failed", ['http_status' => $response->status(), 'body' => $this->redact($json ?? $response->body())]);

        if ($unknown = ChargeResult::unknownForStatus($response->status())) {
            return $unknown;
        }

        // Clover's charge id is kept even for a decline, for tracing it with MTBC.
        return new ChargeResult(success: false, transactionId: $this->cloverError($json)['charge'] ?? null, declineMessage: $this->errorMessage($json));
    }

    /**
     * Safety check after a successful charge. We send dollars (e.g. 12.34); Clover reports what it
     * actually charged in cents (1234). If they ever differ, the money has already moved, so the
     * payment still counts, but it is logged and every admin is alerted to check it in Clover.
     * A reply without an amount is only logged.
     */
    private function checkChargedAmount(float $amount, mixed $chargedCents, ?string $transactionId, string $productName): void
    {
        $expectedCents = (int) round($amount * 100);

        if (! is_numeric($chargedCents)) {
            Log::warning('CloverPayAPI charge reply had no amount to check', ['transaction_id' => $transactionId, 'expected_cents' => $expectedCents]);

            return;
        }

        if ((int) $chargedCents === $expectedCents) {
            return;
        }

        $expected = number_format($expectedCents / 100, 2);
        $charged = number_format(((int) $chargedCents) / 100, 2);
        $message = "Clover charged \${$charged} for {$productName}, but \${$expected} was requested (transaction {$transactionId}). Please check this payment in Clover.";

        Log::error('CloverPayAPI charged amount differs from the amount requested', [
            'transaction_id' => $transactionId,
            'expected_cents' => $expectedCents,
            'charged_cents' => (int) $chargedCents,
            'product' => $productName,
        ]);

        try {
            ActivityLog::record('payment.amount_mismatch', $message, metadata: [
                'transaction_id' => $transactionId,
                'expected_cents' => $expectedCents,
                'charged_cents' => (int) $chargedCents,
            ]);

            Notification::send(
                User::where('role', UserRole::Admin)->where('is_active', true)->get(),
                new ClientNotification('Payment amount mismatch', $message, route('admin.payment-logs')),
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * The API's own field rules (its Swagger), applied before sending so a real-world value
     * doesn't get the whole payment refused: names, cities and states are letters, spaces and
     * . , ' - only; amounts have at most 2 decimals.
     *
     * @param  array{name?: string, address1?: string, city?: string, state?: string, zip?: string}  $billing
     * @return array<string, mixed>
     */
    private function billingFields(array $billing, string $productName, float $amount): array
    {
        return [
            'name' => $this->lettersOnly($billing['name'] ?? ''),
            'address1' => $this->clean($billing['address1'] ?? '', "A-Za-z0-9 .,'\\-_:;#\\/()&@!?+=%$*"),
            'city' => $this->lettersOnly($billing['city'] ?? ''),
            'state' => $this->lettersOnly($billing['state'] ?? ''),
            'zip' => $this->clean($billing['zip'] ?? '', 'A-Za-z0-9 \\-'),
            'product_Name' => Str::limit($this->clean($productName, "A-Za-z0-9 .,'\\-_:;#\\/()&@!?+=%$*"), 200, ''),
            'business_Name' => $this->businessName(),
            'amount' => round($amount, 2),
        ];
    }

    private function businessName(): string
    {
        return $this->clean((string) config('services.clover_pay.business_name'), 'A-Za-z0-9 _&\\-');
    }

    private function lettersOnly(string $value): string
    {
        // Accented letters are allowed (\p{L}\p{M}); digits and other symbols are dropped.
        return trim(preg_replace('/\s+/u', ' ', preg_replace("/[^\\p{L}\\p{M} .,'\\-]/u", '', $value)));
    }

    private function clean(string $value, string $allowed): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^'.$allowed.']/', '', Str::ascii($value))));
    }

    /** @return array{0: string, 1: string} first and last name for save-card */
    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/u', $this->lettersOnly($name), -1, PREG_SPLIT_NO_EMPTY) ?: ['Client'];
        $first = array_shift($parts);

        return [$first, $parts === [] ? $first : implode(' ', $parts)];
    }

    /** @return array<string, mixed> Clover's own error, which the API puts in "message" as a JSON string. */
    private function cloverError(mixed $json): array
    {
        $message = is_array($json) ? ($json['message'] ?? null) : null;
        $decoded = is_string($message) ? json_decode($message, true) : null;

        return is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
    }

    private function errorMessage(mixed $json): string
    {
        $error = $this->cloverError($json);

        if (($error['code'] ?? null) === 'token_already_used') {
            return 'Please re-enter your card details and try again.';
        }

        if (isset($error['message']) && is_string($error['message'])) {
            // "DECLINED: Over limit / Insufficient funds." reads better without the prefix.
            return str_starts_with($error['message'], 'Token verification failed')
                ? 'Your card could not be verified. Please check the details or try a different card.'
                : ucfirst(trim(preg_replace('/^DECLINED:\s*/i', 'Your card was declined: ', $error['message'])));
        }

        $message = is_array($json) ? ($json['message'] ?? null) : null;

        if (is_string($message) && $message !== '' && ! str_starts_with(trim($message), '{')) {
            return $message;
        }

        if (is_array($json) && isset($json['errors']) && is_array($json['errors'])) {
            $first = collect($json['errors'])->flatten()->first();

            if (is_string($first)) {
                return $first;
            }
        }

        return 'The payment could not be processed. Please try again.';
    }

    /** Clover tokens in a logged body are useless once used, but are still hidden. */
    private function redact(mixed $body): mixed
    {
        $text = is_string($body) ? $body : json_encode($body);

        return preg_replace('/clv_[A-Za-z0-9_\-]+/', 'clv_***', (string) $text);
    }
}
