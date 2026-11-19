<?php

declare(strict_types=1);

namespace BasilBook\Payway\Tests;

use BasilBook\Khqr\Khqr;
use BasilBook\Payway\Exception\PaywayConfigException;
use BasilBook\Payway\Exception\PaywayInputException;
use BasilBook\Payway\Exception\PaywayRefusedException;
use BasilBook\Payway\Exception\PaywayUnreachableException;
use BasilBook\Payway\PaywayClient;
use BasilBook\Payway\PaywayConfig;
use BasilBook\Payway\PaywayRefundOutcome;
use PHPUnit\Framework\TestCase;

/**
 * Ported from Bill&Go's specs (payway-refund.spec.ts, payway-deeplink.spec.ts) and the service's
 * documented behavior. Keys are made fresh each run: none is held as text here.
 */
final class PaywayTest extends TestCase
{
    private static string $pem;
    private static \OpenSSLAsymmetricKey $private;
    private static string $apiKey;

    public static function setUpBeforeClass(): void
    {
        $pair = openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($pair, 'OpenSSL could not make a test key: set OPENSSL_CONF');
        self::$private = $pair;
        self::$pem = (string) openssl_pkey_get_details($pair)['key'];
        self::$apiKey = bin2hex(random_bytes(12));
    }

    /** @var list<array{string, string}> */
    private array $logged = [];

    private function client(FakeHttp $http, array $config = []): PaywayClient
    {
        $clock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-15 06:48:07', new \DateTimeZone('UTC'));
        $log = fn (string $level, string $message) => $this->logged[] = [$level, $message];
        return new PaywayClient($config + ['merchantId' => 'ec000262', 'apiKey' => self::$apiKey, 'refundKey' => self::$pem, 'payoutKey' => self::$pem, 'sandbox' => true, 'now' => $clock, 'log' => $log], $http);
    }

    /** `merchant_auth` read back: PKCS#1 v1.5 pieces of the key's size, joined, base64. */
    private static function readAuth(string $merchantAuth): mixed
    {
        $out = '';
        foreach (str_split((string) base64_decode($merchantAuth, true), 128) as $part) {
            self::assertTrue(openssl_private_decrypt($part, $plain, self::$private, OPENSSL_PKCS1_PADDING));
            $out .= $plain;
        }
        return json_decode($out, true);
    }

    // --- generate-qr ---

    public function testAsksGenerateQrAsDocumentedAndSignsIt(): void
    {
        $http = FakeHttp::answering(['status' => ['code' => '0'], 'qrString' => '000201']);
        $k = $this->client($http)->generateQr(450, 'USD', 5);
        $call = $http->last();
        self::assertSame('https://checkout-sandbox.payway.com.kh/api/payment-gateway/v1/payments/generate-qr', $call['url']);
        self::assertSame(['req_time', 'merchant_id', 'tran_id', 'amount', 'currency', 'payment_option', 'purchase_type', 'lifetime', 'qr_image_template', 'hash'], array_keys($call['body']));
        self::assertSame('20261115064807', $call['body']['req_time']);
        self::assertStringContainsString('"amount":4.5,', $call['raw']);
        self::assertSame(20, strlen($call['body']['tran_id']));
        self::assertStringStartsWith('bq', $call['body']['tran_id']);
        $b = $call['body'];
        self::assertSame(PaywayClient::hash(self::$apiKey, [$b['req_time'], 'ec000262', $b['tran_id'], '4.5', '', '', '', '', '', 'purchase', 'abapay_khqr', '', '', 'USD', '', '', '', '5', 'template3_color']), $b['hash']);
        self::assertSame($b['tran_id'], $k->tranId);
        self::assertSame('000201', $k->qr);
        self::assertSame('2026-11-15 06:53:07', $k->expiresAt->format('Y-m-d H:i:s'));
        self::assertNull($k->image);
        self::assertNull($k->imageFrom);
    }

    public function testSendsRielWholeAndWholeDollarsWithNoDecimals(): void
    {
        $http = FakeHttp::answering(['status' => ['code' => '00'], 'qrString' => '000201']);
        $this->client($http)->generateQr(20900, 'KHR', 60);
        self::assertStringContainsString('"amount":20900,', $http->last()['raw']);
        $this->client($http)->generateQr(500, 'USD', 5);
        self::assertStringContainsString('"amount":5,', $http->last()['raw']);
    }

