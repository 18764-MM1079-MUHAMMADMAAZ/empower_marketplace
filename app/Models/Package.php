<?php

namespace App\Models;

use App\Enums\BillingCycle;
use App\Enums\PackageTier;
use Database\Factories\PackageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'slug', 'name', 'tagline', 'monthly_price', 'annual_price', 'billing_type',
    'description', 'features', 'included_document_types', 'is_active', 'sort_order',
])]
class Package extends Model
{
    /** @use HasFactory<PackageFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'monthly_price' => 'decimal:2',
            'annual_price' => 'decimal:2',
            'features' => 'array',
            'included_document_types' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function tier(): PackageTier
    {
        return PackageTier::from($this->slug);
    }

    public function isCustomQuote(): bool
    {
        return $this->tier()->isCustomQuote();
    }

    public function allowsQuestionnaireDownload(): bool
    {
        return $this->tier()->allowsQuestionnaireDownload();
    }

    public function includesWorkflowQuestionnaire(): bool
    {
        return $this->tier()->includesWorkflowQuestionnaire();
    }

    public function includesLmsAccess(): bool
    {
        return $this->tier()->includesLmsAccess();
    }

    public function includesAdvancedDocumentCategories(): bool
    {
        return $this->tier()->includesAdvancedDocumentCategories();
    }

    /** Null for Monthly means this package has no monthly price set — see hasMonthlyPricing(). */
    public function priceForCycle(BillingCycle $cycle): ?float
    {
        return $cycle === BillingCycle::Monthly
            ? ($this->monthly_price !== null ? (float) $this->monthly_price : null)
            : (float) $this->annual_price;
    }

    /**
     * The services this package includes, for My Account › Plan: what the pricing page advertises for this tier and
     * every tier below it ("Includes Essential, plus"), footnote marks removed. Essential also lists the documents
     * the practice supplies, which it reviews. A package that isn't one of the standard tiers keeps its own list.
     *
     * @return array<int, string>
     */
    public function includedServices(): array
    {
        $groups = config('package_features');
        $mark = fn (string $item) => trim(preg_replace('/[\x{00B9}\x{00B2}\x{00B3}\x{2070}-\x{2079}\x{2020}\x{2021}]/u', '', $item));

        if (! isset($groups[$this->slug])) {
            return collect($this->features ?? [])->map($mark)->filter()->unique()->values()->all();
        }

        $items = [];

        foreach (array_keys($groups) as $tier) {
            $items = [...$items, ...$groups[$tier]['provides']['items']];

            if ($tier === 'essential' && $this->slug === 'essential') {
                $items = [...$items, ...($groups[$tier]['second']['items'] ?? [])];
            }

            if ($tier === $this->slug) {
                break;
            }
        }

        return collect($items)->map($mark)->filter()->unique()->values()->all();
    }

    public function hasMonthlyPricing(): bool
    {
        return $this->monthly_price !== null;
    }
}
