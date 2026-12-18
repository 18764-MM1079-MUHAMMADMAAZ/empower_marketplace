<?php

namespace Tests\Feature;

use App\Models\Package;
use Database\Seeders\PackageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PackageFeaturesTest extends TestCase
{
    use RefreshDatabase;

    /** What the pricing page advertises for a tier: its own services plus every lower tier's ("Includes Essential, plus"). */
    private function advertised(string $slug): array
    {
        $items = [];

        foreach (config('package_features') as $tier => $group) {
            $items = [...$items, ...$group['provides']['items']];

            if ($tier === 'essential' && $slug === 'essential') {
                $items = [...$items, ...$group['second']['items']];
            }

            if ($tier === $slug) {
                break;
            }
        }

        return collect($items)->map(fn ($i) => trim(preg_replace('/[\x{2020}\x{2021}]/u', '', $i)))->unique()->values()->all();
    }

    /** The stored lists (admin package form, seeder) must not drift from what the pricing page advertises. */
    public function test_the_seeded_feature_lists_match_the_services_the_pricing_page_advertises(): void
    {
        $this->seed(PackageSeeder::class);

        foreach (['essential', 'professional', 'advanced', 'complete'] as $slug) {
            $package = Package::firstWhere('slug', $slug);
            $this->assertSame($this->advertised($slug), $package->features, "{$slug} features drifted from config/package_features.php");
        }
    }

    public function test_the_migration_rewrites_the_stored_lists_of_existing_packages(): void
    {
        $this->seed(PackageSeeder::class);
        Package::where('slug', 'professional')->update(['features' => ['Manuals & Manual Updates', 'Safety Review']]);

        (include database_path('migrations/2026_12_18_120000_update_package_features_to_match_pricing.php'))->up();

        $professional = Package::firstWhere('slug', 'professional');
        $this->assertSame($this->advertised('professional'), $professional->features);
        $this->assertNotContains('Safety Review', $professional->features);
    }
}
