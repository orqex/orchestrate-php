<?php

declare(strict_types=1);

namespace Orqex\Orchestrate\Tests\Unit\Webhook;

use GuzzleHttp\Psr7\ServerRequest;
use Orqex\Orchestrate\Exception\OrchestrateException;
use Orqex\Orchestrate\Exception\WebhookVerificationException;
use Orqex\Orchestrate\Webhook\Webhook;
use PHPUnit\Framework\TestCase;

final class WebhookTest extends TestCase
{
    private const string KEY = 'orqex-standard-webhooks-test-key';

    private const string SECRET = 'whsec_b3JxZXgtc3RhbmRhcmQtd2ViaG9va3MtdGVzdC1rZXk=';

    private const string MESSAGE_ID = 'msg_2KWPBgLlAfxdpx2AI54pPJ85f4W';

    private const int TIMESTAMP = 1700000000;

    private const string PAYLOAD = '{"type":"payment_intent.succeeded","data":{"id":"pi_123"}}';

    private const string EXPECTED_SIGNATURE = 'I+0/YDbTSaIELssJFKEntPpXVBQA45H6Sh34h1v/Iq4=';

    public function test_the_shared_test_vector_matches_an_independent_computation(): void
    {
        $this->assertSame(
            self::EXPECTED_SIGNATURE,
            $this->signature(self::KEY, self::MESSAGE_ID, self::TIMESTAMP, self::PAYLOAD),
        );
        $this->assertSame(self::SECRET, 'whsec_' . base64_encode(self::KEY));
    }

    public function test_it_returns_the_decoded_payload_for_a_valid_signature(): void
    {
        $event = $this->webhook()->verify(self::PAYLOAD, $this->headers());

        $this->assertSame(['type' => 'payment_intent.succeeded', 'data' => ['id' => 'pi_123']], $event);
    }

    public function test_it_rejects_a_signature_made_with_another_secret(): void
    {
        $headers = $this->headers(signature: 'v1,' . $this->signature('another-key', self::MESSAGE_ID, self::TIMESTAMP, self::PAYLOAD));

        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('No matching webhook signature');

        $this->webhook()->verify(self::PAYLOAD, $headers);
    }

    public function test_it_rejects_a_tampered_body(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('No matching webhook signature');

        $this->webhook()->verify(str_replace('pi_123', 'pi_999', self::PAYLOAD), $this->headers());
    }

    public function test_it_rejects_a_tampered_message_id(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('No matching webhook signature');

        $this->webhook()->verify(self::PAYLOAD, $this->headers(id: 'msg_other'));
    }

    public function test_it_rejects_a_stale_timestamp(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('outside the tolerance window');

        $this->webhook(now: self::TIMESTAMP + 301)->verify(self::PAYLOAD, $this->headers());
    }

    public function test_it_rejects_a_timestamp_too_far_in_the_future(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('outside the tolerance window');

        $this->webhook(now: self::TIMESTAMP - 301)->verify(self::PAYLOAD, $this->headers());
    }

    public function test_it_accepts_a_timestamp_at_the_edge_of_the_tolerance(): void
    {
        $this->assertNotEmpty($this->webhook(now: self::TIMESTAMP + 300)->verify(self::PAYLOAD, $this->headers()));
        $this->assertNotEmpty($this->webhook(now: self::TIMESTAMP - 300)->verify(self::PAYLOAD, $this->headers()));
    }

    public function test_the_tolerance_is_configurable(): void
    {
        $webhook = new Webhook(self::SECRET, 60, static fn (): int => self::TIMESTAMP + 61);

        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('outside the tolerance window');

        $webhook->verify(self::PAYLOAD, $this->headers());
    }

    public function test_it_rejects_a_non_numeric_timestamp(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('Invalid webhook timestamp');

        $this->webhook()->verify(self::PAYLOAD, $this->headers(timestamp: '2023-11-14T22:13:20Z'));
    }

    public function test_it_names_every_missing_header(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('Missing webhook headers: webhook-id, webhook-timestamp, webhook-signature.');

        $this->webhook()->verify(self::PAYLOAD, ['content-type' => 'application/json']);
    }

    public function test_it_treats_an_empty_header_as_missing(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('Missing webhook headers: webhook-signature.');

        $this->webhook()->verify(self::PAYLOAD, $this->headers(signature: ''));
    }

