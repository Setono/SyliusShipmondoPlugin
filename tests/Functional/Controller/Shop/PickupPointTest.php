<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Functional\Controller\Shop;

use Doctrine\Persistence\ObjectRepository;
use Psr\Http\Message\RequestInterface;
use Setono\SyliusShipmondoPlugin\Model\OrderInterface;
use Setono\SyliusShipmondoPlugin\Model\ShipmentInterface;
use Setono\SyliusShipmondoPlugin\Model\ShippingMethodInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\OrderCheckoutStates;
use Sylius\Component\Payment\PaymentTransitions;
use Symfony\Component\DomCrawler\Crawler;
use Tests\Setono\SyliusShipmondoPlugin\Functional\FunctionalTestCase;
use Tests\Setono\SyliusShipmondoPlugin\Functional\Support\ShipmondoApiStub;
use Tests\Setono\SyliusShipmondoPlugin\Functional\Support\ShopFixtures;
use Tests\Setono\SyliusShipmondoPlugin\Support\PickupPoints;
use Webmozart\Assert\Assert;

/**
 * A customer choosing a pickup point in the checkout: the shop's pickup point endpoint, the shipping step, and the
 * checkout's later steps, where Sylius can change the shipping method, or which it reaches by skipping the shipping step
 */
final class PickupPointTest extends FunctionalTestCase
{
    private const ENDPOINT = '/en_US/ajax/get-pickup-points';

    /**
     * @test
     */
    public function it_returns_the_pickup_points_near_the_shipping_address_of_the_cart(): void
    {
        $this->cartOfLoggedInCustomer();
        $this->respondWithPickupPoints();

        $this->browser->request('GET', self::ENDPOINT, ['shippingMethod' => ShopFixtures::SHIPPING_METHOD_CODE]);

        self::assertResponseIsSuccessful();
        $json = $this->json();
        self::assertSame(['96285', '96286'], array_column($json['pickupPoints'], 'id'));
        self::assertStringContainsString('Pakkeshop Netto Vestergade', $json['html']);
        self::assertStringContainsString('Pakkeshop Føtex Frederiks Allé', $json['html']);

        $requests = $this->shipmondo->requests('GET', 'pickup_points');
        self::assertCount(1, $requests);
        self::assertSame([
            'carrier_code' => 'gls',
            'country_code' => ShopFixtures::COUNTRY_CODE,
            'zipcode' => '8000',
            'address' => 'Vestergade 1',
        ], self::query($requests[0]));
        // with the shorter time limits a customer waits for in checkout
        self::assertSame('setono_sylius_shipmondo.pickup_points_http_client', $this->shipmondo->httpClientOf($requests[0]));
    }

    /**
     * @test
     */
    public function it_shows_each_pickup_point_under_the_headings_delivery_address_and_opening_hours(): void
    {
        $this->cartOfLoggedInCustomer();
        $this->respondWithPickupPoints();

        $this->browser->request('GET', self::ENDPOINT, ['shippingMethod' => ShopFixtures::SHIPPING_METHOD_CODE]);

        self::assertResponseIsSuccessful();
        self::assertSame([
            ['Delivery address', 'Opening hours'],
            ['Delivery address', 'Opening hours'],
        ], $this->pickupPointHeadings());
    }

    /**
     * With the test application's translations/messages.da_DK.yaml
     *
     * @test
     */
    public function a_shop_translates_the_headings_of_the_pickup_points_in_its_own_translations(): void
    {
        $this->fixtures->addLocale('da_DK');
        $this->cartOfLoggedInCustomer();
        $this->respondWithPickupPoints();

        $this->browser->request('GET', '/da_DK/ajax/get-pickup-points', ['shippingMethod' => ShopFixtures::SHIPPING_METHOD_CODE]);

        self::assertResponseIsSuccessful();
        self::assertSame([
            ['Udleveringssted', 'Åbent'],
            ['Udleveringssted', 'Åbent'],
        ], $this->pickupPointHeadings());
    }

