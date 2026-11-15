<?php

declare(strict_types=1);

namespace BasilBook\Payway;

use BasilBook\Khqr\Currency;
use BasilBook\Khqr\Khqr;
use BasilBook\Payway\Exception\PaywayConfigException;
use BasilBook\Payway\Exception\PaywayInputException;
use BasilBook\Payway\Exception\PaywayRefusedException;
use BasilBook\Payway\Exception\PaywayUnreachableException;
use BasilBook\Payway\Internal\Json;
use BasilBook\Payway\Internal\Transport;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * One shop's ABA PayWay merchant: a KHQR for an amount (`generateQr`), whether it was paid
 * (`checkQr`, `checkTransaction`), refunds (`refund`, `refundedSoFar`, `checkRefundDetails`), and
 * the signing PayWay checks. Every amount in and out is integer minor units with its currency;
 * PayWay is sent major units (4.5), as it documents.
 *
 * The PHP twin of `PaywayClient` in `@basilbook/payway`: the same calls, the same requests, the
 * same readings of PayWay's answers. Its package functions are the static methods here, the
 * package word dropped (`paywayHash` is `PaywayClient::hash`).
 */
final class PaywayClient
{
    /** ABA PayWay's production and sandbox hosts. */
    public const URL = 'https://checkout.payway.com.kh';
    public const SANDBOX_URL = 'https://checkout-sandbox.payway.com.kh';

    /** The monies PayWay's QR takes. */
    public const CURRENCIES = ['KHR', 'USD'];

    /** PayWay's paths, as ABA documents them. Refund confirmed against ABA's sandbox on 2026-11-12: path, body, hash, RSA. */
    public const PATHS = [
        'generateQr' => '/api/payment-gateway/v1/payments/generate-qr',
        'checkTransaction' => '/api/payment-gateway/v1/payments/check-transaction-2',
        'refund' => '/api/merchant-portal/merchant-access/online-transaction/refund',
    ];

    /**
     * PayWay's refund codes, in words for a person who refunds by hand; PayWay's own message
     * otherwise. From ABA's documentation; PTL36 seen on the sandbox.
     */
    public const REFUND_WORDS = [
        'PTL02' => 'PayWay refused the API key (invalid hash).',
        'PTL36' => 'PayWay does not know this transaction.',
        'PTL37' => 'The refund is more than the payment.',
        'PTL57' => 'PayWay could not refund it.',
        'PTL58' => 'PayWay could not refund it.',
        'PTL62' => 'PayWay did not take the refund key for this merchant.',
        'PTL63' => 'Refunds are not set up for this PayWay merchant. Ask ABA.',
        'PTL169' => 'The shop’s ABA settlement account is closed.',
        'PTL181' => 'There is not enough money in the shop’s PayWay account to refund it.',
        'PTL186' => 'PayWay did not take the amount.',
        'PTL187' => 'The amount is under PayWay’s smallest refund.',
    ];

    /** "Try again in a few seconds": two refunds of one merchant at once. */
    public const REFUND_RETRY = ['PTL168', '11', '429'];

    /** What a QR's image may be asked with (`Khqr::image`); `as` is always a data URL here. */
    private const IMAGE_OPTIONS = ['type' => true, 'size' => true, 'margin' => true, 'errorCorrection' => true];

    private readonly PaywayConfig $config;
    private readonly Transport $http;

    /**
     * @param PaywayConfig|array<string, mixed> $config   The merchant (see `PaywayConfig`).
     * @param ClientInterface|null              $http     A PSR-18 client; Guzzle when null (install guzzlehttp/guzzle).
     * @param RequestFactoryInterface|null      $requests PSR-17; Guzzle's when null.
     * @param StreamFactoryInterface|null       $streams  PSR-17; Guzzle's when null.
     *
     * @throws PaywayConfigException When no HTTP client is given and Guzzle is not installed.
     */
    public function __construct(
        PaywayConfig|array $config,
        ?ClientInterface $http = null,
        ?RequestFactoryInterface $requests = null,
        ?StreamFactoryInterface $streams = null,
    ) {
        $this->config = is_array($config) ? PaywayConfig::fromArray($config) : $config;
        $this->http = Transport::make($http, $requests, $streams, $this->config->timeoutMs);
    }

