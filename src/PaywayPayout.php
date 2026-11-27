<?php

declare(strict_types=1);

namespace BasilBook\Payway;

/** A payout that PayWay made, with amounts in minor units (`PaywayPayout` in `@bill-and-go/payway`). */
final class PaywayPayout
{
    /**
     * @param string                       $tranId           Your `tran_id`.
     * @param string|null                  $transactionId    PayWay's `transaction_id`.
     * @param string|null                  $approval         PayWay's approval number (`apv`).
     * @param string|null                  $transactionDate  PayWay's `transaction_date`, as it writes it.
     * @param int|null                     $amount           The whole payout in minor units; null when PayWay's amount could not be read.
     * @param list<PaywayPaidBeneficiary>  $beneficiaries
     */
    public function __construct(
        public readonly string $tranId,
        public readonly ?string $transactionId,
        public readonly ?string $externalReference,
        public readonly ?string $approval,
        public readonly ?string $transactionDate,
        public readonly ?int $amount,
        public readonly string $currency,
        public readonly array $beneficiaries,
        public readonly ?string $traceId,
    ) {
    }
}
