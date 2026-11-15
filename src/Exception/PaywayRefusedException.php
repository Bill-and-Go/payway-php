<?php

declare(strict_types=1);

namespace BasilBook\Payway\Exception;

/**
 * PayWay answered, and said no. `paywayCode` is PayWay's own status code ("1", "12", "PTL02"…), or
 * empty when it answered with none (`getCode()` gives it too); `paywayMessage` is PayWay's words
 * when it gave some. `PaywayRefusedError` in the TypeScript, where the code is `code`: PHP's own
 * `Exception` already has a `code`.
 */
final class PaywayRefusedException extends PaywayException
{
    public function __construct(public readonly string $paywayCode, public readonly ?string $paywayMessage, string $message)
    {
        parent::__construct($message);
        $this->code = $paywayCode;
    }
}
