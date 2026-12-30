<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Checker;

use Setono\SyliusShipmondoPlugin\Model\ShipmentInterface;
use Setono\SyliusShipmondoPlugin\Model\ShippingMethodInterface;
use Sylius\Component\Core\Checker\OrderShippingMethodSelectionRequirementCheckerInterface;
use Sylius\Component\Core\Model\OrderInterface;

/**
 * Requires the shipping step while a shipment's shipping method has pickup point delivery and the shipment has no
 * pickup point, since the pickup point picker is only on the shipping step. Sylius skips the shipping step, when the
 * channel allows it, for an order whose every shipment has exactly one shipping method to choose from
 */
final readonly class PickupPointShippingMethodSelectionRequirementChecker implements OrderShippingMethodSelectionRequirementCheckerInterface
{
    public function __construct(private OrderShippingMethodSelectionRequirementCheckerInterface $decorated)
    {
    }

    public function isShippingMethodSelectionRequired(OrderInterface $order): bool
    {
        if ($this->decorated->isShippingMethodSelectionRequired($order)) {
            return true;
        }

        foreach ($order->getShipments() as $shipment) {
            if (!$shipment instanceof ShipmentInterface || null !== $shipment->getShipmondoPickupPoint()) {
                continue;
            }

            $shippingMethod = $shipment->getMethod();
            if ($shippingMethod instanceof ShippingMethodInterface && $shippingMethod->isPickupPointDelivery()) {
                return true;
            }
        }

        return false;
    }
}
