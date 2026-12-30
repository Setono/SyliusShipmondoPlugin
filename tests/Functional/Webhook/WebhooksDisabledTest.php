<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Functional\Webhook;

use Firebase\JWT\JWT;
use Setono\SyliusShipmondoPlugin\Controller\Admin\ShipmondoController;
use Setono\SyliusShipmondoPlugin\Model\OrderInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Tests\Setono\SyliusShipmondoPlugin\Functional\FunctionalTestCase;
use Tests\Setono\SyliusShipmondoPlugin\Functional\Support\ShopFixtures;
use Tests\Setono\SyliusShipmondoPlugin\Support\BootsWithWebhooksDisabled;
use Webmozart\Assert\Assert;

/**
 * A shop without Shipmondo Pro, which Shipmondo sends no webhooks, disables them: the test application runs with
 * `setono_sylius_shipmondo.webhooks.enabled: false`, and without SHIPMONDO_WEBHOOKS_KEY in its environment
 */
final class WebhooksDisabledTest extends FunctionalTestCase
{
    use BootsWithWebhooksDisabled;

    private const WEBHOOKS_KEY = 'SHIPMONDO_WEBHOOKS_KEY';

    private const REGISTER_WEBHOOKS_COMMAND = 'setono:sylius-shipmondo:register-webhooks';

    /** @var array{env: mixed, server: mixed} */
    private array $webhooksKey;

