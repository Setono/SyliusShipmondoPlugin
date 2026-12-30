<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Playwright\Admin;

use Playwright\Locator\LocatorInterface;
use Playwright\Page\PageInterface;
use function Playwright\Testing\expect;
use Tests\Setono\SyliusShipmondoPlugin\Functional\Support\ShipmondoApiStub;
use Tests\Setono\SyliusShipmondoPlugin\Functional\Support\ShopFixtures;
use Tests\Setono\SyliusShipmondoPlugin\Playwright\BrowserTestCase;
use Tests\Setono\SyliusShipmondoPlugin\Support\Webhooks;

/**
 * The admin "Shipmondo" page (Configuration > Shipmondo) maps Sylius payment methods to Shipmondo payment gateways
 * and Sylius shipping methods to Shipmondo shipment templates, and registers the webhooks. Server side the page
 * talks to the stubbed Shipmondo API.
 */
final class ShipmondoPageTest extends BrowserTestCase
{
    private const API_ERROR = 'Could not fetch the payment gateways and shipment templates from Shipmondo. Shipmondo did not accept the API credentials.';

    private const NO_PAYMENT_GATEWAYS = 'There are no configured payment gateways inside Shipmondo.';

    private const NO_SHIPMENT_TEMPLATES = 'There are no shipment templates inside Shipmondo.';

    private const PAYMENT_GATEWAYS_NOT_LOADED = 'The payment gateways could not be loaded from Shipmondo, so the payment methods can\'t be mapped now.';

    private const SHIPMENT_TEMPLATES_NOT_LOADED = 'The shipment templates could not be loaded from Shipmondo, so the shipping methods can\'t be mapped now.';

    private const WEBHOOKS_NOT_REGISTERED = 'The webhooks are not registered yet, or not since the plugin started recording where Shipmondo sends them.';

    private const QUICKPAY_ID = 4921;

    private const HOME_DELIVERY_TEMPLATE_ID = 31411785;

    private const PICKUP_PARCEL_TEMPLATE_ID = 31411783;

    /**
     * A host Shipmondo could reach, which the browser's requests to are handled by the test's kernel too
     * (playwright.intercepted_hosts)
     */
    private const SHOP_HOST = 'shop.example.com';

    protected function setUp(): void
    {
        parent::setUp();

        // the baseline payment method is already mapped; this one starts unmapped
        $this->createPaymentMethod('cash_on_delivery', 'Cash on delivery');
        $this->logInAsAdministrator();
    }

    /**
     * @test
     */
    public function the_page_is_reachable_from_the_configuration_menu(): void
    {
        $this->respondWithGatewaysAndTemplates();
        $page = $this->visit('/admin/');

        $configurationMenu = $page->locator('.sylius-admin-menu > .item')->filter(['has' => $page->locator('.header', ['hasText' => 'Configuration'])]);
        $this->clickAndFollowRedirects($configurationMenu->getByRole('link', ['name' => 'Shipmondo']));

        expect($page)->toHaveURL('http://localhost/admin/shipmondo');
        expect($page->getByRole('heading', ['name' => 'Shipmondo']))->toBeVisible();
        expect($page->getByText('Manage your Shipmondo settings'))->toBeVisible();
    }

    /**
     * @test
     */
    public function a_payment_method_is_mapped_to_a_shipmondo_payment_gateway(): void
    {
        $this->respondWithGatewaysAndTemplates();
        $this->visit('/admin/shipmondo');
        $row = $this->mappingRow($this->paymentMethodsForm(), 'Cash on delivery');
        self::assertSame(['QuickPay', 'Stripe'], self::texts($row->locator('.ui.dropdown .menu .item')));

        self::pickDropdownOption($row->locator('.ui.dropdown'), 'QuickPay');
        $this->clickAndFollowRedirects($this->paymentMethodsForm()->getByRole('button', ['name' => 'Save changes']));

        // the page shows the mapping after saving, and it is stored
        expect($this->mappingRow($this->paymentMethodsForm(), 'Cash on delivery')->locator('select'))->toHaveValue((string) self::QUICKPAY_ID);
        expect($this->mappingRow($this->paymentMethodsForm(), 'Cash on delivery')->locator('.ui.dropdown > .text'))->toHaveExactText('QuickPay');
        self::assertSame([
            'bank_transfer' => ShopFixtures::PAYMENT_METHOD_SHIPMONDO_ID,
            'cash_on_delivery' => self::QUICKPAY_ID,
        ], $this->paymentMethodMappings());
    }

