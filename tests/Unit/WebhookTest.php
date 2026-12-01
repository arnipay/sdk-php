<?php

namespace Arnipay\Tests;

use Arnipay\Gateway\Webhook;
use Arnipay\Gateway\WebhookEvent;
use Arnipay\Exception\GatewayException;
use PHPUnit\Framework\TestCase;

class WebhookTest extends TestCase
{
    private $webhook;
    private $webhookSecret;

    protected function setUp(): void
    {
        $this->webhookSecret = $_ENV['WEBHOOK_SECRET'] ?? 'test-webhook-secret';
        $this->webhook = new Webhook($this->webhookSecret);
    }

    private function sign(string $method, string $requestUri, string $timestamp, string $clientId, string $payload, ?string $secret = null): string
    {
        $bodyHash = base64_encode(hash('sha256', $payload, true));
        $canonical = implode("\n", [
            strtoupper($method),
            $requestUri,
            $timestamp,
            $clientId,
            $bodyHash,
        ]);

        return hash_hmac('sha256', $canonical, $secret ?? $this->webhookSecret);
    }

    public function testCaptureRequestWithProvidedData()
    {
        $server = [
            'REQUEST_METHOD' => 'post',
            'REQUEST_URI' => '/webhook/test?foo=bar',
            'HTTP_X_TIMESTAMP' => '1690000100',
            'HTTP_X_CLIENT_ID' => 'demo-client',
            'HTTP_X_SIGNATURE' => 'provided-signature',
        ];
        $payload = '{"event":"demo"}';

        $captured = $this->webhook->captureRequest($server, $payload);

        $this->assertSame('POST', $captured['method']);
        $this->assertSame('/webhook/test?foo=bar', $captured['requestUri']);
        $this->assertSame('1690000100', $captured['timestamp']);
        $this->assertSame('demo-client', $captured['clientId']);
        $this->assertSame($payload, $captured['payload']);
        $this->assertSame('provided-signature', $captured['signature']);
    }

    public function testCaptureRequestAppliesDefaults()
    {
        $captured = $this->webhook->captureRequest([
            'HTTP_X_TIMESTAMP' => '1690000200',
            'HTTP_X_CLIENT_ID' => 'demo-client',
            'HTTP_X_SIGNATURE' => 'provided-signature',
        ], '');

        $this->assertSame('POST', $captured['method']);
        $this->assertSame('/', $captured['requestUri']);
        $this->assertSame('1690000200', $captured['timestamp']);
        $this->assertSame('demo-client', $captured['clientId']);
        $this->assertSame('', $captured['payload']);
        $this->assertSame('provided-signature', $captured['signature']);
    }

