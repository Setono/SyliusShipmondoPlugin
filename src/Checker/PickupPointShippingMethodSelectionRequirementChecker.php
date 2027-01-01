<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Checker;

use Setono\SyliusShipmondoPlugin\Model\ShippingMethodInterface;
use Sylius\Component\Core\Checker\OrderShippingMethodSelectionRequirementCheckerInterface;
use Sylius\Component\Core\Model\OrderInterface;

/**
 * Requires the shipping step for a shipment whose shipping method has pickup point delivery, since the pickup point
 * picker is only on the shipping step. Sylius asks again after every address step, so this also holds when the
 * shipment already has a pickup point, which the customer chose near the shipping address before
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
            $shippingMethod = $shipment->getMethod();
            if ($shippingMethod instanceof ShippingMethodInterface && $shippingMethod->isPickupPointDelivery()) {
                return true;
            }
        }

        return false;
    }
}
