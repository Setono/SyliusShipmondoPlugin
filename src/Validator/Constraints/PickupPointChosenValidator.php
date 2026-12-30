<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Validator\Constraints;

use Setono\SyliusShipmondoPlugin\Model\ShipmentInterface;
use Setono\SyliusShipmondoPlugin\Model\ShippingMethodInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Webmozart\Assert\Assert;

final class PickupPointChosenValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        Assert::isInstanceOf($constraint, PickupPointChosen::class);
        Assert::isInstanceOf($value, OrderInterface::class);

        foreach ($value->getShipments() as $shipment) {
            if (!$shipment instanceof ShipmentInterface || null !== $shipment->getShipmondoPickupPoint()) {
                continue;
            }

            $shippingMethod = $shipment->getMethod();
            if (!$shippingMethod instanceof ShippingMethodInterface || !$shippingMethod->isPickupPointDelivery()) {
                continue;
            }

            $this->context->addViolation($constraint->message, ['%shippingMethodName%' => $shippingMethod->getName()]);
        }
    }
}
