<?php

declare(strict_types=1);

namespace BasilBook\Payway;

/** A beneficiary of a payout that was paid, as PayWay reports it (`PaywayPaidBeneficiary` in `@bill-and-go/payway`). */
final class PaywayPaidBeneficiary
{
    /**
     * @param int|null $amount Minor units, when PayWay's amount could be read; null otherwise.
     */
    public function __construct(
        public readonly ?string $payoutId,
        public readonly string $payee,
        public readonly ?string $name,
        public readonly ?int $amount,
        public readonly ?string $currency,
    ) {
    }
}
