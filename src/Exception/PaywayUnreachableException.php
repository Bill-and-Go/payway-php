<?php

declare(strict_types=1);

namespace BasilBook\Payway\Exception;

/**
 * PayWay did not answer, or answered with something that is not JSON (`status`: its HTTP status,
 * when there was one). `PaywayUnreachableError` in the TypeScript.
 */
final class PaywayUnreachableException extends PaywayException
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
