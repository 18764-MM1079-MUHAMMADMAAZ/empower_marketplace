<?php

namespace Tests\Feature;

use App\Models\GeneratedDocument;
use App\Models\Order;
use App\Models\OshaLocation;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaleDocumentDetectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_editing_a_locked_practice_marks_its_documents_stale(): void
    {
        $user = User::factory()->create();
        $practice = Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id]);
        $document = GeneratedDocument::factory()->completed()->create(['order_id' => $order->id]);

        $practice->update(['address' => '999 New Address Ave']);

        $this->assertTrue($document->fresh()->is_stale);
        $this->assertSame('practice_profile_updated', $document->fresh()->stale_reason);
    }

    public function test_only_generated_ai_documents_go_outdated_not_pending_or_manual_ones(): void
    {
        $user = User::factory()->create();
        $practice = Practice::factory()->locked()->create(['user_id' => $user->id]);
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => Package::factory()->create()->id]);
        $generated = GeneratedDocument::factory()->completed()->create(['order_id' => $order->id, 'document_type' => 'hipaa_privacy_policy']);
        $notGenerated = GeneratedDocument::factory()->create([
            'order_id' => $order->id, 'document_type' => 'hipaa_security_manual',
            'status' => 'pending', 'pdf_storage_path' => null, 'docx_storage_path' => null,
        ]);
        $manual = GeneratedDocument::factory()->completed()->create(['order_id' => $order->id, 'document_type' => 'security_risk_assessment']);

        $practice->update(['address' => '999 New Address Ave']);

        $this->assertTrue($generated->fresh()->is_stale);
        $this->assertFalse($notGenerated->fresh()->is_stale);
        $this->assertFalse($manual->fresh()->is_stale);
    }

    public function test_editing_an_unlocked_practice_does_not_mark_documents_stale(): void
    {
        $user = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $user->id, 'is_profile_locked' => false]);
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id]);
        $document = GeneratedDocument::factory()->completed()->create(['order_id' => $order->id]);

        $practice->update(['address' => '999 New Address Ave']);

        $this->assertFalse($document->fresh()->is_stale);
    }

    public function test_editing_unrelated_practice_field_does_not_mark_documents_stale(): void
    {
        $user = User::factory()->create();
        $practice = Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id]);
        $document = GeneratedDocument::factory()->completed()->create(['order_id' => $order->id]);

        $practice->update(['locked_at' => now()]);

        $this->assertFalse($document->fresh()->is_stale);
    }

    public function test_a_provider_count_change_does_not_mark_documents_stale(): void
    {
        // No template prints it, and it changes without any edit (talkEHR sign-in, checkout).
        $user = User::factory()->create();
        $practice = Practice::factory()->locked()->create(['user_id' => $user->id, 'billable_providers_count' => 5]);
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id]);
        $document = GeneratedDocument::factory()->completed()->create(['order_id' => $order->id]);

        $practice->update(['billable_providers_count' => 3]);

        $this->assertFalse($document->fresh()->is_stale);
        $this->assertSame(3, $practice->fresh()->billable_providers_count, 'The count itself still updates.');
    }

    public function test_name_logo_and_specialty_changes_still_mark_documents_stale(): void
    {
        $package = Package::factory()->create();

        foreach (['name' => 'Renamed Practice', 'logo_path' => 'logos/new.png', 'specialty' => 'Specialty Changed For Test'] as $field => $value) {
            $user = User::factory()->create();
            $practice = Practice::factory()->locked()->create(['user_id' => $user->id]);
            $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id]);
            $document = GeneratedDocument::factory()->completed()->create(['order_id' => $order->id]);

            $practice->update([$field => $value]);

            $this->assertTrue($document->fresh()->is_stale, $field);
        }
    }

    public function test_editing_an_osha_location_marks_its_document_stale(): void
    {
        $user = User::factory()->create();
        $practice = Practice::factory()->locked()->create(['user_id' => $user->id]);
        $location = OshaLocation::factory()->create(['practice_id' => $practice->id]);
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id]);
        $document = GeneratedDocument::factory()->completed()->create([
            'order_id' => $order->id,
            'osha_location_id' => $location->id,
        ]);

        $location->update(['waste_hauler' => 'New Hauler Co']);

        $this->assertTrue($document->fresh()->is_stale);
        $this->assertSame('osha_location_updated', $document->fresh()->stale_reason);
    }
}
