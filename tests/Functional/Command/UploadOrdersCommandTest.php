<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Functional\Command;

use Setono\SyliusShipmondoPlugin\Event\SalesOrderMappedEvent;
use Setono\SyliusShipmondoPlugin\Model\OrderInterface;
use Sylius\Component\Core\OrderPaymentStates;
use Symfony\Component\Console\Command\Command;
use Tests\Setono\SyliusShipmondoPlugin\Functional\FunctionalTestCase;
use Tests\Setono\SyliusShipmondoPlugin\Functional\Support\PaymentDetailsTransactionIdProvider;
use Tests\Setono\SyliusShipmondoPlugin\Functional\Support\ShipmondoApiStub;
use Tests\Setono\SyliusShipmondoPlugin\Functional\Support\ShopFixtures;
use Tests\Setono\SyliusShipmondoPlugin\Support\CommandErrors;
use Tests\Setono\SyliusShipmondoPlugin\Support\PickupPoints;

final class UploadOrdersCommandTest extends FunctionalTestCase
{
    private const COMMAND = 'setono:sylius-shipmondo:upload-orders';

    /**
     * @test
     */
    public function it_uploads_the_paid_and_authorized_orders_and_links_them_to_their_sales_orders(): void
    {
        $this->fixtures->shippingMethod->setAllowedShipmentTemplates([664116, 664115]);
        $customer = $this->fixtures->createCustomer();

        $paid = $this->fixtures->createOrder($customer, pickupPoint: PickupPoints::create());
        $authorized = $this->fixtures->createOrder($customer, paid: false, authorized: true);
        $awaitingPayment = $this->fixtures->createOrder($customer, paid: false);
        $alreadyUploaded = $this->fixtures->createOrder($customer);
        $this->fixtures->markAsUploaded($alreadyUploaded, 999);
        $cart = $this->fixtures->createCart($customer);

        $this->respondWithShipmentTemplates();
        $this->respondWithThePaymentGateway();
        $this->shipmondo
            ->respond('POST', 'sales_orders', 201, ['id' => 1001])
            ->respond('POST', 'sales_orders', 201, ['id' => 1002])
        ;

        $tester = $this->executeCommand(self::COMMAND);
        $tester->assertCommandIsSuccessful();
        self::assertSame('', $tester->getDisplay());

        $requests = $this->shipmondo->requests('POST', 'sales_orders');
        self::assertCount(2, $requests);
        self::assertSame('setono_sylius_shipmondo.http_client', $this->shipmondo->httpClientOf($requests[0]));

        $uploaded = [];
        foreach ($requests as $request) {
            $body = ShipmondoApiStub::jsonBody($request);
            $uploaded[] = $body['order_id'];
        }
        self::assertSame([$paid->getNumber(), $authorized->getNumber()], $uploaded);

        $paidRow = $this->orderRow(self::id($paid));
        self::assertSame(OrderInterface::SHIPMONDO_STATE_UPLOADED_TO_SHIPMONDO, $paidRow['shipmondo_state']);
        self::assertSame(1001, $paidRow['shipmondo_id']);

        $authorizedRow = $this->orderRow(self::id($authorized));
        self::assertSame(OrderInterface::SHIPMONDO_STATE_UPLOADED_TO_SHIPMONDO, $authorizedRow['shipmondo_state']);
        self::assertSame(1002, $authorizedRow['shipmondo_id']);

        foreach ([$awaitingPayment, $cart] as $notUploaded) {
            $row = $this->orderRow(self::id($notUploaded));
            self::assertSame(OrderInterface::SHIPMONDO_STATE_PENDING, $row['shipmondo_state']);
            self::assertNull($row['shipmondo_id']);
        }

        self::assertSame(999, $this->orderRow(self::id($alreadyUploaded))['shipmondo_id']);
    }

