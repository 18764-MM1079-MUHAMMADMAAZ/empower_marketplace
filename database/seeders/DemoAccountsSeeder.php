<?php

namespace Database\Seeders;

use App\Enums\AccountStatus;
use App\Enums\BillingCycle;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\LmsRole;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Account;
use App\Models\IntakeEmail;
use App\Models\IntakeSubmission;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Sample accounts for checking the Accounts & Users admin pages: 34 accounts across talkEHR, CareCloud
 * and Marketplace, about 126 people, every intake status, some stalled intakes with reminder history.
 * Everything uses @demo-accounts.invalid addresses, and running it again replaces the earlier sample.
 *
 *   php artisan db:seed --class=DemoAccountsSeeder
 *
 * Not for production: it writes fake clients, orders and emails.
 */
class DemoAccountsSeeder extends Seeder
{
    private const DOMAIN = 'demo-accounts.invalid';

    /** [name, specialty, city, state] */
    private const PRACTICES = [
        ['Aspen Neurology Clinic', 'Neurology', 'Salt Lake City', 'UT'], ['Blue Heron Family Practice', 'Family Medicine', 'Portland', 'OR'],
        ['Elm Street Pediatrics', 'Pediatrics', 'Columbus', 'OH'], ['Fairview Eye Center', 'Ophthalmology', 'Denver', 'CO'],
        ['Kingsway Cardiology', 'Cardiology', 'Austin', 'TX'], ['Magnolia Internal Medicine', 'Internal Medicine', 'Atlanta', 'GA'],
        ['Oak Hollow Rheumatology', 'Rheumatology', 'Nashville', 'TN'], ['Riverbend Family Medicine', 'Family Medicine', 'Tulsa', 'OK'],
        ['Seaside Dermatology', 'Dermatology', 'San Diego', 'CA'], ['Willow Creek OB/GYN', 'OB/GYN', 'Raleigh', 'NC'],
        ['Copper Canyon Orthopedics', 'Orthopedics', 'Phoenix', 'AZ'], ['Cypress Point Podiatry', 'Podiatry', 'Tampa', 'FL'],
        ['Greenfield Urgent Care', 'Urgent Care', 'Madison', 'WI'], ['Juniper OB/GYN Associates', 'OB/GYN', 'Boise', 'ID'],
        ['Lighthouse Behavioral Health', 'Behavioral Health', 'Seattle', 'WA'], ['Maple Ridge Physical Therapy', 'Physical Therapy', 'Burlington', 'VT'],
        ['Mesa Verde Radiology', 'Radiology', 'Albuquerque', 'NM'], ['Sunrise Podiatry', 'Podiatry', 'Orlando', 'FL'],
        ['Bayside Urgent Care', 'Urgent Care', 'Tampa', 'FL'], ['Clearwater ENT Specialists', 'Otolaryngology (ENT)', 'Clearwater', 'FL'],
        ['Granite Peak Neurology', 'Neurology', 'Billings', 'MT'], ['Harborview Dermatology', 'Dermatology', 'Baltimore', 'MD'],
        ['Hillcrest General Practice', 'General Practice', 'Pittsburgh', 'PA'], ['Ironwood Pain and Spine', 'Pain Management', 'Charlotte', 'NC'],
        ['Pinecrest Behavioral Health', 'Behavioral Health', 'Minneapolis', 'MN'], ['Prairie Urology Partners', 'Urology', 'Omaha', 'NE'],
        ['Silver Lake Oncology', 'Oncology', 'Detroit', 'MI'], ['Stonebridge Pulmonology', 'Pulmonology', 'Louisville', 'KY'],
        ['Summit Pain Management', 'Pain Management', 'Denver', 'CO'], ['Brookfield Gastroenterology', 'Gastroenterology', 'Hartford', 'CT'],
        ['Cedar Grove Internal Medicine', 'Internal Medicine', 'Richmond', 'VA'], ['Northgate Pediatrics', 'Pediatrics', 'Spokane', 'WA'],
        ['Redwood Multi-specialty Group', 'Multi-specialty', 'Sacramento', 'CA'], ['Lakeshore Cardiology Associates', 'Cardiology', 'Cleveland', 'OH'],
    ];

