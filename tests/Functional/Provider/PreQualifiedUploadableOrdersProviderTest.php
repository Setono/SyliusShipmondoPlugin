<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Functional\Provider;

use Setono\SyliusShipmondoPlugin\Event\PreQualifiedUploadableOrdersQueryBuilderCreatedEvent;
use Setono\SyliusShipmondoPlugin\Model\OrderInterface;
use Setono\SyliusShipmondoPlugin\Provider\PreQualifiedUploadableOrdersProviderInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Component\Core\OrderPaymentStates;
use Sylius\Component\Core\OrderShippingStates;
use Sylius\Component\Resource\Factory\FactoryInterface;
use Sylius\Component\Shipping\ShipmentTransitions;
use Tests\Setono\SyliusShipmondoPlugin\Functional\FunctionalTestCase;
use Tests\Setono\SyliusShipmondoPlugin\Functional\Support\ShopFixtures;
use Webmozart\Assert\Assert;

/**
 * Which pending orders qualify for upload, as the upload run gets them from the database
 */
final class PreQualifiedUploadableOrdersProviderTest extends FunctionalTestCase
{
    /**
     * @test
     */
    public function it_provides_the_paid_and_the_authorized_orders_whose_shipments_are_ready(): void
    {
        $customer = $this->fixtures->createCustomer();
        $paid = $this->fixtures->createOrder($customer);
        $authorized = $this->fixtures->createOrder($customer, paid: false, authorized: true);
        $this->fixtures->createOrder($customer, paid: false);

        self::assertEqualsCanonicalizing([$paid->getNumber(), $authorized->getNumber()], $this->providedOrders());
    }

    /**
     * Sylius fulfils an order only once it is both shipped and paid, so an order shipped before its payment is captured
     * stays new
     *
     * @test
     */
    public function it_leaves_out_an_authorized_order_that_has_shipped(): void
    {
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer(), paid: false, authorized: true);
        $this->ship(self::shipments($order)[0]);

