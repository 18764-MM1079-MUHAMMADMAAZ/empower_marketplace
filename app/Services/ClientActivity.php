<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * My Account › Activity Log (v5 design): the client's own activity, grouped into the five types of
 * the design's "Activity type" dropdown. Events that fit none of them (LMS sync, finance, admin
 * edits, test tools) are admin-only and never listed here. Entries are never edited or deleted.
 */
class ClientActivity
{
    /** Times are shown in the application's time zone (config app.timezone: US Eastern). */
    public static function timezone(): string
    {
        return config('app.timezone');
    }

    /** The zone's current abbreviation for labels, e.g. "EST" (or "EDT" during daylight saving). */
    public static function timezoneLabel(): string
    {
        return now(self::timezone())->format('T');
    }

    public const TYPES = [
        'signin' => 'Sign-in',
        'security' => 'Security',
        'documents' => 'Documents',
        'review' => 'Compliance review',
        'account' => 'Account',
    ];

    /** event_type => type. Anything not listed here stays admin-only. */
    public const EVENTS = [
        'auth.login' => 'signin',
        'auth.logout' => 'signin',
        'sso.empower_sso_api_login' => 'signin',
        'sso.login_completed' => 'signin',

        'auth.login_failed' => 'security',
        'auth.two_factor_recovery_code_used' => 'security',
        'account.password_changed' => 'security',
        'account.two_factor_enabled' => 'security',
        'account.two_factor_disabled' => 'security',
        'account.two_factor_recovery_codes_regenerated' => 'security',
        'account.device_signed_out' => 'security',
        'account.devices_signed_out' => 'security',

        'document.downloaded' => 'documents',
        'document.hotline_poster_downloaded' => 'documents',
        'intake_answers.downloaded' => 'documents',
        'document.approved' => 'review',
        'documents.approved' => 'review',
        'document.regenerate_requested' => 'documents',
        'upload.additional_document_submitted' => 'documents',

        'submission.submitted' => 'review',
        'submission.under_review' => 'review',
        'submission.reviewer_question_asked' => 'review',
        'submission.reviewer_question_replied' => 'review',
        'submission.approved' => 'review',
        'submission.rejected' => 'review',
        'submission.sent_back_for_resubmission' => 'review',
        'submission.reopened' => 'review',

        'order.paid' => 'account',
        'order.externally_billed' => 'account',
        'order.renewed' => 'account',
        'trial.started' => 'account',
        'trial.converted' => 'account',
        'trial.cancelled' => 'account',
        'subscription.cancellation_scheduled' => 'account',
        'subscription.cancellation_withdrawn' => 'account',
        'plan.change_requested' => 'account',
        'plan.change_approved' => 'account',
        'plan.change_info_requested' => 'account',
        'plan.change_rejected' => 'account',
        'plan.change_cancelled' => 'account',
        'plan.billing_cycle_updated_by_admin' => 'account',
        'plan.providers_updated_by_admin' => 'account',
        'plan.providers_changed' => 'account',
        'plan.providers_scheduled' => 'account',
        'plan.billing_cycle_changed' => 'account',
        'plan.billing_cycle_scheduled' => 'account',
        'billing.address_updated' => 'account',
        'order.card_updated' => 'account',
        'practice.updated' => 'account',
        'practice.hotline_updated' => 'account',
        'practice.partner_synced' => 'account',
        'account.user_type_changed' => 'account',
    ];

    /** Recorded on the client's account, but done by the Empower team in the admin panel. */
    public const STAFF_EVENTS = ['account.user_type_changed', 'plan.billing_cycle_updated_by_admin', 'plan.providers_updated_by_admin', 'plan.change_approved', 'plan.change_info_requested', 'plan.change_rejected', 'plan.change_cancelled'];

    /** The design's date range choices, in days (null = all time). */
    public const RANGES = ['7' => 7, '30' => 30, '90' => 90, 'all' => null];

    public const PER_PAGE = 10;

    public function __construct(private User $user) {}

    public static function for(User $user): self
    {
        return new self($user);
    }

