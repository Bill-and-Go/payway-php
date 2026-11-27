<?php

declare(strict_types=1);

namespace BasilBook\Payway;

/**
 * Whether the refund details work (`PaywayClient::checkRefundDetails`): PayWay read a probe refund
 * through to "not found" — or why not (`PaywayRefundCheck` in `@bill-and-go/payway`).
 */
final class PaywayRefundCheck
{
    /**
     * @param bool        $ok      The API key and the refund key both work.
     * @param string|null $problem When not: `refund_key_bad`, `no_answer`, `refused_key`, `refused_merchant`, `not_set_up` or `refused`.
     * @param string|null $code    PayWay's code, when it gave one.
     */
    private function __construct(
        public readonly bool $ok,
        public readonly ?string $problem = null,
        public readonly ?string $code = null,
    ) {
    }

    public static function ok(): self
    {
        return new self(true);
    }

    public static function failed(string $problem, ?string $code): self
    {
        return new self(false, $problem, $code);
    }
}
