<?php

namespace Tests\Feature;

use App\Models\LmsPractice;
use App\Models\User;
use App\Services\MoodleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Concerns\FakesLms;
use Tests\TestCase;

/**
 * Gap 8 in lms-enrollment-plan.md: the Moodle account is found by the IDs the two systems keep for
 * each other (saved Moodle id, cross-checked against its ID number), then ID number, username, and
 * email only for accounts made before single sign-on. Never a guess, never a duplicate.
 */
class MoodleAccountLookupTest extends TestCase
{
    use FakesLms, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.moodle.token' => 'test-token', 'services.moodle.base_url' => 'https://lms.test']);
    }

    /** @param  array<string, array<int, array<string, mixed>>>  $byField  Moodle users returned per lookup field */
    private function moodleHas(array $byField): void
    {
        $this->fakeLms($byField);
    }

    private function lookups(): array
    {
        return Http::recorded(fn ($request) => $request['wsfunction'] === 'core_user_get_users_by_field')
            ->map(fn ($pair) => $pair[0]['field'])->values()->all();
    }

    public function test_the_saved_moodle_id_is_used_when_its_id_number_confirms_it(): void
    {
        $user = User::factory()->create(['moodle_user_id' => 900]);
        $this->moodleHas(['id' => [['id' => 900, 'idnumber' => (string) $user->id]]]);

        $this->assertSame(['id' => 900, 'warning' => null], (new MoodleClient)->findLinkedUser($user));
        $this->assertSame(['id'], $this->lookups());
    }

    public function test_a_saved_id_whose_id_number_belongs_to_someone_else_is_not_used(): void
    {
        $user = User::factory()->create(['moodle_user_id' => 900]);
        $this->moodleHas([
            'id' => [['id' => 900, 'idnumber' => '777']],
            'idnumber' => [['id' => 42, 'idnumber' => (string) $user->id]],
        ]);

        $found = (new MoodleClient)->findLinkedUser($user);

        $this->assertSame(42, $found['id']);
        $this->assertStringContainsString('has ID number 777', $found['warning']);
    }

    public function test_a_saved_id_that_no_longer_exists_falls_back_to_the_id_number(): void
    {
        $user = User::factory()->create(['moodle_user_id' => 900]);
        $this->moodleHas(['idnumber' => [['id' => 42, 'idnumber' => (string) $user->id]]]);

        $found = (new MoodleClient)->findLinkedUser($user);

        $this->assertSame(42, $found['id']);
        $this->assertStringContainsString('no longer exists', $found['warning']);
    }

    public function test_a_saved_id_moodle_answers_invalid_user_for_counts_as_deleted(): void
    {
        $user = User::factory()->create(['moodle_user_id' => 900]);
        Http::fake(fn ($request) => Http::response(match (true) {
            $request['wsfunction'] === 'core_user_get_users_by_field' && $request['field'] === 'id' => ['exception' => 'moodle_exception', 'errorcode' => 'invaliduser', 'message' => 'Invalid user'],
            $request['wsfunction'] === 'core_user_get_users_by_field' && $request['field'] === 'idnumber' => [['id' => 42, 'idnumber' => (string) $user->id]],
            default => [],
        }));

        $found = (new MoodleClient)->findLinkedUser($user);

        $this->assertSame(42, $found['id']);
        $this->assertStringContainsString('no longer exists', $found['warning']);
    }

    public function test_without_a_saved_id_the_id_number_is_checked_first(): void
    {
        $user = User::factory()->create();
        $this->moodleHas(['idnumber' => [['id' => 42, 'idnumber' => (string) $user->id]]]);

        $this->assertSame(42, (new MoodleClient)->findLinkedUser($user)['id']);
        $this->assertSame(['idnumber'], $this->lookups());
    }

    public function test_two_moodle_users_with_the_same_id_number_stop_provisioning(): void
    {
        $user = User::factory()->create();
        $this->moodleHas(['idnumber' => [['id' => 42], ['id' => 43]]]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('2 Moodle users have ID number '.$user->id.' (Moodle users #42, #43)');

        (new MoodleClient)->findLinkedUser($user);
    }

    public function test_an_account_the_sign_in_plugin_created_is_found_by_username_and_linked(): void
    {
        $user = User::factory()->create(['name' => 'Jane Provider']);
        $this->moodleHas(['username' => [['id' => 61, 'idnumber' => '']]]);

        $this->runJoin($this->membershipFor($user));

        $this->assertSame(['idnumber', 'username'], $this->lookups());
        Http::assertNotSent(fn ($request) => $request['wsfunction'] === 'core_user_create_users');
        // Linked and updated: ID number written, plus the latest email and name.
        Http::assertSent(fn ($request) => $request['wsfunction'] === 'core_user_update_users'
            && $request['users'][0]['id'] === 61
            && $request['users'][0]['idnumber'] === (string) $user->id
            && $request['users'][0]['firstname'] === 'Jane');
        $this->assertSame(61, $user->fresh()->moodle_user_id);
    }

    public function test_an_email_match_that_belongs_to_another_marketplace_user_is_never_taken_over(): void
    {
        $user = User::factory()->create(['email' => 'shared@practice.com']);
        $other = User::factory()->create();
        $this->moodleHas(['email' => [['id' => 70, 'idnumber' => (string) $other->id]]]);

        try {
            $this->runJoin($this->membershipFor($user));
            $this->fail('Expected provisioning to stop.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('belongs to Marketplace user '.$other->id, $e->getMessage());
        }

        Http::assertNotSent(fn ($request) => in_array($request['wsfunction'], ['core_user_create_users', 'core_user_update_users'], true));
    }

    public function test_an_email_match_whose_id_number_names_a_user_that_does_not_exist_here_is_relinked(): void
    {
        $user = User::factory()->create(['email' => 'same.person@practice.com']);
        $this->moodleHas(['email' => [['id' => 1463, 'idnumber' => '60']]]);

        $this->runJoin($this->membershipFor($user));

        Http::assertNotSent(fn ($request) => $request['wsfunction'] === 'core_user_create_users');
        Http::assertSent(fn ($request) => $request['wsfunction'] === 'core_user_update_users'
            && $request['users'][0]['id'] === 1463
            && $request['users'][0]['idnumber'] === (string) $user->id);
        $this->assertSame(1463, $user->fresh()->moodle_user_id);
    }

    public function test_a_new_company_id_that_belongs_to_another_practice_stops_with_a_readable_message(): void
    {
        $taken = LmsPractice::create(['source' => 'marketplace', 'external_practice_id' => '53', 'company_code' => 'MP-53', 'name' => 'CareCloud Test', 'moodle_company_id' => 28]);
        $cdr = LmsPractice::create(['source' => 'cch', 'external_practice_id' => 'u-1', 'company_code' => 'CC-u-1', 'name' => 'CDR Health']);
        Http::fake([
            '*' => fn ($request) => Http::response(match ($request['wsfunction']) {
                'block_iomad_company_admin_get_companies' => ['companies' => []],
                'block_iomad_company_admin_create_companies' => [['id' => 28]],
                default => [],
            }),
        ]);

        try {
            (new MoodleClient)->ensureCompany($cdr);
            $this->fail('Expected setup to stop.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('company #28 for CDR Health (CC-u-1) is already linked to CareCloud Test (MP-53)', $e->getMessage());
        }

        $this->assertNull($cdr->fresh()->moodle_company_id);
    }

    public function test_the_company_that_really_carries_the_code_wins_over_the_create_reply(): void
    {
        LmsPractice::create(['source' => 'marketplace', 'external_practice_id' => '53', 'company_code' => 'MP-53', 'name' => 'CareCloud Test', 'moodle_company_id' => 28]);
        $cdr = LmsPractice::create(['source' => 'cch', 'external_practice_id' => 'u-1', 'company_code' => 'CC-u-1', 'name' => 'CDR Health']);
        $created = false;
        Http::fake([
            '*' => function ($request) use (&$created) {
                if ($request['wsfunction'] === 'block_iomad_company_admin_create_companies') {
                    $created = true;

                    return Http::response([['id' => 28]]);
                }

                return Http::response($request['wsfunction'] === 'block_iomad_company_admin_get_companies' && $created
                    ? ['companies' => [['id' => 31, 'code' => 'CC-u-1']]]
                    : ['companies' => []]);
            },
        ]);

        $this->assertSame(31, (new MoodleClient)->ensureCompany($cdr));
        $this->assertSame(31, $cdr->fresh()->moodle_company_id);
    }

    public function test_when_moodle_hides_the_id_number_the_saved_id_is_still_used(): void
    {
        $user = User::factory()->create(['moodle_user_id' => 900]);
        $this->moodleHas(['id' => [['id' => 900]]]);

        $this->assertSame(900, (new MoodleClient)->findLinkedUser($user)['id']);
    }

    public function test_provisioning_records_a_warning_when_the_saved_id_was_wrong(): void
    {
        $user = User::factory()->create(['moodle_user_id' => 900]);
        $this->moodleHas(['idnumber' => [['id' => 42, 'idnumber' => (string) $user->id]]]);

        $this->runJoin($this->membershipFor($user));

        $this->assertDatabaseHas('activity_logs', ['event_type' => 'lms.link_warning', 'user_id' => $user->id]);
        $this->assertSame(42, $user->fresh()->moodle_user_id);
    }
}
