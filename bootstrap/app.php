<?php

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\EnsureAccountIsUsable;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifySsoApiKey;
use App\Services\ErrorAlerts;
use App\Support\SplashScreen;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn (Request $request): string => $request->is('account', 'account/*') ? route('login') : route('home'));

        // Only says the welcome video was seen; the page's script reads it.
        $middleware->encryptCookies(except: [SplashScreen::COOKIE]);

        $middleware->alias([
            'admin' => AdminMiddleware::class,
            'sso.apikey' => VerifySsoApiKey::class,
        ]);

        // Server-to-server calls from Moodle's OpenID Connect plugin, authenticated by client secret / bearer token.
        $middleware->preventRequestForgery(except: ['oauth/token', 'oauth/userinfo']);

        // Optional: TRUSTED_HOSTS=marketplace.example.com,www.example.com makes the app refuse requests
        // for any other host name, so links in emails can never follow a forged Host header. Unset = as before.
        $middleware->trustHosts(at: fn (): array => array_map(
            fn (string $host): string => '^'.preg_quote(trim($host)).'$',
            array_filter(explode(',', (string) config('app.trusted_hosts')), fn (string $host): bool => trim($host) !== ''),
        ), subdomains: false);

        $middleware->prependToPriorityList(SubstituteBindings::class, AdminMiddleware::class);
        $middleware->append(SecurityHeaders::class);

        // Logged in with the emailed temporary password: My Account until it's changed.
        $middleware->web(append: [RequirePasswordChange::class, EnsureAccountIsUsable::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Optional email to the team for each reported error (LOG_ALERT_EMAIL); the log is unchanged.
        $exceptions->report(function (Throwable $e): void {
            ErrorAlerts::send($e);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Laravel turns an expired form token (TokenMismatchException) into a 419 HttpException
        // before these callbacks run, so that is the exception to match here.
        $exceptions->render(function (HttpException $exception, Request $request) {
            if ($exception->getStatusCode() !== 419
                || $request->is('api/*')
                || ($request->expectsJson() && ! str_starts_with($request->path(), 'livewire'))
                || $request->user()) {
                return null;
            }

            return redirect()->route('home')
                ->with('toast', 'Your session has expired. Please sign in again.')
                ->with('toast_type', 'error');
        });
    })->create();
