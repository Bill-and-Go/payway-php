<?php

declare(strict_types=1);

namespace BasilBook\Payway;

/** A whitelisted beneficiary, as PayWay's whitelist calls answer it (`PaywayBeneficiary` in `@bill-and-go/payway`). */
final class PaywayBeneficiary
{
    /**
     * @param string|null                $name      The outlet's name for a MID, the account holder's for an account.
     * @param string|null                $type      `Merchant` for a MID, `ABA Account` for an account, as PayWay says.
     * @param 'active'|'inactive'|null   $status
     * @param string|null                $createdAt When it was added, as PayWay writes it.
     * @param array<string, mixed>       $data      The whole `data` PayWay sent, for what this does not read.
     */
    public function __construct(
        public readonly string $payee,
        public readonly ?string $name,
        public readonly ?string $currency,
        public readonly ?string $type,
        public readonly ?string $status,
        public readonly ?string $createdAt,
        public readonly array $data,
    ) {
    }
}
