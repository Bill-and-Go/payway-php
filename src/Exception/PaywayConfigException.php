<?php

declare(strict_types=1);

namespace BasilBook\Payway\Exception;

/**
 * The client cannot do this as configured: no refund key (or one that is not an RSA public key)
 * for a refund, or — PHP only — no HTTP client. Nothing was sent. `PaywayConfigError` in the TypeScript.
 */
final class PaywayConfigException extends PaywayException
{
}