    /**
     * The Shipmondo SDK reads only `zipCode` since 2.0.0-rc.3, while every pickup point stored on a shipment before has
     * `zipcode`. An order whose customer chose its pickup point before the upgrade is still uploaded to it
     *
     * @test
     */
    public function it_uploads_an_order_to_the_pickup_point_stored_before_the_zip_code_was_spelled_zip_code(): void
    {
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer(), pickupPoint: PickupPoints::create());
        $this->connection()->executeStatement(
            'UPDATE sylius_shipment SET shipmondoPickupPoint = ? WHERE order_id = ?',
            [PickupPoints::JSON_WITH_ZIPCODE, self::id($order)],
        );
        $this->entityManager()->clear();

        $this->respondWithThePaymentGateway();
        $this->shipmondo->respond('POST', 'sales_orders', 201, ['id' => 1001]);

        $this->executeCommand(self::COMMAND)->assertCommandIsSuccessful();

        $body = ShipmondoApiStub::jsonBody($this->shipmondo->requests('POST', 'sales_orders')[0]);
        self::assertIsArray($body['service_point']);
        self::assertSame(['96285', '8000'], [$body['service_point']['id'], $body['service_point']['zipcode']]);
    }

    /**
     * @test
     */
    public function it_maps_the_order_to_a_shipmondo_sales_order(): void
    {
        $this->fixtures->shippingMethod->setAllowedShipmentTemplates([664116, 664115]);
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer(), pickupPoint: PickupPoints::create());

        $this->respondWithShipmentTemplates();
        $this->respondWithThePaymentGateway();
        $this->shipmondo->respond('POST', 'sales_orders', 201, ['id' => 1001]);

        $tester = $this->executeCommand(self::COMMAND);
        $tester->assertCommandIsSuccessful();
        self::assertSame('', $tester->getDisplay());

        $requests = $this->shipmondo->requests('POST', 'sales_orders');
        self::assertCount(1, $requests);
        $body = ShipmondoApiStub::jsonBody($requests[0]);

        self::assertSame($order->getNumber(), $body['order_id']);
        self::assertSame('Sylius', $body['source_name']);
        self::assertSame('Please leave the parcel at the door', $body['order_note']);
        // the template for DK → DK (664116); 664115 ships to Sweden
        self::assertSame(664116, $body['shipment_template_id']);

        self::assertIsArray($body['ship_to']);
        self::assertSame('Jane Doe', $body['ship_to']['name']);
        self::assertSame('Vestergade 1', $body['ship_to']['address1']);
        self::assertSame('8000', $body['ship_to']['zipcode']);
        self::assertSame('Aarhus', $body['ship_to']['city']);
        self::assertSame(ShopFixtures::COUNTRY_CODE, $body['ship_to']['country_code']);
        self::assertSame('customer@example.com', $body['ship_to']['email']);

        self::assertSame([
            'id' => '96285',
            'name' => 'Pakkeshop Netto Vestergade',
            'address1' => 'Vestergade 20',
            'zipcode' => '8000',
            'city' => 'Aarhus C',
            'country_code' => 'DK',
        ], $body['service_point']);

        $lines = self::orderLines($body);
        self::assertSame(['shipping', 'item'], array_keys($lines));

        self::assertSame('T-shirt (Blue)', $lines['item']['item_name']);
        self::assertSame('T_SHIRT_BLUE', $lines['item']['item_sku']);
        self::assertSame(2, $lines['item']['quantity']);
        self::assertSame('25', $lines['item']['unit_price_excluding_vat']);
        self::assertSame(250, $lines['item']['unit_weight']);

        self::assertSame('GLS pickup point', $lines['shipping']['item_name']);
        self::assertSame(1, $lines['shipping']['quantity']);
        self::assertSame('5', $lines['shipping']['unit_price_excluding_vat']);

        self::assertIsArray($body['payment_details']);
        self::assertSame('55', $body['payment_details']['amount_including_vat']);
        // the order's one payment, completed with a payment method mapped to the payment gateway, paid it all
        self::assertSame('55', $body['payment_details']['authorized_amount']);
        self::assertSame(ShopFixtures::CURRENCY_CODE, $body['payment_details']['currency_code']);
        self::assertSame('Bank transfer', $body['payment_details']['payment_method']);
        self::assertSame((string) ShopFixtures::PAYMENT_METHOD_SHIPMONDO_ID, $body['payment_details']['payment_gateway_id']);
        // the test application's transaction id provider has no id for the payment
        self::assertArrayNotHasKey('transaction_id', $body['payment_details']);
    }

    /**
     * The test application registers a transaction id provider with autoconfiguration alone, as a shop does, and the
     * plugin asks it about the order's gateway payment
     *
     * @test
     */
    public function it_sends_the_transaction_id_a_shops_transaction_id_provider_gives_for_the_gateway_payment(): void
    {
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer());
        $payment = $order->getLastPayment();
        self::assertNotNull($payment);
        $payment->setDetails([PaymentDetailsTransactionIdProvider::DETAIL => 222]);
        $this->entityManager()->flush();

        $this->respondWithThePaymentGateway();
        $this->shipmondo->respond('POST', 'sales_orders', 201, ['id' => 1001]);

        $this->executeCommand(self::COMMAND)->assertCommandIsSuccessful();

        $body = ShipmondoApiStub::jsonBody($this->shipmondo->requests('POST', 'sales_orders')[0]);
        self::assertIsArray($body['payment_details']);
        self::assertSame((string) ShopFixtures::PAYMENT_METHOD_SHIPMONDO_ID, $body['payment_details']['payment_gateway_id']);
        self::assertSame('222', $body['payment_details']['transaction_id']);
    }

    /**
     * Sylius takes a shipping promotion off the shipping and taxes what is left, which is what the customer pays for the
     * shipping
     *
     * @test
     */
    public function it_maps_the_shipping_after_its_shipping_promotion(): void
    {
        $this->fixtures->taxShipping(0.25);
        $this->fixtures->createShippingPromotion(0.2);
        $this->fixtures->createOrder($this->fixtures->createCustomer());

        $this->respondWithThePaymentGateway();
        $this->shipmondo->respond('POST', 'sales_orders', 201, ['id' => 1001]);

        $this->executeCommand(self::COMMAND)->assertCommandIsSuccessful();

        $body = ShipmondoApiStub::jsonBody($this->shipmondo->requests('POST', 'sales_orders')[0]);
        $shipping = self::orderLines($body)['shipping'];

        // 5.00 less 20 % is 4.00, of which 0.80 is the 25 % VAT
        self::assertSame('3.2', $shipping['unit_price_excluding_vat']);
        self::assertSame('0.25', $shipping['vat_percent']);
        // what the customer pays: the two t-shirts (2 × 25.00) and the shipping
        self::assertIsArray($body['payment_details']);
        self::assertSame('54', $body['payment_details']['amount_including_vat']);
    }

    /**
     * A payment gateway or shipment template deleted in Shipmondo stays mapped until an admin changes it. Shipmondo
     * accepts a sales order with a payment gateway it doesn't have, so the upload logs it, and uploads the order as it is
     *
     * @test
     */
    public function it_uploads_an_order_whose_mappings_no_longer_exist_in_shipmondo_and_logs_them(): void
    {
        $this->fixtures->shippingMethod->setAllowedShipmentTemplates([999, 664116]);
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer());

        $this->respondWithShipmentTemplates();
        $this->shipmondo
            ->respond('GET', 'payment_gateways', 200, [
                ['id' => 4712, 'name' => 'Quickpay', 'provider' => 'quickpay', 'merchant_number' => '12345'],
            ], ['X-Total-Pages' => '1'])
            ->respond('POST', 'sales_orders', 201, ['id' => 1001])
        ;

        $this->executeCommand(self::COMMAND)->assertCommandIsSuccessful();

        $body = ShipmondoApiStub::jsonBody($this->shipmondo->requests('POST', 'sales_orders')[0]);
        self::assertSame(664116, $body['shipment_template_id']);
        self::assertIsArray($body['payment_details']);
        self::assertSame((string) ShopFixtures::PAYMENT_METHOD_SHIPMONDO_ID, $body['payment_details']['payment_gateway_id']);
        $row = $this->orderRow(self::id($order));
        self::assertSame([OrderInterface::SHIPMONDO_STATE_UPLOADED_TO_SHIPMONDO, 1001], [$row['shipmondo_state'], $row['shipmondo_id']]);

        $staleMappings = array_values(array_filter(
            $this->logs(),
            static fn (array $log): bool => str_contains($log['message'], 'no longer exist'),
        ));
        self::assertSame([
            ['warning', ['order' => $order->getNumber(), 'shippingMethod' => ShopFixtures::SHIPPING_METHOD_CODE, 'shipmentTemplates' => [999]]],
            ['error', ['order' => $order->getNumber(), 'paymentMethod' => ShopFixtures::PAYMENT_METHOD_CODE, 'paymentGateway' => ShopFixtures::PAYMENT_METHOD_SHIPMONDO_ID]],
        ], array_map(static fn (array $log): array => [$log['level'], $log['context']], $staleMappings));
    }

    /**
     * @test
     */
    public function it_does_nothing_when_no_order_is_ready_for_upload(): void
    {
        $this->fixtures->createOrder($this->fixtures->createCustomer(), paid: false);

        $tester = $this->executeCommand(self::COMMAND);
        $tester->assertCommandIsSuccessful();
        self::assertSame('', $tester->getDisplay());
        self::assertSame([], $this->shipmondo->requests());
    }

    /**
     * Sylius 1.14 leaves the order's payment state authorized, so only its payments tell
     *
     * @test
     *
     * @dataProvider paymentCancellationsAndFailures
     */
    public function it_does_not_upload_an_order_whose_payment_was_cancelled_or_failed_before_its_first_upload(string $transition): void
    {
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer(), paid: false, authorized: true);
        $this->applyToLastPayment($order, $transition);
        self::assertSame(OrderPaymentStates::STATE_AUTHORIZED, $this->orderRow(self::id($order))['payment_state']);

        $tester = $this->executeCommand(self::COMMAND);
        $tester->assertCommandIsSuccessful();
        self::assertSame('', $tester->getDisplay());

        self::assertSame([], $this->shipmondo->requests());
        $row = $this->orderRow(self::id($order));
        self::assertSame([OrderInterface::SHIPMONDO_STATE_PENDING, null], [$row['shipmondo_state'], $row['shipmondo_id']]);
    }

    /**
     * @test
     *
     * @dataProvider failuresTheUploadRunCarriesOnAfter
     */
    public function it_settles_an_order_whose_upload_failed_and_keeps_uploading_the_other_orders(\Closure $fail, string $state): void
    {
        $customer = $this->fixtures->createCustomer();
        $failed = $this->fixtures->createOrder($customer);
        $uploaded = $this->fixtures->createOrder($customer);

        $this->respondWithThePaymentGateway();
        $fail($this, $failed);
        $this->shipmondo->respond('POST', 'sales_orders', 201, ['id' => 1002]);

        $this->executeCommand(self::COMMAND)->assertCommandIsSuccessful();

        $failedRow = $this->orderRow(self::id($failed));
        self::assertSame([$state, null], [$failedRow['shipmondo_state'], $failedRow['shipmondo_id']]);

        $uploadedRow = $this->orderRow(self::id($uploaded));
        self::assertSame([OrderInterface::SHIPMONDO_STATE_UPLOADED_TO_SHIPMONDO, 1002], [$uploadedRow['shipmondo_state'], $uploadedRow['shipmondo_id']]);
    }

    /**
     * @return iterable<string, array{\Closure(self, OrderInterface): mixed, string}>
     */
    public static function failuresTheUploadRunCarriesOnAfter(): iterable
    {
        yield 'rejected upload (422)' => [
            static fn (self $test): mixed => $test->shipmondo->respond('POST', 'sales_orders', 422, ['error' => 'The payment gateway does not exist']),
            OrderInterface::SHIPMONDO_STATE_FAILED,
        ];
        // Shipmondo may have created the sales order before the failure, so a sales order lookup settles the order later
        yield 'temporary failure (500)' => [
            static fn (self $test): mixed => $test->shipmondo->respond('POST', 'sales_orders', 500, ['error' => 'Internal Server Error']),
            OrderInterface::SHIPMONDO_STATE_UNLINKED,
        ];
        yield 'temporary failure (network)' => [
            static fn (self $test): mixed => $test->shipmondo->failToConnect('POST', 'sales_orders'),
            OrderInterface::SHIPMONDO_STATE_UNLINKED,
        ];
        yield 'unexpected failure (a data mapper throws)' => [
            static function (self $test, OrderInterface $order): void {
                $test->failToMap($order);
            },
            OrderInterface::SHIPMONDO_STATE_FAILED,
        ];
    }

    /**
     * @test
     *
     * @dataProvider answersThatStopTheUploadRun
     */
    public function it_stops_the_upload_run_when_shipmondo_turns_the_store_away(int $statusCode, string $error): void
    {
        $customer = $this->fixtures->createCustomer();
        $turnedAway = $this->fixtures->createOrder($customer);
        $notTried = $this->fixtures->createOrder($customer);

        $this->respondWithThePaymentGateway();
        $this->shipmondo
            ->respond('POST', 'sales_orders', $statusCode, ['error' => 'No'])
        ;

        // fails, so whatever runs the command (cron, a scheduler) notices that no order can be uploaded
        $tester = $this->executeCommand(self::COMMAND);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame([$error], CommandErrors::of($tester));

        self::assertCount(1, $this->shipmondo->requests('POST', 'sales_orders'));
        foreach ([$turnedAway, $notTried] as $order) {
            $row = $this->orderRow(self::id($order));
            self::assertSame([OrderInterface::SHIPMONDO_STATE_PENDING, null], [$row['shipmondo_state'], $row['shipmondo_id']]);
        }
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function answersThatStopTheUploadRun(): iterable
    {
        $credentialsFailure = 'The upload run stopped, because Shipmondo did not accept the API credentials. Check the Shipmondo API user and key. The remaining orders wait for the next run.';

        yield 'credentials failure (401)' => [401, $credentialsFailure];
        yield 'credentials failure (403)' => [403, $credentialsFailure];
        yield 'rate limited (429)' => [429, 'The upload run stopped, because Shipmondo rate limited an upload. If it keeps happening, check what else calls Shipmondo with the same API user. The remaining orders wait for the next run.'];
    }

    /**
     * @test
     */
    public function it_stops_the_upload_run_after_three_uploads_in_a_row_that_make_the_order_failed(): void
    {
        $customer = $this->fixtures->createCustomer();
        $rejected = [$this->fixtures->createOrder($customer), $this->fixtures->createOrder($customer)];
        $unmappable = $this->fixtures->createOrder($customer);
        $notTried = $this->fixtures->createOrder($customer);

        // e.g. the payment gateway every order is mapped to was deleted in Shipmondo
        $this->respondWithThePaymentGateway();
        $this->shipmondo->respond('POST', 'sales_orders', 422, ['error' => 'The payment gateway does not exist']);
        $this->failToMap($unmappable);

        $tester = $this->executeCommand(self::COMMAND);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(
            ['The upload run stopped after three uploads in a row that made the order failed, which suggests a shop-wide problem, such as a payment gateway or shipment template that no longer exists in Shipmondo, or a data mapper that fails for every order. The log has the errors. The remaining orders wait for the next run.'],
            CommandErrors::of($tester),
        );
        self::assertCount(2, $this->shipmondo->requests('POST', 'sales_orders'));
        foreach ([...$rejected, $unmappable] as $order) {
            self::assertSame(OrderInterface::SHIPMONDO_STATE_FAILED, $this->orderRow(self::id($order))['shipmondo_state']);
        }
        self::assertSame(OrderInterface::SHIPMONDO_STATE_PENDING, $this->orderRow(self::id($notTried))['shipmondo_state']);
    }

    /**
     * During an outage, each upload would wait out the time limit and make its order unlinked
     *
     * @test
     */
    public function it_stops_the_upload_run_after_three_uploads_in_a_row_that_fail_temporarily(): void
    {
        $customer = $this->fixtures->createCustomer();
        $unlinked = [$this->fixtures->createOrder($customer), $this->fixtures->createOrder($customer), $this->fixtures->createOrder($customer)];
        $notTried = $this->fixtures->createOrder($customer);

        $this->respondWithThePaymentGateway();
        $this->shipmondo
            ->respond('POST', 'sales_orders', 503, ['error' => 'Service Unavailable'])
            ->failToConnect('POST', 'sales_orders')
        ;

        $tester = $this->executeCommand(self::COMMAND);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(
            ['The upload run stopped after three temporary failures in a row: Shipmondo answered with a server error, or not in time. Check whether Shipmondo is down, and the log. The remaining orders wait for the next run.'],
            CommandErrors::of($tester),
        );
        self::assertCount(3, $this->shipmondo->requests('POST', 'sales_orders'));
        foreach ($unlinked as $order) {
            self::assertSame(OrderInterface::SHIPMONDO_STATE_UNLINKED, $this->orderRow(self::id($order))['shipmondo_state']);
        }
        self::assertSame(OrderInterface::SHIPMONDO_STATE_PENDING, $this->orderRow(self::id($notTried))['shipmondo_state']);
    }

    /**
     * Shipmondo created the sales orders, so the run goes on, but the command fails, so cron monitoring notices that
     * every order may be hit
     *
     * @test
     */
    public function it_uploads_every_order_but_fails_after_three_unread_successes_in_a_row(): void
    {
        $customer = $this->fixtures->createCustomer();
        $unlinked = [$this->fixtures->createOrder($customer), $this->fixtures->createOrder($customer), $this->fixtures->createOrder($customer)];
        $uploaded = $this->fixtures->createOrder($customer);

        $this->respondWithThePaymentGateway();
        $this->shipmondo
            ->respond('POST', 'sales_orders', 201, null)
            ->respond('POST', 'sales_orders', 201, null)
            ->respond('POST', 'sales_orders', 201, null)
            ->respond('POST', 'sales_orders', 201, ['id' => 1004])
        ;

        $tester = $this->executeCommand(self::COMMAND);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(
            ['Shipmondo answered three uploads in a row with a success that was cut off or could not be read, so it created the sales orders, but the orders are unlinked until sales order lookups link them, at least ten minutes later. Its answers can\'t be read or arrive too late: check the log, the time limits of the requests to Shipmondo and the version of the Shipmondo SDK.'],
            CommandErrors::of($tester),
        );
        foreach ($unlinked as $order) {
            self::assertSame(OrderInterface::SHIPMONDO_STATE_UNLINKED, $this->orderRow(self::id($order))['shipmondo_state']);
        }
        self::assertSame(1004, $this->orderRow(self::id($uploaded))['shipmondo_id']);
    }

    /**
     * Each kind of failure starts the count of another over
     *
     * @test
     */
    public function it_succeeds_silently_when_the_run_has_fewer_than_three_of_each_in_a_row(): void
    {
        $customer = $this->fixtures->createCustomer();
        foreach (range(1, 7) as $i) {
            $this->fixtures->createOrder($customer);
        }

        $this->respondWithThePaymentGateway();
        $this->shipmondo
            ->respond('POST', 'sales_orders', 500, ['error' => 'Internal Server Error'])
            ->respond('POST', 'sales_orders', 500, ['error' => 'Internal Server Error'])
            ->respond('POST', 'sales_orders', 422, ['error' => 'Invalid'])
            ->respond('POST', 'sales_orders', 422, ['error' => 'Invalid'])
            ->respond('POST', 'sales_orders', 201, null)
            ->respond('POST', 'sales_orders', 201, null)
            ->respond('POST', 'sales_orders', 201, ['id' => 1007])
        ;

        $tester = $this->executeCommand(self::COMMAND);
        $tester->assertCommandIsSuccessful();
        self::assertSame('', $tester->getDisplay());
        self::assertCount(7, $this->shipmondo->requests('POST', 'sales_orders'));
    }

    /**
     * @test
     */
    public function it_skips_an_order_that_changed_after_the_upload_run_loaded_it_such_as_one_that_was_cancelled(): void
    {
        $customer = $this->fixtures->createCustomer();
        $first = $this->fixtures->createOrder($customer);
        $cancelled = $this->fixtures->createOrder($customer);
        $last = $this->fixtures->createOrder($customer);

        // While the first order is uploaded, an admin cancels the second order, which the upload run has already loaded
        $this->onceWhen('workflow.setono_sylius_shipmondo__order.completed.complete_upload', function () use ($cancelled): void {
            $this->cancelBehindTheApplicationsBack($cancelled);
        });

        $this->respondWithThePaymentGateway();
        $this->shipmondo
            ->respond('POST', 'sales_orders', 201, ['id' => 1001])
            ->respond('POST', 'sales_orders', 201, ['id' => 1003])
        ;

        $this->executeCommand(self::COMMAND)->assertCommandIsSuccessful();

        self::assertSame(1001, $this->orderRow(self::id($first))['shipmondo_id']);
        self::assertSame(1003, $this->orderRow(self::id($last))['shipmondo_id']);
        $cancelledRow = $this->orderRow(self::id($cancelled));
        self::assertSame([OrderInterface::SHIPMONDO_STATE_PENDING, null], [$cancelledRow['shipmondo_state'], $cancelledRow['shipmondo_id']]);

        // the next upload run checks again whether the order qualifies for upload, and a cancelled order doesn't
        $this->executeCommand(self::COMMAND)->assertCommandIsSuccessful();
        self::assertCount(2, $this->shipmondo->requests('POST', 'sales_orders'));
    }

    /**
     * @test
     */
    public function it_links_the_sales_order_to_an_order_that_changed_while_shipmondo_was_called(): void
    {
        $customer = $this->fixtures->createCustomer();
        $changed = $this->fixtures->createOrder($customer);
        $other = $this->fixtures->createOrder($customer);

        // While its sales order is created in Shipmondo, something else changes the order, e.g. its payment is captured
        $this->onceWhen(SalesOrderMappedEvent::class, function () use ($changed): void {
            $this->connection()->executeStatement('UPDATE sylius_order SET version = version + 1 WHERE id = ?', [self::id($changed)]);
        });

        $this->respondWithThePaymentGateway();
        $this->shipmondo
            ->respond('POST', 'sales_orders', 201, ['id' => 1001])
            ->respond('POST', 'sales_orders', 201, ['id' => 1002])
        ;

        $this->executeCommand(self::COMMAND)->assertCommandIsSuccessful();

        $changedRow = $this->orderRow(self::id($changed));
        self::assertSame([OrderInterface::SHIPMONDO_STATE_UPLOADED_TO_SHIPMONDO, 1001], [$changedRow['shipmondo_state'], $changedRow['shipmondo_id']]);
        self::assertSame(1002, $this->orderRow(self::id($other))['shipmondo_id']);
    }

    /**
     * The upload command carries the order's version from when the upload run put the order in uploading, and the
     * handler gets that same order back, so the version check can't notice a cancellation while Shipmondo is called
     *
     * @test
     */
    public function it_deletes_the_sales_order_of_an_order_that_was_cancelled_while_shipmondo_was_called(): void
    {
        $customer = $this->fixtures->createCustomer();
        $cancelled = $this->fixtures->createOrder($customer);
        $other = $this->fixtures->createOrder($customer);

        // an admin cancels the order while its sales order is created, so the cancellation finds no sales order to delete
        $this->cancelWhenMapped($cancelled);

        $this->respondWithThePaymentGateway();
        $this->shipmondo
            ->respond('POST', 'sales_orders', 201, ['id' => 1001])
            ->respond('DELETE', 'sales_orders/1001', 204, null)
            ->respond('POST', 'sales_orders', 201, ['id' => 1002])
        ;

        $this->executeCommand(self::COMMAND)->assertCommandIsSuccessful();

        self::assertCount(1, $this->shipmondo->requests('DELETE', 'sales_orders/1001'));
        $cancelledRow = $this->orderRow(self::id($cancelled));
        self::assertSame([OrderInterface::SHIPMONDO_STATE_CANCELLED, null], [$cancelledRow['shipmondo_state'], $cancelledRow['shipmondo_id']]);
        self::assertSame(1002, $this->orderRow(self::id($other))['shipmondo_id']);
    }

    /**
     * @test
     *
     * @dataProvider failedStatusCodes
     */
    public function it_cancels_an_order_that_was_cancelled_while_its_upload_failed(int $statusCode): void
    {
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer());
        $this->cancelWhenMapped($order);

        $this->respondWithThePaymentGateway();
        $this->shipmondo
            ->respond('POST', 'sales_orders', $statusCode, ['error' => 'No'])
        ;

        $this->executeCommand(self::COMMAND);

        $row = $this->orderRow(self::id($order));
        self::assertSame([OrderInterface::SHIPMONDO_STATE_CANCELLED, null], [$row['shipmondo_state'], $row['shipmondo_id']]);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function failedStatusCodes(): iterable
    {
        yield 'rejected upload (failed)' => [422];
        yield 'credentials failure (back to pending)' => [401];
    }

    /**
     * Cancels the order behind the upload run's back while its sales order is created, as an admin in another request
     * would: the cancellation leaves an order in uploading to its upload
     */
    private function cancelWhenMapped(OrderInterface $order): void
    {
        $this->onceWhen(SalesOrderMappedEvent::class, function () use ($order): void {
            $this->cancelBehindTheApplicationsBack($order);
        });
    }

    private function respondWithShipmentTemplates(): void
    {
        $template = static fn (int $id, string $name, string $receiverCountry): array => [
            'id' => $id,
            'name' => $name,
            'sender' => ['country_code' => 'DK'],
            'receiver' => ['country_code' => $receiverCountry],
            'parcels' => [['quantity' => 1, 'weight' => 1000]],
        ];

        $this->shipmondo->respond('GET', 'shipment_templates', 200, [
            $template(664116, 'GLS pickup point (DK)', 'DK'),
            $template(664115, 'GLS pickup point (SE)', 'SE'),
            $template(664114, 'PostNord (DK)', 'DK'),
        ], ['X-Total-Pages' => '1']);
    }

    /**
     * The sales order's order lines by their line type, in the order they were sent
     *
     * @param array<array-key, mixed> $salesOrder
     *
     * @return array<string, array<array-key, mixed>>
     */
    private static function orderLines(array $salesOrder): array
    {
        self::assertIsArray($salesOrder['order_lines']);

        $lines = [];
        foreach ($salesOrder['order_lines'] as $line) {
            self::assertIsArray($line);
            self::assertIsString($line['line_type']);
            $lines[$line['line_type']] = $line;
        }

        return $lines;
    }
}
