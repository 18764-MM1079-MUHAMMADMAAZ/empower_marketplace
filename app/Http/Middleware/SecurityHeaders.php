<?php

namespace App\Http\Middleware;

use App\Services\CloverPayApiClient;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds baseline hardening headers to every response. The CSP keeps 'unsafe-inline'/'unsafe-eval'
 * on script-src because Alpine (bundled with Livewire) evaluates directive expressions via
 * `new Function(...)` and the app relies on inline event handlers — tightening that would require
 * adopting Alpine's dedicated CSP build, a separate change. Everything else here (frame-ancestors,
 * object-src, base-uri, form-action) is new restriction with no behavior change for this app.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // A fresh value for every response. Vite and Livewire put it on the script tags they write;
        // a script without it does not run, so one injected into a page is refused by the browser.
        $nonce = config('app.csp_script_nonce') ? Vite::useCspNonce() : null;

        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        // Clover's secure card fields (CloverPayAPI): its SDK script and the iframes it hosts, from
        // the configured SDK's host (sandbox or live), plus its token service.
        $clover = $this->cloverHosts();

        $response->headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'self'",
            // 'unsafe-eval' stays: Alpine evaluates the expressions written in the page's attributes.
            // 'unsafe-inline' is only kept with debug on (Laravel's error page needs it) or when
            // the nonce is switched off with CSP_SCRIPT_NONCE=false.
            trim("script-src 'self' ".($nonce !== null && ! config('app.debug') ? "'nonce-{$nonce}'" : "'unsafe-inline'")." 'unsafe-eval' {$clover['script']}"),
            "style-src 'self' 'unsafe-inline' https://fonts.bunny.net https://fonts.googleapis.com",
            "font-src 'self' https://fonts.bunny.net https://fonts.gstatic.com data:",
            // Clover's card form footer shows its lock icon and logo from the SDK's host.
            trim("img-src 'self' data: {$clover['frame']}"),
            // Address autocomplete (resources/js/app.js) calls these two keyless public APIs
            // directly from the browser — see workflow-changes.md §5.
            trim("connect-src 'self' https://photon.komoot.io https://api.zippopotam.us {$clover['connect']}"),
            // The logout page loads the Empower LMS's front-channel logout URL in a hidden iframe.
            trim("frame-src 'self' ".config('oidc.moodle.base_url')." {$clover['frame']}"),
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ]));

        if ($request->secure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    /**
     * Clover's hosts, only once CloverPayAPI checkout is switched on. The SDK and its card-field
     * iframes come from the SDK's own host (checkout.sandbox.dev.clover.com or checkout.clover.com);
     * tokens are created on Clover's token service for the same environment.
     *
     * @return array{script: string, frame: string, connect: string}
     */
    private function cloverHosts(): array
    {
        if (! CloverPayApiClient::enabled()) {
            return ['script' => '', 'frame' => '', 'connect' => ''];
        }

        $parts = parse_url((string) config('services.clover_pay.sdk_url'));
        $sdkHost = isset($parts['scheme'], $parts['host']) ? "{$parts['scheme']}://{$parts['host']}" : '';
        $tokenHost = str_contains($sdkHost, 'sandbox') || str_contains($sdkHost, '.dev.')
            ? 'https://token-sandbox.dev.clover.com'
            : 'https://token.clover.com';

        return ['script' => $sdkHost, 'frame' => $sdkHost, 'connect' => trim("{$sdkHost} {$tokenHost}")];
    }
}
