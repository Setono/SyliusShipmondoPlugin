<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Unit\Validator\Constraints;

use Setono\SyliusShipmondoPlugin\Validator\Constraints\PickupPointChosen;
use Setono\SyliusShipmondoPlugin\Validator\Constraints\PickupPointChosenValidator;
use Sylius\Component\Core\Model\Shipment as BaseShipment;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Component\Core\Model\ShippingMethod as BaseShippingMethod;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;
use Tests\Setono\SyliusShipmondoPlugin\Application\Model\Order;
use Tests\Setono\SyliusShipmondoPlugin\Application\Model\Shipment;
use Tests\Setono\SyliusShipmondoPlugin\Application\Model\ShippingMethod;
use Tests\Setono\SyliusShipmondoPlugin\Support\PickupPoints;

/**
 * @extends ConstraintValidatorTestCase<PickupPointChosenValidator>
 */
final class PickupPointChosenValidatorTest extends ConstraintValidatorTestCase
{
    /**
     * @test
     */
    public function it_is_a_constraint_on_the_order(): void
    {
        self::assertSame(Constraint::CLASS_CONSTRAINT, (new PickupPointChosen())->getTargets());
    }

    /**
     * @test
     */
    public function it_accepts_an_order_whose_pickup_point_shipping_method_has_a_pickup_point(): void
    {
        $shipment = self::shipment(self::shippingMethod('GLS pickup point', true));
        $shipment->setShipmondoPickupPoint(PickupPoints::create());

        $this->validator->validate(self::order($shipment), new PickupPointChosen());

        $this->assertNoViolation();
    }

    /**
     * @test
     *
     * @dataProvider shipmentsThatNeedNoPickupPoint
     */
    public function it_accepts_an_order_whose_shipping_method_needs_no_pickup_point(ShipmentInterface $shipment): void
    {
        $this->validator->validate(self::order($shipment), new PickupPointChosen());

        $this->assertNoViolation();
    }

    /**
     * @return iterable<string, array{ShipmentInterface}>
     */
    public static function shipmentsThatNeedNoPickupPoint(): iterable
    {
        yield 'no pickup point delivery' => [self::shipment(self::shippingMethod('UPS', false))];
        yield 'a shipping method without the plugin\'s setting' => [self::shipment(new BaseShippingMethod())];
        yield 'no shipping method' => [new Shipment()];
        yield 'a shipment that cannot hold a pickup point' => [(static function (): BaseShipment {
            $shipment = new BaseShipment();
            $shipment->setMethod(self::shippingMethod('GLS pickup point', true));

            return $shipment;
        })()];
    }

    /**
     * @test
     */
    public function it_accepts_an_order_without_shipments(): void
    {
        $this->validator->validate(new Order(), new PickupPointChosen());

        $this->assertNoViolation();
    }

    /**
     * @test
     */
    public function it_refuses_an_order_whose_pickup_point_shipping_method_has_no_pickup_point(): void
    {
        $this->validator->validate(self::order(self::shipment(self::shippingMethod('GLS pickup point', true))), new PickupPointChosen());

        $this->buildViolation('setono_sylius_shipmondo.checkout.pickup_point.not_chosen')
            ->setParameter('%shippingMethodName%', 'GLS pickup point')
            ->assertRaised()
        ;
    }

    /**
     * @test
     */
    public function it_names_each_shipping_method_whose_shipment_has_no_pickup_point(): void
    {
        $withPickupPoint = self::shipment(self::shippingMethod('GLS pickup point', true));
        $withPickupPoint->setShipmondoPickupPoint(PickupPoints::create());

        $this->validator->validate(self::order(
            self::shipment(self::shippingMethod('PostNord pickup point', true)),
            $withPickupPoint,
            self::shipment(self::shippingMethod('UPS', false)),
            self::shipment(self::shippingMethod('DAO pickup point', true)),
        ), new PickupPointChosen(['message' => 'Choose a pickup point for %shippingMethodName%']));

        $this->buildViolation('Choose a pickup point for %shippingMethodName%')
            ->setParameter('%shippingMethodName%', 'PostNord pickup point')
            ->buildNextViolation('Choose a pickup point for %shippingMethodName%')
            ->setParameter('%shippingMethodName%', 'DAO pickup point')
            ->assertRaised()
        ;
    }

    /**
     * @test
     */
    public function it_validates_only_its_own_constraint(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->validator->validate(new Order(), new NotBlank());
    }

    /**
     * @test
     */
    public function it_validates_only_an_order(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->validator->validate(new Shipment(), new PickupPointChosen());
    }

    protected function createValidator(): PickupPointChosenValidator
    {
        return new PickupPointChosenValidator();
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

    private static function shippingMethod(string $name, bool $pickupPointDelivery): BaseShippingMethod
    {
        $shippingMethod = new ShippingMethod();
        $shippingMethod->setCurrentLocale('en_US');
        $shippingMethod->setFallbackLocale('en_US');
        $shippingMethod->setName($name);
        $shippingMethod->setPickupPointDelivery($pickupPointDelivery);

        return $shippingMethod;
    }
}
