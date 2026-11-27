<?php

declare(strict_types=1);

namespace BasilBook\Payway;

/**
 * One shop's ABA PayWay merchant. Passed in, never read from the environment: where the values
 * come from (a vault, a settings table, env) is the calling app's business. Never log it.
 * The PHP twin of `PaywayConfig` in `@bill-and-go/payway`, with the same keys.
 */
final class PaywayConfig
{
    /**
     * @param string                                     $merchantId The PayWay merchant ID ABA gave the shop (`merchant_id`).
     * @param string                                     $apiKey     The merchant's API key: what every request's `hash` is made with.
     * @param string|null                                $refundKey  ABA's RSA public key for refunds, as a PEM (or pasted in one line). Only refunds need it.
     * @param bool                                       $sandbox    ABA's sandbox: calls go to `PaywayClient::SANDBOX_URL`, paid with test money.
     * @param string|null                                $baseUrl    Another host than PayWay's own (a proxy, a test server). Wins over `sandbox`.
     * @param int                                        $timeoutMs  How long one call may take, in milliseconds (the default Guzzle client only).
     * @param (\Closure(): \DateTimeInterface)|null      $now        The clock: `req_time` and a QR's expiry read it. The system's unless given.
     * @param (\Closure(string): int)|null               $decimals   Minor units in a major unit, per money. Riel 0, dollars 2, anything else 2 unless given.
     * @param (\Closure(string, string): void)|null      $log        Told what happened (`info`, `warn` or `error`, then the words), without a secret in it.
     * @param string|null                                $payoutKey  ABA's RSA public key for payouts (the beneficiary calls and `payout`), as a PEM or pasted in one line. Only those need it.
     */
    public function __construct(
        public readonly string $merchantId,
        public readonly string $apiKey,
        public readonly ?string $refundKey = null,
        public readonly bool $sandbox = false,
        public readonly ?string $baseUrl = null,
        public readonly int $timeoutMs = 10_000,
        public readonly ?\Closure $now = null,
        public readonly ?\Closure $decimals = null,
        public readonly ?\Closure $log = null,
        public readonly ?string $payoutKey = null,
    ) {
    }

    /**
     * The same from an array with these keys: `merchantId`, `apiKey`, and optionally `refundKey`,
     * `sandbox`, `baseUrl`, `timeoutMs`, `now`, `decimals`, `log`, `payoutKey`.
     *
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        $closure = static fn (string $k): ?\Closure => isset($config[$k]) ? \Closure::fromCallable($config[$k]) : null;
        return new self(
            merchantId: (string) ($config['merchantId'] ?? ''),
            apiKey: (string) ($config['apiKey'] ?? ''),
            refundKey: isset($config['refundKey']) ? (string) $config['refundKey'] : null,
            sandbox: (bool) ($config['sandbox'] ?? false),
            baseUrl: isset($config['baseUrl']) && $config['baseUrl'] !== '' ? (string) $config['baseUrl'] : null,
            timeoutMs: (int) ($config['timeoutMs'] ?? 10_000),
            now: $closure('now'),
            decimals: $closure('decimals'),
            log: $closure('log'),
            payoutKey: isset($config['payoutKey']) ? (string) $config['payoutKey'] : null,
        );
    }

    /** Never print the key. */
    public function __debugInfo(): array
    {
        return ['merchantId' => $this->merchantId, 'sandbox' => $this->sandbox, 'baseUrl' => $this->baseUrl];
    }
}
