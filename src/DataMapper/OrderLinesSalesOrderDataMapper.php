<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\DataMapper;

use Psr\EventDispatcher\EventDispatcherInterface;
use Setono\Shipmondo\Request\SalesOrder\OrderLine;
use Setono\Shipmondo\Request\SalesOrder\SalesOrderRequest;
use Setono\SyliusShipmondoPlugin\Event\OrderLineMappedEvent;
use Setono\SyliusShipmondoPlugin\Model\OrderInterface;
use Sylius\Component\Core\Model\OrderItemUnitInterface;
use Webmozart\Assert\Assert;

final readonly class OrderLinesSalesOrderDataMapper implements SalesOrderDataMapperInterface
{
    public function __construct(private EventDispatcherInterface $eventDispatcher)
    {
    }

    public function map(OrderInterface $order, SalesOrderRequest $salesOrder): void
    {
        foreach ($order->getItems() as $orderItem) {
            /** @var OrderItemUnitInterface|false $orderItemUnit */
            $orderItemUnit = $orderItem->getUnits()->first();
            Assert::isInstanceOf($orderItemUnit, OrderItemUnitInterface::class);

            $unitPrice = AmountWithVat::fromAmountIncludingVat($orderItemUnit->getTotal(), $orderItemUnit->getTaxTotal());

            $itemName = (string) $orderItem->getProductName();
            $variantName = $orderItem->getVariantName();
            if (null !== $variantName && '' !== trim($variantName)) {
                $itemName .= sprintf(' (%s)', $variantName);
            }

            $orderLine = new OrderLine(
                itemName: $itemName,
                itemSku: $orderItem->getVariant()?->getCode(),
                quantity: $orderItem->getQuantity(),
                unitPriceExcludingVat: $unitPrice->amountExcludingVat(),
                vatPercent: $unitPrice->vatPercent(),
                currencyCode: $order->getCurrencyCode(),
                unitWeight: null === $orderItem->getVariant()?->getWeight() ? null : (int) $orderItem->getVariant()->getWeight(),
            );

            $this->eventDispatcher->dispatch(new OrderLineMappedEvent($orderLine, $orderItem, $order));

            $salesOrder->orderLines[] = $orderLine;
        }
    }
}
