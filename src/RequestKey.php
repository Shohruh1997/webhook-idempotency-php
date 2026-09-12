<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency;

use Ecomdev\WebhookIdempotency\Exception\InvalidRequestKey;

/**
 * Identity of a single webhook delivery.
 *
 * The pair (provider, externalId) is what the storage layer makes unique.
 * externalId must come from the provider — a transaction id, an update id,
 * an event id. Never generate it locally: a locally generated value is
 * different on every delivery and defeats the whole mechanism.
 */
final class RequestKey
{
    /** Fits a utf8mb4 composite unique index in MySQL without prefixing. */
    public const MAX_LENGTH = 160;

    public readonly string $provider;

    public readonly string $externalId;

    public function __construct(string $provider, string $externalId)
    {
        $provider = trim($provider);
        $externalId = trim($externalId);

        if ($provider === '') {
            throw new InvalidRequestKey('Provider name must not be empty.');
        }

        if ($externalId === '') {
            throw new InvalidRequestKey(
                'External id must not be empty. Use the identifier sent by the provider, '
                . 'not a locally generated one.'
            );
        }

        foreach (['provider' => $provider, 'external id' => $externalId] as $label => $value) {
            if (mb_strlen($value) > self::MAX_LENGTH) {
                throw new InvalidRequestKey(sprintf(
                    'The %s is longer than %d characters; hash it before building the key.',
                    $label,
                    self::MAX_LENGTH
                ));
            }
        }

        $this->provider = $provider;
        $this->externalId = $externalId;
    }

    public function equals(self $other): bool
    {
        return $this->provider === $other->provider
            && $this->externalId === $other->externalId;
    }

    public function __toString(): string
    {
        return $this->provider . ':' . $this->externalId;
    }
}
