<?php

declare(strict_types=1);

namespace BasilBook\Payway\Exception;

/**
 * What PayWay would refuse, caught before anything is sent. `problem`: `currency` (PayWay's QR and
 * payouts take riel and US dollars only), `format` (a QR is asked as 'string' or 'image'), `payee`
 * (an account or merchant ID that is not digits), `amount` (under PayWay's minimum, not a whole
 * number of minor units, or a split that does not add up), `beneficiaries` (none, or more than ten,
 * or a split too long for PayWay), `status` (not 'active' or 'inactive') or `tranId` (a payout's over 20 characters).
 * `PaywayInputError` in the TypeScript.
 */
final class PaywayInputException extends PaywayException
{
    /** @param 'currency'|'format'|'payee'|'amount'|'beneficiaries'|'status'|'tranId' $problem */
    public function __construct(public readonly string $problem, string $message)
    {
        parent::__construct($message);
    }
}