    /**
     * @test
     */
    public function the_payment_mapping_labels_shipmondo_s_side_as_payment_gateways(): void
    {
        $this->respondWithGatewaysAndTemplates();
        $this->visit('/admin/shipmondo');
        $form = $this->paymentMethodsForm();

        self::assertSame(['Payment method in Sylius', 'Payment gateway in Shipmondo'], self::texts($form->locator('thead th')));
        // the dropdown of a payment method mapped to no payment gateway shows the empty option as its placeholder
        expect($this->mappingRow($form, 'Cash on delivery')->locator('.ui.dropdown > .text'))->toHaveExactText('Select payment gateway...');
        expect($form)->not()->toContainText('setono_sylius_shipmondo.');
    }

    /**
     * @test
     */
    public function shipment_templates_are_mapped_to_a_shipping_method(): void
    {
        $this->respondWithGatewaysAndTemplates();
        $page = $this->visit('/admin/shipmondo');
        $dropdown = $this->mappingRow($this->shippingMethodsForm(), self::REGULAR_SHIPPING_METHOD_NAME)->locator('.ui.dropdown');

        self::pickDropdownOption($dropdown, 'DK - Bring - Home Delivery Parcel - 0-1 kg');
        $page->keyboard()->press('Escape');
        self::pickDropdownOption($dropdown, 'DK - Bring - Pickup Parcel - 0-1 kg');
        $page->keyboard()->press('Escape');
        $this->clickAndFollowRedirects($this->shippingMethodsForm()->getByRole('button', ['name' => 'Save changes']));

        $this->visit('/admin/shipmondo');
        $labels = $this->mappingRow($this->shippingMethodsForm(), self::REGULAR_SHIPPING_METHOD_NAME)->locator('.ui.dropdown a.ui.label');
        expect($labels)->toHaveCount(2);
        self::assertSame(['DK - Bring - Home Delivery Parcel - 0-1 kg', 'DK - Bring - Pickup Parcel - 0-1 kg'], self::texts($labels));
        self::assertSame([self::HOME_DELIVERY_TEMPLATE_ID, self::PICKUP_PARCEL_TEMPLATE_ID], $this->allowedShipmentTemplates(self::REGULAR_SHIPPING_METHOD_CODE));
        self::assertSame([], $this->allowedShipmentTemplates(ShopFixtures::SHIPPING_METHOD_CODE));
    }

    /**
     * @test
     */
    public function the_webhooks_are_registered_with_shipmondo(): void
    {
        $this->respondWithGatewaysAndTemplates();
        // the plugin leaves both alone: neither carries the shop's id, nor is sent to the endpoint it registers, so
        // deleting either would be a request this test did not stub
        $this->respondWithList('webhooks');
        $this->shipmondo->respond('POST', 'webhooks', 201, self::shipmondoResponse('webhooks')[1]);
        // then the page compares the shop's webhooks in Shipmondo, which are the ones it registered
        $this->respondWithList('webhooks', [...self::shipmondoResponse('webhooks'), ...Webhooks::wanted(static::getContainer(), 'http://shop.example.com/webhook/shipmondo')]);
        // at the shop's hostname: Shipmondo can't reach localhost
        $page = $this->visitAt(self::SHOP_HOST, '/admin/shipmondo');
        expect($page->getByText(self::WEBHOOKS_NOT_REGISTERED))->toBeVisible();

        $this->clickAndFollowRedirects($page->getByRole('button', ['name' => 'Register webhooks']));

        expect($page)->toHaveURL('http://shop.example.com/admin/shipmondo');
        expect($this->flash('success'))->toContainText('Webhooks registered successfully');
        expect($page->getByText('The webhooks were last registered at http://shop.example.com/webhook/shipmondo on'))->toBeVisible();
        expect($page->getByText('This shop\'s webhooks in Shipmondo match the ones the plugin handles.'))->toBeVisible();
        expect($page->getByText(self::WEBHOOKS_NOT_REGISTERED))->toBeHidden();
        self::assertSame([], $this->shipmondo->requests('DELETE'));

        $created = $this->shipmondo->requests('POST', 'webhooks');
        self::assertNotEmpty($created);
        foreach ($created as $request) {
            $webhook = ShipmondoApiStub::jsonBody($request);
            self::assertIsString($webhook['name']);
            self::assertMatchesRegularExpression('/^Setono Sylius Shipmondo Plugin \[[0-9a-f]{8}\] - \[/', $webhook['name']);
            self::assertSame('http://shop.example.com/webhook/shipmondo', $webhook['endpoint']);
        }
    }

