<?php

declare(strict_types=1);

namespace BasilBook\Payway\Exception;

/**
 * What PayWay would refuse, caught before anything is sent. `problem`: `currency` (PayWay's QR
 * takes riel and US dollars only) or `format` (a QR is asked as 'string' or 'image').
 * `PaywayInputError` in the TypeScript.
 */
final class PaywayInputException extends PaywayException
{
    /** @param 'currency'|'format' $problem */
    public function __construct(public readonly string $problem, string $message)
    {
        parent::__construct($message);
    }
}
