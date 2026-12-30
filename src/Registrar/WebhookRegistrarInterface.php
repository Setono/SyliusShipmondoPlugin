<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Registrar;

use Setono\Shipmondo\Exception\ShipmondoException;

interface WebhookRegistrarInterface
{
    /**
     * Makes this shop's webhooks in Shipmondo match the wanted ones at the shop's webhook endpoint, as the router
     * generates it, e.g. at the host the admin is opened at: it creates the missing ones, including those Shipmondo has
     * deactivated or sends to another endpoint, deletes the ones that aren't wanted and the duplicates, and leaves the
     * rest. When nothing differs, it only fetches the webhooks. Then it records the registration: the endpoint, and the
     * time. So it is safe to run often, e.g. daily with setono:sylius-shipmondo:register-webhooks
     *
     * @throws UnreachableWebhookEndpointException when Shipmondo can't reach the endpoint, before anything is asked of
     *                                             Shipmondo
     * @throws WebhooksKeyTooShortException when the webhooks key is too short to sign the webhooks, before anything is
     *                                      asked of Shipmondo
     * @throws ShipmondoException when a call to Shipmondo fails, which can leave only some of the differences fixed.
     *                            The registration isn't recorded
     */
    public function register(): void;

    /**
     * Compares this shop's webhooks in Shipmondo with the wanted ones at the endpoint, without changing anything
     *
     * @param string $endpoint the URL Shipmondo sends the webhooks to, e.g. https://shop.example.com/webhook/shipmondo
     *
     * @throws ShipmondoException when the webhooks can't be fetched from Shipmondo
     */
    public function compare(string $endpoint): WebhookComparison;
}
