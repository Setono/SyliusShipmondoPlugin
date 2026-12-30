<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Model;

use Doctrine\ORM\Mapping as ORM;
use Setono\Shipmondo\Response\PickupPoint\PickupPoint;
use Setono\SyliusShipmondoPlugin\Doctrine\Type\PickupPointType;
use Sylius\Component\Shipping\Model\ShippingMethodInterface;

trait ShipmentTrait
{
    /** @ORM\Column(type="setono_sylius_shipmondo_pickup_point", nullable=true) */
    #[ORM\Column(type: PickupPointType::NAME, nullable: true)]
    protected ?PickupPoint $shipmondoPickupPoint = null;

    /**
     * A pickup point is chosen for one shipping method, so any other shipping method drops it, also one with the same
     * carrier: Sylius sets the default shipping method outside the shipping step, where nothing checks the pickup point
     */
    public function setMethod(?ShippingMethodInterface $method): void
    {
        if ($method !== $this->getMethod()) {
            $this->shipmondoPickupPoint = null;
        }

        parent::setMethod($method);
    }

    public function setShipmondoPickupPoint(?PickupPoint $shipmondoPickupPoint): void
    {
        $this->shipmondoPickupPoint = $shipmondoPickupPoint;
    }

    public function getShipmondoPickupPoint(): ?PickupPoint
    {
        return $this->shipmondoPickupPoint;
    }
}
