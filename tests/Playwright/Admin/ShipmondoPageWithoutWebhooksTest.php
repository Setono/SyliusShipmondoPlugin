<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Playwright\Admin;

use function Playwright\Testing\expect;
use Tests\Setono\SyliusShipmondoPlugin\Functional\Support\ShopFixtures;
use Tests\Setono\SyliusShipmondoPlugin\Playwright\BrowserTestCase;
use Tests\Setono\SyliusShipmondoPlugin\Support\BootsWithWebhooksDisabled;

/**
 * The admin Shipmondo page of a shop that disables the webhooks (`setono_sylius_shipmondo.webhooks.enabled: false`), as
 * a shop without Shipmondo Pro does
 */
final class ShipmondoPageWithoutWebhooksTest extends BrowserTestCase
{
    use BootsWithWebhooksDisabled;

    private const QUICKPAY_ID = 4921;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logInAsAdministrator();
    }

    /**
     * @test
     */
    public function the_payment_methods_take_the_place_of_the_webhooks_and_are_mapped_as_before(): void
    {
        $this->respondWithList('payment_gateways');
        $this->respondWithList('shipment_templates');
        $page = $this->visit('/admin/shipmondo');

        expect($page->getByRole('heading', ['name' => 'Webhooks']))->toHaveCount(0);
        expect($page->getByRole('button', ['name' => 'Register webhooks']))->toHaveCount(0);
        $paymentMethods = $page->locator('.ui.segment:has-text("Map payment methods")');
        // as wide as the shipping methods below them
        self::assertSame(
            $page->locator('.ui.segment:has-text("Map shipping methods")')->boundingBox()['width'] ?? null,
            $paymentMethods->boundingBox()['width'] ?? null,
        );

        $form = $page->locator('form:has(select[name^="payment_methods"])');
        self::pickDropdownOption($form->locator('tbody tr:has(> td:text-is("Bank transfer")) .ui.dropdown'), 'QuickPay');
        $this->clickAndFollowRedirects($form->getByRole('button', ['name' => 'Save changes']));

        expect($this->flash('error'))->toHaveCount(0);
        $shipmondoId = $this->connection()->fetchOne('SELECT shipmondoId FROM sylius_payment_method WHERE code = ?', [ShopFixtures::PAYMENT_METHOD_CODE]);
        self::assertIsNumeric($shipmondoId);
        self::assertSame(self::QUICKPAY_ID, (int) $shipmondoId);
    }
}
