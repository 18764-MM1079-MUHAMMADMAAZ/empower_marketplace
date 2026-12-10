<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\AdminEmail;
use App\Enums\LmsRole;
use App\Enums\OrderStatus;
use App\Enums\PackageTier;
use App\Enums\UserRole;
use App\Jobs\SyncLmsAccess;
use App\Jobs\SyncLmsPractice;
use App\Jobs\UpdateLmsProfile;
use App\Mail\ResetPasswordMail;
use App\Services\LmsOffboarding;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Laravel\Fortify\TwoFactorAuthenticatable;

#[Fillable(['name', 'middle_name', 'npi', 'title', 'email', 'password', 'must_change_password', 'role', 'user_type', 'is_active', 'moodle_user_id', 'lms_suspended_at', 'external_id', 'is_practice_admin'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, TwoFactorAuthenticatable;

    /** Matches the column default, so a user created in this request (checkout signs them in
     *  straight away) is active before the row is read back: hasLmsAccess() needs it. */
    protected $attributes = ['is_active' => true];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
            'is_practice_admin' => 'boolean',
            'notification_preferences' => 'array',
            'two_factor_confirmed_at' => 'datetime',
            'lms_suspended_at' => 'datetime',
            'must_change_password' => 'boolean',
        ];
    }

    /** Keeps the client's Empower LMS (Moodle) account in step: deactivating turns it off (and
     *  reactivating back on), and an email or name change is copied across straight away. A
     *  deactivated or deleted buyer can also end their practice's subscription (v6 PF-02). */
    protected static function booted(): void
    {
        static::updated(function (User $user) {
            if ($user->wasChanged('is_active') && $user->touchesLms()) {
                SyncLmsAccess::dispatch($user)->afterCommit();
            }

            if ($user->moodle_user_id !== null && $user->wasChanged(['email', 'name'])) {
                UpdateLmsProfile::dispatch($user)->afterCommit();
            }
        });

        // BR-09/BR-11: their LMS records stay as "Access ended" and their Moodle account is
        // suspended; the practices they paid for are checked once they're gone.
        static::deleting(function (User $user) {
            $user->lmsPracticesToRecheck = LmsPractice::affectedBy($user)->modelKeys();
            app(LmsOffboarding::class)->userDeleting($user);
        });

        static::deleted(function (User $user) {
            foreach ($user->lmsPracticesToRecheck as $practiceId) {
                SyncLmsPractice::dispatch($practiceId)->afterCommit();
            }
        });
    }

    /** @var array<int, int> LMS practices to check after this user is deleted. */
    public array $lmsPracticesToRecheck = [];

    /** Whether a change to this user can matter to the Empower LMS. */
    public function touchesLms(): bool
    {
        return $this->moodle_user_id !== null || LmsPractice::affectedBy($this)->isNotEmpty();
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    /** My Profile › User type, set by Empower admins: 'actual' (default) or 'dummy'. */
    public const USER_TYPES = ['actual' => 'Actual user', 'dummy' => 'Dummy user'];

    public function userTypeLabel(): string
    {
        return self::USER_TYPES[$this->user_type ?? 'actual'] ?? self::USER_TYPES['actual'];
    }

    /** Whether this user still gets an optional email (My Account › Notifications). Emails are on
     *  until turned off, so a user with no saved preferences gets them all. */
    public function wantsEmail(AdminEmail $email): bool
    {
        return ($this->notification_preferences[$email->value] ?? true) !== false;
    }

    /** Key in notification_preferences for the "finish signing up" reminder emails. */
    public const SIGNUP_REMINDERS_PREFERENCE = 'signup_reminders';

    /** Whether this client still gets "finish signing up" reminders (on until they unsubscribe). */
    public function wantsSignupReminders(): bool
    {
        return ($this->notification_preferences[self::SIGNUP_REMINDERS_PREFERENCE] ?? true) !== false;
    }

    public function sendPasswordResetNotification($token): void
    {
        try {
            Mail::to($this->email)->send(new ResetPasswordMail($this, $token));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** The Empower LMS (Moodle) username, keyed on the Marketplace user id rather than the email
     *  so the two accounts stay linked through an email change. Also sent as the OpenID Connect
     *  preferred_username claim, which the Moodle plugin binds to this username. */
    public function lmsUsername(): string
    {
        return 'mp_'.$this->id;
    }

    /** Whether the client owns a live (paid, not cancelled) order for a package that includes the
     *  Empower LMS — gates the "Go to LMS" button and the OpenID Connect sign-in to Moodle. */
    public function hasLmsAccess(): bool
    {
        if ($this->isAdmin() || ! $this->is_active) {
            return false;
        }

        return $this->liveOrders()->contains(fn (Order $order) => $order->package?->includesLmsAccess())
            || $this->practiceHasLmsPurchase();
    }

    /**
     * Decision 2026-12-03 (LMS practice onboarding): one LMS purchase covers every staff member of
     * that practice. The practice is the one picked at sign-in, else the user's own; a practice
     * that signed up on Marketplace directly has only its owner, so it is covered by their orders.
     */
    private function practiceHasLmsPurchase(): bool
    {
        $identity = LmsPractice::identityFor($this, request()->hasSession() ? session('sso_active_practice') : null);

        if ($identity === null) {
            return false;
        }

        // Phase 5: practices already on the LMS and billed outside Marketplace.
        $licensedElsewhere = LmsPractice::where('source', $identity['source'])
            ->where('external_practice_id', $identity['external_practice_id'])
            ->where('licensed_outside_marketplace', true)
            ->exists();

        if ($licensedElsewhere || $identity['source'] === LmsPractice::SOURCE_MARKETPLACE) {
            return $licensedElsewhere;
        }

        return Order::query()
            ->where('external_practice_id', $identity['external_practice_id'])
            ->whereIn('payment_status', Order::PAID_STATUSES)
            ->where('status', '!=', OrderStatus::Cancelled)
            ->whereNull('cancelled_at')
            ->whereHas('package', fn ($query) => $query->whereIn('slug', collect(PackageTier::cases())
                ->filter(fn (PackageTier $tier) => $tier->includesLmsAccess())
                ->map(fn (PackageTier $tier) => $tier->value)
                ->all()))
            ->whereHas('user', fn ($query) => $query->where('is_active', true)
                ->whereHas('practice', fn ($practice) => $practice->where('source_system', $identity['source'])))
            ->exists();
    }

    /** Why "Go to LMS" is greyed out (spec §7): an Essential client is told to upgrade, anyone
     *  without a live package to buy one. Both link to the packages. */
    public function lmsLockedMessage(): string
    {
        return $this->liveOrders()->isNotEmpty()
            ? 'Upgrade to Professional, Advanced or Complete to unlock training'
            : 'Buy a package to unlock training';
    }

    /** Whether the client also has a live package without the LMS (Essential): getting LMS access
     *  then counts as an upgrade ("LMS access is now on", spec §4). */
    public function hasLiveNonLmsPackage(): bool
    {
        return $this->liveOrders()->contains(fn (Order $order) => $order->package !== null && ! $order->package->includesLmsAccess());
    }

    /** Paid (or trialling / partner-billed) orders that haven't been cancelled. @return \Illuminate\Support\Collection<int, Order> */
    private function liveOrders(): Collection
    {
        return $this->orders()
            ->whereIn('payment_status', Order::PAID_STATUSES)
            ->where('status', '!=', OrderStatus::Cancelled)
            ->whereNull('cancelled_at')
            ->with('package')
            ->get();
    }

    public function practice(): HasOne
    {
        return $this->hasOne(Practice::class);
    }

    /** The Empower LMS practices this user has joined, one per practice (v6 onboarding). */
    public function lmsMemberships(): HasMany
    {
        return $this->hasMany(LmsMembership::class);
    }

    /** Practice admin of an LMS practice: they get the team page (v6 C1). */
    public function isLmsPracticeAdmin(): bool
    {
        return $this->lmsMemberships()
            ->where('manager_type', LmsRole::MANAGER_COMPANY)
            ->whereNull('suspended_at')
            ->exists();
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class)->latest();
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class)->latest();
    }
}
