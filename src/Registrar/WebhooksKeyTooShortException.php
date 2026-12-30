<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Registrar;

use Setono\Shipmondo\Webhook\WebhookParser;

/**
 * The webhooks were not registered, because the webhooks key is too short to sign them: Shipmondo signs them with
 * HS256, which needs a key of at least {@see WebhookParser::MINIMUM_KEY_LENGTH} bytes, so the SDK refuses a shorter
 * one. Nothing was asked of Shipmondo, so the webhooks registered before are kept. It carries the key's length, never
 * the key
 */
final class WebhooksKeyTooShortException extends \RuntimeException
{
    public readonly int $minimumLength;

    /**
     * @param int $length the webhooks key's length in bytes
     */
    public function __construct(public readonly int $length)
    {
        $this->minimumLength = WebhookParser::MINIMUM_KEY_LENGTH;

        parent::__construct(sprintf('The webhooks were not registered: the webhooks key is %d bytes long, and it must be at least %d bytes long.', $length, $this->minimumLength));
    }
}
