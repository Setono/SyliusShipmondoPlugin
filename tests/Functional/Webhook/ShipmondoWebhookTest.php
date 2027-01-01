<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Functional\Webhook;

use Firebase\JWT\JWT;
use Setono\SyliusShipmondoPlugin\Model\OrderInterface;
use Sylius\Component\Core\OrderPaymentStates;
use Sylius\Component\Core\OrderShippingStates;
use Tests\Setono\SyliusShipmondoPlugin\Functional\FunctionalTestCase;
use Tests\Setono\SyliusShipmondoPlugin\Unit\Webhook\WebhookPayloadFixtures;
use Webmozart\Assert\Assert;

/**
 * Posts signed Shipmondo webhooks (real captured payloads) to the Symfony webhook endpoint and asserts what the
 * plugin's webhook handlers persisted.
 */
final class ShipmondoWebhookTest extends FunctionalTestCase
{
    private const SHIPMONDO_ID = 37707019;

    private const UPLOAD_COMMAND = 'setono:sylius-shipmondo:upload-orders';

    /**
     * @test
     */
    public function it_ships_and_fulfils_a_paid_order_when_shipmondo_reports_it_fully_shipped(): void
    {
        $order = $this->uploadedOrder();

        $this->postWebhook('Orders', 'create_shipment', $this->payload('orders_create_shipment', $order));

        self::assertResponseStatusCodeSame(200);
        self::assertSame('OK', $this->browser->getResponse()->getContent());

        $row = $this->orderRow(self::id($order));
        self::assertSame(OrderShippingStates::STATE_SHIPPED, $row['shipping_state']);
        self::assertSame(OrderInterface::STATE_FULFILLED, $row['state']);
        self::assertSame(['shipped'], $this->shipmentStates($order));
    }

    /**
     * Another shop on the same Shipmondo account numbers its orders the same way, so only the order number matches
     *
     * @test
     */
    public function it_ignores_a_sales_order_no_order_is_linked_to_even_when_its_order_number_matches(): void
    {
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer(), paid: false, authorized: true);
        $before = $this->orderRow(self::id($order));

        $this->postWebhook('Orders', 'create_shipment', $this->payload('orders_create_shipment', $order));
        self::assertResponseStatusCodeSame(200);

        $this->postWebhook('Orders', 'payment_captured', $this->payload('orders_payment_captured', $order));
        self::assertResponseStatusCodeSame(200);