    /**
     * @test
     */
    public function it_lists_the_pickup_point_the_customer_already_chose_first(): void
    {
        $cart = $this->cartOfLoggedInCustomer();
        $shipment = $cart->getShipments()->first();
        self::assertInstanceOf(ShipmentInterface::class, $shipment);
        $shipment->setShipmondoPickupPoint(PickupPoints::create('96286', 'Pakkeshop Føtex Frederiks Allé'));
        $this->entityManager()->flush();
        $this->respondWithPickupPoints();

        $this->browser->request('GET', self::ENDPOINT, ['shippingMethod' => ShopFixtures::SHIPPING_METHOD_CODE]);

        self::assertResponseIsSuccessful();
        self::assertSame(['96286', '96285'], array_column($this->json()['pickupPoints'], 'id'));
    }

    /**
     * @test
     */
    public function it_rejects_a_request_without_a_shipping_method(): void
    {
        $this->cartOfLoggedInCustomer();

        $this->browser->request('GET', self::ENDPOINT);

        self::assertResponseStatusCodeSame(400);
        self::assertSame([], $this->shipmondo->requests());
    }

    /**
     * @test
     */
    public function it_rejects_a_shipping_method_that_does_not_exist(): void
    {
        $this->cartOfLoggedInCustomer();

        $this->browser->request('GET', self::ENDPOINT, ['shippingMethod' => 'unknown']);

        self::assertResponseStatusCodeSame(400);
        self::assertSame([], $this->shipmondo->requests());
    }