    /** The host this client talks to. */
    public function baseUrl(): string
    {
        return rtrim($this->config->baseUrl ?? ($this->config->sandbox ? self::SANDBOX_URL : self::URL), '/');
    }

    /**
     * A KHQR from the merchant (`generate-qr`, KHQR only), with the amount and a lifetime on it.
     *
     * @param int                  $amount      Integer minor units: 450 is $4.50, 20900 is 20,900 riel.
     * @param string               $currency    `KHR` or `USD`.
     * @param int                  $lifetimeMin How long the QR takes payment, in minutes.
     * @param string|null          $tranId      Your `tran_id` (up to 20 characters). One is made (`tranId()`) unless given.
     * @param 'string'|'image'     $format      'image': the text and an image of it (`image`, `imageFrom`).
     * @param array<string, mixed> $image       How to draw the image when PayWay sends none: `type`, `size`, `margin`, `errorCorrection` (`Khqr::image`).
     * @param string|null          $template    PayWay's `qr_image_template`. `template3_color` unless given.
     *
     * @throws PaywayInputException       `format`, then `currency`: nothing was sent.
     * @throws PaywayRefusedException     PayWay made no QR, with its code.
     * @throws PaywayUnreachableException PayWay did not answer.
     */
    public function generateQr(
        int $amount,
        string $currency,
        int $lifetimeMin,
        ?string $tranId = null,
        string $format = 'string',
        array $image = [],
        ?string $template = null,
    ): PaywayQr {
        if ($format !== 'string' && $format !== 'image') {
            throw new PaywayInputException('format', "A QR is asked as 'string' or 'image', not '{$format}'");
        }
        if (!self::takes($currency)) {
            throw new PaywayInputException('currency', "ABA PayWay QR takes riel and US dollars only, not {$currency}");
        }
        $tranId ??= self::tranId('bq', $this->now());
        $fields = [
            'req_time' => self::reqTime($this->now()),
            'merchant_id' => $this->config->merchantId,
            'tran_id' => $tranId,
            'amount' => $this->major($amount, $currency),
            'currency' => $currency,
            'payment_option' => 'abapay_khqr',
            'purchase_type' => 'purchase',
            'lifetime' => $lifetimeMin,
            'qr_image_template' => $template ?? 'template3_color',
        ];
        // The documented order; the fields not sent are empty in it.
        $hash = self::hash($this->config->apiKey, [
            $fields['req_time'], $fields['merchant_id'], $fields['tran_id'], Currency::jsNumber($fields['amount']),
            '', '', '', '', '', $fields['purchase_type'], $fields['payment_option'], '', '', $fields['currency'], '', '', '',
            (string) $fields['lifetime'], $fields['qr_image_template'],
        ]);
        $body = $this->send(self::PATHS['generateQr'], $fields + ['hash' => $hash]);
        if ($body === null) {
            throw new PaywayUnreachableException('PayWay did not answer generate-qr');
        }
        $status = is_array($body['status'] ?? null) ? $body['status'] : [];
        $code = Json::code($status['code'] ?? null);
        $qr = $body['qrString'] ?? null;
        if (!is_string($qr) || $qr === '' || ($code !== '0' && $code !== '00')) {
            $said = isset($status['message']) && is_string($status['message']) ? $status['message'] : null;
            $words = 'PayWay did not make the QR' . ($code !== '' ? " (code {$code})" : '') . ($said !== null && $said !== '' ? ": {$said}" : '');
            throw new PaywayRefusedException($code, $said, $words);
        }
        $drawing = null;
        $from = null;
        if ($format === 'image') {
            $sent = $body['qrImage'] ?? null;
            $sent = is_string($sent) && preg_match('#^data:image/(png|jpeg|svg\+xml);base64,#', $sent) === 1 ? $sent : null;
            $drawing = $sent ?? Khqr::image($qr, ...array_intersect_key($image, self::IMAGE_OPTIONS), as: 'dataUrl');
            $from = $sent !== null ? PaywayQr::FROM_PAYWAY : PaywayQr::DRAWN;
        }
        return new PaywayQr(
            tranId: $tranId,
            qr: $qr,
            expiresAt: \DateTimeImmutable::createFromInterface($this->now())->modify("+{$lifetimeMin} minutes"),
            deeplink: self::abaDeeplink($body['abapay_deeplink'] ?? null),
            checkoutUrl: self::checkoutUrl($body['checkout_qr_url'] ?? null),
            image: $drawing,
            imageFrom: $from,
        );
    }