    public function testHandleRequestWithValidData()
    {
        $payload = json_encode([
            'event' => 'payment.completed',
            'timestamp' => '2023-01-01T00:00:00Z',
            'data' => [
                'link_id' => '550e8400-e29b-41d4-a716-446655440000',
                'payment_id' => '12345',
                'status' => 'paid',
                'amount' => 150000
            ]
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $timestamp = (string) time();
        $signature = $this->sign('POST', '/webhook/test?foo=bar', $timestamp, 'demo-client', $payload);

        $server = [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/webhook/test?foo=bar',
            'HTTP_X_TIMESTAMP' => $timestamp,
            'HTTP_X_CLIENT_ID' => 'demo-client',
            'HTTP_X_SIGNATURE' => $signature,
        ];

        $result = $this->webhook->handleRequest($server, $payload);

        $this->assertInstanceOf(WebhookEvent::class, $result);
        $this->assertTrue($result->isPaid());
        $this->assertEquals('payment.completed', $result['event']);
        $this->assertEquals('12345', $result['data']['payment_id']);
        $this->assertEquals('12345', $result->get('payment_id'));
    }

    public function testValidateSignatureWithValidSignature()
    {
        $method = 'POST';
        $requestUri = '/webhook/test?foo=bar';
        $timestamp = (string) time();
        $clientId = 'demo-client';

        $payload = json_encode([
            'event' => 'payment.completed',
            'timestamp' => '2023-01-01T00:00:00Z',
            'data' => [
                'link_id' => '550e8400-e29b-41d4-a716-446655440000',
                'payment_id' => '12345',
                'status' => 'paid',
                'amount' => 150000
            ]
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $signature = $this->sign($method, $requestUri, $timestamp, $clientId, $payload);

        $this->assertTrue(
            $this->webhook->validateSignature($method, $requestUri, $timestamp, $clientId, $payload, $signature)
        );
    }

    public function testValidateSignatureWithInvalidSignature()
    {
        $method = 'POST';
        $requestUri = '/webhook/test';
        $timestamp = (string) time();
        $clientId = 'demo-client';
        $payload = '{"event":"payment.completed","data":{}}';
        $signature = $this->sign($method, $requestUri, $timestamp, $clientId, $payload, 'wrong-secret');

        $this->assertFalse(
            $this->webhook->validateSignature($method, $requestUri, $timestamp, $clientId, $payload, $signature)
        );
    }

    public function testValidateSignatureRejectsStaleTimestamp()
    {
        $method = 'POST';
        $requestUri = '/webhook/test';
        $timestamp = (string) (time() - 3600);
        $clientId = 'demo-client';
        $payload = '{"event":"payment.completed","data":{}}';
        $signature = $this->sign($method, $requestUri, $timestamp, $clientId, $payload);

        $this->assertFalse(
            $this->webhook->validateSignature($method, $requestUri, $timestamp, $clientId, $payload, $signature)
        );
    }

    public function testProcessEventWithValidSignature()
    {
        $method = 'POST';
        $requestUri = '/webhook/test';
        $timestamp = (string) time();
        $clientId = 'demo-client';

        $payload = json_encode([
            'event' => 'payment.completed',
            'timestamp' => '2023-01-01T00:00:00Z',
            'data' => [
                'link_id' => '550e8400-e29b-41d4-a716-446655440000',
                'payment_id' => '12345',
                'status' => 'paid',
                'amount' => 150000,
                'reference' => 'ORD-1',
            ]
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $signature = $this->sign($method, $requestUri, $timestamp, $clientId, $payload);
        $result = $this->webhook->processEvent($method, $requestUri, $timestamp, $clientId, $payload, $signature);

        $this->assertInstanceOf(WebhookEvent::class, $result);
        $this->assertTrue($result->isPaid());
        $this->assertEquals('payment.completed', $result['event']);
        $this->assertEquals('550e8400-e29b-41d4-a716-446655440000', $result['data']['link_id']);
        $this->assertEquals('12345', $result['data']['payment_id']);
        $this->assertEquals('paid', $result['data']['status']);
        $this->assertEquals(150000, $result['data']['amount']);
        $this->assertEquals('ORD-1', $result->get('reference'));
    }

    public function testProcessEventWithInvalidSignature()
    {
        $method = 'POST';
        $requestUri = '/webhook/test';
        $timestamp = (string) time();
        $clientId = 'demo-client';
        $payload = '{"event":"payment.completed","data":{"amount":1}}';
        $signature = $this->sign($method, $requestUri, $timestamp, $clientId, $payload, 'wrong-secret');

        $this->expectException(GatewayException::class);
        $this->expectExceptionMessage('Invalid webhook signature');
        $this->expectExceptionCode(401);

        $this->webhook->processEvent($method, $requestUri, $timestamp, $clientId, $payload, $signature);
    }

    public function testProcessEventWithInvalidPayload()
    {
        $method = 'POST';
        $requestUri = '/webhook/test';
        $timestamp = (string) time();
        $clientId = 'demo-client';
        $payload = 'not-a-json-string';
        $signature = $this->sign($method, $requestUri, $timestamp, $clientId, $payload);

        $this->expectException(GatewayException::class);
        $this->expectExceptionMessage('Invalid JSON payload');
        $this->expectExceptionCode(400);

        $this->webhook->processEvent($method, $requestUri, $timestamp, $clientId, $payload, $signature);
    }

    public function testProcessEventWithMissingFields()
    {
        $method = 'POST';
        $requestUri = '/webhook/test';
        $timestamp = (string) time();
        $clientId = 'demo-client';

        $payload = json_encode([
            'timestamp' => '2023-01-01T00:00:00Z'
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $signature = $this->sign($method, $requestUri, $timestamp, $clientId, $payload);

        $this->expectException(GatewayException::class);
        $this->expectExceptionMessage('Invalid webhook payload');
        $this->expectExceptionCode(422);

        $this->webhook->processEvent($method, $requestUri, $timestamp, $clientId, $payload, $signature);
    }

    public function testRefundEventsAreNotPaid()
    {
        foreach (['payment.refunded' => 'refunded', 'payment.refund_pending' => 'pending_refund'] as $event => $status) {
            $result = new WebhookEvent([
                'event' => $event,
                'timestamp' => '2023-01-01T00:00:00Z',
                'data' => ['status' => $status, 'amount' => 150000],
            ]);

            $this->assertFalse($result->isPaid());
            $this->assertSame($event, $result->getType());
            $this->assertSame($status, $result->get('status'));
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: bool, 4: bool, 5: bool}>
     */
    public function webhookEventProvider(): array
    {
        return [
            'completed' => [WebhookEvent::COMPLETED, 'payment.completed', 'paid', true, false, false],
            'pending' => [WebhookEvent::PENDING, 'payment.pending', 'pending', false, false, false],
            'failed' => [WebhookEvent::FAILED, 'payment.failed', 'failed', false, true, false],
            'cancelled' => [WebhookEvent::CANCELLED, 'payment.cancelled', 'cancelled', false, true, false],
            'expired' => [WebhookEvent::EXPIRED, 'payment.expired', 'expired', false, true, false],
            'voided' => [WebhookEvent::VOIDED, 'payment.voided', 'voided', false, false, false],
            'void_pending' => [WebhookEvent::VOID_PENDING, 'payment.void_pending', 'pending_void', false, false, false],
            'chargeback_pending' => [WebhookEvent::CHARGEBACK_PENDING, 'payment.chargeback_pending', 'pending_chargeback', false, false, false],
            'refunded' => [WebhookEvent::REFUNDED, 'payment.refunded', 'refunded', false, false, true],
            'refund_pending' => [WebhookEvent::REFUND_PENDING, 'payment.refund_pending', 'pending_refund', false, false, false],
        ];
    }

    /**
     * @dataProvider webhookEventProvider
     */
    public function testEventConstantsAndHelpers(string $constant, string $eventName, string $status, bool $paid, bool $failed, bool $refunded)
    {
        $this->assertSame($eventName, $constant);

        $event = new WebhookEvent([
            'event' => $eventName,
            'timestamp' => 1741620645,
            'commerce_id' => 456,
            'data' => [
                'id' => 12345,
                'payment_id' => 12345,
                'link_id' => '550e8400-e29b-41d4-a716-446655440000',
                'amount' => 150000,
                'status' => $status,
                'payment_method' => 'qr',
                'payment_date' => null,
                'reference' => 'ORDER-1001',
            ],
        ]);

        $this->assertSame($eventName, $event->getType());
        $this->assertSame($status, $event->get('status'));
        $this->assertSame($paid, $event->isPaid());
        $this->assertSame($failed, $event->isFailed());
        $this->assertSame($refunded, $event->isRefunded());
    }

    public function testUnknownEventDoesNotThrow()
    {
        $method = 'POST';
        $requestUri = '/webhook/test';
        $timestamp = (string) time();
        $clientId = 'demo-client';
        $payload = json_encode([
            'event' => 'payment.some_future_event',
            'timestamp' => 1741620645,
            'commerce_id' => 456,
            'data' => ['id' => 1, 'payment_id' => 1, 'link_id' => null, 'amount' => 1, 'status' => 'future', 'payment_method' => 'qr', 'payment_date' => null, 'reference' => null],
        ]);
        $signature = $this->sign($method, $requestUri, $timestamp, $clientId, $payload);

        $event = $this->webhook->processEvent($method, $requestUri, $timestamp, $clientId, $payload, $signature);

        $this->assertSame('payment.some_future_event', $event->getType());
        $this->assertFalse($event->isPaid());
        $this->assertFalse($event->isFailed());
        $this->assertFalse($event->isRefunded());
    }

    public function testOffsetExistsSeesDataKeys()
    {
        $event = new WebhookEvent([
            'event' => 'payment.completed',
            'timestamp' => 1741620645,
            'data' => ['payment_id' => 12345, 'link_id' => null],
        ]);

        $this->assertTrue(isset($event['timestamp']), 'top-level key');
        $this->assertTrue($event->offsetExists('payment_id'), 'data key');
        $this->assertTrue($event->offsetExists('link_id'), 'data key with null value');
        $this->assertFalse($event->offsetExists('missing_key'));
        $this->assertSame(
            $event->get('payment_id') !== null,
            $event->offsetExists('payment_id'),
            'offsetExists should agree with get()'
        );
    }
}
