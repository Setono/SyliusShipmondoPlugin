<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Functional\Controller\Admin;

use Setono\SyliusShipmondoPlugin\Model\OrderInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Tests\Setono\SyliusShipmondoPlugin\Functional\FunctionalTestCase;
use Tests\Setono\SyliusShipmondoPlugin\Functional\Support\ShopFixtures;

/**
 * What the plugin adds to Sylius's own admin pages: grid columns and the shipping method form fields
 */
final class AdminIntegrationTest extends FunctionalTestCase
{
    private const PAYMENT_METHOD_REMINDER = 'The payment method is not mapped to a payment gateway in Shipmondo, so Shipmondo can\'t capture its payments. For Shipmondo to capture them, map it under Configuration → Shipmondo.';

    private const SHIPPING_METHOD_REMINDER = 'The shipping method allows no shipment templates in Shipmondo, so its orders are uploaded without one. For its orders to get one, allow shipment templates for it under Configuration → Shipmondo.';

    /**
     * @test
     */
    public function it_shows_the_shipmondo_state_of_each_order_in_the_order_grid(): void
    {
        $this->logIn();
        $customer = $this->fixtures->createCustomer();
        $this->fixtures->createOrder($customer);
        $this->fixtures->markAsUploaded($this->fixtures->createOrder($customer), 1001);
        $this->cancel($this->fixtures->createOrder($customer));
        $unlinked = $this->fixtures->createOrder($customer);
        $unlinked->setShipmondoState(OrderInterface::SHIPMONDO_STATE_UNLINKED);
        $this->entityManager()->flush();

        $crawler = $this->browser->request('GET', '/admin/orders/');

        self::assertResponseIsSuccessful();
        $headers = $crawler->filter('table thead th')->each(static fn (Crawler $th): string => trim($th->text()));
        $column = array_search('Shipmondo state', $headers, true);
        self::assertIsInt($column);

        $labels = $crawler->filter('table tbody tr')->each(static function (Crawler $row) use ($column): array {
            $label = $row->filter('td')->eq($column)->filter('.ui.label');

            return [trim($label->text()), implode(' ', array_filter(explode(' ', (string) $label->attr('class')), static fn (string $class): bool => '' !== $class))];
        });
        sort($labels);

        self::assertSame([
            ['Cancelled', 'ui yellow label'],
            ['Pending', 'ui label'],
            ['Unlinked', 'ui orange label'],
            ['Uploaded to Shipmondo', 'ui green label'],
        ], $labels);
    }

    /**
     * @test
     */
    public function it_shows_whether_a_shipping_method_delivers_to_pickup_points_in_the_shipping_method_grid(): void
    {
        $this->logIn();

        $crawler = $this->browser->request('GET', '/admin/shipping-methods/');

        self::assertResponseIsSuccessful();
        self::assertContains('Pickup point delivery', $crawler->filter('table thead th')->each(static fn (Crawler $th): string => trim($th->text())));
        self::assertSelectorTextContains('table tbody', 'Yes (gls)');
    }

