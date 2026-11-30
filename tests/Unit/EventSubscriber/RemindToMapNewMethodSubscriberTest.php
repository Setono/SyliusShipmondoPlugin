<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Unit\EventSubscriber;

use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Setono\SyliusShipmondoPlugin\EventSubscriber\RemindToMapNewMethodSubscriber;
use Sylius\Component\Core\Model\PaymentMethod as BasePaymentMethod;
use Sylius\Component\Core\Model\ShippingMethod as BaseShippingMethod;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Tests\Setono\SyliusShipmondoPlugin\Application\Model\PaymentMethod;
use Tests\Setono\SyliusShipmondoPlugin\Application\Model\ShippingMethod;

final class RemindToMapNewMethodSubscriberTest extends TestCase
{
    use ProphecyTrait;

    private Session $session;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
    }

    /**
     * @test
     */
    public function it_subscribes_to_the_creation_of_payment_and_shipping_methods_in_the_admin(): void
    {
        self::assertSame([
            'sylius.payment_method.post_create' => 'remindToMapPaymentMethod',
            'sylius.shipping_method.post_create' => 'remindToMapShippingMethod',
        ], RemindToMapNewMethodSubscriber::getSubscribedEvents());
    }

    /**
     * @test
     */
    public function it_reminds_the_admin_to_map_a_new_payment_method_to_a_payment_gateway(): void
    {
        $this->subscriber()->remindToMapPaymentMethod(new GenericEvent(new PaymentMethod()));

        self::assertSame(['info' => ['setono_sylius_shipmondo.payment_method_not_mapped']], $this->session->getFlashBag()->all());
    }

    /**
     * @test
     */
    public function it_does_not_remind_the_admin_to_map_a_new_payment_method_that_is_mapped_already(): void
    {
        $paymentMethod = new PaymentMethod();
        $paymentMethod->setShipmondoId(4711);

        $this->subscriber()->remindToMapPaymentMethod(new GenericEvent($paymentMethod));

        self::assertSame([], $this->session->getFlashBag()->all());
    }

    /**
     * @test
     */
    public function it_reminds_the_admin_to_allow_shipment_templates_for_a_new_shipping_method(): void
    {
        $this->subscriber()->remindToMapShippingMethod(new GenericEvent(new ShippingMethod()));

        self::assertSame(['info' => ['setono_sylius_shipmondo.shipping_method_not_mapped']], $this->session->getFlashBag()->all());
    }

    /**
     * @test
     */
    public function it_does_not_remind_the_admin_to_map_a_new_shipping_method_that_allows_a_shipment_template_already(): void
    {
        $shippingMethod = new ShippingMethod();
        $shippingMethod->addAllowedShipmentTemplate(664116);

        $this->subscriber()->remindToMapShippingMethod(new GenericEvent($shippingMethod));

        self::assertSame([], $this->session->getFlashBag()->all());
    }

    /**
     * @test
     *
     * @doesNotPerformAssertions
     */
    public function it_reminds_no_one_when_a_method_is_created_outside_a_request(): void
    {
        $subscriber = new RemindToMapNewMethodSubscriber(new RequestStack());

        $subscriber->remindToMapPaymentMethod(new GenericEvent(new PaymentMethod()));
        $subscriber->remindToMapShippingMethod(new GenericEvent(new ShippingMethod()));
    }

    /**
     * @test
     *
     * @doesNotPerformAssertions
     */
    public function it_reminds_no_one_when_the_session_has_no_flash_bag(): void
    {
        $subscriber = $this->subscriber($this->prophesize(SessionInterface::class)->reveal());

        $subscriber->remindToMapPaymentMethod(new GenericEvent(new PaymentMethod()));
        $subscriber->remindToMapShippingMethod(new GenericEvent(new ShippingMethod()));
    }

    /**
     * Only a method the plugin extends can be mapped
     *
     * @test
     */
    public function it_ignores_a_created_method_the_plugin_does_not_extend(): void
    {
        $subscriber = $this->subscriber();

        $subscriber->remindToMapPaymentMethod(new GenericEvent(new BasePaymentMethod()));
        $subscriber->remindToMapShippingMethod(new GenericEvent(new BaseShippingMethod()));

        self::assertSame([], $this->session->getFlashBag()->all());
    }

    private function subscriber(?SessionInterface $session = null): RemindToMapNewMethodSubscriber
    {
        $request = new Request();
        $request->setSession($session ?? $this->session);

        $requestStack = new RequestStack();
        $requestStack->push($request);

        return new RemindToMapNewMethodSubscriber($requestStack);
    }
}