    private const FIRST = ['James', 'Ethan', 'Camila', 'Harper', 'Logan', 'Matthew', 'Ruby', 'Sophia', 'Omar', 'Priya', 'Adrian', 'Rosa', 'Zoe', 'Aisha', 'Nora', 'Elijah', 'Liam', 'Tara', 'Owen', 'Ella', 'Henry', 'Isabella', 'Marcus', 'Amelia', 'Daniel', 'Chloe', 'Samuel', 'Lily'];

    private const LAST = ['Walsh', 'Greene', 'Lindqvist', 'Garcia', 'Sato', 'Park', 'Barnes', 'Abbott', 'Romero', 'Thompson', 'Fleming', 'Moreno', 'Castillo', 'Diaz', 'Murphy', 'Hart', 'Kim', 'Coleman', 'Larsen', 'Mensah', 'Vance', 'Brooks', 'Carter', 'Fischer', 'Grant', 'Hughes', 'Tran', 'Mensah'];

    /** Plan per account: Essential 10, Professional 8, Advanced 11, Complete 5. */
    private const PLANS = ['essential' => 10, 'professional' => 8, 'advanced' => 11, 'complete' => 5];

    /** Intake per account: approved 8, review 3, rejected 3, sent back 3, incomplete 12, not opened yet 5 (these show as Incomplete too). */
    private const INTAKE = ['approved' => 8, 'review' => 3, 'rejected' => 3, 'sent_back' => 3, 'incomplete' => 12, 'not_started' => 5];

    private string $password = '';

    private const SCREENS = ['documents', 'b_profile', 't_officers', 'question'];

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('The demo accounts are not for production.');