    public function test_it_accepts_one_valid_signature_among_several(): void
    {
        $signatures = implode(' ', [
            'v1,' . $this->signature('old-key', self::MESSAGE_ID, self::TIMESTAMP, self::PAYLOAD),
            'v1a,' . self::EXPECTED_SIGNATURE,
            'v1,' . self::EXPECTED_SIGNATURE,
        ]);

        $event = $this->webhook()->verify(self::PAYLOAD, $this->headers(signature: $signatures));

        $this->assertSame('pi_123', $event['data']['id']);
    }

    public function test_it_ignores_a_valid_signature_under_another_version(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('No matching webhook signature');

        $this->webhook()->verify(self::PAYLOAD, $this->headers(signature: 'v2,' . self::EXPECTED_SIGNATURE));
    }

    public function test_header_names_are_case_insensitive(): void
    {
        $headers = [
            'Webhook-Id'        => self::MESSAGE_ID,
            'WEBHOOK-TIMESTAMP' => (string) self::TIMESTAMP,
            'Webhook-Signature' => 'v1,' . self::EXPECTED_SIGNATURE,
        ];

        $this->assertSame('pi_123', $this->webhook()->verify(self::PAYLOAD, $headers)['data']['id']);
    }

    public function test_it_accepts_header_values_as_lists(): void
    {
        $headers = [
            'webhook-id'        => [self::MESSAGE_ID],
            'webhook-timestamp' => [(string) self::TIMESTAMP],
            'webhook-signature' => ['v1,' . self::EXPECTED_SIGNATURE],
        ];

        $this->assertSame('pi_123', $this->webhook()->verify(self::PAYLOAD, $headers)['data']['id']);
    }

    public function test_it_verifies_a_psr7_request(): void
    {
        $request = new ServerRequest('POST', 'https://merchant.example/webhooks/orqex', $this->headers(), self::PAYLOAD);

        $this->assertSame('pi_123', $this->webhook()->verifyRequest($request)['data']['id']);
    }

    public function test_it_rejects_a_signed_body_that_is_not_json(): void
    {
        $headers = $this->headers(signature: 'v1,' . $this->signature(self::KEY, self::MESSAGE_ID, self::TIMESTAMP, 'not json'));

        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('Invalid webhook payload');

        $this->webhook()->verify('not json', $headers);
    }

    public function test_it_rejects_a_signed_body_that_is_a_json_scalar(): void
    {
        $headers = $this->headers(signature: 'v1,' . $this->signature(self::KEY, self::MESSAGE_ID, self::TIMESTAMP, '42'));

        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('Invalid webhook payload');

        $this->webhook()->verify('42', $headers);
    }

    public function test_it_rejects_a_secret_without_the_whsec_prefix(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('Invalid webhook secret');

        new Webhook(base64_encode(self::KEY));
    }

    public function test_it_rejects_a_secret_that_is_not_base64(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('Invalid webhook secret');

        new Webhook('whsec_not*base64!');
    }

    public function test_it_rejects_an_empty_secret_key(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('Invalid webhook secret');

        new Webhook('whsec_');
    }

    public function test_it_rejects_a_negative_tolerance(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('Invalid webhook tolerance');

        new Webhook(self::SECRET, -1);
    }

    public function test_the_exception_is_an_orchestrate_exception(): void
    {
        $this->assertInstanceOf(OrchestrateException::class, WebhookVerificationException::noMatchingSignature());
    }

    public function test_dumping_the_verifier_hides_the_secret(): void
    {
        ob_start();
        var_dump($this->webhook());
        print_r($this->webhook());
        $dump = (string) ob_get_clean();

        $this->assertStringNotContainsString(self::SECRET, $dump);
        $this->assertStringNotContainsString(self::KEY, $dump);
        $this->assertStringNotContainsString('b3JxZXgt', $dump);
        $this->assertStringContainsString('whsec_***', $dump);
    }

    public function test_serialising_the_verifier_is_refused(): void
    {
        $this->expectException(OrchestrateException::class);

        serialize($this->webhook());
    }

    private function webhook(int $now = self::TIMESTAMP): Webhook
    {
        return new Webhook(self::SECRET, now: static fn (): int => $now);
    }

    /**
     * @return array<string, string>
     */
    private function headers(
        string $id = self::MESSAGE_ID,
        string $timestamp = '1700000000',
        string $signature = 'v1,' . self::EXPECTED_SIGNATURE,
    ): array {
        return [
            'webhook-id'        => $id,
            'webhook-timestamp' => $timestamp,
            'webhook-signature' => $signature,
        ];
    }

    private function signature(string $key, string $messageId, int $timestamp, string $payload): string
    {
        return base64_encode(hash_hmac('sha256', "{$messageId}.{$timestamp}.{$payload}", $key, true));
    }
}
