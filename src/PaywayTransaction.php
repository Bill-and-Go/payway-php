<?php

declare(strict_types=1);

namespace BasilBook\Payway;

/**
 * check-transaction-2's answer, read: the status, PayWay's code for it, and what has been
 * refunded (`PaywayTransaction` in `@bill-and-go/payway`).
 */
final class PaywayTransaction
{
    /**
     * @param 'pending'|'paid'|'failed' $status            Paid, failed, or not yet.
     * @param int|float|null            $paymentStatusCode PayWay's `payment_status_code`: 0 paid, 3 or 7 failed, 4 refunded, others pending.
     * @param string|null               $paymentStatus     PayWay's `payment_status` words when it sent them (`APPROVED`, `REFUNDED`…).
     * @param int|null                  $refunded          What PayWay has given back so far, in minor units of the currency asked; null when not asked or not read.
     * @param array<string, mixed>      $data              The whole `data` PayWay sent, for what this does not read.
     */
    public function __construct(
        public readonly string $status,
        public readonly int|float|null $paymentStatusCode,
        public readonly ?string $paymentStatus,
        public readonly ?int $refunded,
        public readonly array $data,
    ) {
    }
}
