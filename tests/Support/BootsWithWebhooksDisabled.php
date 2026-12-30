<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Support;

use Symfony\Component\HttpKernel\KernelInterface;
use Tests\Setono\SyliusShipmondoPlugin\Application\Kernel;
use Webmozart\Assert\Assert;

/**
 * Boots the test application with the plugin's webhooks disabled (`setono_sylius_shipmondo.webhooks.enabled: false`),
 * as a shop without Shipmondo Pro configures it
 */
trait BootsWithWebhooksDisabled
{
    /**
     * @param array<array-key, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        $environment = $options['environment'] ?? 'test';
        Assert::string($environment);

        return new Kernel($environment, (bool) ($options['debug'] ?? true), webhooksEnabled: false);
    }
}
