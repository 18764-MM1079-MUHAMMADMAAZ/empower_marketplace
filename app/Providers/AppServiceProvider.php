<?php

namespace App\Providers;

use App\Http\Middleware\AdminMiddleware;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Fortify;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Fortify only provides two-step verification here; our own Livewire forms handle sign-in.
        Fortify::ignoreRoutes();
    }

    public function boot(): void
    {
        // Every password a person chooses (My Account, password reset, admin user form). The
        // strength meter in components/auth/⚡change-password-form.blade.php shows the same rules.
        Password::defaults(fn () => Password::min(12)->mixedCase()->numbers()->symbols());

        // Admin pages are Livewire components, and their actions arrive at /livewire/update, not at
        // the /admin route. Both of these re-check the admin role on every such request, so a page
        // left open stops working the moment its user is no longer an admin.
        Livewire::addPersistentMiddleware([AdminMiddleware::class]);

        $adminOnly = function ($component): void {
            if (str_starts_with($component->getName(), 'admin.')) {
                abort_unless(auth()->user()?->isAdmin() === true, 403);
            }
        };

        // "before": ahead of the component's own mount() / hydrate and of any action it is sent.
        \Livewire\before('mount', $adminOnly);
        \Livewire\before('hydrate', $adminOnly);
    }
}
