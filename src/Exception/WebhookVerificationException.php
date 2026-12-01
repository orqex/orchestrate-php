<?php

declare(strict_types=1);

namespace Orqex\Orchestrate\Exception;

/**
 * Thrown when an incoming Orqex webhook cannot be trusted: a header is
 * missing, the timestamp is outside the tolerance window, no signature
 * matches, the payload is not a JSON object, or the signing secret itself
 * is malformed.
 *
 * Answer the delivery with a 4xx and do not act on its payload.
 */
final class WebhookVerificationException extends \RuntimeException implements OrchestrateException
{
    public static function invalidSecret(): self
    {
        return new self('Invalid webhook secret: it must start with "whsec_" followed by a base64-encoded key.');
    }

    public static function invalidTolerance(): self
    {
        return new self('Invalid webhook tolerance: it must be zero or a positive number of seconds.');
    }

    /**
     * @param list<string> $missingHeaders
     */
    public static function missingHeaders(array $missingHeaders): self
    {
        return new self('Missing webhook headers: ' . implode(', ', $missingHeaders) . '.');
    }

    public static function invalidTimestamp(): self
    {
        return new self('Invalid webhook timestamp: "webhook-timestamp" must be a Unix time in seconds.');
    }

    public static function timestampOutsideTolerance(): self
    {
        return new self('Webhook timestamp is outside the tolerance window: the message is too old or too far in the future.');
    }

    public static function noMatchingSignature(): self
    {
        return new self('No matching webhook signature: the payload or the secret does not match.');
    }

    public static function invalidPayload(?\JsonException $previous = null): self
    {
        return new self('Invalid webhook payload: the body is not a JSON object.', 0, $previous);
    }
}
