<?php

declare(strict_types=1);

namespace Orqex\Orchestrate\Webhook;

use Orqex\Orchestrate\Exception\InvalidArgumentException;
use Orqex\Orchestrate\Exception\WebhookVerificationException;
use Psr\Http\Message\RequestInterface;

/**
 * Verifies Orqex webhook deliveries signed with the Standard Webhooks scheme
 * (https://www.standardwebhooks.com/).
 *
 * Each webhook URL has its own `whsec_` secret, shown in the Orqex dashboard.
 * Pass the raw request body exactly as received: re-encoding the JSON changes
 * the bytes and breaks the signature.
 *
 *   $webhook = new Webhook('whsec_...');
 *   $event = $webhook->verify($rawBody, $headers);
 */
final class Webhook
{
    public const string HEADER_ID = 'webhook-id';

    public const string HEADER_TIMESTAMP = 'webhook-timestamp';

    public const string HEADER_SIGNATURE = 'webhook-signature';

    public const int DEFAULT_TOLERANCE_SECONDS = 300;

    private const string SECRET_PREFIX = 'whsec_';

    private const string SIGNATURE_VERSION = 'v1';

    private readonly string $key;

    /** @var \Closure(): int */
    private readonly \Closure $now;

    /**
     * @param null|\Closure(): int $now Current Unix time in seconds; defaults to time().
     *
     * @throws WebhookVerificationException When the secret or the tolerance is malformed.
     */
    public function __construct(
        #[\SensitiveParameter]
        string $secret,
        private readonly int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
        ?\Closure $now = null,
    ) {
        if ($toleranceSeconds < 0) {
            throw WebhookVerificationException::invalidTolerance();
        }

        $this->key = $this->decodeSecret($secret);
        $this->now = $now ?? static fn (): int => time();
    }

    /**
     * Verify a delivery and return its decoded JSON payload.
     *
     * Header names are matched case-insensitively. Values may be plain strings
     * or lists of strings, as returned by PSR-7 `getHeaders()` or Symfony's
     * `HeaderBag::all()`.
     *
     * @param array<string, mixed> $headers
     *
     * @return array<array-key, mixed>
     *
     * @throws WebhookVerificationException
     */
    public function verify(string $payload, array $headers): array
    {
        $normalisedHeaders = $this->normaliseHeaders($headers);

        $missingHeaders = array_values(array_filter(
            [self::HEADER_ID, self::HEADER_TIMESTAMP, self::HEADER_SIGNATURE],
            static fn (string $name): bool => ($normalisedHeaders[$name] ?? '') === '',
        ));

        if ($missingHeaders !== []) {
            throw WebhookVerificationException::missingHeaders($missingHeaders);
        }

        $messageId = $normalisedHeaders[self::HEADER_ID];
        $timestamp = $normalisedHeaders[self::HEADER_TIMESTAMP];

        if (abs(($this->now)() - $this->parseTimestamp($timestamp)) > $this->toleranceSeconds) {
            throw WebhookVerificationException::timestampOutsideTolerance();
        }

        $expectedSignature = $this->sign($messageId, $timestamp, $payload);

        if (! $this->hasMatchingSignature($normalisedHeaders[self::HEADER_SIGNATURE], $expectedSignature)) {
            throw WebhookVerificationException::noMatchingSignature();
        }

        return $this->decodePayload($payload);
    }

    /**
     * Verify a PSR-7 request (a `ServerRequestInterface` included).
     *
     * @return array<array-key, mixed>
     *
     * @throws WebhookVerificationException
     */
    public function verifyRequest(RequestInterface $request): array
    {
        return $this->verify((string) $request->getBody(), $request->getHeaders());
    }

    /**
     * Keep the signing secret out of var_dump, dd() and Laravel's exception pages.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'secret'           => self::SECRET_PREFIX . '***',
            'toleranceSeconds' => $this->toleranceSeconds,
        ];
    }

    /**
     * Never serialise the signing secret: a cached or queued payload must not carry it.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new InvalidArgumentException(
            'An Orqex webhook verifier must not be serialised: it holds a signing secret. '
            . 'Rebuild it from configuration instead.',
        );
    }

    private function decodeSecret(#[\SensitiveParameter] string $secret): string
    {
        $secret = trim($secret);

        if (! str_starts_with($secret, self::SECRET_PREFIX)) {
            throw WebhookVerificationException::invalidSecret();
        }

        $key = base64_decode(substr($secret, strlen(self::SECRET_PREFIX)), true);

        if ($key === false || $key === '') {
            throw WebhookVerificationException::invalidSecret();
        }

        return $key;
    }

    /**
     * @param array<string, mixed> $headers
     *
     * @return array<string, string>
     */
    private function normaliseHeaders(array $headers): array
    {
        $normalised = [];

        foreach ($headers as $name => $value) {
            $values = array_filter(
                is_array($value) ? $value : [$value],
                static fn (mixed $item): bool => is_string($item) && trim($item) !== '',
            );

            if ($values === []) {
                continue;
            }

            $normalised[strtolower((string) $name)] = trim(implode(' ', $values));
        }

        return $normalised;
    }

    private function parseTimestamp(string $timestamp): int
    {
        if (! ctype_digit($timestamp) || strlen($timestamp) > 12) {
            throw WebhookVerificationException::invalidTimestamp();
        }

        return (int) $timestamp;
    }

    private function sign(string $messageId, string $timestamp, string $payload): string
    {
        return base64_encode(hash_hmac('sha256', "{$messageId}.{$timestamp}.{$payload}", $this->key, true));
    }

    private function hasMatchingSignature(string $signatureHeader, string $expectedSignature): bool
    {
        foreach (preg_split('/\s+/', $signatureHeader, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $versionedSignature) {
            [$version, $signature] = array_pad(explode(',', $versionedSignature, 2), 2, '');

            if ($version === self::SIGNATURE_VERSION && hash_equals($expectedSignature, $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decodePayload(string $payload): array
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw WebhookVerificationException::invalidPayload($e);
        }

        if (! is_array($decoded)) {
            throw WebhookVerificationException::invalidPayload();
        }

        return $decoded;
    }
}
