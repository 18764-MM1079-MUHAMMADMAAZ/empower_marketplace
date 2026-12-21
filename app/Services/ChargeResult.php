<?php

namespace App\Services;

/** Normalizes the Clover/MTBC charge API's several response shapes into one simple result. */
class ChargeResult
{
    /** Shown to a client when we can't tell whether their card was charged. */
    public const UNKNOWN_MESSAGE = "We couldn't confirm whether your card was charged. Please don't try again: our team has been told and will check and contact you.";

    public function __construct(
        public readonly bool $success,
        public readonly ?string $transactionId = null,
        public readonly ?string $declineMessage = null,
        /** The request reached the processor but no answer came back: the card may have been charged. */
        public readonly bool $outcomeUnknown = false,
    ) {}

    /**
     * 502 and 504 come from a proxy in front of the processor after the request was passed on: the
     * charge may have gone through even though no answer reached us. (503 means it was not taken.)
     */
    public static function unknownForStatus(int $httpStatus): ?self
    {
        return in_array($httpStatus, [502, 504], true)
            ? new self(success: false, declineMessage: self::UNKNOWN_MESSAGE, outcomeUnknown: true)
            : null;
    }

    /**
     * The result for a charge request that threw. $posted says whether the charge itself had been
     * sent (as opposed to failing earlier, e.g. while fetching a service token). A request that was
     * sent and then timed out waiting for the reply is "outcome unknown", never "declined".
     */
    public static function fromSendFailure(\Throwable $e, bool $posted): self
    {
        // cURL 28 = timed out, 52 = empty reply, 56 = connection dropped while receiving. A timeout
        // while still connecting or resolving the host means nothing was sent.
        $message = $e->getMessage();

        if ($posted && preg_match('/cURL error (28|52|56)\b/i', $message) === 1
            && preg_match('/(Connection|Resolving) timed out|Failed to connect|Could not resolve/i', $message) !== 1) {
            return new self(success: false, declineMessage: self::UNKNOWN_MESSAGE, outcomeUnknown: true);
        }

        return new self(success: false, declineMessage: 'Could not reach the payment processor. Please try again.');
    }
}