    /**
     * Registering replaces this shop's webhooks, so registering them at localhost, e.g. on a developer's machine with
     * the production credentials, would also remove the ones that work
     *
     * @test
     */
    public function the_webhooks_are_not_registered_when_the_admin_is_opened_at_localhost(): void
    {
        $this->respondWithGatewaysAndTemplates();
        $page = $this->visit('/admin/shipmondo');

        $this->clickAndFollowRedirects($page->getByRole('button', ['name' => 'Register webhooks']));

        expect($page)->toHaveURL('http://localhost/admin/shipmondo');
        expect($this->flash('error'))->toHaveCount(1);
        expect($this->flash('error'))->toContainText('The webhooks were not registered, because Shipmondo can\'t reach their endpoint, http://localhost/webhook/shipmondo. Open the admin at the shop\'s hostname and register them there. The webhooks registered before are kept.');
        expect($this->flash('success'))->toHaveCount(0);
        expect($page->getByText(self::WEBHOOKS_NOT_REGISTERED))->toBeVisible();
        // not even asked which webhooks Shipmondo has
        self::assertSame([], $this->shipmondo->requests('GET', 'webhooks'));
    }

    /**
     * @test
     */
    public function the_webhooks_are_not_registered_with_a_webhooks_key_shorter_than_32_bytes(): void
    {
        $this->useWebhooksKey('a-30-byte-key-from-1.x-shop!!!');
        $this->respondWithGatewaysAndTemplates();
        $page = $this->visitAt(self::SHOP_HOST, '/admin/shipmondo');

        $this->clickAndFollowRedirects($page->getByRole('button', ['name' => 'Register webhooks']));

        expect($page)->toHaveURL('http://shop.example.com/admin/shipmondo');
        expect($this->flash('error'))->toHaveCount(1);
        expect($this->flash('error'))->toContainText('The webhooks were not registered, because SHIPMONDO_WEBHOOKS_KEY must be at least 32 bytes long to sign them, and it is 30 bytes long. Set it to a longer key, then register the webhooks again.');
        expect($this->flash('success'))->toHaveCount(0);
        expect($page->getByText(self::WEBHOOKS_NOT_REGISTERED))->toBeVisible();
        self::assertSame([], $this->shipmondo->requests('GET', 'webhooks'));
    }

    /**
     * @test
     */
    public function the_page_explains_the_problem_when_shipmondo_rejects_the_credentials(): void
    {
        $this->shipmondo->respond('GET', 'payment_gateways', 401, ['error' => 'Invalid API credentials']);
        $this->shipmondo->respond('GET', 'shipment_templates', 401, ['error' => 'Invalid API credentials']);

        $page = $this->visit('/admin/shipmondo');

        expect($this->flash('error'))->toHaveCount(1);
        expect($this->flash('error'))->toContainText(self::API_ERROR);
        // the page doesn't know whether Shipmondo has any, so it doesn't send the admin to create them
        expect($page->getByText(self::PAYMENT_GATEWAYS_NOT_LOADED))->toBeVisible();
        expect($page->getByText(self::SHIPMENT_TEMPLATES_NOT_LOADED))->toBeVisible();
        expect($page->getByText(self::NO_PAYMENT_GATEWAYS))->toBeHidden();
        expect($page->getByText(self::NO_SHIPMENT_TEMPLATES))->toBeHidden();
        expect($page->locator('select[name^="payment_methods"]'))->toHaveCount(0);
        expect($page->locator('select[name^="shipping_methods"]'))->toHaveCount(0);
        // the webhooks can still be registered once the credentials are fixed
        expect($page->getByRole('button', ['name' => 'Register webhooks']))->toBeVisible();
    }