    public function testKeepsAbaDeeplinkAndPaywaysCheckoutPageWithTheQr(): void
    {
        $http = FakeHttp::answering([
            'status' => ['code' => '0'],
            'qrString' => '000201',
            'abapay_deeplink' => 'abamobilebank://ababank.com?type=payway&qrcode=x',
            'checkout_qr_url' => 'https://checkout-uat.payway.com.kh/eyJ',
        ]);
        $k = $this->client($http)->generateQr(450, 'USD', 5);
        self::assertSame('abamobilebank://ababank.com?type=payway&qrcode=x', $k->deeplink);
        self::assertSame('https://checkout-uat.payway.com.kh/eyJ', $k->checkoutUrl);

        $http->answer(['status' => ['code' => '0'], 'qrString' => '000201', 'abapay_deeplink' => 'https://evil.example/aba', 'checkout_qr_url' => 'https://evil.example/eyJ']);
        $elsewhere = $this->client($http)->generateQr(450, 'USD', 5);
        self::assertNull($elsewhere->deeplink);
        self::assertNull($elsewhere->checkoutUrl);
        self::assertSame('000201', $elsewhere->qr);
    }

    public function testHandsPaywaysOwnImageThroughWhenAskedForAnImage(): void
    {
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $http = FakeHttp::answering(['status' => ['code' => '0'], 'qrString' => '000201', 'qrImage' => $png]);
        $k = $this->client($http)->generateQr(450, 'USD', 5, format: 'image');
        self::assertSame($png, $k->image);
        self::assertSame('payway', $k->imageFrom);
        self::assertSame('000201', $k->qr);
    }

