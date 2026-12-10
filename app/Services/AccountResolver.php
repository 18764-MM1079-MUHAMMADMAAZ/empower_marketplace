<?php

namespace App\Services;

use App\Models\Account;
use App\Models\LmsPractice;
use App\Models\Practice;
use Illuminate\Database\QueryException;

/**
 * Puts every practice row in its account. A talkEHR / CareCloud practice joins the account for its
 * partner practice id (so all its staff end up together); a Marketplace practice is its own account.
 * Runs whenever a practice is saved (see Practice::booted) and for old rows (accounts:backfill).
 */
class AccountResolver
{
    /** The Marketplace practice IDs run from this number up (partners keep their own ids). */
    public const MARKETPLACE_FIRST_PID = 3030001;

    /** @return array{0: string, 1: string} the account's source and external practice id */
    public function keyFor(Practice $practice): array
    {
        $partner = in_array($practice->source_system, [LmsPractice::SOURCE_TALKEHR, LmsPractice::SOURCE_CARECLOUD], true)
            && filled($practice->external_practice_id);

        return $partner
            ? [$practice->source_system, (string) $practice->external_practice_id]
            : [LmsPractice::SOURCE_MARKETPLACE, (string) $practice->id];
    }

    /** Finds or makes the practice's account, points the practice at it and keeps the name current. */
    public function sync(Practice $practice): Account
    {
        [$source, $externalId] = $this->keyFor($practice);

        $account = $practice->account_id ? Account::find($practice->account_id) : null;

        // A Marketplace account can hold several people (an admin adds them from the account page), so a
        // Marketplace practice already in a Marketplace account stays there. Partner practices always
        // follow their partner practice id.
        $staysPut = $account && $source === LmsPractice::SOURCE_MARKETPLACE && $account->source === LmsPractice::SOURCE_MARKETPLACE;

        if (! $staysPut && (! $account || $account->source !== $source || (string) $account->external_practice_id !== $externalId)) {
            $account = $this->findOrCreate($source, $externalId, $practice);
            $practice->forceFill(['account_id' => $account->id])->saveQuietly();
        }

        $this->syncName($account, $practice);

        return $account;
    }

    private function findOrCreate(string $source, string $externalId, Practice $practice): Account
    {
        $existing = Account::where('source', $source)->where('external_practice_id', $externalId)->first();

        if ($existing) {
            return $existing;
        }

        // Two requests can pick the same number; the unique index decides and the loser tries again.
        for ($attempt = 0; ; $attempt++) {
            try {
                return Account::create([
                    'pid' => $this->nextPid($source, $externalId),
                    'source' => $source,
                    'external_practice_id' => $externalId,
                    'name' => $this->nameOf($practice),
                ]);
            } catch (QueryException $e) {
                $existing = Account::where('source', $source)->where('external_practice_id', $externalId)->first();

                if ($existing) {
                    return $existing;
                }

                if ($attempt >= 3) {
                    throw $e;
                }
            }
        }
    }

    /** The partner's own practice id, or the next free 303xxxx number for a Marketplace practice. */
    private function nextPid(string $source, string $externalId): string
    {
        if ($source !== LmsPractice::SOURCE_MARKETPLACE) {
            // Two partners could use the same number: the second one gets its source in front.
            return Account::where('pid', $externalId)->exists() ? "{$source}-{$externalId}" : $externalId;
        }

        $highest = Account::where('source', LmsPractice::SOURCE_MARKETPLACE)->pluck('pid')
            ->filter(fn ($pid) => ctype_digit((string) $pid))->map(fn ($pid) => (int) $pid)->max();

        return (string) max(self::MARKETPLACE_FIRST_PID, ($highest ?? 0) + 1);
    }

    private function nameOf(Practice $practice): string
    {
        return (string) (filled($practice->legal_practice_name) ? $practice->legal_practice_name : $practice->name);
    }

    /**
     * An account takes the name of its oldest practice row, so a colleague's later sign-in or a
     * newly added user doesn't rename it.
     */
    private function syncName(Account $account, Practice $practice): void
    {
        $name = $this->nameOf($practice);

        if ($name === '' || $account->name === $name) {
            return;
        }

        if ($account->name !== '' && (int) $account->practices()->min('id') !== $practice->id) {
            return;
        }

        $account->forceFill(['name' => $name])->saveQuietly();
    }
}