    /**
     * @test
     */
    public function it_rejects_a_shipping_method_without_pickup_point_delivery(): void
    {
        $this->fixtures->createRegularShippingMethod()->setCarrierCode('ups');
        $this->entityManager()->flush();
        $this->cartOfLoggedInCustomer();

        $this->browser->request('GET', self::ENDPOINT, ['shippingMethod' => ShopFixtures::REGULAR_SHIPPING_METHOD_CODE]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame([], $this->shipmondo->requests());
    }

    /**
     * @test
     */
    public function it_rejects_a_visitor_without_a_shipping_address(): void
    {
        $this->browser->request('GET', self::ENDPOINT, ['shippingMethod' => ShopFixtures::SHIPPING_METHOD_CODE]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame([], $this->shipmondo->requests());
    }

    /**
     * The pickup point picker shows that the pickup points couldn't be loaded on any answer that isn't a success
     *
     * @test
     *
     * @dataProvider failedSearches
     */
    public function it_answers_bad_gateway_when_shipmondo_cannot_search_for_pickup_points(?int $statusCode): void
    {
        $this->cartOfLoggedInCustomer();
        if (null === $statusCode) {
            $this->shipmondo->failToConnect('GET', 'pickup_points');
        } else {
            $this->shipmondo->respond('GET', 'pickup_points', $statusCode, ['error' => 'Something went wrong']);
        }

        $this->browser->request('GET', self::ENDPOINT, ['shippingMethod' => ShopFixtures::SHIPPING_METHOD_CODE]);

        self::assertResponseStatusCodeSame(502);
        // the failure is logged, and the shop's visitors aren't told what went wrong
        self::assertSame('{}', $this->browser->getResponse()->getContent());
    }

    /**
     * @test
     */
    public function it_gives_the_pickup_point_picker_what_to_show_when_the_pickup_points_cannot_be_loaded(): void
    {
        $this->cartOfLoggedInCustomer();

        $this->browser->request('GET', '/en_US/checkout/select-shipping');

        self::assertResponseIsSuccessful();
        $script = $this->browser->getCrawler()->filter('script[type="module"]')->reduce(
            static fn (Crawler $script): bool => str_contains($script->text(), 'PickupPointManager'),
        );
        self::assertCount(1, $script);
        self::assertStringContainsString('loadFailedHtml: "', $script->text());
        self::assertStringContainsString('The pickup points could not be loaded. Try again, or choose another shipping method.', $script->text());
        // the button the picker loads the pickup points again with
        self::assertStringContainsString('data-pickup-point-manager-load-again', $script->text());
        self::assertStringContainsString('Try again', $script->text());
    }

    /**
     * The picker treats an empty list of pickup point shipping methods as all of them, so it would request pickup points
     * for every shipping method
     *
     * @test
     */
    public function the_shipping_step_has_no_pickup_point_picker_when_no_shipping_method_has_pickup_point_delivery(): void
    {
        $this->fixtures->shippingMethod->setPickupPointDelivery(false);
        $this->entityManager()->flush();
        $this->cartOfLoggedInCustomer();

        $crawler = $this->browser->request('GET', '/en_US/checkout/select-shipping');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('script[type="module"]')->reduce(
            static fn (Crawler $script): bool => str_contains($script->text(), 'PickupPointManager'),
        ));
    }

    /**
     * @return iterable<string, array{?int}>
     */
    public static function failedSearches(): iterable
    {
        yield 'server error' => [500];
        yield 'network problem' => [null];
        yield 'credentials failure' => [401];
        yield 'rejected' => [400];
    }

    /**
     * The shipping step of the checkout loads the pickup point picker and stores the chosen pickup point on the
     * shipment, from where it is uploaded to Shipmondo as the sales order's service point.
     *
     * @test
     */
    public function it_stores_the_chosen_pickup_point_on_the_shipment_in_the_checkout(): void
    {
        $cart = $this->cartOfLoggedInCustomer();

        $this->browser->request('GET', '/en_US/checkout/select-shipping');

        self::assertResponseIsSuccessful();
        // the pickup point picker is loaded for the shipping methods with pickup point delivery
        self::assertStringContainsString('PickupPointManager', (string) $this->browser->getResponse()->getContent());
        self::assertStringContainsString(
            sprintf('allowedShippingMethods: ["%s"]', ShopFixtures::SHIPPING_METHOD_CODE),
            (string) $this->browser->getResponse()->getContent(),
        );

        $this->submitShippingStep(ShopFixtures::SHIPPING_METHOD_CODE, PickupPoints::JSON);

        self::assertResponseRedirects('/en_US/checkout/select-payment');
        self::assertEquals(json_decode(PickupPoints::JSON, true), $this->storedPickupPoint($cart));
    }

    /**
     * Pickup points that arrive after the customer selected another shipping method, or a tampered request
     *
     * @test
     */
    public function it_drops_a_pickup_point_chosen_for_a_shipping_method_without_pickup_point_delivery(): void
    {
        $this->fixtures->createRegularShippingMethod();
        $cart = $this->cartOfLoggedInCustomer();

        $this->submitShippingStep(ShopFixtures::REGULAR_SHIPPING_METHOD_CODE, PickupPoints::JSON);

        self::assertResponseRedirects('/en_US/checkout/select-payment');
        self::assertNull($this->storedPickupPoint($cart));
    }

    /**
     * E.g. when the pickup point picker couldn't load the pickup points
     *
     * @test
     */
    public function it_asks_for_a_pickup_point_when_the_shipping_method_has_pickup_point_delivery(): void
    {
        $cart = $this->cartOfLoggedInCustomer();

        $this->submitShippingStep(ShopFixtures::SHIPPING_METHOD_CODE, null);

        $this->assertShippingStepShowsError('Please choose a pickup point, or another shipping method.');
        self::assertNull($this->storedPickupPoint($cart));
    }

    /**
     * A tampered request or a broken pickup point picker
     *
     * @test
     *
     * @dataProvider unreadablePickupPoints
     */
    public function it_rejects_a_pickup_point_it_cannot_read_without_failing(string $pickupPoint): void
    {
        $cart = $this->cartOfLoggedInCustomer();

        $this->submitShippingStep(ShopFixtures::SHIPPING_METHOD_CODE, $pickupPoint);

        $this->assertShippingStepShowsError('The chosen pickup point could not be read. Please choose it again.');
        self::assertNull($this->storedPickupPoint($cart));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadablePickupPoints(): iterable
    {
        yield 'not JSON (#20)' => ['not json'];
        yield 'JSON of the wrong shape (#37)' => ['{"id":"96285"}'];
    }

    /**
     * Sylius sets the default shipping method, outside the shipping step, when the chosen one is no longer supported, e.g.
     * because an admin disabled it
     *
     * @test
     */
    public function it_drops_the_pickup_point_when_sylius_switches_to_a_shipping_method_without_pickup_point_delivery(): void
    {
        $this->fixtures->createRegularShippingMethod();
        $cart = $this->cartOfLoggedInCustomer();
        $this->submitShippingStep(ShopFixtures::SHIPPING_METHOD_CODE, PickupPoints::JSON);
        self::assertResponseRedirects('/en_US/checkout/select-payment');

        $this->disableShippingMethod(ShopFixtures::SHIPPING_METHOD_CODE);
        $this->submitPaymentStep();

        self::assertSame(ShopFixtures::REGULAR_SHIPPING_METHOD_CODE, $this->shippingMethodOf($cart));
        self::assertNull($this->storedPickupPoint($cart));

        $this->submitCompleteStep();

        $this->assertPlaced($cart);
        self::assertArrayNotHasKey('service_point', $this->upload($cart));
    }

    /**
     * The pickup point was chosen among the pickup points of another carrier
     *
     * @test
     */
    public function it_asks_for_a_pickup_point_at_the_complete_step_when_sylius_switches_to_another_carriers_pickup_point_delivery(): void
    {
        $this->fixtures->createOtherCarriersPickupPointShippingMethod();
        $cart = $this->cartOfLoggedInCustomer();
        $this->submitShippingStep(ShopFixtures::SHIPPING_METHOD_CODE, PickupPoints::JSON);
        self::assertResponseRedirects('/en_US/checkout/select-payment');

        $this->disableShippingMethod(ShopFixtures::SHIPPING_METHOD_CODE);
        $this->submitPaymentStep();

        self::assertSame(ShopFixtures::OTHER_CARRIERS_PICKUP_POINT_SHIPPING_METHOD_CODE, $this->shippingMethodOf($cart));
        self::assertNull($this->storedPickupPoint($cart));

        $this->submitCompleteStep();

        $this->assertCompleteStepShowsError('The "PostNord pickup point" shipping method delivers to a pickup point. Please go back to the shipping step and choose one.');
        $this->assertStillACart($cart);

        // the customer goes back to the shipping step and chooses one of PostNord's pickup points
        $pickupPoint = json_encode(PickupPoints::create('5123', 'Pakkeboks Bruuns Galleri'), \JSON_THROW_ON_ERROR);
        $this->submitShippingStep(ShopFixtures::OTHER_CARRIERS_PICKUP_POINT_SHIPPING_METHOD_CODE, $pickupPoint);
        self::assertResponseRedirects('/en_US/checkout/select-payment');
        $this->submitPaymentStep();
        $this->submitCompleteStep();

        $this->assertPlaced($cart);
        $servicePoint = $this->upload($cart)['service_point'] ?? null;
        self::assertIsArray($servicePoint);
        self::assertSame(['5123', 'Pakkeboks Bruuns Galleri'], [$servicePoint['id'], $servicePoint['name']]);
    }

    /**
     * @test
     */
    public function it_asks_for_a_pickup_point_at_the_complete_step_when_sylius_switches_to_pickup_point_delivery(): void
    {
        $this->fixtures->createRegularShippingMethod();
        $cart = $this->cartOfLoggedInCustomer();
        $this->submitShippingStep(ShopFixtures::REGULAR_SHIPPING_METHOD_CODE, null);
        self::assertResponseRedirects('/en_US/checkout/select-payment');

        $this->disableShippingMethod(ShopFixtures::REGULAR_SHIPPING_METHOD_CODE);
        $this->submitPaymentStep();

        self::assertSame(ShopFixtures::SHIPPING_METHOD_CODE, $this->shippingMethodOf($cart));

        $this->submitCompleteStep();

        $this->assertCompleteStepShowsError('The "GLS pickup point" shipping method delivers to a pickup point. Please go back to the shipping step and choose one.');
        $this->assertStillACart($cart);
    }

    /**
     * A channel can skip the shipping step of a cart with one shipping method to choose from, and the pickup point
     * picker is on the shipping step
     *
     * @test
     */
    public function it_does_not_skip_the_shipping_step_while_the_shipment_needs_a_pickup_point(): void
    {
        $this->fixtures->channel->setSkippingShippingStepAllowed(true);
        $this->entityManager()->flush();
        $cart = $this->cartOfLoggedInCustomer();

        $this->submitAddressStep();

        self::assertResponseRedirects('/en_US/checkout/select-shipping');
        self::assertSame(OrderCheckoutStates::STATE_ADDRESSED, $this->orderRow(self::id($cart))['checkout_state']);

        $this->browser->request('GET', '/en_US/checkout/select-shipping');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            sprintf('allowedShippingMethods: ["%s"]', ShopFixtures::SHIPPING_METHOD_CODE),
            (string) $this->browser->getResponse()->getContent(),
        );

        $this->submitShippingStep(ShopFixtures::SHIPPING_METHOD_CODE, PickupPoints::JSON);
        self::assertResponseRedirects('/en_US/checkout/select-payment');
        $this->submitPaymentStep();
        $this->submitCompleteStep();

        $this->assertPlaced($cart);
        $servicePoint = $this->upload($cart)['service_point'] ?? null;
        self::assertIsArray($servicePoint);
        self::assertSame('96285', $servicePoint['id']);
    }

    /**
     * Sylius decides whether to skip the shipping step after every address step, and a pickup point is chosen near the
     * shipping address
     *
     * @test
     */
    public function it_does_not_skip_the_shipping_step_when_the_address_step_is_submitted_again_after_a_pickup_point_was_chosen(): void
    {
        $this->fixtures->channel->setSkippingShippingStepAllowed(true);
        $this->entityManager()->flush();
        $cart = $this->cartOfLoggedInCustomer();
        $this->submitShippingStep(ShopFixtures::SHIPPING_METHOD_CODE, PickupPoints::JSON);
        self::assertResponseRedirects('/en_US/checkout/select-payment');
        $this->submitPaymentStep();

        $this->submitAddressStep();

        self::assertResponseRedirects('/en_US/checkout/select-shipping');
        self::assertSame(OrderCheckoutStates::STATE_ADDRESSED, $this->orderRow(self::id($cart))['checkout_state']);
    }

    /**
     * @test
     */
    public function it_still_skips_the_shipping_step_when_the_one_shipping_method_has_no_pickup_point_delivery(): void
    {
        $this->fixtures->channel->setSkippingShippingStepAllowed(true);
        $this->fixtures->shippingMethod->setPickupPointDelivery(false);
        $this->entityManager()->flush();
        $cart = $this->cartOfLoggedInCustomer();

        $this->submitAddressStep();

        self::assertResponseRedirects('/en_US/checkout/select-payment');
        self::assertSame(OrderCheckoutStates::STATE_SHIPPING_SKIPPED, $this->orderRow(self::id($cart))['checkout_state']);
    }

    private function cartOfLoggedInCustomer(): OrderInterface
    {
        $customer = $this->fixtures->createCustomer();
        $this->loginAs($this->fixtures->createShopUser($customer), 'shop');

        return $this->fixtures->createCart($customer);
    }

    /**
     * Submits the real shipping step form with the given shipping method and, as pickup-point-manager.js does, the
     * given pickup point in the field named after the method field (…[method] → …[shipmondoPickupPoint])
     */
    private function submitShippingStep(string $shippingMethod, ?string $pickupPoint): void
    {
        $crawler = $this->browser->request('GET', '/en_US/checkout/select-shipping');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="sylius_checkout_select_shipping"]')->form();
        self::choice($form, 'sylius_checkout_select_shipping[shipments][0][method]')->setValue($shippingMethod);

        $values = $form->getPhpValues();
        self::assertIsArray($values['sylius_checkout_select_shipping']);
        self::assertIsArray($values['sylius_checkout_select_shipping']['shipments']);
        self::assertIsArray($values['sylius_checkout_select_shipping']['shipments'][0]);
        if (null !== $pickupPoint) {
            $values['sylius_checkout_select_shipping']['shipments'][0]['shipmondoPickupPoint'] = $pickupPoint;
        }

        $this->browser->request($form->getMethod(), $form->getUri(), $values);
    }