    /**
     * check-transaction-2, read. Null when PayWay did not answer clearly (no answer, or a status
     * code other than "00"). `refunded` is read only when `$currency` is given. Never throws.
     */
    public function checkTransaction(string $tranId, ?string $currency = null): ?PaywayTransaction
    {
        $t = self::reqTime($this->now());
        $body = $this->send(self::PATHS['checkTransaction'], [
            'req_time' => $t,
            'merchant_id' => $this->config->merchantId,
            'tran_id' => $tranId,
            'hash' => self::hash($this->config->apiKey, [$t, $this->config->merchantId, $tranId]),
        ]);
        $status = is_array($body['status'] ?? null) ? $body['status'] : [];
        if ($body === null || !array_key_exists('code', $status) || Json::code($status['code']) !== '00') {
            return null;
        }
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $s = $data['payment_status_code'] ?? null;
        $s = is_int($s) || is_float($s) ? $s : null;
        $refunded = null;
        if ($currency !== null && $currency !== '' && isset($body['data'])) {
            $major = self::refundAmount(array_key_exists('refund_amount', $data) ? $data['refund_amount'] : null);
            $refunded = $major === null ? null : Currency::toMinor($major, $this->decimals($currency));
        }
        return new PaywayTransaction(
            status: $s !== null && $s == 0 ? 'paid' : ($s !== null && ($s == 3 || $s == 7) ? 'failed' : 'pending'),
            paymentStatusCode: $s,
            paymentStatus: isset($data['payment_status']) && is_string($data['payment_status']) ? $data['payment_status'] : null,
            refunded: $refunded,
            data: $data,
        );
    }

    /**
     * Was it paid? Anything but a clear answer is 'pending', and you ask again. Never throws.
     *
     * @return 'pending'|'paid'|'failed'
     */
    public function checkQr(string $tranId): string
    {
        return $this->checkTransaction($tranId)?->status ?? 'pending';
    }

    /**
     * How much of a transaction PayWay has already given back, in minor units, from
     * check-transaction-2's `refund_amount`: ask before every refund, so one sent before a crash is
     * never sent twice. Null when PayWay did not answer clearly: then send nothing. Never throws.
     */
    public function refundedSoFar(string $tranId, string $currency): ?int
    {
        return $this->checkTransaction($tranId, $currency)?->refunded;
    }

    /**
     * Gives a payment back: PayWay's refund API, for `$amount` (minor units) of transaction
     * `$tranId`. `merchant_auth` is `{ mc_id, tran_id, refund_amount }` encrypted with ABA's refund
     * key (`merchantAuth`); `hash` is base64(HMAC-SHA512(request_time + merchant_id +
     * merchant_auth, the API key)).
     *
     * Confirmed on ABA's sandbox (2026-11-12): the path, the four fields, the hash, PKCS#1 v1.5 in
     * 117-byte pieces, a refusal's shape `{ status: { code, message } }` with HTTP 403, and the
     * success answer with `status: { code: "00" }`.
     *
     * @throws PaywayConfigException When the config has no refund key, or one that is not an RSA public key. Nothing was sent.
     */
    public function refund(string $tranId, int $amount, string $currency): PaywayRefundOutcome
    {
        $body = $this->refundCall($tranId, $this->major($amount, $currency));
        if ($body === null) {
            return PaywayRefundOutcome::noAnswer();
        }
        $status = is_array($body['status'] ?? null) ? $body['status'] : [];
        $code = Json::code($status['code'] ?? null);
        if ($code === '00' || $code === '0') {
            return PaywayRefundOutcome::refunded();
        }
        if ($code === '' || in_array($code, self::REFUND_RETRY, true)) {
            return PaywayRefundOutcome::noAnswer();
        }
        $message = isset($status['message']) && is_string($status['message']) ? $status['message'] : '';
        return PaywayRefundOutcome::refused($code, self::REFUND_WORDS[$code] ?? ($message !== '' ? $message : "PayWay refused the refund ({$code})."));
    }