        self::assertSame($before, $this->orderRow(self::id($order)));
        self::assertSame(['authorized'], $this->paymentStates($order));
    }

    /**
     * @test
     */
    public function it_ignores_a_status_update_for_an_order_that_is_packed_but_not_shipped(): void
    {
        $order = $this->uploadedOrder();

        $this->postWebhook('Orders', 'status_update', $this->payload('orders_status_update', $order));

        self::assertResponseStatusCodeSame(200);

        $row = $this->orderRow(self::id($order));
        self::assertSame(OrderShippingStates::STATE_READY, $row['shipping_state']);
        self::assertSame(OrderInterface::STATE_NEW, $row['state']);
        self::assertSame(['ready'], $this->shipmentStates($order));
    }

    /**
     * @test
     */
    public function it_completes_an_authorized_payment_when_shipmondo_reports_it_captured(): void
    {
        $order = $this->uploadedOrder(authorized: true);
        self::assertSame(OrderPaymentStates::STATE_AUTHORIZED, $this->orderRow(self::id($order))['payment_state']);

        $this->postWebhook('Orders', 'payment_captured', $this->payload('orders_payment_captured', $order));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(OrderPaymentStates::STATE_PAID, $this->orderRow(self::id($order))['payment_state']);
        self::assertSame(['completed'], $this->paymentStates($order));
    }

    /**
     * @test
     */
    public function it_cancels_an_authorized_order_when_shipmondo_reports_its_payment_voided(): void
    {
        $order = $this->uploadedOrder(authorized: true);
        $this->shipmondo->respond('DELETE', 'sales_orders/' . self::SHIPMONDO_ID, 204, null);

        $this->postWebhook('Orders', 'payment_voided', $this->voidedPayload($order));

        self::assertResponseStatusCodeSame(200);
        $row = $this->orderRow(self::id($order));
        self::assertSame(
            [OrderInterface::STATE_CANCELLED, OrderPaymentStates::STATE_CANCELLED, OrderShippingStates::STATE_CANCELLED],
            [$row['state'], $row['payment_state'], $row['shipping_state']],
        );
        self::assertSame(['cancelled'], $this->shipmentStates($order));
        // Sylius adds no replacement payment to an order it cancels
        self::assertSame(['cancelled'], $this->paymentStates($order));
        self::assertSame(['DELETE sales_orders/' . self::SHIPMONDO_ID], $this->shipmondo->requestLines());
        self::assertSame([OrderInterface::SHIPMONDO_STATE_CANCELLED, null], [$row['shipmondo_state'], $row['shipmondo_id']]);
    }

    /**
     * @test
     */
    public function it_changes_nothing_when_shipmondo_reports_the_payment_of_a_paid_order_voided(): void
    {
        $order = $this->uploadedOrder();
        $before = $this->orderRow(self::id($order));
        self::assertSame([OrderInterface::STATE_NEW, OrderPaymentStates::STATE_PAID], [$before['state'], $before['payment_state']]);

        $this->postWebhook('Orders', 'payment_voided', $this->voidedPayload($order));

        self::assertResponseStatusCodeSame(200);
        self::assertSame($before, $this->orderRow(self::id($order)));
        self::assertSame(['completed'], $this->paymentStates($order));
        self::assertSame([], $this->shipmondo->requestLines());
    }

    /**
     * Shipmondo couldn't delete the sales order when the order was cancelled, so the order is still linked to it
     *
     * @test
     */
    public function it_changes_nothing_when_shipmondo_reports_the_payment_of_a_cancelled_order_voided(): void
    {
        $order = $this->uploadedOrder(authorized: true);
        $this->shipmondo->respond('DELETE', 'sales_orders/' . self::SHIPMONDO_ID, 500, ['error' => 'Internal Server Error']);
        $this->cancel($order);
        $before = $this->orderRow(self::id($order));
        self::assertSame(
            [OrderInterface::STATE_CANCELLED, OrderInterface::SHIPMONDO_STATE_UPLOADED_TO_SHIPMONDO],
            [$before['state'], $before['shipmondo_state']],
        );
        $requestsBefore = $this->shipmondo->requestLines();

        $this->postWebhook('Orders', 'payment_voided', $this->voidedPayload($order));

        self::assertResponseStatusCodeSame(200);
        self::assertSame($before, $this->orderRow(self::id($order)));
        self::assertSame($requestsBefore, $this->shipmondo->requestLines());
    }

    /**
     * @test
     */
    public function it_resets_the_upload_state_when_the_sales_order_is_deleted_in_shipmondo(): void
    {
        $order = $this->uploadedOrder();

        $this->postWebhook('Orders', 'delete', $this->payload('orders_delete', $order));

        self::assertResponseStatusCodeSame(200);

        $row = $this->orderRow(self::id($order));
        self::assertSame(OrderInterface::SHIPMONDO_STATE_PENDING, $row['shipmondo_state']);
        self::assertNull($row['shipmondo_id']);
        // deleting the sales order in Shipmondo is not a cancellation
        self::assertSame(OrderInterface::STATE_NEW, $row['state']);
    }

    /**
     * @test
     */
    public function it_keeps_the_link_when_a_duplicate_sales_order_with_the_same_order_number_is_deleted(): void
    {
        $order = $this->uploadedOrder();

        $payload = $this->payload('orders_delete', $order);
        $payload['id'] = self::SHIPMONDO_ID + 1;

        $this->postWebhook('Orders', 'delete', $payload);

        self::assertResponseStatusCodeSame(200);

        $row = $this->orderRow(self::id($order));
        self::assertSame(OrderInterface::SHIPMONDO_STATE_UPLOADED_TO_SHIPMONDO, $row['shipmondo_state']);
        self::assertSame(self::SHIPMONDO_ID, $row['shipmondo_id']);
    }

    /**
     * Sylius fulfils an order only once it is paid too, so an authorized order Shipmondo shipped stays new. Uploading it
     * again would give Shipmondo a second sales order for goods that were sent
     *
     * @test
     */
    public function it_does_not_upload_an_order_that_has_shipped_again_once_its_sales_order_is_deleted(): void
    {
        $order = $this->uploadedOrder(authorized: true);
        $this->postWebhook('Orders', 'create_shipment', $this->payload('orders_create_shipment', $order));
        self::assertResponseStatusCodeSame(200);

        $this->postWebhook('Orders', 'delete', $this->payload('orders_delete', $order));
        self::assertResponseStatusCodeSame(200);

        $this->executeCommand(self::UPLOAD_COMMAND)->assertCommandIsSuccessful();

        self::assertSame([], $this->shipmondo->requests());
        $row = $this->orderRow(self::id($order));
        self::assertSame(
            [OrderInterface::STATE_NEW, OrderShippingStates::STATE_SHIPPED, OrderInterface::SHIPMONDO_STATE_PENDING, null],
            [$row['state'], $row['shipping_state'], $row['shipmondo_state'], $row['shipmondo_id']],
        );
    }

    /**
     * Sylius 1.14 leaves the order's payment state authorized, so only its payments tell
     *
     * @test
     *
     * @dataProvider paymentCancellationsAndFailures
     */
    public function it_does_not_upload_an_order_whose_payment_was_cancelled_or_failed_again_once_its_sales_order_is_deleted(string $transition): void
    {
        $order = $this->uploadedOrder(authorized: true);
        $this->applyToLastPayment($order, $transition);
        self::assertSame(OrderPaymentStates::STATE_AUTHORIZED, $this->orderRow(self::id($order))['payment_state']);

        $this->postWebhook('Orders', 'delete', $this->payload('orders_delete', $order));
        self::assertResponseStatusCodeSame(200);

        $this->executeCommand(self::UPLOAD_COMMAND)->assertCommandIsSuccessful();

        self::assertSame([], $this->shipmondo->requests());
        $row = $this->orderRow(self::id($order));
        self::assertSame([OrderInterface::SHIPMONDO_STATE_PENDING, null], [$row['shipmondo_state'], $row['shipmondo_id']]);
    }

    /**
     * Shipmondo couldn't delete the sales order when the order was cancelled, so an admin deletes it in Shipmondo later
     *
     * @test
     */
    public function it_cancels_a_cancelled_order_when_its_sales_order_is_deleted_in_shipmondo(): void
    {
        $order = $this->uploadedOrder();
        $this->shipmondo->respond('DELETE', 'sales_orders/' . self::SHIPMONDO_ID, 500, ['error' => 'Internal Server Error']);
        $this->cancel($order);
        self::assertSame(OrderInterface::SHIPMONDO_STATE_UPLOADED_TO_SHIPMONDO, $this->orderRow(self::id($order))['shipmondo_state']);

        $this->postWebhook('Orders', 'delete', $this->payload('orders_delete', $order));

        self::assertResponseStatusCodeSame(200);

        $row = $this->orderRow(self::id($order));
        self::assertSame([OrderInterface::SHIPMONDO_STATE_CANCELLED, null], [$row['shipmondo_state'], $row['shipmondo_id']]);
    }

    /**
     * @test
     */
    public function it_acknowledges_a_webhook_for_an_order_it_does_not_know(): void
    {
        $order = $this->uploadedOrder();

        $payload = WebhookPayloadFixtures::load('orders_create_shipment');
        $payload['id'] = 1;
        $payload['order_id'] = 'UNKNOWN';

        $this->postWebhook('Orders', 'create_shipment', $payload);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(OrderShippingStates::STATE_READY, $this->orderRow(self::id($order))['shipping_state']);
    }

    /**
     * Shipmondo keeps sending the webhooks of an earlier webhook registration until the webhooks are registered again
     *
     * @test
     */
    public function it_acknowledges_a_webhook_no_webhook_handler_handles_and_changes_nothing(): void
    {
        $order = $this->uploadedOrder();
        $before = $this->orderRow(self::id($order));

        // a fully shipped sales order, which the handler of create_shipment would ship
        $this->postWebhook('Orders', 'create_fulfillment', $this->payload('orders_create_shipment', $order));

        self::assertResponseStatusCodeSame(200);
        self::assertSame($before, $this->orderRow(self::id($order)));
    }

    /**
     * @test
     */
    public function it_rejects_a_webhook_signed_with_another_key_and_changes_nothing(): void
    {
        $order = $this->uploadedOrder();

        $this->postWebhook('Orders', 'create_shipment', $this->payload('orders_create_shipment', $order), 'another-key-that-is-also-at-least-32-bytes');

        self::assertResponseStatusCodeSame(406);
        self::assertSame(OrderShippingStates::STATE_READY, $this->orderRow(self::id($order))['shipping_state']);
    }

    /**
     * @test
     */
    public function it_rejects_a_request_without_the_shipmondo_headers(): void
    {
        $order = $this->uploadedOrder();

        $this->browser->request(
            'POST',
            '/webhook/shipmondo',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $this->signedBody($this->payload('orders_create_shipment', $order), $this->webhooksKey()),
        );

        self::assertResponseStatusCodeSame(406);
        self::assertSame(OrderShippingStates::STATE_READY, $this->orderRow(self::id($order))['shipping_state']);
    }

    private function uploadedOrder(bool $authorized = false): OrderInterface
    {
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer(), paid: !$authorized, authorized: $authorized);
        $this->fixtures->markAsUploaded($order, self::SHIPMONDO_ID);

        return $order;
    }

    /**
     * A captured payload, pointed at the given order
     *
     * @return array<string, mixed>
     */
    private function payload(string $fixture, OrderInterface $order): array
    {
        $payload = WebhookPayloadFixtures::load($fixture);
        $payload['id'] = self::SHIPMONDO_ID;
        $payload['order_id'] = $order->getNumber();

        return $payload;
    }

    /**
     * No voided delivery was captured from the sandbox, and the handler reads only the action header, so a captured
     * payment's payload stands in
     *
     * @return array<string, mixed>
     */
    private function voidedPayload(OrderInterface $order): array
    {
        return $this->payload('orders_payment_captured', $order);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function postWebhook(string $resourceType, string $action, array $data, ?string $key = null): void
    {
        $this->browser->request(
            'POST',
            '/webhook/shipmondo',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_SMD_RESOURCE_TYPE' => $resourceType,
                'HTTP_SMD_ACTION' => $action,
            ],
            content: $this->signedBody($data, $key ?? $this->webhooksKey()),
        );
    }

    /**
     * The body Shipmondo posts: the HS256-signed envelope, carrying the resource in its `data` claim
     *
     * @param array<string, mixed> $data
     */
    private function signedBody(array $data, string $key): string
    {
        $jwt = JWT::encode([
            'webhook' => 'Setono Sylius Shipmondo Plugin - [orders:test]',
            'data' => $data,
            'url' => 'https://localhost/webhook/shipmondo',
        ], $key, 'HS256');

        return json_encode(['data' => $jwt], \JSON_THROW_ON_ERROR);
    }

    private function webhooksKey(): string
    {
        $key = static::getContainer()->getParameter('setono_sylius_shipmondo.webhooks.key');
        Assert::stringNotEmpty($key);

        return $key;
    }

    /**
     * @return list<string>
     */
    private function shipmentStates(OrderInterface $order): array
    {
        /** @var list<string> $states */
        $states = $this->database()->fetchFirstColumn('SELECT state FROM sylius_shipment WHERE order_id = ?', [self::id($order)]);

        return $states;
    }
}
