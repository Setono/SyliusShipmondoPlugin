<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Unit\Model;

use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\ShippingMethod as BaseShippingMethod;
use Sylius\Component\Shipping\Model\ShippingMethodInterface;
use Tests\Setono\SyliusShipmondoPlugin\Application\Model\Shipment;
use Tests\Setono\SyliusShipmondoPlugin\Application\Model\ShippingMethod;
use Tests\Setono\SyliusShipmondoPlugin\Support\PickupPoints;

final class ShipmentTraitTest extends TestCase
{
    /**
     * @test
     */
    public function it_holds_the_chosen_pickup_point(): void
    {
        $shipment = new Shipment();
        self::assertNull($shipment->getShipmondoPickupPoint());

        $pickupPoint = PickupPoints::create();
        $shipment->setShipmondoPickupPoint($pickupPoint);
        self::assertSame($pickupPoint, $shipment->getShipmondoPickupPoint());

        $shipment->setShipmondoPickupPoint(null);
        self::assertNull($shipment->getShipmondoPickupPoint());
    }

    /**
     * The pickup point was chosen for the shipping method, also when the next one has pickup point delivery with the
     * same carrier
     *
     * @test
     *
     * @dataProvider otherShippingMethods
     */
    public function it_drops_the_pickup_point_when_its_shipping_method_changes(?ShippingMethodInterface $next): void
    {
        $shipment = new Shipment();
        $shipment->setMethod(self::pickupPointShippingMethod());
        $shipment->setShipmondoPickupPoint(PickupPoints::create());

        $shipment->setMethod($next);

        self::assertSame($next, $shipment->getMethod());
        self::assertNull($shipment->getShipmondoPickupPoint());
    }

    /**
     * @return iterable<string, array{?ShippingMethodInterface}>
     */
    public static function otherShippingMethods(): iterable
    {
        yield 'pickup point delivery with the same carrier' => [self::pickupPointShippingMethod()];
        yield 'no pickup point delivery' => [new BaseShippingMethod()];
        yield 'none' => [null];
    }

    /**
     * @test
     */
    public function it_keeps_the_pickup_point_when_its_shipping_method_is_set_again(): void
    {
        $shippingMethod = self::pickupPointShippingMethod();
        $shipment = new Shipment();
        $shipment->setMethod($shippingMethod);
        $pickupPoint = PickupPoints::create();
        $shipment->setShipmondoPickupPoint($pickupPoint);

        $shipment->setMethod($shippingMethod);

        self::assertSame($shippingMethod, $shipment->getMethod());
        self::assertSame($pickupPoint, $shipment->getShipmondoPickupPoint());
    }

    private static function pickupPointShippingMethod(): ShippingMethod
    {
        $shippingMethod = new ShippingMethod();
        $shippingMethod->setPickupPointDelivery(true);
        $shippingMethod->setCarrierCode('gls');

        return $shippingMethod;
    }
}