    /**
     * Whose activity this user may see: their own, plus everyone at their practice when they are
     * the practice administrator. A practice is the partner's practice (same system and ID), so
     * nobody sees another practice, and a practice without a partner ID is just its one user.
     *
     * @return array<int, int>
     */
    public function visibleUserIds(): array
    {
        $practice = $this->user->practice;

        // A colleague who joined an already set-up practice only ever sees their own activity.
        if ($this->user->isPracticeMember()) {
            return [$this->user->id];
        }

        if (! $this->user->is_practice_admin || blank($practice?->external_practice_id) || blank($practice->source_system)) {
            return [$this->user->id];
        }

        return Practice::where('source_system', $practice->source_system)
            ->where('external_practice_id', $practice->external_practice_id)
            ->pluck('user_id')->push($this->user->id)->unique()->values()->all();
    }

    /** The user's entries plus anything recorded on their orders (e.g. by the compliance team). */
    public function query(string $type = 'all', string $range = '7', string $search = ''): Builder
    {
        $events = $type === 'all'
            ? array_keys(self::EVENTS)
            : array_keys(array_filter(self::EVENTS, fn (string $t) => $t === $type));

        $userIds = $this->visibleUserIds();
        $orderIds = Order::whereIn('user_id', $userIds)->pluck('id');

        return ActivityLog::query()
            ->with('user')
            ->whereIn('event_type', $events)
            ->where(fn (Builder $q) => $q->whereIn('user_id', $userIds)->orWhereIn('order_id', $orderIds))
            ->when(self::RANGES[$range] ?? null, fn (Builder $q, int $days) => $q->where('created_at', '>=', now()->subDays($days)))
            ->when(trim($search) !== '', function (Builder $q) use ($search) {
                $term = '%'.trim($search).'%';
                $needle = mb_strtolower(preg_replace('/\s+/', ' ', trim($search)));

                $q->where(function (Builder $w) use ($term, $needle) {
                    $w->where('description', 'like', $term)
                        ->orWhereHas('user', fn (Builder $u) => $u->where('name', 'like', $term));

                    // The "Performed by", "Device & location" and "Type" labels of staff and system
                    // entries are worked out when a row is shown, so they are matched here by the
                    // same rules rather than by a stored name.
                    $matches = fn (string ...$labels) => collect($labels)->contains(fn (string $label) => str_contains(mb_strtolower($label), $needle));

                    if ($matches('Empower compliance team', 'Compliance team', 'Empower')) {
                        $w->orWhere(fn (Builder $s) => $s->whereNotIn('event_type', self::STAFF_EVENTS)
                            ->where('user_id', '!=', $this->user->id)
                            ->whereHas('user', fn (Builder $u) => $u->where('role', UserRole::Admin)));
                    }

                    if ($matches('Empower team', 'Admin panel', 'Empower')) {
                        $w->orWhereIn('event_type', self::STAFF_EVENTS);
                    }
                });
            })
            ->latest('id');
    }

    /**
     * One row of the table, as the design shows it.
     *
     * @return array{when: Carbon, title: string, actor: string, where: string, detail: string, type: string, type_label: string, failed: bool}
     */
    public function present(ActivityLog $log): array
    {
        $type = self::EVENTS[$log->event_type] ?? 'account';
        // Recorded on the client but done by an admin (e.g. after a "Request a change").
        $staffOnClient = in_array($log->event_type, self::STAFF_EVENTS, true);
        $byClient = $log->user_id === $this->user->id && ! $staffOnClient;
        $byStaff = $staffOnClient || (! $byClient && $log->user?->isAdmin());

        [$where, $detail] = match (true) {
            $staffOnClient => ['Empower', 'Admin panel'],
            $byStaff => ['Empower', 'Compliance team'],
            // Queued jobs and scheduled tasks have no browser (their IP is the server's own).
            blank($log->user_agent) => ['Empower', 'Automatic'],
            default => [self::device($log->user_agent), $log->ip_address ? 'IP '.$log->ip_address : ''],
        };

        return [
            'when' => $log->created_at->copy()->timezone(self::timezone()),
            'title' => $log->description,
            'actor' => match (true) {
                $byClient => $this->user->name,
                $staffOnClient => 'Empower team',
                $byStaff => 'Empower compliance team',
                $log->user !== null => $log->user->name,
                default => 'System',
            },
            'where' => $where,
            'detail' => $detail,
            'type' => $type,
            'type_label' => self::TYPES[$type],
            'failed' => $log->event_type === 'auth.login_failed',
        ];
    }

    /** "Chrome on Windows" from a user agent. */
    public static function device(?string $userAgent): string
    {
        if (blank($userAgent)) {
            return 'Unknown device';
        }

        $d = UserSessions::describe($userAgent);

        return "{$d['browser']} on {$d['platform']}";
    }
}
