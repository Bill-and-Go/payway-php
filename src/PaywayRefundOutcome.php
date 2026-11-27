<?php

declare(strict_types=1);

namespace BasilBook\Payway;

/**
 * What PayWay's refund API answered (`PaywayRefundOutcome` in `@bill-and-go/payway`):
 * - `refunded`: `status.code` "00"; the money is on its way back to the payer.
 * - `refused`: a clear no, with PayWay's code and words for a person. Not worth trying again.
 * - `no_answer`: nothing, a 5xx, or "try again" (`PTL168`, two refunds at once): try again later.
 */
final class PaywayRefundOutcome
{
    public const REFUNDED = 'refunded';
    public const REFUSED = 'refused';
    public const NO_ANSWER = 'no_answer';

    /**
     * @param self::REFUNDED|self::REFUSED|self::NO_ANSWER $kind
     * @param string|null                                  $code  PayWay's code, when refused.
     * @param string|null                                  $words In words for a person, when refused.
     */
    private function __construct(
        public readonly string $kind,
        public readonly ?string $code = null,
        public readonly ?string $words = null,
    ) {
    }

    public static function refunded(): self
    {
        return new self(self::REFUNDED);
    }

    public static function refused(string $code, string $words): self
    {
        return new self(self::REFUSED, $code, $words);
    }

    public static function noAnswer(): self
    {
        return new self(self::NO_ANSWER);
    }
}
