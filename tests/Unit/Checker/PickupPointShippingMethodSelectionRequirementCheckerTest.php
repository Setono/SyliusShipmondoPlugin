<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Unit\Checker;

use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Setono\SyliusShipmondoPlugin\Checker\PickupPointShippingMethodSelectionRequirementChecker;
use Sylius\Component\Core\Checker\OrderShippingMethodSelectionRequirementCheckerInterface;
use Sylius\Component\Core\Model\Shipment as BaseShipment;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Component\Core\Model\ShippingMethod as BaseShippingMethod;
use Tests\Setono\SyliusShipmondoPlugin\Application\Model\Order;
use Tests\Setono\SyliusShipmondoPlugin\Application\Model\Shipment;
use Tests\Setono\SyliusShipmondoPlugin\Application\Model\ShippingMethod;
use Tests\Setono\SyliusShipmondoPlugin\Support\PickupPoints;

final class PickupPointShippingMethodSelectionRequirementCheckerTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @test
     */
    public function it_requires_the_shipping_step_when_sylius_does(): void
    {
        $order = self::order(self::shipment(self::shippingMethod(false)));

        self::assertTrue($this->checker($order, true)->isShippingMethodSelectionRequired($order));
    }

    /**
     * The pickup point picker is only on the shipping step, and a pickup point is chosen near the shipping address,
     * which the address step can change
     *
     * @test
     *
     * @dataProvider shipmentsWithPickupPointDelivery
     */
    public function it_requires_the_shipping_step_for_a_shipment_with_pickup_point_delivery(ShipmentInterface $shipment): void
    {
        $order = self::order(self::shipment(self::shippingMethod(false)), $shipment);

        self::assertTrue($this->checker($order, false)->isShippingMethodSelectionRequired($order));
    }

    /**
     * @return iterable<string, array{ShipmentInterface}>
     */
    public static function shipmentsWithPickupPointDelivery(): iterable
    {
        $withPickupPoint = self::shipment(self::shippingMethod(true));
        $withPickupPoint->setShipmondoPickupPoint(PickupPoints::create());

        $withoutThePluginsShipment = new BaseShipment();
        $withoutThePluginsShipment->setMethod(self::shippingMethod(true));

        yield 'without a pickup point' => [self::shipment(self::shippingMethod(true))];
        yield 'with a pickup point' => [$withPickupPoint];
        yield 'a shipment that cannot hold a pickup point' => [$withoutThePluginsShipment];
    }

    /**
     * @test
     *
     * @dataProvider shipmentsWithoutPickupPointDelivery
     */
    public function it_lets_sylius_skip_the_shipping_step_otherwise(ShipmentInterface $shipment): void
    {
        $order = self::order($shipment);

        self::assertFalse($this->checker($order, false)->isShippingMethodSelectionRequired($order));
    }

    /**
     * @return iterable<string, array{ShipmentInterface}>
     */
    public static function shipmentsWithoutPickupPointDelivery(): iterable
    {
        yield 'no pickup point delivery' => [self::shipment(self::shippingMethod(false))];
        yield 'a shipping method without the plugin\'s setting' => [self::shipment(new BaseShippingMethod())];
        yield 'no shipping method' => [new Shipment()];
    }

    /**
     * @test
     */
    public function it_lets_sylius_skip_the_shipping_step_of_an_order_without_shipments(): void
    {
        $order = new Order();

        self::assertFalse($this->checker($order, false)->isShippingMethodSelectionRequired($order));
    }

    private function checker(Order $order, bool $requiredBySylius): PickupPointShippingMethodSelectionRequirementChecker
    {
        $decorated = $this->prophesize(OrderShippingMethodSelectionRequirementCheckerInterface::class);
        $decorated->isShippingMethodSelectionRequired($order)->willReturn($requiredBySylius);

        return new PickupPointShippingMethodSelectionRequirementChecker($decorated->reveal());
    }

    private static function order(ShipmentInterface ...$shipments): Order
    {
        $order = new Order();
        foreach ($shipments as $shipment) {
            $order->addShipment($shipment);
        }

        return $order;
    }

    private static function shipment(BaseShippingMethod $shippingMethod): Shipment
    {
        $shipment = new Shipment();
        $shipment->setMethod($shippingMethod);

        return $shipment;
    }

    private static function shippingMethod(bool $pickupPointDelivery): ShippingMethod
    {
        $shippingMethod = new ShippingMethod();
        $shippingMethod->setPickupPointDelivery($pickupPointDelivery);

        return $shippingMethod;
    }
}
