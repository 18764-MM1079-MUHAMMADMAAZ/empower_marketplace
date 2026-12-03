<?php

namespace App\Services;

/** The outcome of saving a card at Clover (CloverPayAPI save-card): the customer to charge later. */
final class SavedCardResult
{
    public function __construct(
        public readonly bool $success,
        public readonly ?string $customerId = null,
        public readonly ?string $cardId = null,
        public readonly ?string $declineMessage = null,
    ) {}
}
