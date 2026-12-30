<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Event;

use Setono\Shipmondo\Request\SalesOrder\SalesOrderRequest;
use Setono\SyliusShipmondoPlugin\Model\OrderInterface;

/**
 * Dispatched after every sales order data mapper has mapped the order, so what a listener sets on the sales order
 * replaces what they mapped
 */
final readonly class SalesOrderMappedEvent
{
    public function __construct(
        public SalesOrderRequest $salesOrder,
        public OrderInterface $order,
    ) {
    }
}