    protected function setUp(): void
    {
        $this->webhooksKey = ['env' => $_ENV[self::WEBHOOKS_KEY] ?? null, 'server' => $_SERVER[self::WEBHOOKS_KEY] ?? null];
        unset($_ENV[self::WEBHOOKS_KEY], $_SERVER[self::WEBHOOKS_KEY]);
        self::assertFalse(getenv(self::WEBHOOKS_KEY), 'The test application\'s .env files put the webhooks key in $_ENV and $_SERVER only');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            if (null !== $this->webhooksKey['env']) {
                $_ENV[self::WEBHOOKS_KEY] = $this->webhooksKey['env'];
            }

            if (null !== $this->webhooksKey['server']) {
                $_SERVER[self::WEBHOOKS_KEY] = $this->webhooksKey['server'];
            }
        }
    }

    /**
     * @test
     *
     * @dataProvider webhookEndpoints
     */
    public function a_shipmondo_webhook_finds_no_endpoint(string $endpoint): void
    {
        $this->browser->request(
            'POST',
            $endpoint,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_SMD_RESOURCE_TYPE' => 'Orders',
                'HTTP_SMD_ACTION' => 'create_shipment',
            ],
            content: json_encode(['data' => JWT::encode(['data' => ['id' => 37707019]], str_repeat('k', 32), 'HS256')], \JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function webhookEndpoints(): iterable
    {
        yield "Symfony's webhook route" => ['/webhook/shipmondo'];
        yield "the plugin's webhook route" => ['/shipmondo/webhook'];
    }

    /**
     * @test
     */
    public function registering_the_webhooks_in_the_admin_answers_404(): void
    {
        $this->logIn();
        $token = $this->csrfToken(ShipmondoController::REGISTER_WEBHOOKS_CSRF_TOKEN_ID);

        $this->browser->request('POST', '/admin/shipmondo/register-webhooks', ['_csrf_token' => $token]);

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->webhookRegistrations());
    }

    /**
     * @test
     */
    public function the_debug_webhook_page_answers_404(): void
    {
        $this->browser->request('GET', '/shipmondo/debug-webhook');
        self::assertResponseStatusCodeSame(404);

        $this->browser->xmlHttpRequest('POST', '/shipmondo/debug-webhook/decode', content: '{"data": "a.b.c"}');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * A registration recorded before the webhooks were disabled makes no difference
     *
     * @test
     */
    public function the_admin_shipmondo_page_leaves_the_webhooks_out(): void
    {
        $this->logIn();
        $this->recordWebhookRegistration(self::WEBHOOK_ENDPOINT);
        $this->respondWithGatewaysAndTemplates();

        $crawler = $this->browser->request('GET', '/admin/shipmondo');

        self::assertResponseIsSuccessful();
        self::assertSame(['Map payment methods', 'Map shipping methods'], $crawler->filter('.ui.segment > h4.header')->each(static fn ($header): string => $header->text()));
        self::assertSelectorNotExists('form[action="/admin/shipmondo/register-webhooks"]');
        self::assertSelectorExists(sprintf('.sixteen.wide.column select[name="payment_methods[%d]"]', self::id($this->fixtures->paymentMethod)));
        // the mappings are as before
        self::assertSelectorExists(sprintf('select[name="shipping_methods[%d][]"] option[value="664116"]', self::id($this->fixtures->shippingMethod)));
        self::assertSame(['GET payment_gateways', 'GET shipment_templates'], $this->shipmondo->requestLines());
    }

    /**
     * @test
     */
    public function an_admin_maps_a_payment_method_to_a_shipmondo_payment_gateway(): void
    {
        $this->logIn();
        $this->respondWithGatewaysAndTemplates();

        $crawler = $this->browser->request('GET', '/admin/shipmondo');
        $form = $crawler->filter('select[name^="payment_methods"]')->closest('form')?->form();
        self::assertNotNull($form);
        self::choice($form, sprintf('payment_methods[%d]', self::id($this->fixtures->paymentMethod)))->setValue('4712');
        $this->browser->submit($form);

        self::assertResponseIsSuccessful();
        self::assertSame(4712, self::nullableInt($this->database()->fetchOne('SELECT shipmondoId FROM sylius_payment_method WHERE code = ?', [ShopFixtures::PAYMENT_METHOD_CODE])));
    }

    /**
     * @test
     */
    public function the_console_lists_no_command_that_registers_the_webhooks(): void
    {
        $kernel = static::$kernel;
        Assert::notNull($kernel);
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        $tester->run(['command' => 'list']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('setono:sylius-shipmondo:upload-orders', $tester->getDisplay());
        self::assertStringNotContainsString(self::REGISTER_WEBHOOKS_COMMAND, $tester->getDisplay());
        self::assertFalse($application->has(self::REGISTER_WEBHOOKS_COMMAND));
    }

    /**
     * @test
     */
    public function the_upload_run_uploads_an_order(): void
    {
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer());
        $this->respondWithThePaymentGateway();
        $this->shipmondo->respond('POST', 'sales_orders', 201, ['id' => 1001]);

        $tester = $this->executeCommand('setono:sylius-shipmondo:upload-orders');

        $tester->assertCommandIsSuccessful();
        self::assertSame(1001, $this->orderRow(self::id($order))['shipmondo_id']);
    }

    /**
     * @test
     */
    public function a_customer_searches_the_pickup_points(): void
    {
        $customer = $this->fixtures->createCustomer();
        $this->loginAs($this->fixtures->createShopUser($customer), 'shop');
        $this->fixtures->createCart($customer);
        $this->shipmondo->respond('GET', 'pickup_points', 200, [[
            'id' => '96285', 'number' => '96285', 'company_name' => 'GLS', 'name' => 'Pakkeshop Netto Vestergade', 'address' => 'Vestergade 20',
            'address2' => null, 'zipcode' => '8000', 'city' => 'Aarhus C', 'country' => 'DK', 'opening_hours' => [],
        ]]);

        $this->browser->request('GET', '/en_US/ajax/get-pickup-points', ['shippingMethod' => ShopFixtures::SHIPPING_METHOD_CODE]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Pakkeshop Netto Vestergade', (string) $this->browser->getResponse()->getContent());
    }

    /**
     * @test
     */
    public function an_admin_cancels_an_uploaded_order(): void
    {
        $order = $this->fixtures->createOrder($this->fixtures->createCustomer());
        $this->fixtures->markAsUploaded($order, 1001);
        $this->shipmondo->respond('DELETE', 'sales_orders/1001', 204, null);
        $this->logIn();
        $crawler = $this->browser->request('GET', sprintf('/admin/orders/%d', self::id($order)));
        self::assertResponseIsSuccessful();

        $this->browser->submit($crawler->filter('form[action*="/cancel"]')->form());

        self::assertResponseRedirects(sprintf('/admin/orders/%d', self::id($order)));
        self::assertCount(1, $this->shipmondo->requests('DELETE', 'sales_orders/1001'));
        self::assertSame([OrderInterface::STATE_CANCELLED, OrderInterface::SHIPMONDO_STATE_CANCELLED], [$this->orderRow(self::id($order))['state'], $this->orderRow(self::id($order))['shipmondo_state']]);
    }

    private function logIn(): void
    {
        $this->loginAs($this->fixtures->admin(), 'admin');
    }

    /**
     * A valid CSRF token for the logged-in admin's session, as a form on the page would have it
     */
    private function csrfToken(string $id): string
    {
        $this->respondWithGatewaysAndTemplates();
        $this->browser->request('GET', '/admin/shipmondo');
        self::assertResponseIsSuccessful();
        $session = $this->browser->getRequest()->getSession();

        $requestStack = static::getContainer()->get('request_stack');
        Assert::isInstanceOf($requestStack, RequestStack::class);
        $tokenManager = static::getContainer()->get('security.csrf.token_manager');
        Assert::isInstanceOf($tokenManager, CsrfTokenManagerInterface::class);

        // the token manager keeps its tokens in the session of the current request
        $request = new Request();
        $request->setSession($session);
        $requestStack->push($request);

        try {
            $token = $tokenManager->getToken($id)->getValue();
        } finally {
            $requestStack->pop();
        }

        $session->save();

        return $token;
    }

    private function respondWithGatewaysAndTemplates(): void
    {
        $this->shipmondo->respond('GET', 'payment_gateways', 200, [
            ['id' => 4711, 'name' => 'Bank transfer', 'provider' => 'manual', 'merchant_number' => ''],
            ['id' => 4712, 'name' => 'Quickpay', 'provider' => 'quickpay', 'merchant_number' => '12345'],
        ], ['X-Total-Pages' => '1']);
        $this->shipmondo->respond('GET', 'shipment_templates', 200, [
            ['id' => 664116, 'name' => 'GLS pickup point (DK)', 'sender' => ['country_code' => 'DK'], 'receiver' => ['country_code' => 'DK'], 'parcels' => []],
        ], ['X-Total-Pages' => '1']);
    }
}