    /**
     * Do the refund details work? A refund for a transaction that does not exist: PayWay reading it
     * through to "not found" (`PTL36`) is the yes — the hash (API key) and `merchant_auth` (refund
     * key) were both understood, and nothing moves. Confirmed on ABA's sandbox: `PTL36` for good
     * details, `PTL02` for a wrong API key, `PTL62` for a wrong refund key. Never throws.
     *
     * @param string|null $probeTranId The transaction asked about; one made (`tranId('check')`) unless given. Cut to 20.
     */
    public function checkRefundDetails(?string $probeTranId = null): PaywayRefundCheck
    {
        if (self::refundPublicKey($this->config->refundKey ?? '') === null) {
            return PaywayRefundCheck::failed('refund_key_bad', null);
        }
        $body = $this->refundCall(substr($probeTranId ?? self::tranId('check'), 0, 20), 0.01);
        if ($body === null) {
            return PaywayRefundCheck::failed('no_answer', null);
        }
        $status = is_array($body['status'] ?? null) ? $body['status'] : [];
        $code = Json::code($status['code'] ?? null);
        return match (true) {
            $code === 'PTL36', $code === '00' => PaywayRefundCheck::ok(),
            $code === 'PTL02' => PaywayRefundCheck::failed('refused_key', $code),
            $code === 'PTL62' => PaywayRefundCheck::failed('refused_merchant', $code),
            $code === 'PTL63' => PaywayRefundCheck::failed('not_set_up', $code),
            in_array($code, self::REFUND_RETRY, true) => PaywayRefundCheck::failed('no_answer', $code),
            default => PaywayRefundCheck::failed('refused', $code !== '' ? $code : null),
        };
    }

    // --- The package functions (`paywayHash`, `paywayTranId`, …), the package word dropped. ---

    /**
     * base64(HMAC-SHA512(fields joined with nothing, the merchant's API key)): PayWay's `hash`.
     *
     * @param list<string> $fields
     */
    public static function hash(string $apiKey, array $fields): string
    {
        return base64_encode(hash_hmac('sha512', implode('', $fields), $apiKey, true));
    }

    /** PayWay's own clock for `req_time` / `request_time`: UTC, YYYYMMDDHHmmss. A machine field, never read by a person. */
    public static function reqTime(?\DateTimeInterface $now = null): string
    {
        $now ??= new \DateTimeImmutable('now');
        return \DateTimeImmutable::createFromInterface($now)->setTimezone(new \DateTimeZone('UTC'))->format('YmdHis');
    }

    /**
     * PayWay's `merchant_auth` for a refund: the refund's JSON encrypted with ABA's RSA public
     * key, PKCS#1 v1.5, in pieces of the key's size less 11 bytes (117 for ABA's 1024-bit key),
     * joined, base64. Confirmed on ABA's sandbox: OAEP is refused (`PTL62`), PKCS#1 v1.5 is read.
     *
     * @param string|\OpenSSLAsymmetricKey $key     ABA's refund key, as a PEM or a key.
     * @param array<string, mixed>         $payload `{ mc_id, tran_id, refund_amount }`.
     *
     * @throws PaywayConfigException When `$key` is not an RSA public key.
     */
    public static function merchantAuth(string|\OpenSSLAsymmetricKey $key, array $payload): string
    {
        $key = is_string($key) ? self::refundPublicKey($key) : $key;
        $details = $key === null ? false : openssl_pkey_get_details($key);
        if ($key === null || $details === false || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw new PaywayConfigException('That is not an RSA public key');
        }
        $bytes = Json::encode($payload);
        $size = intdiv((int) ($details['bits'] ?? 1024), 8) - 11;
        $out = '';
        foreach (str_split($bytes, $size) as $part) {
            if (!openssl_public_encrypt($part, $encrypted, $key, OPENSSL_PKCS1_PADDING)) {
                throw new PaywayConfigException('That is not an RSA public key');
            }
            $out .= $encrypted;
        }
        return base64_encode($out);
    }

