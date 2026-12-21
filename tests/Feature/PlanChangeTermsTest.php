<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Package;
use App\Services\PlanChangeTerms;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PlanChangeTermsTest extends TestCase
{
    private function package(string $slug, ?float $monthly = null): Package
    {
        return (new Package)->forceFill(['slug' => $slug, 'name' => ucfirst($slug).' Compliance', 'monthly_price' => $monthly, 'annual_price' => ($monthly ?? 0) * 12]);
    }

    private function order(string $subscribed): Order
    {
        return (new Order)->forceFill(['created_at' => Carbon::parse($subscribed, config('app.timezone', 'America/New_York'))]);
    }

    public function test_the_type_follows_the_package_tier(): void
    {
        $this->assertSame('downgrade', PlanChangeTerms::type($this->package('professional'), $this->package('essential')));
        $this->assertSame('upgrade', PlanChangeTerms::type($this->package('professional'), $this->package('advanced')));
        $this->assertSame('upgrade', PlanChangeTerms::type($this->package('professional'), $this->package('complete')));
        $this->assertNull(PlanChangeTerms::type($this->package('professional'), $this->package('professional')));
    }

    public function test_the_renewal_is_a_year_after_subscribing_and_never_moves(): void
    {
        $this->assertSame('2027-12-18', PlanChangeTerms::renewalDate($this->order('2026-12-18'))->toDateString());
        $this->assertSame('2025-02-28', PlanChangeTerms::renewalDate($this->order('2024-02-29'))->toDateString());
    }

    public function test_the_next_subscription_date_keeps_the_day_or_uses_the_last_day_of_a_short_month(): void
    {
        $order = $this->order('2026-12-18');
        $this->assertSame('2027-01-18', PlanChangeTerms::nextSubscriptionDate($order, Carbon::parse('2026-12-21'))->toDateString());
        $this->assertSame('2026-12-18', PlanChangeTerms::nextSubscriptionDate($order, Carbon::parse('2026-12-01'))->toDateString());
        // On the day itself the next one is a month later.
        $this->assertSame('2027-01-18', PlanChangeTerms::nextSubscriptionDate($order, Carbon::parse('2026-12-18'))->toDateString());

        $thirty = $this->order('2026-01-31');
        $this->assertSame('2026-04-30', PlanChangeTerms::nextSubscriptionDate($thirty, Carbon::parse('2026-04-02'))->toDateString());
        $this->assertSame('2027-02-28', PlanChangeTerms::nextSubscriptionDate($thirty, Carbon::parse('2027-02-01'))->toDateString());
    }

    public function test_a_downgrade_starts_at_renewal_and_an_upgrade_on_the_next_subscription_date(): void
    {
        $order = $this->order('2026-12-18');
        $this->assertSame('2027-12-18', PlanChangeTerms::effectiveOn('downgrade', $order)->toDateString());
        $this->assertSame(PlanChangeTerms::nextSubscriptionDate($order)->toDateString(), PlanChangeTerms::effectiveOn('upgrade', $order)->toDateString());
    }

    public function test_prices_per_provider_and_the_custom_quote(): void
    {
        $this->assertSame(99.0, PlanChangeTerms::monthlyPrice($this->package('essential', 99)));
        $this->assertNull(PlanChangeTerms::monthlyPrice($this->package('complete', 500)));
    }

    public function test_professional_to_essential_moves_three_services_to_the_practice(): void
    {
        $compare = PlanChangeTerms::compare($this->package('professional'), $this->package('essential'));

        $this->assertSame(['Exclusions Screening', 'Compliance Hotline'], array_column($compare['empower'], 'label'));
        $this->assertSame(['included', 'included'], array_column($compare['empower'], 'state'));
        $this->assertSame(['Compliance & Ethics Program', 'HIPAA Privacy & Security Policies', 'Trainings'], array_column($compare['practice'], 'label'));
        $this->assertSame(['moves', 'moves', 'moves'], array_column($compare['practice'], 'state'));
    }

    public function test_professional_to_advanced_adds_four_services_and_the_employee_manual_is_new_for_the_practice(): void
    {
        $compare = PlanChangeTerms::compare($this->package('professional'), $this->package('advanced'));
        $states = array_count_values(array_column($compare['empower'], 'state'));

        $this->assertSame(5, $states['included']);
        $this->assertSame(4, $states['added']);
        $this->assertSame([['label' => 'Your employee manual', 'state' => 'new']], $compare['practice']);
    }

    public function test_professional_to_complete_adds_two_more_services(): void
    {
        $compare = PlanChangeTerms::compare($this->package('advanced'), $this->package('complete'));

        $this->assertSame(['added', 'added'], array_column(array_filter($compare['empower'], fn ($s) => $s['state'] === 'added'), 'state'));
        $this->assertSame(2, count(array_filter($compare['empower'], fn ($s) => $s['state'] === 'added')));
    }

    public function test_the_terms_wording(): void
    {
        $from = Carbon::parse('2027-12-18');
        $down = PlanChangeTerms::text('downgrade', 'Professional Compliance', 'Essential Compliance', $from, $from);
        $this->assertStringContainsString('fees for the current term cannot be cancelled', $down);
        $this->assertStringContainsString('until your renewal date, Dec 18, 2027', $down);
        $this->assertStringContainsString('No refund or credit is given for the rest of the current term.', $down);

        $up = PlanChangeTerms::text('upgrade', 'Professional Compliance', 'Advanced Compliance', Carbon::parse('2027-01-18'), $from);
        $this->assertStringContainsString('start on Jan 18, 2027', $up);
        $this->assertStringContainsString('Your renewal date does not change', $up);
    }
}