    /**
     * @test
     */
    public function the_page_tells_the_admin_to_create_a_payment_gateway_when_shipmondo_has_none(): void
    {
        // a mapped payment method would be a stale mapping, which the page lists in a form so it can be removed
        $this->fixtures->paymentMethod->setShipmondoId(null);
        $this->entityManager()->flush();
        $this->respondWithList('payment_gateways', []);
        $this->respondWithList('shipment_templates', []);

        $page = $this->visit('/admin/shipmondo');

        expect($this->flash('error'))->toHaveCount(0);
        expect($page->getByText(self::NO_PAYMENT_GATEWAYS))->toBeVisible();
        expect($page->locator('.ui.segment:has-text("Map payment methods")')->getByRole('link', ['name' => 'Shipmondo', 'exact' => true]))->toHaveAttribute('href', 'https://app.shipmondo.com/main/app/#/setting/integration/payment-gateway');
        expect($page->locator('select[name^="payment_methods"]'))->toHaveCount(0);
    }

    /**
     * @test
     */
    public function the_page_tells_the_admin_to_create_a_shipment_template_when_shipmondo_has_none(): void
    {
        $this->respondWithList('payment_gateways', []);
        $this->respondWithList('shipment_templates', []);

        $page = $this->visit('/admin/shipmondo');

        $segment = $page->locator('.ui.segment:has-text("Map shipping methods")');
        expect($segment)->not()->toContainText('setono_sylius_shipmondo.ui.');
        expect($segment)->toContainText(self::NO_SHIPMENT_TEMPLATES . ' Go to Shipmondo and create your first shipment template.');
        expect($segment->getByRole('link', ['name' => 'Shipmondo', 'exact' => true]))->toHaveAttribute('href', 'https://app.shipmondo.com/');
    }

    /**
     * @test
     */
    public function a_payment_method_mapping_can_be_removed(): void
    {
        // the dropdown shows its empty choice as placeholder text, so its clear icon is the way to empty it
        $this->respondWithGatewaysAndTemplates();
        $this->fixtures->paymentMethod->setShipmondoId(self::QUICKPAY_ID);
        $this->entityManager()->flush();
        $this->visit('/admin/shipmondo');
        $row = $this->mappingRow($this->paymentMethodsForm(), 'Bank transfer');
        $select = $row->locator('select');
        expect($select)->toHaveValue((string) self::QUICKPAY_ID);

        $row->locator('.ui.dropdown > .dropdown.icon.clear')->click();
        expect($select)->toHaveValue('');
        $this->clickAndFollowRedirects($this->paymentMethodsForm()->getByRole('button', ['name' => 'Save changes']));

        self::assertNull($this->paymentMethodMappings()['bank_transfer']);
    }

    /**
     * @test
     */
    public function all_shipment_templates_can_be_removed_from_a_shipping_method(): void
    {
        // removing the last shipment template leaves a multi-select that isn't submitted
        $this->respondWithGatewaysAndTemplates();
        $this->regularShippingMethod->setAllowedShipmentTemplates([self::HOME_DELIVERY_TEMPLATE_ID]);
        $this->entityManager()->flush();
        $this->visit('/admin/shipmondo');
        $row = $this->mappingRow($this->shippingMethodsForm(), self::REGULAR_SHIPPING_METHOD_NAME);
        expect($row->locator('.ui.dropdown a.ui.label'))->toHaveExactText('DK - Bring - Home Delivery Parcel - 0-1 kg');

        $row->locator('.ui.dropdown a.ui.label .delete.icon')->click();
        $this->clickAndFollowRedirects($this->shippingMethodsForm()->getByRole('button', ['name' => 'Save changes']));

        self::assertSame([], $this->allowedShipmentTemplates(self::REGULAR_SHIPPING_METHOD_CODE));
    }

