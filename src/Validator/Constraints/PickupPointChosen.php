<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Validator\Constraints;

use Symfony\Component\Validator\Constraint;

/**
 * Every shipment of the order whose shipping method has pickup point delivery has a pickup point. Sylius can change a
 * shipment's shipping method after the shipping step, which drops its pickup point, so the complete step checks it
 * again
 */
final class PickupPointChosen extends Constraint
{
    public string $message = 'setono_sylius_shipmondo.checkout.pickup_point.not_chosen';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