    /**
     * Submits the real address step form with the addresses the cart already has
     */
    private function submitAddressStep(): void
    {
        $crawler = $this->browser->request('GET', '/en_US/checkout/address');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="sylius_checkout_address"]')->form();
        $this->browser->request($form->getMethod(), $form->getUri(), $form->getPhpValues());
    }

    /**
     * Submits the real payment step form with the baseline payment method
     */
    private function submitPaymentStep(): void
    {
        $crawler = $this->browser->request('GET', '/en_US/checkout/select-payment');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="sylius_checkout_select_payment"]')->form();
        self::choice($form, 'sylius_checkout_select_payment[payments][0][method]')->setValue(ShopFixtures::PAYMENT_METHOD_CODE);
        $this->browser->request($form->getMethod(), $form->getUri(), $form->getPhpValues());
        self::assertResponseRedirects('/en_US/checkout/complete');
    }

    private function submitCompleteStep(): void
    {
        $crawler = $this->browser->request('GET', '/en_US/checkout/complete');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="sylius_checkout_complete"]')->form();
        $this->browser->request($form->getMethod(), $form->getUri(), $form->getPhpValues());
    }

    /**
     * As an admin does while the customer is in the checkout
     */
    private function disableShippingMethod(string $code): void
    {
        $repository = static::getContainer()->get('sylius.repository.shipping_method');
        Assert::isInstanceOf($repository, ObjectRepository::class);
        $shippingMethod = $repository->findOneBy(['code' => $code]);
        Assert::isInstanceOf($shippingMethod, ShippingMethodInterface::class);

        $shippingMethod->setEnabled(false);
        $this->entityManager()->flush();
    }

    private function shippingMethodOf(OrderInterface $cart): string
    {
        $code = $this->database()->fetchOne(
            'SELECT m.code FROM sylius_shipment s JOIN sylius_shipping_method m ON m.id = s.method_id WHERE s.order_id = ?',
            [self::id($cart)],
        );
        self::assertIsString($code);

        return $code;
    }

    private function assertCompleteStepShowsError(string $error): void
    {
        $response = $this->browser->getResponse();
        self::assertLessThan(500, $response->getStatusCode(), 'The complete step must show an error, not fail');
        self::assertFalse($response->isRedirection(), 'The order must not be placed');

        // the errors Sylius renders at the top of the complete step (form_errors(form))
        $errors = $this->browser->getCrawler()->filter('form[name="sylius_checkout_complete"] > .sylius-validation-error');
        self::assertStringContainsString($error, $errors->text(''), 'The error must be shown at the top of the complete step');
    }

    /**
     * Placing an order redirects to its payment, which the baseline payment method leaves to the customer
     */
    private function assertPlaced(OrderInterface $cart): void
    {
        self::assertResponseRedirects();
        $row = $this->orderRow(self::id($cart));
        self::assertSame(
            [OrderInterface::STATE_NEW, OrderCheckoutStates::STATE_COMPLETED],
            [$row['state'], $row['checkout_state']],
        );
    }

    private function assertStillACart(OrderInterface $cart): void
    {
        $row = $this->orderRow(self::id($cart));
        self::assertSame(
            [OrderInterface::STATE_CART, OrderCheckoutStates::STATE_PAYMENT_SELECTED],
            [$row['state'], $row['checkout_state']],
        );
    }

    /**
     * Pays the placed order, as its customer does, and uploads it to Shipmondo
     *
     * @return array<array-key, mixed> the sales order the upload sent
     */
    private function upload(OrderInterface $placed): array
    {
        $repository = static::getContainer()->get('sylius.repository.order');
        Assert::isInstanceOf($repository, ObjectRepository::class);
        $order = $repository->find(self::id($placed));
        Assert::isInstanceOf($order, OrderInterface::class);

        $stateMachine = static::getContainer()->get('sylius_abstraction.state_machine');
        Assert::isInstanceOf($stateMachine, StateMachineInterface::class);
        foreach ($order->getPayments() as $payment) {
            $stateMachine->apply($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_COMPLETE);
        }
        $this->entityManager()->flush();

        $this->respondWithThePaymentGateway();
        $this->shipmondo->respond('POST', 'sales_orders', 201, ['id' => 1001]);
        $this->executeCommand('setono:sylius-shipmondo:upload-orders')->assertCommandIsSuccessful();

        $requests = $this->shipmondo->requests('POST', 'sales_orders');
        self::assertCount(1, $requests);

        return ShipmondoApiStub::jsonBody($requests[0]);
    }

    private function assertShippingStepShowsError(string $error): void
    {
        $response = $this->browser->getResponse();
        self::assertLessThan(500, $response->getStatusCode(), 'The shipping step must show an error, not fail');
        self::assertFalse($response->isRedirection(), 'The shipping step must not be accepted');

        // the errors Sylius renders at the top of the shipping step (form_errors(form))
        $errors = $this->browser->getCrawler()->filter('form[name="sylius_checkout_select_shipping"] > .sylius-validation-error');
        self::assertStringContainsString($error, $errors->text(''), 'The error must be shown at the top of the shipping step');
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function storedPickupPoint(OrderInterface $cart): ?array
    {
        $stored = $this->database()->fetchOne('SELECT shipmondoPickupPoint FROM sylius_shipment WHERE order_id = ?', [self::id($cart)]);
        if (null === $stored) {
            return null;
        }

        self::assertIsString($stored);
        $stored = json_decode($stored, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($stored);

        return $stored;
    }

    private function respondWithPickupPoints(): void
    {
        $pickupPoint = static fn (string $id, string $name, string $address): array => [
            'id' => $id,
            'number' => $id,
            'company_name' => 'GLS',
            'name' => $name,
            'address' => $address,
            'address2' => null,
            'zipcode' => '8000',
            'city' => 'Aarhus C',
            'country' => 'DK',
            'opening_hours' => ['Man-Fre: 08:00-21:00'],
        ];

        $this->shipmondo->respond('GET', 'pickup_points', 200, [
            $pickupPoint('96285', 'Pakkeshop Netto Vestergade', 'Vestergade 20'),
            $pickupPoint('96286', 'Pakkeshop Føtex Frederiks Allé', 'Frederiks Allé 22'),
        ]);
    }

    /**
     * @return array{pickupPoints: list<array<string, mixed>>, html: string}
     */
    private function json(): array
    {
        /** @var array{pickupPoints: list<array<string, mixed>>, html: string} $json */
        $json = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $json;
    }

    /**
     * The headings of each pickup point in the HTML the endpoint returned
     *
     * @return array<array-key, mixed>
     */
    private function pickupPointHeadings(): array
    {
        return (new Crawler($this->json()['html']))->filter('.ui.grid')->each(
            static fn (Crawler $pickupPoint): array => $pickupPoint->filter('h4')->each(static fn (Crawler $heading): string => $heading->text()),
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function query(RequestInterface $request): array
    {
        parse_str($request->getUri()->getQuery(), $query);

        return $query;
    }
}
