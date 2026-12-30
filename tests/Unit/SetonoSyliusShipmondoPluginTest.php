<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Unit;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass;
use PHPUnit\Framework\TestCase;
use Setono\CompositeCompilerPass\CompositeCompilerPass;
use Setono\SyliusShipmondoPlugin\DataMapper\CompositeSalesOrderDataMapper;
use Setono\SyliusShipmondoPlugin\DependencyInjection\Compiler\RegisterOrderWebhookHandlersPass;
use Setono\SyliusShipmondoPlugin\Provider\CompositeTransactionIdProvider;
use Setono\SyliusShipmondoPlugin\SetonoSyliusShipmondoPlugin;
use Sylius\Bundle\ResourceBundle\SyliusResourceBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class SetonoSyliusShipmondoPluginTest extends TestCase
{
    /**
     * @test
     */
    public function it_supports_the_doctrine_orm_driver(): void
    {
        self::assertSame([SyliusResourceBundle::DRIVER_DOCTRINE_ORM], (new SetonoSyliusShipmondoPlugin())->getSupportedDrivers());
    }

    /**
     * @test
     */
    public function it_registers_the_doctrine_mapping_the_composites_and_the_webhook_handlers_compiler_passes(): void
    {
        $container = new ContainerBuilder();
        (new SetonoSyliusShipmondoPlugin())->build($container);

        $passes = $container->getCompilerPassConfig()->getBeforeOptimizationPasses();

        // registered by the parent resource bundle
        self::assertNotEmpty(array_filter($passes, static fn (object $pass): bool => $pass instanceof DoctrineOrmMappingsPass));

        self::assertCount(1, array_filter($passes, static fn (object $pass): bool => $pass instanceof RegisterOrderWebhookHandlersPass));

        $compositePasses = array_filter($passes, static fn (object $pass): bool => $pass instanceof CompositeCompilerPass);
        self::assertCount(2, $compositePasses);

        // run the composite passes against a container with the composites, a tagged data mapper and a tagged
        // transaction id provider
        $target = new ContainerBuilder();
        $target->register(CompositeSalesOrderDataMapper::class);
        $target->register(CompositeTransactionIdProvider::class);
        $target->register('mapper')->addTag('setono_sylius_shipmondo.sales_order_data_mapper');
        $target->register('transaction_id_provider')->addTag('setono_sylius_shipmondo.transaction_id_provider');

        foreach ($compositePasses as $pass) {
            $pass->process($target);
        }

        self::assertEquals(
            [['add', [new Reference('mapper')]]],
            $target->getDefinition(CompositeSalesOrderDataMapper::class)->getMethodCalls(),
        );
        self::assertEquals(
            [['add', [new Reference('transaction_id_provider')]]],
            $target->getDefinition(CompositeTransactionIdProvider::class)->getMethodCalls(),
        );
    }
}