    /**
     * ABA's refund key read as an RSA public key, or null when it is not one. The text is put back
     * into PEM lines first (`refundPem`), so a key pasted in one line reads too.
     */
    public static function refundPublicKey(string $pem): ?\OpenSSLAsymmetricKey
    {
        $pem = self::refundPem($pem);
        if ($pem === null) {
            return null;
        }
        $key = @openssl_pkey_get_public($pem);
        if ($key === false && str_contains($pem, 'BEGIN RSA PUBLIC KEY')) {
            // An OpenSSL that reads only SPKI: wrap the PKCS#1 key in one.
            $key = @openssl_pkey_get_public(self::spkiOf($pem));
        }
        while (openssl_error_string() !== false) {
            // Drop OpenSSL's queue so a later call does not read our errors.
        }
        if ($key === false) {
            return null;
        }
        $details = openssl_pkey_get_details($key);
        return $details !== false && ($details['type'] ?? null) === OPENSSL_KEYTYPE_RSA ? $key : null;
    }

    /**
     * ABA's refund key as a PEM, whatever was pasted: the body's base64 kept, every space and line
     * break dropped, its header and footer put back with 64 characters a line. `RSA PUBLIC KEY`
     * (PKCS#1) stays so; anything else is read as `PUBLIC KEY` (SPKI), as ABA's is. Null when
     * there is no base64 in it at all.
     */
    public static function refundPem(string $pasted): ?string
    {
        $pkcs1 = str_contains($pasted, 'BEGIN RSA PUBLIC KEY');
        $body = (string) preg_replace('/\s+/', '', (string) preg_replace('/-----(BEGIN|END)[A-Z ]*-----/', '', $pasted));
        if ($body === '' || preg_match('/^[A-Za-z0-9+\/]+=*$/D', $body) !== 1) {
            return null;
        }
        $label = $pkcs1 ? 'RSA PUBLIC KEY' : 'PUBLIC KEY';
        return "-----BEGIN {$label}-----\n" . implode("\n", str_split($body, 64)) . "\n-----END {$label}-----\n";
    }

    /**
     * PayWay's `tran_id` holds 20 characters: a prefix, base-36 time in milliseconds, then random.
     * Unique enough per merchant.
     *
     * @param int|\DateTimeInterface|null $now Milliseconds since the epoch, or a time; now when null.
     */
    public static function tranId(string $prefix = 'bq', int|\DateTimeInterface|null $now = null): string
    {
        $ms = match (true) {
            $now === null => (int) floor(microtime(true) * 1000),
            is_int($now) => $now,
            default => (int) $now->format('Uv'),
        };
        return substr($prefix . base_convert((string) $ms, 10, 36) . bin2hex(random_bytes(8)), 0, 20);
    }

