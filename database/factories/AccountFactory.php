<?php

namespace Database\Factories;

use App\Enums\AccountStatus;
use App\Models\Account;
use App\Models\LmsPractice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Account>
 */
class AccountFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->unique()->numerify('303####');

        return [
            'pid' => $number,
            'source' => LmsPractice::SOURCE_MARKETPLACE,
            'external_practice_id' => $number,
            'name' => fake()->company().' Medical Practice',
            'status' => AccountStatus::Active,
        ];
    }

    public function talkehr(): static
    {
        return $this->partner(LmsPractice::SOURCE_TALKEHR, '101');
    }

    public function carecloud(): static
    {
        return $this->partner(LmsPractice::SOURCE_CARECLOUD, '202');
    }

    private function partner(string $source, string $prefix): static
    {
        return $this->state(function () use ($source, $prefix) {
            $id = $prefix.fake()->unique()->numerify('####');

            return ['source' => $source, 'pid' => $id, 'external_practice_id' => $id];
        });
    }

    public function suspended(): static
    {
        return $this->state(['status' => AccountStatus::Suspended]);
    }

    public function inactive(): static
    {
        return $this->state(['status' => AccountStatus::Inactive]);
    }
}