    /**
     * @test
     */
    public function registering_the_webhooks_explains_the_problem_when_shipmondo_rejects_the_credentials(): void
    {
        $this->shipmondo->respond('GET', 'payment_gateways', 401, ['error' => 'Invalid API credentials']);
        $this->shipmondo->respond('GET', 'shipment_templates', 401, ['error' => 'Invalid API credentials']);
        $this->shipmondo->respond('GET', 'webhooks', 401, ['error' => 'Invalid API credentials']);
        $page = $this->visitAt(self::SHOP_HOST, '/admin/shipmondo');

        $this->clickAndFollowRedirects($page->getByRole('button', ['name' => 'Register webhooks']));

        self::assertLessThan(500, $this->getLastResponse()?->getStatusCode() ?? 500);
        expect($page)->toHaveURL('http://shop.example.com/admin/shipmondo');
        // the page itself can't fetch from Shipmondo either, so it flashes that too
        expect($this->flash('error'))->toHaveCount(2);
        expect($page->getByText('The webhooks could not be registered, so this shop\'s webhooks in Shipmondo may still differ from the ones the plugin handles. Register them again once the problem is solved. Shipmondo did not accept the API credentials.'))->toBeVisible();
        expect($this->flash('success'))->toHaveCount(0);
    }

    /**
     * @return list<string>
     */
    private static function texts(LocatorInterface $locator): array
    {
        $texts = $locator->evaluateAll('(elements) => elements.map((element) => element.textContent.trim())');
        self::assertIsArray($texts);

        return array_values(array_map(static function (mixed $text): string {
            self::assertIsString($text);

            return $text;
        }, $texts));
    }

    /**
     * Opens the page at this host instead of localhost, as the administrator setUp() logged in. The client starts
     * handling the browser's requests on its first visit, which is to localhost, so the page is opened there first. The
     * browser sends the session cookie to localhost only, so it gets it for this host too
     */
    private function visitAt(string $host, string $path): PageInterface
    {
        $this->visit($path);

        $session = static::getPlaywrightClient()->getSession();
        self::assertNotNull($session);
        $this->setCookie($session->getName(), $session->getId(), ['domain' => $host, 'httpOnly' => true]);

        $page = $this->getPage();
        $page->goto(sprintf('http://%s%s', $host, $path));
        $this->waitUntilLoaded();

        return $page;
    }

    private function respondWithGatewaysAndTemplates(): void
    {
        $this->respondWithList('payment_gateways');
        $this->respondWithList('shipment_templates');
    }

    private function paymentMethodsForm(): LocatorInterface
    {
        return $this->getPage()->locator('form:has(select[name^="payment_methods"])');
    }

    private function shippingMethodsForm(): LocatorInterface
    {
        return $this->getPage()->locator('form:has(select[name^="shipping_methods"])');
    }

    private function mappingRow(LocatorInterface $form, string $name): LocatorInterface
    {
        return $form->locator(sprintf('tbody tr:has(> td:text-is("%s"))', $name));
    }

    /**
     * @return array<string, int|null> the Shipmondo id of each payment method, by code
     */
    private function paymentMethodMappings(): array
    {
        $mappings = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT code, shipmondoId FROM sylius_payment_method ORDER BY code') as $row) {
            self::assertIsString($row['code']);
            $shipmondoId = $row['shipmondoId'];
            if (null !== $shipmondoId) {
                self::assertIsNumeric($shipmondoId);
                $shipmondoId = (int) $shipmondoId;
            }

            $mappings[$row['code']] = $shipmondoId;
        }

        return $mappings;
    }

    /**
     * @return list<int>
     */
    private function allowedShipmentTemplates(string $shippingMethodCode): array
    {
        $json = $this->connection()->fetchOne('SELECT allowedShipmentTemplates FROM sylius_shipping_method WHERE code = ?', [$shippingMethodCode]);
        if (null === $json || false === $json) {
            return [];
        }

        self::assertIsString($json);
        $templates = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($templates);

        return array_values(array_map(static function (mixed $id): int {
            self::assertIsNumeric($id);

            return (int) $id;
        }, $templates));
    }
}