    /**
     * PayWay's `abapay_deeplink`, kept only when it is an ABA address: ABA Mobile's own scheme
     * (`abamobilebank://…`) or https on an ABA host (ababank.com, payway.com.kh). Anything else is
     * null, so a page never sends a payer somewhere a reply could name.
     */
    public static function abaDeeplink(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 2048) {
            return null;
        }
        $url = self::plain($value);
        if ($url === null) {
            return null;
        }
        if (preg_match('/^abamobilebank:/i', $url) === 1) {
            return $url;
        }
        if (preg_match('#^https://(?:[^/?\#@]*@)?([A-Za-z0-9.-]+)(?::\d{0,5})?(?:[/?\#]|$)#i', $url, $m) !== 1) {
            return null;
        }
        return preg_match('/(^|\.)(ababank\.com|payway\.com\.kh)$/iD', $m[1]) === 1 ? $url : null;
    }

    /**
     * PayWay's `checkout_qr_url`, kept only when it is exactly https on PayWay's own host
     * (`payway.com.kh` or under it): no user before the host, no port (not even :443). Anything
     * else is null.
     */
    public static function checkoutUrl(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 4096) {
            return null;
        }
        $url = self::plain($value);
        if ($url === null || preg_match('#^https://([A-Za-z0-9.-]+)(?:[/?\#]|$)#i', $url, $m) !== 1) {
            return null;
        }
        return preg_match('/(^|\.)payway\.com\.kh$/iD', $m[1]) === 1 ? $url : null;
    }

    /** PayWay's QR takes this money: `KHR` or `USD`. */
    public static function takes(string $currency): bool
    {
        return in_array($currency, self::CURRENCIES, true);
    }

    // --- The rest is private. ---

    /**
     * One POST to PayWay. The answer is read as JSON whatever the HTTP status (PayWay answers
     * refusals as 403 with a body); null on no answer or one that is not a JSON object.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>|null
     */
    private function send(string $path, array $body): ?array
    {
        $url = $this->baseUrl() . $path;
        $res = $this->http->postJson($url, $body);
        if ($res === null) {
            $this->log('warn', 'PayWay ' . (parse_url($url, PHP_URL_PATH) ?: '/') . ' did not answer: ' . ($this->http->lastError ?? 'no answer'));
            return null;
        }
        return is_array($res['json']) ? $res['json'] : null;
    }

    /**
     * @return array<string, mixed>|null
     *
     * @throws PaywayConfigException No refund key, or not an RSA public key.
     */
    private function refundCall(string $tranId, int|float $refundAmount): ?array
    {
        $key = self::refundPublicKey($this->config->refundKey ?? '');
        if ($key === null) {
            throw new PaywayConfigException("PayWay refunds need ABA's refund key (refundKey), as an RSA public key");
        }
        $requestTime = self::reqTime($this->now());
        $merchantAuth = self::merchantAuth($key, ['mc_id' => $this->config->merchantId, 'tran_id' => $tranId, 'refund_amount' => $refundAmount]);
        return $this->send(self::PATHS['refund'], [
            'request_time' => $requestTime,
            'merchant_id' => $this->config->merchantId,
            'merchant_auth' => $merchantAuth,
            'hash' => self::hash($this->config->apiKey, [$requestTime, $this->config->merchantId, $merchantAuth]),
        ]);
    }

    /** An amount in major units, as PayWay writes it: 4.5 dollars, 20900 riel. */
    private function major(int $minor, string $currency): int|float
    {
        return Currency::toMajor($minor, $this->decimals($currency));
    }

    private function decimals(string $currency): int
    {
        return $this->config->decimals !== null ? (int) ($this->config->decimals)($currency) : Currency::decimals($currency);
    }

    private function now(): \DateTimeInterface
    {
        return $this->config->now !== null ? ($this->config->now)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private function log(string $level, string $message): void
    {
        if ($this->config->log !== null) {
            ($this->config->log)($level, $message);
        }
    }

    /**
     * `refund_amount` as major units: missing or null is nothing given back yet (0), a number is
     * itself, a string is its number ('' is 0); anything else is not read (null).
     */
    private static function refundAmount(mixed $value): int|float|null
    {
        if ($value === null) {
            return 0;
        }
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return 0;
            }
        }
        return Currency::number($value);
    }

    /**
     * A link as these filters read it: ASCII whitespace trimmed from both ends, and null when what
     * is left is empty, or holds a space, a control character, anything outside printable ASCII,
     * or a backslash (a browser reads one as a slash: the host would not be the one checked).
     */
    private static function plain(string $value): ?string
    {
        $url = trim($value, " \t\n\r\0\x0B");
        if ($url === '' || preg_match('/[^\x21-\x7E]|\\\\/', $url) === 1) {
            return null;
        }
        return $url;
    }

    /** A PKCS#1 RSA public key PEM wrapped as SPKI (`BEGIN PUBLIC KEY`). */
    private static function spkiOf(string $pkcs1Pem): string
    {
        $der = (string) base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $pkcs1Pem), true);
        $len = static function (int $n): string {
            if ($n < 0x80) {
                return chr($n);
            }
            $bytes = ltrim(pack('N', $n), "\0");
            return chr(0x80 | strlen($bytes)) . $bytes;
        };
        $algorithm = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $bitString = "\x03" . $len(strlen($der) + 1) . "\x00" . $der;
        $spki = "\x30" . $len(strlen($algorithm) + strlen($bitString)) . $algorithm . $bitString;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }
}