    public function testDrawsTheImageFromTheStringWhenPaywaySendsNone(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('ext-gd is not loaded');
        }
        $qr = Khqr::encode(['accountId' => 'shop@aba', 'merchantName' => 'Lotus', 'amount' => 450, 'currency' => 'USD', 'createdAt' => 1, 'expiresAt' => 2]);
        $http = FakeHttp::answering(['status' => ['code' => '0'], 'qrString' => $qr, 'qrImage' => 'not a picture']);
        $k = $this->client($http)->generateQr(450, 'USD', 5, format: 'image', image: ['size' => 300]);
        self::assertSame('drawn', $k->imageFrom);
        $image = (string) $k->image;
        self::assertStringStartsWith('data:image/png;base64,', $image);
        $bytes = (string) base64_decode(substr($image, 22), true);
        self::assertSame($qr, (string) (new \chillerlan\QRCode\QRCode())->readFromBlob($bytes));
        self::assertSame(300, getimagesizefromstring($bytes)[0] ?? null);
    }

    public function testRefusesWithPaywaysCodeAndWords(): void
    {
        foreach (['1', '6', '102', '12', '23', '44', '47', '96', '999'] as $code) {
            try {
                $this->client(FakeHttp::answering(['status' => ['code' => $code, 'message' => 'x']]))->generateQr(450, 'USD', 5);
                self::fail("PayWay code {$code} made a QR");
            } catch (PaywayRefusedException $e) {
                self::assertSame($code, $e->paywayCode);
                self::assertSame($code, $e->getCode());
                self::assertSame('x', $e->paywayMessage);
                self::assertSame("PayWay did not make the QR (code {$code}): x", $e->getMessage());
            }
        }
        try {
            $this->client(FakeHttp::answering(['status' => ['code' => '0']]))->generateQr(450, 'USD', 5);
            self::fail('No qrString made a QR');
        } catch (PaywayRefusedException $e) {
            self::assertSame('0', $e->paywayCode);
            self::assertNull($e->paywayMessage);
            self::assertSame('PayWay did not make the QR (code 0)', $e->getMessage());
        }
        try {
            $this->client(FakeHttp::offline())->generateQr(450, 'USD', 5);
            self::fail('No answer made a QR');
        } catch (PaywayUnreachableException $e) {
            self::assertNull($e->status);
            self::assertSame('PayWay did not answer generate-qr', $e->getMessage());
        }
        self::assertSame(['warn', 'PayWay /api/payment-gateway/v1/payments/generate-qr did not answer: offline'], $this->logged[0]);
    }

    public function testTakesRielAndDollarsOnlyAndSendsNothingElse(): void
    {
        $http = FakeHttp::answering([]);
        try {
            $this->client($http)->generateQr(100, 'THB', 5);
            self::fail('THB was taken');
        } catch (PaywayInputException $e) {
            self::assertSame('currency', $e->problem);
            self::assertSame('ABA PayWay QR takes riel and US dollars only, not THB', $e->getMessage());
        }
        $this->expectException(PaywayInputException::class);
        try {
            $this->client($http)->generateQr(100, 'USD', 5, format: 'gif');
        } finally {
            self::assertSame([], $http->calls);
        }
    }

    // --- check-transaction-2 ---

    public function testReadsCheckTransactionAndNeverThrows(): void
    {
        $http = FakeHttp::answering(['status' => ['code' => '00'], 'data' => ['payment_status_code' => 0]]);
        $payway = $this->client($http);
        self::assertSame('paid', $payway->checkQr('bq123'));
        $b = $http->last()['body'];
        self::assertSame(['req_time', 'merchant_id', 'tran_id', 'hash'], array_keys($b));
        self::assertSame(PaywayClient::hash(self::$apiKey, [$b['req_time'], 'ec000262', 'bq123']), $b['hash']);
        foreach ([[3, 'failed'], [7, 'failed'], [2, 'pending'], ['0', 'pending']] as [$s, $status]) {
            $http->answer(['status' => ['code' => '00'], 'data' => ['payment_status_code' => $s]]);
            self::assertSame($status, $payway->checkQr('bq123'));
        }
        $http->answer(['status' => ['code' => '0'], 'data' => ['payment_status_code' => 0]]);
        self::assertSame('pending', $payway->checkQr('bq123'), 'only "00" is a clear answer');
        self::assertSame('pending', $this->client(FakeHttp::offline())->checkQr('bq123'));
        self::assertSame('pending', $this->client(FakeHttp::answering(null, 500))->checkQr('bq123'));
    }

    // --- refunds (payway-refund.spec.ts) ---

    public function testAsksTheRefundApiAsAbaDocumentsIt(): void
    {
        $http = FakeHttp::answering(['grand_total' => 2.5, 'total_refunded' => 2.5, 'currency' => 'USD', 'transaction_status' => 'REFUNDED', 'status' => ['code' => '00', 'message' => 'Success!']]);
        self::assertEquals(PaywayRefundOutcome::refunded(), $this->client($http)->refund('bq12345', 250, 'USD'));
        $call = $http->last();
        self::assertMatchesRegularExpression('#/api/merchant-portal/merchant-access/online-transaction/refund$#', $call['url']);
        // A sandbox account's refunds go to ABA's sandbox.
        self::assertStringStartsWith('https://checkout-sandbox.payway.com.kh/', $call['url']);
        $keys = array_keys($call['body']);
        sort($keys);
        self::assertSame(['hash', 'merchant_auth', 'merchant_id', 'request_time'], $keys);
        self::assertMatchesRegularExpression('/^\d{14}$/', $call['body']['request_time']);
        self::assertSame(['mc_id' => 'ec000262', 'tran_id' => 'bq12345', 'refund_amount' => 2.5], self::readAuth($call['body']['merchant_auth']));
        $hash = base64_encode(hash_hmac('sha512', $call['body']['request_time'] . 'ec000262' . $call['body']['merchant_auth'], self::$apiKey, true));
        self::assertSame($hash, $call['body']['hash']);
    }

    public function testSaysARefundRefusalInWordsTriesAgainOnNoAnswerAndNeverThrows(): void
    {
        $out = $this->client(FakeHttp::answering(['status' => ['code' => 'PTL181', 'message' => 'Insufficient balance']], 403))->refund('bq1', 100, 'USD');
        self::assertSame(PaywayRefundOutcome::REFUSED, $out->kind);
        self::assertSame('PTL181', $out->code);
        $out = $this->client(FakeHttp::answering(['status' => ['code' => 'PTL999', 'message' => 'Something new']], 403))->refund('bq1', 100, 'USD');
        self::assertEquals(PaywayRefundOutcome::refused('PTL999', 'Something new'), $out);
        self::assertEquals(PaywayRefundOutcome::noAnswer(), $this->client(FakeHttp::answering(['status' => ['code' => 'PTL168', 'message' => 'Concurrent request']], 403))->refund('bq1', 100, 'USD'));
        self::assertEquals(PaywayRefundOutcome::noAnswer(), $this->client(FakeHttp::offline())->refund('bq1', 100, 'USD'));
    }

    public function testRefundsWholeDollarsAsANumberWithNoDecimals(): void
    {
        $http = FakeHttp::answering(['status' => ['code' => '00']]);
        $this->client($http)->refund('bq1', 100, 'USD');
        self::assertSame(['mc_id' => 'ec000262', 'tran_id' => 'bq1', 'refund_amount' => 1], self::readAuth($http->last()['body']['merchant_auth']));
    }

    public function testChecksRefundDetailsWithATransactionThatDoesNotExist(): void
    {
        self::assertTrue($this->client(FakeHttp::answering(['status' => ['code' => 'PTL36', 'message' => 'Transaction not found or is invalid']], 403))->checkRefundDetails()->ok);
        $c = $this->client(FakeHttp::answering(['status' => ['code' => 'PTL02', 'message' => 'Invalid hash']], 403))->checkRefundDetails();
        self::assertFalse($c->ok);
        self::assertSame('refused_key', $c->problem);
        self::assertSame('PTL02', $c->code);
        self::assertSame('refused_merchant', $this->client(FakeHttp::answering(['status' => ['code' => 'PTL62']], 403))->checkRefundDetails()->problem);
        self::assertSame('not_set_up', $this->client(FakeHttp::answering(['status' => ['code' => 'PTL63']], 403))->checkRefundDetails()->problem);
        $busy = $this->client(FakeHttp::answering(['status' => ['code' => 'PTL168']], 403))->checkRefundDetails();
        self::assertSame(['no_answer', 'PTL168'], [$busy->problem, $busy->code]);
        $other = $this->client(FakeHttp::answering(['status' => ['code' => 'PTL99']], 403))->checkRefundDetails();
        self::assertSame(['refused', 'PTL99'], [$other->problem, $other->code]);
        $blank = $this->client(FakeHttp::answering(['status' => []]))->checkRefundDetails();
        self::assertSame(['refused', null], [$blank->problem, $blank->code]);
        $none = $this->client(FakeHttp::offline())->checkRefundDetails();
        self::assertSame(['no_answer', null], [$none->problem, $none->code]);
        $http = FakeHttp::answering([]);
        self::assertSame('refund_key_bad', $this->client($http, ['refundKey' => 'nope'])->checkRefundDetails()->problem);
        self::assertSame('refund_key_bad', (new PaywayClient(['merchantId' => 'ec000262', 'apiKey' => 'k'], $http))->checkRefundDetails()->problem);
        self::assertSame([], $http->calls);
        $http = FakeHttp::answering(['status' => ['code' => 'PTL36']]);
        $this->client($http)->checkRefundDetails();
        $auth = self::readAuth($http->last()['body']['merchant_auth']);
        self::assertSame(0.01, $auth['refund_amount']);
        self::assertStringStartsWith('check', $auth['tran_id']);
        self::assertSame(20, strlen($auth['tran_id']));
        $this->client($http)->checkRefundDetails('probe-for-a-long-time-01');
        self::assertSame('probe-for-a-long-tim', self::readAuth($http->last()['body']['merchant_auth'])['tran_id']);
    }

    public function testRefusesARefundWithNoRefundKeyBeforeSendingAnything(): void
    {
        $http = FakeHttp::answering([]);
        foreach ([new PaywayConfig('ec000262', self::$apiKey), new PaywayConfig('ec000262', self::$apiKey, refundKey: ''), new PaywayConfig('ec000262', self::$apiKey, refundKey: 'not a key')] as $config) {
            try {
                (new PaywayClient($config, $http))->refund('bq1', 100, 'USD');
                self::fail('A refund went with no key');
            } catch (PaywayConfigException $e) {
                self::assertSame("PayWay refunds need ABA's refund key (refundKey), as an RSA public key", $e->getMessage());
            }
        }
        self::assertSame([], $http->calls);
    }

    public function testReadsWhatPaywayHasAlreadyGivenBackInMinorUnits(): void
    {
        self::assertSame(250, $this->client(FakeHttp::answering(['status' => ['code' => '00'], 'data' => ['payment_status_code' => 4, 'refund_amount' => 2.5]]))->refundedSoFar('bq1', 'USD'));
        self::assertSame(0, $this->client(FakeHttp::answering(['status' => ['code' => '00'], 'data' => ['payment_status_code' => 0]]))->refundedSoFar('bq1', 'USD'));
        self::assertNull($this->client(FakeHttp::answering(['status' => ['code' => '6', 'message' => 'Transaction not found']]))->refundedSoFar('bq1', 'USD'));
        self::assertNull($this->client(FakeHttp::answering(['status' => ['code' => '00'], 'data' => ['refund_amount' => 'abc']]))->refundedSoFar('bq1', 'USD'));
        self::assertSame(10, $this->client(FakeHttp::answering(['status' => ['code' => '00'], 'data' => ['refund_amount' => ' 0.1 ']]))->refundedSoFar('bq1', 'USD'));
        self::assertSame(0, $this->client(FakeHttp::answering(['status' => ['code' => '00'], 'data' => ['refund_amount' => '']]))->refundedSoFar('bq1', 'USD'));
        self::assertNull($this->client(FakeHttp::answering(['status' => ['code' => '00'], 'data' => ['refund_amount' => true]]))->refundedSoFar('bq1', 'USD'));
        self::assertSame(20900, $this->client(FakeHttp::answering(['status' => ['code' => '00'], 'data' => ['refund_amount' => 20900]]))->refundedSoFar('bq1', 'KHR'));
    }

    public function testReadsCheckTransactionWhole(): void
    {
        $data = ['payment_status_code' => 4, 'payment_status' => 'REFUNDED', 'refund_amount' => 0.1, 'total_amount' => 0.1];
        $t = $this->client(FakeHttp::answering(['status' => ['code' => '00'], 'data' => $data]))->checkTransaction('bq1', 'USD');
        self::assertNotNull($t);
        self::assertSame('pending', $t->status);
        self::assertSame(4, $t->paymentStatusCode);
        self::assertSame('REFUNDED', $t->paymentStatus);
        self::assertSame(10, $t->refunded);
        self::assertSame($data, $t->data);
        $plain = $this->client(FakeHttp::answering(['status' => ['code' => '00'], 'data' => $data]))->checkTransaction('bq1');
        self::assertNull($plain?->refunded, 'not read without a currency');
        $bare = $this->client(FakeHttp::answering(['status' => ['code' => '00']]))->checkTransaction('bq1', 'USD');
        self::assertSame(['pending', null, null, null, []], [$bare?->status, $bare?->paymentStatusCode, $bare?->paymentStatus, $bare?->refunded, $bare?->data]);
        self::assertNull($this->client(FakeHttp::answering(['status' => ['code' => 'PTL36']]))->checkTransaction('bq1'));
        self::assertNull($this->client(FakeHttp::offline())->checkTransaction('bq1'));
    }

    public function testTalksToTheAddressGivenAndReadsMoneyWithTheDecimalsGiven(): void
    {
        $http = FakeHttp::answering(['status' => ['code' => '0'], 'qrString' => '000201']);
        $this->client($http, ['baseUrl' => 'https://payway.test/', 'decimals' => static fn (string $c): int => 3])->generateQr(4500, 'USD', 5);
        self::assertSame('https://payway.test/api/payment-gateway/v1/payments/generate-qr', $http->last()['url']);
        self::assertStringContainsString('"amount":4.5,', $http->last()['raw']);
        self::assertSame('https://checkout.payway.com.kh', (new PaywayClient(['merchantId' => 'm', 'apiKey' => 'k'], $http))->baseUrl());
    }

    public function testUsesTheTranIdAndTemplateGiven(): void
    {
        $http = FakeHttp::answering(['status' => ['code' => '0'], 'qrString' => '000201']);
        $k = $this->client($http)->generateQr(450, 'USD', 5, tranId: 'order-7', template: 'template1');
        self::assertSame('order-7', $k->tranId);
        self::assertSame('order-7', $http->last()['body']['tran_id']);
        self::assertSame('template1', $http->last()['body']['qr_image_template']);
    }

    public function testMakesTranIds(): void
    {
        $id = PaywayClient::tranId('bq', 1763189287000);
        self::assertSame(20, strlen($id));
        self::assertStringStartsWith('bq' . base_convert('1763189287000', 10, 36), $id);
        self::assertStringStartsWith('check' . base_convert('1763189287000', 10, 36), PaywayClient::tranId('check', new \DateTimeImmutable('@1763189287')));
    }

    public function testPutsAPastedRefundKeyBackIntoPemLines(): void
    {
        $oneLine = str_replace("\n", '', self::$pem);
        self::assertSame(self::$pem, PaywayClient::refundPem($oneLine));
        self::assertSame(self::$pem, PaywayClient::refundPem(str_replace("\n", ' ', self::$pem)));
        self::assertNotNull(PaywayClient::refundPublicKey($oneLine));
    }

    public function testReadsAPkcs1RefundKeyToo(): void
    {
        $der = (string) base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', self::$pem), true);
        $pkcs1 = "-----BEGIN RSA PUBLIC KEY-----\n" . chunk_split(base64_encode(substr($der, 22)), 64, "\n") . "-----END RSA PUBLIC KEY-----\n";
        $key = PaywayClient::refundPublicKey($pkcs1);
        self::assertNotNull($key);
        self::assertSame(['a' => 1], self::readAuth(PaywayClient::merchantAuth($key, ['a' => 1])));
    }

    public function testEncryptsALongPayloadInPiecesOfTheKeysSizeLess11(): void
    {
        $payload = ['mc_id' => str_repeat('m', 150), 'tran_id' => 'bq1', 'refund_amount' => 2.5];
        $auth = PaywayClient::merchantAuth(self::$pem, $payload);
        self::assertSame(256, strlen((string) base64_decode($auth, true)), 'two 128-byte pieces');
        self::assertSame($payload, self::readAuth($auth));
    }

    public function testUsesGuzzleWhenGivenNoClientAndNeverPrintsTheKey(): void
    {
        $config = PaywayConfig::fromArray(['merchantId' => 'ec000262', 'apiKey' => self::$apiKey, 'refundKey' => self::$pem]);
        self::assertInstanceOf(PaywayClient::class, new PaywayClient($config));
        $text = print_r($config, true);
        self::assertStringNotContainsString(self::$apiKey, $text);
        self::assertStringNotContainsString('BEGIN', $text);
    }

    // --- reading PayWay's links (payway-deeplink.spec.ts) ---

    public function testKeepsOnlyAnHttpsPageOnPaywaysOwnHostAsTheCheckoutPage(): void
    {
        self::assertSame('https://checkout-uat.payway.com.kh/eyJ', PaywayClient::checkoutUrl('https://checkout-uat.payway.com.kh/eyJ'));
        self::assertSame('https://checkout.payway.com.kh/eyJ', PaywayClient::checkoutUrl('https://checkout.payway.com.kh/eyJ'));
        self::assertSame('https://payway.com.kh/x', PaywayClient::checkoutUrl(' https://payway.com.kh/x '));
        foreach ([
            'http://checkout.payway.com.kh/eyJ', 'https://checkout.payway.com.kh.evil.example/eyJ', 'https://evilpayway.com.kh/eyJ',
            'https://user@checkout.payway.com.kh/eyJ', 'https://checkout.payway.com.kh:8443/eyJ', 'https://ababank.com/pay',
            'abamobilebank://ababank.com?type=payway', 'javascript:alert(1)', 42, null,
            // Odd addresses a browser would read otherwise, or that are not exactly PayWay's.
            'https://checkout.payway.com.kh:443/eyJ', 'https://checkout.payway.com.kh/a b', "https://checkout.payway.com.kh/a\tb",
            'https://evil.example\\@checkout.payway.com.kh/eyJ', 'https://checkout.payway.com.kh\\evil', "https://checkout.payway.com.kh/caf\u{E9}",
            str_repeat('x', 4097), '',
        ] as $bad) {
            self::assertNull(PaywayClient::checkoutUrl($bad), (string) json_encode($bad));
        }
    }

    // --- payouts ---

    public function testWhitelistsABeneficiaryWithItsDetailsEncryptedWithThePayoutKey(): void
    {
        $http = FakeHttp::answering(['data' => ['name' => 'Kiri', 'payee' => '200030000', 'currency' => 'USD', 'type' => 'ABA Account', 'status' => 1, 'created_at' => '2026-11-15 10:04:05'], 'status' => ['code' => '00']]);
        $b = $this->client($http)->addPayoutBeneficiary('200030000');
        self::assertSame('active', $b->status);
        self::assertSame('ABA Account', $b->type);
        $call = $http->last();
        self::assertMatchesRegularExpression('#/whitelist-account/add-whitelist-payout$#', $call['url']);
        self::assertSame(['request_time', 'merchant_id', 'merchant_auth', 'hash'], array_keys($call['body']));
        self::assertSame(['mc_id' => 'ec000262', 'payee' => '200030000'], self::readAuth($call['body']['merchant_auth']));
        self::assertSame(base64_encode(hash_hmac('sha512', $call['body']['request_time'] . $call['body']['merchant_auth'], self::$apiKey, true)), $call['body']['hash']);
    }

    public function testSwitchesABeneficiaryOffWithStatusZeroInsideMerchantAuth(): void
    {
        $http = FakeHttp::answering(['data' => ['payee' => '200030000', 'status' => 0], 'status' => ['code' => '00']]);
        self::assertSame('inactive', $this->client($http)->setPayoutBeneficiaryStatus('200030000', 'inactive')->status);
        self::assertSame(['mc_id' => 'ec000262', 'payee' => '200030000', 'status' => 0], self::readAuth($http->last()['body']['merchant_auth']));
    }

    public function testPaysOutToBeneficiariesEncryptedWithTheDocumentedHash(): void
    {
        $http = FakeHttp::answering([
            'transaction_id' => '1725', 'transaction_amount' => 3.44, 'transaction_currency' => 'USD', 'apv' => '328097',
            'beneficiaries' => [['payout_id' => '9', 'name' => '', 'mid_acccount' => '200030000', 'amount' => 1.72, 'currency' => 'USD']],
            'status' => ['code' => '0', 'message' => 'Success!', 'trace_id' => 'e728'],
        ]);
        $out = $this->client($http)->payout([['payee' => '200030000', 'amount' => 172], ['payee' => '012538302', 'amount' => 172]], 'USD', 'po1');
        self::assertSame(344, $out->amount);
        self::assertSame(172, $out->beneficiaries[0]->amount);
        self::assertSame('200030000', $out->beneficiaries[0]->payee);
        $call = $http->last();
        self::assertMatchesRegularExpression('#/direct-payment/merchant/payout$#', $call['url']);
        self::assertSame(['merchant_id', 'tran_id', 'beneficiaries', 'amount', 'currency', 'hash'], array_keys($call['body']));
        self::assertSame([['account' => '200030000', 'amount' => 1.72], ['account' => '012538302', 'amount' => 1.72]], self::readAuth($call['body']['beneficiaries']));
        $hash = hash_hmac('sha512', implode('', ['ec000262', 'po1', $call['body']['beneficiaries'], '3.44', '', 'USD']), self::$apiKey);
        self::assertSame($hash, $call['body']['hash']);
    }

    public function testRefusesAPayoutWhoseTranIdOrEncryptedBeneficiariesAreTooLongBeforeSending(): void
    {
        $http = FakeHttp::answering([]);
        $client = $this->client($http);
        try {
            $client->payout([['payee' => '200030000', 'amount' => 100]], 'USD', str_repeat('x', 21));
            self::fail('A payout went out with a tran_id over 20 characters');
        } catch (PaywayInputException $e) {
            self::assertSame('tranId', $e->problem);
        }
        try {
            // Encrypted, the list must fit PayWay's 1000 characters: a long payee is the way to go over.
            $client->payout([['payee' => str_repeat('9', 600), 'amount' => 100]], 'USD');
            self::fail('A payout went out with beneficiaries over 1000 characters');
        } catch (PaywayInputException $e) {
            self::assertSame('beneficiaries', $e->problem);
        }
        self::assertSame([], $http->calls);
    }

    public function testOnlyCodeZeroIsAPayoutThatWasPaid(): void
    {
        $http = FakeHttp::answering(['status' => ['code' => '00', 'message' => 'x']]);
        $this->expectException(PaywayRefusedException::class);
        $this->client($http)->payout([['payee' => '200030000', 'amount' => 100]], 'USD');
    }

    public function testRefusesAPayoutBeforeSendingWhenItBreaksAPayWayRule(): void
    {
        $http = FakeHttp::answering([]);
        $client = $this->client($http);
        $cases = [
            [[['payee' => '200030000', 'amount' => 50]], 'KHR', 'amount'],
            [[['payee' => '200030000', 'amount' => 0]], 'USD', 'amount'],
            [[['payee' => 'shop@aba', 'amount' => 100]], 'USD', 'payee'],
            [[], 'USD', 'beneficiaries'],
            [[['payee' => '200030000', 'amount' => 100]], 'THB', 'currency'],
        ];
        foreach ($cases as [$beneficiaries, $currency, $problem]) {
            try {
                $client->payout($beneficiaries, $currency);
                self::fail("A payout went out for {$problem}");
            } catch (PaywayInputException $e) {
                self::assertSame($problem, $e->problem);
            }
        }
        self::assertSame([], $http->calls);
    }

    public function testAPayoutWithNoPayoutKeyIsAConfigErrorAndSendsNothing(): void
    {
        $http = FakeHttp::answering(['status' => ['code' => '00']]);
        $client = new PaywayClient(['merchantId' => 'ec000262', 'apiKey' => self::$apiKey, 'sandbox' => true], $http);
        try {
            $client->payout([['payee' => '200030000', 'amount' => 100]], 'USD');
            self::fail('A payout went out with no payout key');
        } catch (PaywayConfigException $e) {
            self::assertSame("PayWay payouts need ABA's payout key (payoutKey), as an RSA public key", $e->getMessage());
        }
        self::assertSame([], $http->calls);
    }

    public function testSplitsAQrAmongBeneficiariesAsBase64JsonInTheHash(): void
    {
        $http = FakeHttp::answering(['status' => ['code' => '0'], 'qrString' => '000201']);
        $this->client($http)->generateQr(amount: 344, currency: 'USD', lifetimeMin: 5, tranId: 'bqsplit', payout: [['payee' => '201030101', 'amount' => 172], ['payee' => '012538302', 'amount' => 172]]);
        $body = $http->last()['body'];
        self::assertSame('[{"account":"201030101","amount":1.72},{"account":"012538302","amount":1.72}]', base64_decode($body['payout'], true));
        $fields = ['20261115064807', 'ec000262', 'bqsplit', '3.44', '', '', '', '', '', 'purchase', 'abapay_khqr', '', '', 'USD', '', '', $body['payout'], '5', 'template3_color'];
        self::assertSame(base64_encode(hash_hmac('sha512', implode('', $fields), self::$apiKey, true)), $body['hash']);
    }

    public function testRefusesASplitThatDoesNotAddUpBeforeSendingAnything(): void
    {
        $http = FakeHttp::answering(['status' => ['code' => '0'], 'qrString' => '000201']);
        try {
            $this->client($http)->generateQr(amount: 350, currency: 'USD', lifetimeMin: 5, payout: [['payee' => '201030101', 'amount' => 172]]);
            self::fail('A split that does not add up went out');
        } catch (PaywayInputException $e) {
            self::assertSame('amount', $e->problem);
        }
        self::assertSame([], $http->calls);
    }

    public function testKeepsOnlyAnAbaAddressAsTheAppLink(): void
    {
        self::assertSame('abamobilebank://ababank.com?type=payway&qrcode=x', PaywayClient::abaDeeplink('abamobilebank://ababank.com?type=payway&qrcode=x'));
        self::assertSame('abamobilebank://x', PaywayClient::abaDeeplink(" abamobilebank://x \n"));
        self::assertSame('https://link.payway.com.kh/aba?id=1', PaywayClient::abaDeeplink('https://link.payway.com.kh/aba?id=1'));
        self::assertSame('https://ababank.com/pay', PaywayClient::abaDeeplink('https://ababank.com/pay'));
        // An app link may carry a user or a port; the host is still ABA's.
        self::assertSame('https://u@ababank.com:8443/pay', PaywayClient::abaDeeplink('https://u@ababank.com:8443/pay'));
        foreach ([
            'https://evil.example/aba', 'http://ababank.com/x', 'not a url', 'https://ababank.com.evil.example/x', 42, null, '',
            'abamobilebank://a b', "abamobilebank://a\tb", 'https://evil.example\\@ababank.com/x', 'https://a@b@ababank.com/x',
            "https://ababank.com/caf\u{E9}", str_repeat('x', 2049),
        ] as $bad) {
            self::assertNull(PaywayClient::abaDeeplink($bad), (string) json_encode($bad));
        }
    }
}