    /**
     * @test
     */
    public function it_requires_a_carrier_when_pickup_point_delivery_is_enabled(): void
    {
        $this->logIn();

        $form = $this->shippingMethodForm();
        self::choice($form, 'sylius_shipping_method[carrierCode]')->setValue('');
        $this->browser->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="sylius_shipping_method"]', 'When the pickup point delivery is set, you have to select a carrier.');
        self::assertSame([true, 'gls'], $this->pickupPointColumns());
    }

    /**
     * @test
     */
    public function it_saves_the_carrier_of_a_pickup_point_shipping_method(): void
    {
        $this->logIn();

        $form = $this->shippingMethodForm();
        self::choice($form, 'sylius_shipping_method[carrierCode]')->setValue('post_nord');
        $this->browser->submit($form);

        self::assertResponseRedirects();
        self::assertSame([true, 'post_nord'], $this->pickupPointColumns());
    }

    /**
     * @test
     */
    public function it_clears_the_carrier_when_pickup_point_delivery_is_disabled(): void
    {
        $this->logIn();

        $form = $this->shippingMethodForm();
        self::choice($form, 'sylius_shipping_method[pickupPointDelivery]')->untick();
        $this->browser->submit($form);

        self::assertResponseRedirects();
        self::assertSame([false, null], $this->pickupPointColumns());
    }

    /**
     * @test
     */
    public function it_reminds_the_admin_to_map_a_new_payment_method_on_the_shipmondo_page(): void
    {
        $this->logIn();

        $crawler = $this->browser->request('GET', '/admin/payment-methods/new/offline');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="sylius_payment_method"]')->form([
            'sylius_payment_method[code]' => 'cash_on_delivery',
            'sylius_payment_method[translations][en_US][name]' => 'Cash on delivery',
        ]);
        $this->browser->submit($form);

        self::assertResponseRedirects();
        $this->browser->followRedirect();
        self::assertSelectorTextContains('.sylius-flash-message.positive', 'Payment method has been successfully created.');
        self::assertSelectorTextSame('.sylius-flash-message.info p', self::PAYMENT_METHOD_REMINDER);
    }

    /**
     * @test
     */
    public function it_reminds_the_admin_to_allow_shipment_templates_for_a_new_shipping_method_on_the_shipmondo_page(): void
    {
        $this->logIn();

        $crawler = $this->browser->request('GET', '/admin/shipping-methods/new');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="sylius_shipping_method"]')->form([
            'sylius_shipping_method[code]' => 'dhl',
            'sylius_shipping_method[zone]' => ShopFixtures::COUNTRY_CODE,
            'sylius_shipping_method[translations][en_US][name]' => 'DHL',
            'sylius_shipping_method[calculator]' => 'flat_rate',
        ]);
        $shippingMethod = $form->getPhpValues()['sylius_shipping_method'];
        self::assertIsArray($shippingMethod);
        // Sylius's admin script adds the calculator's configuration fields from a prototype
        $shippingMethod['configuration'] = [ShopFixtures::CHANNEL_CODE => ['amount' => '9']];
        $this->browser->request($form->getMethod(), $form->getUri(), ['sylius_shipping_method' => $shippingMethod]);

        self::assertResponseRedirects();
        $this->browser->followRedirect();
        self::assertSelectorTextContains('.sylius-flash-message.positive', 'Shipping method has been successfully created.');
        self::assertSelectorTextSame('.sylius-flash-message.info p', self::SHIPPING_METHOD_REMINDER);
    }

    /**
     * @test
     */
    public function it_does_not_remind_the_admin_to_map_a_method_they_update(): void
    {
        $this->logIn();
        // neither method is mapped
        $this->fixtures->paymentMethod->setShipmondoId(null);
        $this->entityManager()->flush();

        $crawler = $this->browser->request('GET', sprintf('/admin/payment-methods/%d/edit', self::id($this->fixtures->paymentMethod)));
        self::assertResponseIsSuccessful();
        $this->browser->submit($crawler->filter('form[name="sylius_payment_method"]')->form());

        self::assertResponseRedirects();
        $this->browser->followRedirect();
        self::assertSelectorTextContains('.sylius-flash-message.positive', 'Payment method has been successfully updated.');
        self::assertSelectorNotExists('.sylius-flash-message.info');

        $this->browser->submit($this->shippingMethodForm());

        self::assertResponseRedirects();
        $this->browser->followRedirect();
        self::assertSelectorTextContains('.sylius-flash-message.positive', 'Shipping method has been successfully updated.');
        self::assertSelectorNotExists('.sylius-flash-message.info');
    }

    private function logIn(): void
    {
        $this->loginAs($this->fixtures->admin(), 'admin');
    }

    private function shippingMethodForm(): Form
    {
        $crawler = $this->browser->request('GET', sprintf('/admin/shipping-methods/%d/edit', self::id($this->fixtures->shippingMethod)));
        self::assertResponseIsSuccessful();
        // the carrier field is toggled by the plugin's admin script
        self::assertStringContainsString('bundles/setonosyliusshipmondoplugin/js/carrier.js', (string) $this->browser->getResponse()->getContent());

        return $crawler->filter('form[name="sylius_shipping_method"]')->form();
    }

    /**
     * @return array{0: bool, 1: string|null} whether pickup point delivery is enabled, and the carrier code
     */
    private function pickupPointColumns(): array
    {
        $row = $this->database()->fetchAssociative(
            'SELECT pickupPointDelivery, carrierCode FROM sylius_shipping_method WHERE code = ?',
            [ShopFixtures::SHIPPING_METHOD_CODE],
        );
        self::assertIsArray($row);
        $carrierCode = $row['carrierCode'];
        self::assertTrue(null === $carrierCode || is_string($carrierCode));

        return [1 === self::nullableInt($row['pickupPointDelivery']), $carrierCode];
    }
}
