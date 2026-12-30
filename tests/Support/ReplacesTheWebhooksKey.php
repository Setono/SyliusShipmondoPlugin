<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Support;

use Webmozart\Assert\Assert;

/**
 * Lets a test give the shop another SHIPMONDO_WEBHOOKS_KEY than the test application's. The test case puts the
 * application's back in its tearDown() with restoreTheWebhooksKey()
 */
trait ReplacesTheWebhooksKey
{
    private ?string $applicationsWebhooksKey = null;

    /**
     * Gives the shop this SHIPMONDO_WEBHOOKS_KEY for the rest of the test. A container reads an environment variable
     * once, so call it before anything reads the key, e.g. before the first request
     */
    protected function useWebhooksKey(string $webhooksKey): void
    {
        if (null === $this->applicationsWebhooksKey) {
            $applicationsWebhooksKey = $_ENV['SHIPMONDO_WEBHOOKS_KEY'] ?? null;
            Assert::string($applicationsWebhooksKey);
            $this->applicationsWebhooksKey = $applicationsWebhooksKey;
        }

        $_ENV['SHIPMONDO_WEBHOOKS_KEY'] = $_SERVER['SHIPMONDO_WEBHOOKS_KEY'] = $webhooksKey;
    }

    private function restoreTheWebhooksKey(): void
    {
        if (null === $this->applicationsWebhooksKey) {
            return;
        }

        $_ENV['SHIPMONDO_WEBHOOKS_KEY'] = $_SERVER['SHIPMONDO_WEBHOOKS_KEY'] = $this->applicationsWebhooksKey;
        $this->applicationsWebhooksKey = null;
    }
}
