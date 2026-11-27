<?php

declare(strict_types=1);

namespace BasilBook\Payway\Tests;

use BasilBook\Khqr\Currency;
use BasilBook\Payway\Exception\PaywayException;
use BasilBook\Payway\PaywayClient;
use PHPUnit\Framework\TestCase;

/**
 * What the TypeScript `@bill-and-go/payway` sent, returned and threw for the same calls and the same
 * answers from PayWay (tests/fixtures/ts-vectors.json, written by packages/php-vectors.mjs from the
 * built package). PHP must do exactly the same: a failure here is a difference between the two.
 */
final class TsVectorsTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private static ?array $vectors = null;

    /** @return array<string, mixed> */
    private static function vectors(): array
    {
        return self::$vectors ??= json_decode((string) file_get_contents(__DIR__ . '/fixtures/ts-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * A client as the vectors' TypeScript one was made: sandbox merchant, the vectors' refund key,
     * their clock, a log kept in `$logs`.
     *
     * @param list<array{status: int, body: string}|null> $answers
     * @param array<string, mixed>                       $extra
     * @param list<array{0: string, 1: string}>          $logs
     */
    private static function client(array $answers, array $extra, ?array &$logs, ?VectorHttp &$http): PaywayClient
    {
        $v = self::vectors();
        $logs = [];
        $http = new VectorHttp($answers);
        $now = new \DateTimeImmutable($v['now']);
        return new PaywayClient($extra + $v['config'] + [
            'refundKey' => $v['refundKey'],
            'payoutKey' => $v['payoutKey'],
            'now' => static fn (): \DateTimeImmutable => $now,
            'log' => static function (string $level, string $message) use (&$logs): void {
                $logs[] = [$level, $message];
            },
        ], $http);
    }

    /** @param array<string, mixed> $case */
    private static function assertThrewTheSame(array $case, \Throwable $e, string $label): void
    {
        self::assertInstanceOf(PaywayException::class, $e, $label);
        self::assertArrayHasKey('error', $case, "{$label}: PHP threw " . $e::class . ': ' . $e->getMessage());
        self::assertSame($case['error'], preg_replace('/^.*\\\\|Exception$/', '', $e::class), $label);
        self::assertSame($case['message'], $e->getMessage(), $label);
        foreach (['problem', 'paywayCode', 'paywayMessage', 'status'] as $key) {
            if (array_key_exists($key, $case)) {
                self::assertSame($case[$key], $e->{$key}, "{$label} {$key}");
            }
        }
    }

    public function testMakesTheSameQrRequestsAndReadsTheSameAnswers(): void
    {
        foreach (self::vectors()['generateQr'] as $case) {
            $client = self::client($case['answers'], $case['extra'], $logs, $http);
            $p = $case['params'];
            try {
                $qr = $client->generateQr(
                    amount: $p['amount'],
                    currency: $p['currency'],
                    lifetimeMin: $p['lifetimeMin'],
                    tranId: $p['tranId'] ?? null,
                    format: $p['format'] ?? 'string',
                    image: $p['image'] ?? [],
                    template: $p['template'] ?? null,
                    payout: $p['payout'] ?? null,
                );
            } catch (\Throwable $e) {
                self::assertThrewTheSame($case, $e, $case['name']);
                self::assertSame($case['requests'], $http->requests, $case['name']);
                continue;
            }
            self::assertArrayNotHasKey('error', $case, "{$case['name']}: TypeScript threw " . ($case['message'] ?? ''));
            $got = [
                'tranId' => $qr->tranId,
                'qr' => $qr->qr,
                'expiresAt' => (int) $qr->expiresAt->format('Uv'),
                'deeplink' => $qr->deeplink,
                'checkoutUrl' => $qr->checkoutUrl,
                'image' => $qr->imageFrom === 'drawn' ? substr((string) $qr->image, 0, 22) : $qr->image,
                'imageFrom' => $qr->imageFrom,
            ];
            $want = $case['result'] + ['deeplink' => null, 'checkoutUrl' => null, 'image' => null, 'imageFrom' => null];
            ksort($want);
            ksort($got);
            self::assertSame($want, $got, $case['name']);
            self::assertSame($case['requests'], $http->requests, $case['name']);
            self::assertSame($case['logs'], $logs, $case['name']);
        }
    }

    public function testChecksTransactionsAsTheTypeScriptDoes(): void
    {
        foreach (self::vectors()['checkTransaction'] as $case) {
            $client = self::client($case['answers'], [], $logs, $http);
            $t = $client->checkTransaction($case['tranId'], $case['currency']);
            $got = $t === null ? null : [
                'status' => $t->status,
                'paymentStatusCode' => $t->paymentStatusCode,
                'paymentStatus' => $t->paymentStatus,
                'refunded' => $t->refunded,
                'data' => $t->data,
            ];
            self::assertEquals($case['result'], $got, $case['name']);
            if ($case['result'] !== null) {
                self::assertSame(array_diff_key($case['result'], ['data' => 1]), array_diff_key($got, ['data' => 1]), $case['name']);
            }
            self::assertSame($case['requests'], $http->requests, $case['name']);
            self::assertSame($case['logs'], $logs, $case['name']);
            self::assertSame($case['checkQr'], self::client($case['answers'], [], $l2, $h2)->checkQr($case['tranId']), $case['name']);
            if ($case['currency'] !== null) {
                self::assertSame($case['refundedSoFar'], self::client($case['answers'], [], $l3, $h3)->refundedSoFar($case['tranId'], $case['currency']), $case['name']);
            }
        }
    }

    public function testRefundsAsTheTypeScriptDoes(): void
    {
        $v = self::vectors();
        foreach ($v['refund'] as $case) {
            $extra = array_key_exists('refundKey', $case) ? ['refundKey' => $case['refundKey']] : [];
            $client = self::client($case['answers'], $extra, $logs, $http);
            try {
                $out = $client->refund($case['tranId'], $case['amount'], $case['currency']);
            } catch (\Throwable $e) {
                self::assertThrewTheSame($case, $e, $case['name']);
                self::assertSame([], $http->requests, "{$case['name']}: nothing is sent");
                continue;
            }
            self::assertArrayNotHasKey('error', $case, "{$case['name']}: TypeScript threw " . ($case['message'] ?? ''));
            $got = ['kind' => $out->kind] + ($out->kind === 'refused' ? ['code' => $out->code, 'words' => $out->words] : []);
            self::assertSame($case['result'], $got, $case['name']);
            self::assertSame($case['requestKeys'], array_map(static fn (array $r): array => array_keys($r['body']), $http->requests), $case['name']);
            foreach ($http->requests as $r) {
                // The same four fields, signed the same way: hash over request_time, merchant_id, merchant_auth.
                self::assertSame($case['requestTime'], $r['body']['request_time']);
                self::assertSame(PaywayClient::hash($v['config']['apiKey'], [$r['body']['request_time'], $r['body']['merchant_id'], $r['body']['merchant_auth']]), $r['body']['hash']);
            }
            self::assertSame($case['logs'], $logs, $case['name']);
        }
    }

    public function testChecksRefundDetailsAsTheTypeScriptDoes(): void
    {
        foreach (self::vectors()['checkRefundDetails'] as $case) {
            $client = self::client($case['answers'], ['refundKey' => $case['refundKey']], $logs, $http);
            $check = $client->checkRefundDetails($case['probeTranId']);
            $got = $check->ok ? ['ok' => true] : ['ok' => false, 'problem' => $check->problem, 'code' => $check->code];
            self::assertSame($case['result'], $got, $case['name']);
            self::assertCount($case['requestCount'], $http->requests, $case['name']);
        }
    }

    /** The payouts: the requests the TypeScript sent (encrypted fields as their size), and what it answered or threw. */
    public function testPaysOutAndWhitelistsAsTheTypeScriptDoes(): void
    {
        $v = self::vectors();
        foreach ($v['payout'] as $case) {
            $client = self::client($case['answers'], $case['extra'] ?? [], $logs, $http);
            $p = $case['params'];
            try {
                $result = $client->payout($p['beneficiaries'], $p['currency'], $p['tranId'] ?? null);
            } catch (\Throwable $e) {
                self::assertThrewTheSame($case, $e, $case['name']);
                self::assertSame($case['requests'], self::masked($http->requests), $case['name']);
                self::assertHashesHold($http->requests, $v['config']['apiKey'], $case['name']);
                self::assertSame($case['logs'], $logs, $case['name']);
                continue;
            }
            self::assertArrayNotHasKey('error', $case, "{$case['name']}: TypeScript threw " . ($case['message'] ?? ''));
            self::assertEquals($case['result'], self::plain($result), $case['name']);
            self::assertSame($case['requests'], self::masked($http->requests), $case['name']);
            self::assertHashesHold($http->requests, $v['config']['apiKey'], $case['name']);
            self::assertSame($case['logs'], $logs, $case['name']);
        }
        foreach ($v['beneficiary'] as $case) {
            $client = self::client($case['answers'], $case['extra'] ?? [], $logs, $http);
            try {
                $result = $client->{$case['call']}(...$case['args']);
            } catch (\Throwable $e) {
                self::assertThrewTheSame($case, $e, $case['name']);
                self::assertSame($case['requests'], self::masked($http->requests), $case['name']);
                self::assertHashesHold($http->requests, $v['config']['apiKey'], $case['name']);
                self::assertSame($case['logs'], $logs, $case['name']);
                continue;
            }
            self::assertArrayNotHasKey('error', $case, "{$case['name']}: TypeScript threw " . ($case['message'] ?? ''));
            self::assertEquals($case['result'], self::plain($result), $case['name']);
            self::assertSame($case['requests'], self::masked($http->requests), $case['name']);
            self::assertHashesHold($http->requests, $v['config']['apiKey'], $case['name']);
            self::assertSame($case['logs'], $logs, $case['name']);
        }
    }

    /** A result as the vectors write it: objects as their public properties, so both languages compare the same. */
    private static function plain(mixed $value): mixed
    {
        if (is_object($value)) {
            return array_map(self::plain(...), get_object_vars($value));
        }
        return is_array($value) ? array_map(self::plain(...), $value) : $value;
    }

    /** The requests as the vectors record them: an encrypted field as its size in bytes (its padding is random), and the hash left out with it. */
    private static function masked(array $requests): array
    {
        return array_map(static function (array $request): array {
            foreach (['merchant_auth', 'beneficiaries'] as $field) {
                if (array_key_exists($field, $request['body'])) {
                    $request['body'][$field] = ['encrypted' => strlen((string) base64_decode((string) $request['body'][$field], true))];
                    $request['body']['hash'] = '<hash>';
                }
            }
            return $request;
        }, $requests);
    }

    /**
     * Each hash over the bytes that were sent: a whitelist call's base64 one, and a payout's hex one
     * (the fields in the order the docs give).
     *
     * @param list<array{url: string, body: array<string, mixed>, authorization: string|null}> $requests
     */
    private static function assertHashesHold(array $requests, string $apiKey, string $label): void
    {
        foreach ($requests as $request) {
            $body = $request['body'];
            if (array_key_exists('merchant_auth', $body)) {
                self::assertSame(PaywayClient::hash($apiKey, [$body['request_time'], $body['merchant_auth']]), $body['hash'], $label);
            }
            if (array_key_exists('beneficiaries', $body)) {
                $expected = hash_hmac('sha512', implode('', [$body['merchant_id'], $body['tran_id'], $body['beneficiaries'], Currency::jsNumber($body['amount']), '', $body['currency']]), $apiKey);
                self::assertSame($expected, $body['hash'], $label);
            }
        }
    }

    public function testSignsAndReadsAsTheTypeScriptDoes(): void
    {
        $v = self::vectors();
        foreach ($v['paywayHash'] as $case) {
            self::assertSame($case['hash'], PaywayClient::hash($case['apiKey'], $case['fields']));
        }
        foreach ($v['paywayReqTime'] as $case) {
            self::assertSame($case['text'], PaywayClient::reqTime(new \DateTimeImmutable($case['iso'])));
        }
        foreach ($v['paywayRefundPem'] as $case) {
            self::assertSame($case['pem'], PaywayClient::refundPem($case['pasted']), $case['pasted']);
            self::assertSame($case['rsa'], PaywayClient::refundPublicKey($case['pasted']) !== null, $case['pasted']);
        }
        foreach ($v['paywayTranId'] as $case) {
            $id = PaywayClient::tranId($case['prefix'], $case['nowMs']);
            self::assertSame($case['length'], strlen($id), $case['prefix']);
            self::assertStringStartsWith($case['start'], $id, $case['prefix']);
        }
        foreach ($v['abaDeeplink'] as $case) {
            self::assertSame($case['result'], PaywayClient::abaDeeplink($case['value']), (string) json_encode($case['value']));
        }
        foreach ($v['paywayCheckoutUrl'] as $case) {
            self::assertSame($case['result'], PaywayClient::checkoutUrl($case['value']), (string) json_encode($case['value']));
        }
        foreach ($v['paywayTakes'] as $case) {
            self::assertSame($case['ok'], PaywayClient::takes($case['currency']), $case['currency']);
        }
        $c = $v['constants'];
        self::assertSame($c['PAYWAY_URL'], PaywayClient::URL);
        self::assertSame($c['PAYWAY_SANDBOX_URL'], PaywayClient::SANDBOX_URL);
        self::assertSame($c['PAYWAY_CURRENCIES'], PaywayClient::CURRENCIES);
        self::assertSame($c['PAYWAY_PATHS'], PaywayClient::PATHS);
        self::assertSame($c['PAYWAY_REFUND_WORDS'], PaywayClient::REFUND_WORDS);
        self::assertSame($c['PAYWAY_REFUND_RETRY'], PaywayClient::REFUND_RETRY);
        self::assertSame($c['PAYWAY_PAYOUT_MINIMUM'], PaywayClient::PAYOUT_MINIMUM);
        self::assertSame($c['PAYWAY_PAYOUT_MAX_BENEFICIARIES'], PaywayClient::PAYOUT_MAX_BENEFICIARIES);
    }
}