            return;
        }

        foreach (['essential', 'professional', 'advanced', 'complete'] as $slug) {
            if (! Package::where('slug', $slug)->exists()) {
                $this->command?->error('Packages are missing. Run: php artisan db:seed --class=PackageSeeder');

                return;
            }
        }

        $this->clearEarlierSample();
        mt_srand(20261206);
        // One hash for everyone (hashing 126 passwords one by one is slow): Demo#Accounts2026
        $this->password = Hash::make('Demo#Accounts2026');

        $plans = $this->spread(self::PLANS);
        $intakes = $this->spread(self::INTAKE);
        // 10 talkEHR, 11 CareCloud, 13 Marketplace, mixed through the list.
        $domains = $this->spread(['talkehr' => 10, 'cch' => 11, 'marketplace' => 13]);
        $suspended = [28, 21]; // account numbers, one of each domain mix
        $sizes = [1, 3, 2, 3, 6, 5, 3, 4, 3, 4, 6, 1, 4, 2, 3, 8, 3, 1, 7, 4, 3, 3, 2, 4, 3, 2, 7, 4, 3, 5, 3, 3, 5, 4];
        $nameNumber = 0;

        foreach (self::PRACTICES as $i => [$name, $specialty, $city, $state]) {
            $this->makeAccount($i, $name, $specialty, $city, $state, $domains[$i], $plans[$i], $intakes[$i], $sizes[$i % count($sizes)], in_array($i, $suspended, true), $nameNumber);
        }

        $this->command?->info('Demo accounts: '.Account::where('name', '!=', '')->whereHas('practices.user', fn ($q) => $q->where('email', 'like', '%.'.self::DOMAIN))->count().', people: '.User::where('email', 'like', '%.'.self::DOMAIN)->count().'.');
    }

    /** @return list<string> a shuffled list holding each key as often as its count says */
    private function spread(array $counts): array
    {
        $list = [];

        foreach ($counts as $key => $n) {
            array_push($list, ...array_fill(0, $n, $key));
        }

        mt_srand(count($list) * 7919);
        for ($i = count($list) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
        }

        return $list;
    }

    private function clearEarlierSample(): void
    {
        $users = User::where('email', 'like', '%.'.self::DOMAIN);
        $accountIds = Practice::whereIn('user_id', (clone $users)->select('id'))->pluck('account_id')->filter()->unique();
        $lmsIds = LmsPractice::where('company_code', 'like', 'DEMO-%')->pluck('id');

        DB::transaction(function () use ($users, $accountIds, $lmsIds) {
            LmsMembership::whereIn('lms_practice_id', $lmsIds)->delete();
            LmsPractice::whereIn('id', $lmsIds)->delete();
            $users->get()->each->delete();
            Account::whereIn('id', $accountIds)->delete();
        });
    }

    private function makeAccount(int $i, string $name, string $specialty, string $city, string $state, string $domain, string $plan, string $intake, int $size, bool $suspended, int &$nameNumber): void
    {
        $partner = $domain !== 'marketplace';
        $externalId = $domain === 'talkehr' ? (string) (1010000 + ($i + 1) * 37) : ($domain === 'cch' ? (string) (2020000 + ($i + 1) * 41) : null);
        $created = Carbon::parse('2026-02-01')->addDays(($i * 7) % 280);
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '', $name));
        $package = Package::where('slug', $plan)->first();
        $providers = max(1, ($size * 2 + $i) % 13);

        $firstPractice = null;
        $users = [];

        for ($u = 0; $u < $size; $u++) {
            $first = self::FIRST[($nameNumber + $u * 3) % count(self::FIRST)];
            $last = self::LAST[($nameNumber * 2 + $u) % count(self::LAST)];
            $nameNumber++;

            $user = User::create([
                'name' => "{$first} {$last}",
                'email' => strtolower("{$first}.{$last}.{$i}{$u}@{$slug}.".self::DOMAIN),
                'password' => $this->password,
                'role' => UserRole::Client,
                'must_change_password' => false,
                'is_active' => ! ($u === $size - 1 && $size > 4 && $i % 5 === 0),
                'is_practice_admin' => $u === 0 || ($u === 1 && $size >= 5),
            ]);
            User::whereKey($user->id)->update(['created_at' => $created->copy()->addDays($u * 3), 'updated_at' => now()]);

            $attributes = [
                'user_id' => $user->id,
                'name' => $name,
                'specialty' => $specialty,
                'address' => ($i * 97 % 9000 + 1000).' '.['Maple Avenue', 'Park Boulevard', 'Lakeview Drive', 'Main Street'][$i % 4].", {$city}, {$state}",
                'billable_providers_count' => $providers,
                'source_system' => $partner ? $domain : null,
                'external_practice_id' => $externalId,
                'practice_type' => $providers > 3 ? 'Group' : 'Individual',
                'tax_id' => sprintf('%02d-%07d', 10 + $i, 1000000 + $i * 7919 % 9000000),
                'main_email' => "office@{$slug}.example",
                'phone' => sprintf('(%03d) 555-%04d', 200 + $i * 7 % 700, $i * 131 % 10000),
            ];

            if ($firstPractice !== null && ! $partner) {
                $attributes['account_id'] = $firstPractice->account_id;
            }

            $practice = Practice::create($attributes);
            $firstPractice ??= $practice;
            $users[] = $user;
        }

        $account = $firstPractice->account->fresh();
        $account->forceFill(['created_at' => $created, 'updated_at' => $created])->saveQuietly();

        $this->orderAndIntake($account, $users[0], $package, $partner, $externalId, $created, $providers, $intake, $i);

        if ($suspended) {
            $account->update(['status' => AccountStatus::Suspended, 'status_reason' => 'Failed payment', 'status_changed_at' => now()->subDays(12)]);
        }

        if ($size >= 4) {
            $this->officeManager($account, $users, $name);
        }
    }

    private function orderAndIntake(Account $account, User $buyer, Package $package, bool $partner, ?string $externalId, Carbon $created, int $providers, string $intake, int $i): void
    {
        $annual = $i % 2 === 0;
        $price = (float) ($package->priceForCycle($annual ? BillingCycle::Annual : BillingCycle::Monthly) ?? $package->annual_price ?? 0) * $providers;

        $order = Order::create([
            'user_id' => $buyer->id,
            'external_practice_id' => $externalId,
            'package_id' => $package->id,
            'status' => OrderStatus::Paid,
            'payment_status' => $partner ? PaymentStatus::ExternallyBilled : PaymentStatus::Paid,
            'billing_cycle' => $annual ? 'annual' : 'monthly',
            'amount_paid' => $partner ? 0 : $price,
            'original_price' => $price,
            'paid_at' => $created,
            'next_bill_date' => $created->copy()->addYear()->toDateString(),
        ]);
        Order::whereKey($order->id)->update(['created_at' => $created, 'updated_at' => $created]);

        // A practice that hasn't opened the intake has an order but no (started) submission.
        $status = match ($intake) {
            'approved' => IntakeSubmissionStatus::Approved,
            'review' => IntakeSubmissionStatus::Submitted,
            'sent_back' => IntakeSubmissionStatus::Rejected,
            'rejected' => IntakeSubmissionStatus::Submitted,
            'incomplete' => IntakeSubmissionStatus::Draft,
            default => IntakeSubmissionStatus::Pending,
        };
        $reviewedAt = in_array($intake, ['approved', 'sent_back'], true) ? now()->subDays(8 + $i % 20) : null;

        IntakeSubmission::create([
            'order_id' => $order->id,
            'status' => $status,
            'submitted_at' => in_array($intake, ['approved', 'review', 'sent_back', 'rejected'], true) ? $created->copy()->addDays(10) : null,
            'reviewed_at' => $reviewedAt,
            'wizard_screen' => $intake === 'incomplete' ? self::SCREENS[$i % count(self::SCREENS)] : null,
        ]);

        if ($intake === 'rejected') {
            $account->update(['intake_closed_at' => now()->subDays(5 + $i % 9)]);
        }

        $this->emails($account, $intake, $created, $reviewedAt, $i);
    }

    /** The invitation to each contact, and reminders for the intakes that stalled. */
    private function emails(Account $account, string $intake, Carbon $created, ?Carbon $reviewedAt, int $i): void
    {
        $contacts = $account->users()->where('is_practice_admin', true)->get();
        $contacts = $contacts->isNotEmpty() ? $contacts : $account->users()->get();
        $invited = now()->subDays(12 + ($i * 5) % 40);

        foreach ($contacts as $n => $contact) {
            $this->email($contact, $account, IntakeEmail::INVITATION, $invited->copy()->addDays($n));
        }

        if ($intake === 'sent_back' && $reviewedAt) {
            foreach ($contacts as $contact) {
                $this->email($contact, $account, IntakeEmail::SENT_BACK, $reviewedAt);
            }
        }

        if (in_array($intake, ['incomplete', 'sent_back'], true)) {
            $every = $intake === 'incomplete' ? 7 : 7;
            $age = $intake === 'sent_back' ? $reviewedAt->diffInDays(now()) : $invited->diffInDays(now());
            // Some are due today (last reminder a week ago or more), some paid up for a few more days.
            $lastDaysAgo = $i % 3 === 0 ? $every + ($i % 3) : ($i * 2) % $every;
            $count = max(0, (int) floor(($age - $lastDaysAgo) / $every));
            $start = $intake === 'sent_back' ? $reviewedAt->copy() : $invited->copy();

            for ($r = 1; $r <= $count; $r++) {
                $date = $start->copy()->addDays($r * $every);
                if ($date->isAfter(now()->subDays($lastDaysAgo))) {
                    break;
                }
                foreach ($contacts as $contact) {
                    $this->email($contact, $account, IntakeEmail::REMINDER, $date, $intake === 'incomplete' ? 'draft' : 'reo');
                }
            }
        }
    }

    private function email(User $user, Account $account, string $kind, Carbon $at, ?string $category = null): void
    {
        IntakeEmail::create([
            'user_id' => $user->id,
            'account_id' => $account->id,
            'kind' => $kind,
            'category' => $category,
            'sent_at' => $at,
            'subject' => $category ? 'Finish your practice intake for '.$account->name : null,
        ]);
    }

    /** An office manager and learners in the practice's LMS record. */
    private function officeManager(Account $account, array $users, string $name): void
    {
        $lms = LmsPractice::create([
            'source' => $account->source,
            'external_practice_id' => (string) $account->external_practice_id,
            'company_code' => 'DEMO-'.$account->pid,
            'name' => $name,
        ]);

        foreach ($users as $n => $user) {
            LmsMembership::create([
                'user_id' => $user->id,
                'lms_practice_id' => $lms->id,
                'role' => $n === 0 ? LmsRole::Admin : ($n === 2 ? LmsRole::OfficeManager : LmsRole::Provider),
                'joined_at' => now()->subDays(5 + $n),
            ]);
        }
    }
}