        $row = $this->orderRow(self::id($order));
        self::assertSame([OrderInterface::STATE_NEW, OrderShippingStates::STATE_SHIPPED], [$row['state'], $row['shipping_state']]);
        self::assertSame([], $this->providedOrders());
    }

    /**
     * @test
     */
    public function it_leaves_out_an_order_with_one_shipment_shipped_and_one_ready(): void
    {
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer());
        $this->addShipment($order);
        $this->ship(self::shipments($order)[0]);

        $row = $this->orderRow(self::id($order));
        self::assertSame([OrderInterface::STATE_NEW, OrderShippingStates::STATE_PARTIALLY_SHIPPED], [$row['state'], $row['shipping_state']]);
        self::assertSame([], $this->providedOrders());
    }

    /**
     * @test
     */
    public function it_leaves_out_an_order_with_a_shipment_in_a_state_another_plugin_adds(): void
    {
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer());
        self::shipments($order)[0]->setState('returned');
        $this->entityManager()->flush();

        self::assertSame([], $this->providedOrders());
    }

    /**
     * Sylius gives an order without shipments the shipping state shipped, so only its shipments tell that nothing of it
     * has shipped
     *
     * @test
     */
    public function it_provides_an_order_without_shipments(): void
    {
        $this->fixtures->variant->setShippingRequired(false);
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer(), paid: false, authorized: true);

        self::assertSame([], self::shipments($order));
        self::assertSame(OrderShippingStates::STATE_SHIPPED, $this->orderRow(self::id($order))['shipping_state']);
        self::assertSame([$order->getNumber()], $this->providedOrders());
    }

    /**
     * @test
     */
    public function it_provides_a_free_order_without_payments(): void
    {
        $channelPricing = $this->fixtures->variant->getChannelPricingForChannel($this->fixtures->channel);
        Assert::notNull($channelPricing);
        $channelPricing->setPrice(0);
        $this->fixtures->shippingMethod->setConfiguration([ShopFixtures::CHANNEL_CODE => ['amount' => 0]]);

        $order = $this->fixtures->createOrder($this->fixtures->createCustomer());

        self::assertSame(0, $order->getTotal());
        self::assertSame([], $this->paymentStates($order));
        self::assertSame(OrderPaymentStates::STATE_PAID, $this->orderRow(self::id($order))['payment_state']);
        self::assertSame([$order->getNumber()], $this->providedOrders());
    }

    /**
     * The order's payment state stays authorized whatever its payments are, as Sylius 1.14 leaves it after a payment's
     * cancel or fail, and as setono/sylius-gift-card-plugin resolves a completed gift card payment and an authorized
     * payment
     *
     * @test
     *
     * @dataProvider payments
     *
     * @param non-empty-list<array{string, int}> $payments
     */
    public function it_provides_an_order_only_when_its_authorized_and_completed_payments_cover_its_total(array $payments, bool $provided): void
    {
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer(), paid: false, authorized: true);
        self::assertSame(5500, $order->getTotal());
        $this->replacePayments($order, $payments);

        self::assertSame(OrderPaymentStates::STATE_AUTHORIZED, $this->orderRow(self::id($order))['payment_state']);
        self::assertSame($provided ? [$order->getNumber()] : [], $this->providedOrders());
    }

    /**
     * The order's total is 55.00
     *
     * @return iterable<string, array{non-empty-list<array{string, int}>, bool}>
     */
    public static function payments(): iterable
    {
        yield 'two authorized payments' => [[[PaymentInterface::STATE_AUTHORIZED, 3000], [PaymentInterface::STATE_AUTHORIZED, 2500]], true];
        yield 'a completed and an authorized payment, e.g. a gift card and a card' => [[[PaymentInterface::STATE_COMPLETED, 1000], [PaymentInterface::STATE_AUTHORIZED, 4500]], true];
        yield 'two completed payments' => [[[PaymentInterface::STATE_COMPLETED, 3000], [PaymentInterface::STATE_COMPLETED, 2500]], true];
        yield 'an authorized payment of a cent less than the total' => [[[PaymentInterface::STATE_AUTHORIZED, 5499]], false];
        yield 'a completed payment, and a cancelled one with the new one Sylius replaced it with' => [[[PaymentInterface::STATE_COMPLETED, 1000], [PaymentInterface::STATE_CANCELLED, 4500], [PaymentInterface::STATE_NEW, 4500]], false];
        yield 'a failed payment with the new one Sylius replaced it with' => [[[PaymentInterface::STATE_FAILED, 5500], [PaymentInterface::STATE_NEW, 5500]], false];
        yield 'an authorized and a processing payment' => [[[PaymentInterface::STATE_AUTHORIZED, 3000], [PaymentInterface::STATE_PROCESSING, 2500]], false];
    }

    /**
     * A listener may join the order's shipments and payments under aliases of its own, and narrows what qualifies. The
     * upload run iterates the orders, and Doctrine iterates a query that joins a to-many association only when it is
     * distinct, so such a listener makes it distinct
     *
     * @test
     */
    public function it_lets_a_listener_that_joins_the_shipments_and_the_payments_narrow_the_selection(): void
    {
        $ups = $this->fixtures->createRegularShippingMethod();
        $customer = $this->fixtures->createCustomer();
        $byUps = $this->fixtures->createOrder($customer, paid: false, authorized: true);
        $shippedByUps = $this->fixtures->createOrder($customer, paid: false, authorized: true);
        $paidByUps = $this->fixtures->createOrder($customer);
        $this->fixtures->createOrder($customer, paid: false, authorized: true);
        foreach ([$byUps, $shippedByUps, $paidByUps] as $order) {
            self::shipments($order)[0]->setMethod($ups);
        }
        $this->entityManager()->flush();
        $this->ship(self::shipments($shippedByUps)[0]);

        $this->eventDispatcher()->addListener(PreQualifiedUploadableOrdersQueryBuilderCreatedEvent::class, static function (PreQualifiedUploadableOrdersQueryBuilderCreatedEvent $event) use ($ups): void {
            $event->queryBuilder
                ->distinct()
                ->join('o.shipments', 'shipment')
                ->join('o.payments', 'payment')
                ->andWhere('shipment.method = :shippingMethod')
                ->andWhere('payment.state = :paymentState')
                ->setParameter('shippingMethod', $ups)
                ->setParameter('paymentState', PaymentInterface::STATE_AUTHORIZED)
            ;
        });

        self::assertSame([$byUps->getNumber()], $this->providedOrders());
    }

    /**
     * The numbers of the orders the provider provides
     *
     * @return list<string|null>
     */
    private function providedOrders(): array
    {
        $provider = static::getContainer()->get(PreQualifiedUploadableOrdersProviderInterface::class);
        Assert::isInstanceOf($provider, PreQualifiedUploadableOrdersProviderInterface::class);

        $numbers = [];
        foreach ($provider->getOrders() as $order) {
            $numbers[] = $order->getNumber();
        }

        return $numbers;
    }

    /**
     * Gives the order these payments, by their state and amount: the first replaces the order's own payment, the rest
     * are added
     *
     * @param non-empty-list<array{string, int}> $payments
     */
    private function replacePayments(OrderInterface $order, array $payments): void
    {
        $existing = $order->getLastPayment();
        Assert::isInstanceOf($existing, PaymentInterface::class);

        foreach ($payments as $i => [$state, $amount]) {
            $payment = 0 === $i ? $existing : $this->create('sylius.factory.payment', PaymentInterface::class);
            $payment->setMethod($this->fixtures->paymentMethod);
            $payment->setCurrencyCode(ShopFixtures::CURRENCY_CODE);
            $payment->setAmount($amount);
            $payment->setState($state);
            $order->addPayment($payment);
        }

        $this->entityManager()->flush();
    }

    /**
     * Adds a second shipment, ready to ship, as an admin who splits the order would
     */
    private function addShipment(OrderInterface $order): void
    {
        $shipment = $this->create('sylius.factory.shipment', ShipmentInterface::class);
        $shipment->setMethod($this->fixtures->shippingMethod);
        $shipment->setState(ShipmentInterface::STATE_READY);
        $order->addShipment($shipment);

        $this->entityManager()->flush();
    }

    private function ship(ShipmentInterface $shipment): void
    {
        $stateMachine = static::getContainer()->get('sylius_abstraction.state_machine');
        Assert::isInstanceOf($stateMachine, StateMachineInterface::class);

        $stateMachine->apply($shipment, ShipmentTransitions::GRAPH, ShipmentTransitions::TRANSITION_SHIP);
        $this->entityManager()->flush();
    }

    /**
     * @return list<ShipmentInterface>
     */
    private static function shipments(OrderInterface $order): array
    {
        $shipments = $order->getShipments()->getValues();
        Assert::allIsInstanceOf($shipments, ShipmentInterface::class);

        return $shipments;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function create(string $factoryId, string $class): object
    {
        $factory = static::getContainer()->get($factoryId);
        Assert::isInstanceOf($factory, FactoryInterface::class);

        $object = $factory->createNew();
        if (!$object instanceof $class) {
            throw new \UnexpectedValueException(sprintf('The factory "%s" did not create a %s', $factoryId, $class));
        }

        return $object;
    }
}
