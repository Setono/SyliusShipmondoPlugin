<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Unit\DependencyInjection;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Setono\Shipmondo\Client\ClientInterface;
use Setono\Shipmondo\Client\Endpoint\PaymentGatewaysEndpoint;
use Setono\Shipmondo\Client\Endpoint\PickupPointsEndpoint;
use Setono\Shipmondo\Client\Endpoint\SalesOrdersEndpoint;
use Setono\Shipmondo\Client\Endpoint\ShipmentTemplatesEndpoint;
use Setono\Shipmondo\Client\Endpoint\WebhooksEndpoint;
use Setono\Shipmondo\Request\Payload;

/**
 * Decorates the Shipmondo client as a shop would, and records which of its methods it was asked for. The SDK's Client
 * is final, so a decorator implements ClientInterface
 */
final class ClientDecoratorSpy implements ClientInterface
{
    /** @var list<string> */
    private array $calls = [];

    public function __construct(private readonly ClientInterface $client)
    {
    }

    /**
     * @return list<string> the names of the methods it was asked for, in order
     */
    public function calls(): array
    {
        return $this->calls;
    }

    public function getLastRequest(): ?RequestInterface
    {
        $this->calls[] = __FUNCTION__;

        return $this->client->getLastRequest();
    }

    public function getLastResponse(): ?ResponseInterface
    {
        $this->calls[] = __FUNCTION__;

        return $this->client->getLastResponse();
    }

    public function request(RequestInterface $request): ResponseInterface
    {
        $this->calls[] = __FUNCTION__;

        return $this->client->request($request);
    }

    public function get(string $uri, array $query = []): array
    {
        $this->calls[] = __FUNCTION__;

        return $this->client->get($uri, $query);
    }

    public function post(string $uri, Payload $body): array
    {
        $this->calls[] = __FUNCTION__;

        return $this->client->post($uri, $body);
    }

    public function delete(string $uri, int $id): array
    {
        $this->calls[] = __FUNCTION__;

        return $this->client->delete($uri, $id);
    }

    public function paymentGateways(): PaymentGatewaysEndpoint
    {
        $this->calls[] = __FUNCTION__;

        return $this->client->paymentGateways();
    }

    public function pickupPoints(): PickupPointsEndpoint
    {
        $this->calls[] = __FUNCTION__;

        return $this->client->pickupPoints();
    }

    public function salesOrders(): SalesOrdersEndpoint
    {
        $this->calls[] = __FUNCTION__;

        return $this->client->salesOrders();
    }

    public function shipmentTemplates(): ShipmentTemplatesEndpoint
    {
        $this->calls[] = __FUNCTION__;

        return $this->client->shipmentTemplates();
    }

    public function webhooks(): WebhooksEndpoint
    {
        $this->calls[] = __FUNCTION__;

        return $this->client->webhooks();
    }
}
