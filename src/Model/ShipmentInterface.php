<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Model;

use Setono\Shipmondo\Response\PickupPoint\PickupPoint;
use Sylius\Component\Core\Model\ShipmentInterface as BaseShipmentInterface;

interface ShipmentInterface extends BaseShipmentInterface
{
    /**
     * The pickup point the customer chose in the shipping step of the checkout for the shipment's shipping method. The
     * shipping step drops it for a shipping method without pickup point delivery, and the shipment drops it whenever its
     * shipping method changes ({@see ShipmentTrait::setMethod()}). The checkout's complete step refuses an order whose
     * shipment has a shipping method with pickup point delivery and no pickup point, and the checkout doesn't skip the
     * shipping step for it
     */
    public function setShipmondoPickupPoint(?PickupPoint $shipmondoPickupPoint): void;

    public function getShipmondoPickupPoint(): ?PickupPoint;
}
