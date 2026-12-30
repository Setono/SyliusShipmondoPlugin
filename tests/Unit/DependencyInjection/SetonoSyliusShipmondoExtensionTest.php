<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Unit\DependencyInjection;

use Matthias\SymfonyDependencyInjectionTest\PhpUnit\AbstractExtensionTestCase;
use Setono\Shipmondo\Client\Client;
use Setono\Shipmondo\Webhook\WebhookParser as SdkWebhookParser;
use Setono\SyliusShipmondoPlugin\Canceller\OrderCanceller;
use Setono\SyliusShipmondoPlugin\Canceller\OrderCancellerInterface;
use Setono\SyliusShipmondoPlugin\Command\RegisterWebhooksCommand;
use Setono\SyliusShipmondoPlugin\Controller\Admin\ShipmondoController;
use Setono\SyliusShipmondoPlugin\Controller\DebugWebhookController;
use Setono\SyliusShipmondoPlugin\Controller\Shop\GetPickupPointsAction;
use Setono\SyliusShipmondoPlugin\DataMapper\CompositeSalesOrderDataMapper;
use Setono\SyliusShipmondoPlugin\DataMapper\SalesOrderDataMapperInterface;
use Setono\SyliusShipmondoPlugin\DependencyInjection\Compiler\RegisterOrderWebhookHandlersPass;
use Setono\SyliusShipmondoPlugin\DependencyInjection\SetonoSyliusShipmondoExtension;
use Setono\SyliusShipmondoPlugin\Doctrine\Type\PickupPointType;
use Setono\SyliusShipmondoPlugin\Doctrine\Type\RecordedShipmondoFailureType;
use Setono\SyliusShipmondoPlugin\EventListener\OrderCancellationListener;
use Setono\SyliusShipmondoPlugin\HttpClient\ShipmondoHttpClient;
use Setono\SyliusShipmondoPlugin\Linker\OrderLinker;
use Setono\SyliusShipmondoPlugin\Linker\OrderLinkerInterface;
use Setono\SyliusShipmondoPlugin\Message\Middleware\AbsorbDeleteOrderFailureMiddleware;
use Setono\SyliusShipmondoPlugin\Model\RegisteredWebhooks;
use Setono\SyliusShipmondoPlugin\Provider\CompositeTransactionIdProvider;
use Setono\SyliusShipmondoPlugin\Provider\OrderIdProvider;
use Setono\SyliusShipmondoPlugin\Provider\OrderIdProviderInterface;
use Setono\SyliusShipmondoPlugin\Provider\PreQualifiedUploadableOrdersProvider;
use Setono\SyliusShipmondoPlugin\Provider\PreQualifiedUploadableOrdersProviderInterface;
use Setono\SyliusShipmondoPlugin\Provider\SetupProvider;
use Setono\SyliusShipmondoPlugin\Provider\SetupProviderInterface;
use Setono\SyliusShipmondoPlugin\Provider\TransactionIdProviderInterface;
use Setono\SyliusShipmondoPlugin\Provider\UnlinkedOrdersProvider;
use Setono\SyliusShipmondoPlugin\Provider\UnlinkedOrdersProviderInterface;
use Setono\SyliusShipmondoPlugin\Registrar\WebhookRegistrar;
use Setono\SyliusShipmondoPlugin\Registrar\WebhookRegistrarInterface;
use Setono\SyliusShipmondoPlugin\Uploader\OrderUploader;
use Setono\SyliusShipmondoPlugin\Uploader\OrderUploaderInterface;
use Setono\SyliusShipmondoPlugin\Webhook\Handler\OrderWebhookHandlerInterface;
use Setono\SyliusShipmondoPlugin\Webhook\Handler\OrderWebhookHandlers;
use Setono\SyliusShipmondoPlugin\Webhook\Handler\SalesOrderDeletedHandler;
use Setono\SyliusShipmondoPlugin\Webhook\Handler\SalesOrderPaymentHandler;
use Setono\SyliusShipmondoPlugin\Webhook\Handler\SalesOrderShippedHandler;
use Setono\SyliusShipmondoPlugin\Webhook\OrderResolver;
use Setono\SyliusShipmondoPlugin\Webhook\OrderResolverInterface;
use Setono\SyliusShipmondoPlugin\Webhook\WebhookConsumer;
use Setono\SyliusShipmondoPlugin\Webhook\WebhookParser;
use Setono\SyliusShipmondoPlugin\Workflow\OrderWorkflow;
use Sylius\Component\Core\Checker\OrderShippingMethodSelectionRequirementChecker;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;
use Tests\Setono\SyliusShipmondoPlugin\Unit\ScriptedHttpClient;

/**
 * See examples of tests and configuration options here: https://github.com/SymfonyTest/SymfonyDependencyInjectionTest
 */
final class SetonoSyliusShipmondoExtensionTest extends AbstractExtensionTestCase
{
    /**
     * What receives the webhooks or registers them, and the debug webhook page
     */
    private const WEBHOOK_SERVICES = [
        SdkWebhookParser::class,
        WebhookParser::class,
        WebhookConsumer::class,
        WebhookRegistrar::class,
        RegisterWebhooksCommand::class,
        DebugWebhookController::class,
    ];

    protected function getContainerExtensions(): array
    {
        return [
            new SetonoSyliusShipmondoExtension(),
        ];
    }

    /**
     * @test
     */
    public function after_loading_the_correct_parameter_has_been_set(): void
    {
        $this->load();

        $this->assertContainerBuilderHasParameter('setono_sylius_shipmondo.api.username', '%env(SHIPMONDO_USERNAME)%');
        $this->assertContainerBuilderHasParameter('setono_sylius_shipmondo.api.key', '%env(SHIPMONDO_KEY)%');
        $this->assertContainerBuilderHasParameter('setono_sylius_shipmondo.api.sandbox', '%env(bool:default::SHIPMONDO_SANDBOX)%');
        $this->assertContainerBuilderHasParameter('setono_sylius_shipmondo.webhooks.key', '%env(SHIPMONDO_WEBHOOKS_KEY)%');
        $this->assertContainerBuilderHasParameter('setono_sylius_shipmondo.webhooks.name_prefix', 'Setono Sylius Shipmondo Plugin');
        $this->assertContainerBuilderHasParameter('setono_sylius_shipmondo.order_id_prefix', '');
    }

    /**
     * @test
     */
    public function the_order_id_provider_puts_the_configured_order_id_prefix_before_the_order_number(): void
    {
        $this->load(['order_id_prefix' => 'WEB-']);

        $this->assertContainerBuilderHasParameter('setono_sylius_shipmondo.order_id_prefix', 'WEB-');
        $this->assertContainerBuilderHasServiceDefinitionWithArgument(OrderIdProvider::class, 0, '%setono_sylius_shipmondo.order_id_prefix%');
    }

    /**
     * e.g. `order_id_prefix: ~`, which would otherwise make creating the order id provider fail
     *
     * @test
     */
    public function an_order_id_prefix_of_null_is_no_prefix(): void
    {
        $this->load(['order_id_prefix' => null]);

        // the parameter assertion compares loosely, and null equals ''
        self::assertSame('', $this->container->getParameter('setono_sylius_shipmondo.order_id_prefix'));
    }

    /**
     * @test
     */
    public function the_shipmondo_client_uses_the_sandbox_option_that_a_shop_sets_over_the_environment_variable(): void
    {
        $this->load(['api' => ['sandbox' => true]]);

        // the parameter assertion compares loosely, and true equals the environment variable's placeholder
        self::assertTrue($this->container->getParameter('setono_sylius_shipmondo.api.sandbox'));
        $this->assertContainerBuilderHasServiceDefinitionWithArgument(Client::class, 2, '%setono_sylius_shipmondo.api.sandbox%');
    }

    /**
     * @test
     */
    public function it_registers_the_resources_and_loads_the_services(): void
    {
        $this->load();

        $this->assertContainerBuilderHasParameter('setono_sylius_shipmondo.model.registered_webhooks.class', RegisteredWebhooks::class);
        $this->assertContainerBuilderHasService(WebhookParser::class);
    }

    /**
     * @test
     */
    public function it_names_every_service_it_defines_after_its_class(): void
    {
        $this->load();

        // gives a service without a class the class its id names, as when the container is compiled
        (new ResolveClassPass())->process($this->container);

        // the services Sylius registers for the plugin's resource follow Sylius's naming
        $resourceServices = [
            'setono_sylius_shipmondo.controller.registered_webhooks',
            'setono_sylius_shipmondo.factory.registered_webhooks',
            'setono_sylius_shipmondo.repository.registered_webhooks',
        ];

        $misnamed = [];
        foreach ($this->container->getDefinitions() as $id => $definition) {
            // the container itself, and anonymous services, which have no id of their own
            if ($definition->isSynthetic() || str_starts_with($id, '.') || in_array($id, $resourceServices, true)) {
                continue;
            }

            if ($id !== $definition->getClass()) {
                $misnamed[$id] = $definition->getClass();
            }
        }

        self::assertSame([], $misnamed);
    }

    /**
     * @test
     */
    public function it_aliases_the_interfaces_of_its_services_to_them(): void
    {
        $this->load();

        $aliases = [
            OrderCancellerInterface::class => OrderCanceller::class,
            SalesOrderDataMapperInterface::class => CompositeSalesOrderDataMapper::class,
            PreQualifiedUploadableOrdersProviderInterface::class => PreQualifiedUploadableOrdersProvider::class,
            UnlinkedOrdersProviderInterface::class => UnlinkedOrdersProvider::class,
            OrderIdProviderInterface::class => OrderIdProvider::class,
            SetupProviderInterface::class => SetupProvider::class,
            TransactionIdProviderInterface::class => CompositeTransactionIdProvider::class,
            WebhookRegistrarInterface::class => WebhookRegistrar::class,
            OrderUploaderInterface::class => OrderUploader::class,
            OrderLinkerInterface::class => OrderLinker::class,
            OrderResolverInterface::class => OrderResolver::class,
        ];

        foreach ($aliases as $interface => $implementation) {
            $this->assertContainerBuilderHasAlias($interface, $implementation);
            self::assertFalse($this->container->getAlias($interface)->isPublic(), sprintf('"%s" is private', $interface));
        }
    }

    /**
     * @test
     *
     * @dataProvider webhooksEnabledConfigs
     *
     * @param array<string, mixed> $config
     */
    public function it_registers_the_webhooks_unless_they_are_disabled(array $config): void
    {
        $this->load($config);

        // the parameter assertion compares loosely
        self::assertTrue($this->container->getParameter('setono_sylius_shipmondo.webhooks.enabled'));
        $this->assertContainerBuilderHasParameter('setono_sylius_shipmondo.webhooks.key', '%env(SHIPMONDO_WEBHOOKS_KEY)%');
        $this->assertContainerBuilderHasParameter('setono_sylius_shipmondo.webhooks.name_prefix', 'Setono Sylius Shipmondo Plugin');
        foreach (self::WEBHOOK_SERVICES as $id) {
            $this->assertContainerBuilderHasService($id);
        }
        $this->assertContainerBuilderHasAlias(WebhookRegistrarInterface::class, WebhookRegistrar::class);
        $this->assertContainerBuilderHasServiceDefinitionWithArgument(ShipmondoController::class, 1, new Reference(WebhookRegistrarInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function webhooksEnabledConfigs(): iterable
    {
        yield 'no webhooks configuration' => [[]];
        yield 'webhooks: true' => [['webhooks' => true]];
        yield 'webhooks: ~' => [['webhooks' => null]];
        yield 'webhooks.enabled: true' => [['webhooks' => ['enabled' => true]]];
    }

    /**
     * A shop without Shipmondo Pro receives no webhooks and can't register any, so it needs no webhooks key either
     *
     * @test
     *
     * @dataProvider webhooksDisabledConfigs
     *
     * @param array<string, mixed> $config
     */
    public function it_registers_nothing_that_receives_or_registers_webhooks_when_they_are_disabled(array $config): void
    {
        $this->load($config);

        self::assertFalse($this->container->getParameter('setono_sylius_shipmondo.webhooks.enabled'));
        self::assertFalse($this->container->hasParameter('setono_sylius_shipmondo.webhooks.key'));
        self::assertFalse($this->container->hasParameter('setono_sylius_shipmondo.webhooks.name_prefix'));
        foreach (self::WEBHOOK_SERVICES as $id) {
            self::assertFalse($this->container->has($id), sprintf('"%s" is registered', $id));
        }
        self::assertFalse($this->container->has(WebhookRegistrarInterface::class));
        // the admin Shipmondo page still is, without the registrar
        $this->assertContainerBuilderHasServiceDefinitionWithArgument(ShipmondoController::class, 1, new Reference(WebhookRegistrarInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE));
    }

    /**
     * A catch-up run hands the webhook handlers the sales orders it reads, and a shop without webhooks is the one that
     * needs it. Nothing else uses them yet while the webhooks are disabled, so a compiled container drops them, and
     * this checks what the extension and the plugin's compiler pass register
     *
     * @test
     *
     * @dataProvider webhooksDisabledConfigs
     *
     * @param array<string, mixed> $config
     */
    public function it_keeps_the_webhook_handlers_when_the_webhooks_are_disabled(array $config): void
    {
        $this->load($config);

        (new ResolveClassPass())->process($this->container);
        (new RegisterOrderWebhookHandlersPass())->process($this->container);

        $this->assertContainerBuilderHasAlias(OrderResolverInterface::class, OrderResolver::class);
        self::assertTrue($this->container->getAutoconfiguredInstanceof()[OrderWebhookHandlerInterface::class]->hasTag('setono_sylius_shipmondo.order_webhook_handler'));
        $this->assertContainerBuilderHasServiceDefinitionWithArgument(OrderWebhookHandlers::class, 0, [
            'create_shipment' => new IteratorArgument([new Reference(SalesOrderShippedHandler::class)]),
            'status_update' => new IteratorArgument([new Reference(SalesOrderShippedHandler::class)]),
            'delete' => new IteratorArgument([new Reference(SalesOrderDeletedHandler::class)]),
            'payment_captured' => new IteratorArgument([new Reference(SalesOrderPaymentHandler::class)]),
            'payment_voided' => new IteratorArgument([new Reference(SalesOrderPaymentHandler::class)]),
        ]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function webhooksDisabledConfigs(): iterable
    {
        yield 'webhooks: false' => [['webhooks' => false]];
        yield 'webhooks.enabled: false' => [['webhooks' => ['enabled' => false]]];
    }

    /**
     * @test
     */
    public function the_shipmondo_client_sends_its_requests_through_the_plugins_two_http_clients(): void
    {
        $this->load();

        $this->assertContainerBuilderHasServiceDefinitionWithArgument(Client::class, 3, new Reference(ShipmondoHttpClient::class));
        $this->assertContainerBuilderHasServiceDefinitionWithArgument(ShipmondoHttpClient::class, 0, new Reference('psr18.setono_sylius_shipmondo.http_client'));
        $this->assertContainerBuilderHasServiceDefinitionWithArgument(ShipmondoHttpClient::class, 1, new Reference('psr18.setono_sylius_shipmondo.pickup_points_http_client'));
    }

    /**
     * @test
     */
    public function the_shops_pickup_point_search_uses_the_shipmondo_client(): void
    {
        $this->load();

        $this->assertContainerBuilderHasServiceDefinitionWithArgument(GetPickupPointsAction::class, 2, new Reference(Client::class));
    }

    /**
     * @test
     */
    public function a_shops_decorator_of_the_shipmondo_client_reaches_the_setup_provider(): void
    {
        $this->load();

        // what the Shipmondo client is built from, which the framework and the environment give an application
        $this->container->set('psr18.setono_sylius_shipmondo.http_client', (new ScriptedHttpClient())->respond(200, []));
        $this->container->set('psr18.setono_sylius_shipmondo.pickup_points_http_client', new ScriptedHttpClient());
        $this->setParameter('setono_sylius_shipmondo.api.username', 'username');
        $this->setParameter('setono_sylius_shipmondo.api.key', 'key');
        $this->setParameter('setono_sylius_shipmondo.api.sandbox', true);
        // and the Sylius service the plugin decorates, which Sylius gives an application
        $this->registerService('sylius.checker.order_shipping_method_selection_requirement', OrderShippingMethodSelectionRequirementChecker::class);

        $this->registerService(ClientDecoratorSpy::class, ClientDecoratorSpy::class)
            ->setDecoratedService(Client::class)
            ->setArguments([new Reference('.inner')]);

        // as when the container is compiled
        (new ResolveClassPass())->process($this->container);
        (new DecoratorServicePass())->process($this->container);

        $setupProvider = $this->container->get(SetupProviderInterface::class);
        self::assertInstanceOf(SetupProviderInterface::class, $setupProvider);
        self::assertSame([], $setupProvider->paymentGateways());

        $decorator = $this->container->get(Client::class);
        self::assertInstanceOf(ClientDecoratorSpy::class, $decorator);
        self::assertSame(['paymentGateways'], $decorator->calls());
    }

    /**
     * @test
     */
    public function it_autoconfigures_data_mappers_webhook_handlers_and_transaction_id_providers(): void
    {
        $this->load();

        $autoconfigured = $this->container->getAutoconfiguredInstanceof();

        self::assertTrue($autoconfigured[SalesOrderDataMapperInterface::class]->hasTag('setono_sylius_shipmondo.sales_order_data_mapper'));
        self::assertTrue($autoconfigured[OrderWebhookHandlerInterface::class]->hasTag('setono_sylius_shipmondo.order_webhook_handler'));
        self::assertTrue($autoconfigured[TransactionIdProviderInterface::class]->hasTag('setono_sylius_shipmondo.transaction_id_provider'));
    }

    /**
     * @test
     */
    public function it_prepends_the_framework_sylius_grid_and_sylius_ui_configuration(): void
    {
        (new SetonoSyliusShipmondoExtension())->prepend($this->container);

        $javascripts = static fn (string $template): array => [
            'blocks' => [
                'javascripts' => [
                    'template' => $template,
                ],
            ],
        ];

        self::assertSame([[
            'messenger' => [
                'buses' => [
                    'setono_sylius_shipmondo.command_bus' => [
                        'middleware' => [
                            'doctrine_transaction',
                            AbsorbDeleteOrderFailureMiddleware::class,
                        ],
                    ],
                ],
            ],
            'webhook' => [
                'routing' => [
                    'shipmondo' => [
                        'service' => WebhookParser::class,
                    ],
                ],
            ],
            'workflows' => OrderWorkflow::getConfig(),
            'http_client' => [
                'scoped_clients' => [
                    'setono_sylius_shipmondo.http_client' => [
                        'scope' => 'https://(app|sandbox)\.shipmondo\.com/',
                        'timeout' => 10,
                        'max_duration' => 30,
                        'retry_failed' => false,
                    ],
                    'setono_sylius_shipmondo.pickup_points_http_client' => [
                        'scope' => 'https://(app|sandbox)\.shipmondo\.com/',
                        'timeout' => 5,
                        'max_duration' => 10,
                        'retry_failed' => false,
                    ],
                ],
            ],
        ]], $this->container->getExtensionConfig('framework'));

        self::assertSame([[
            'templates' => [
                'bulk_action' => [
                    'setono_sylius_shipmondo_retry_upload' => '@SetonoSyliusShipmondoPlugin/admin/order/grid/bulk_action/retry_upload.html.twig',
                ],
            ],
        ]], $this->container->getExtensionConfig('sylius_grid'));

        self::assertSame([[
            'events' => [
                'sylius.admin.order.show.sidebar' => [
                    'blocks' => [
                        'setono_sylius_shipmondo' => [
                            'template' => '@SetonoSyliusShipmondoPlugin/admin/order/show/_shipmondo.html.twig',
                            'priority' => 32,
                        ],
                    ],
                ],
                'sylius.admin.shipping_method.update.javascripts' => $javascripts('@SetonoSyliusShipmondoPlugin/admin/shipping_method/form/_javascripts.html.twig'),
                'sylius.admin.shipping_method.create.javascripts' => $javascripts('@SetonoSyliusShipmondoPlugin/admin/shipping_method/form/_javascripts.html.twig'),
                'sylius.shop.layout.javascripts' => $javascripts('@SetonoSyliusShipmondoPlugin/shop/_javascripts.html.twig'),
            ],
        ]], $this->container->getExtensionConfig('sylius_ui'));
    }

    /**
     * Symfony's webhook controller then answers 404 at /webhook/shipmondo, as for any type it has no parser for
     *
     * @test
     *
     * @dataProvider webhooksDisabledConfigs
     *
     * @param array<string, mixed> $config
     */
    public function it_prepends_no_webhook_routing_when_the_webhooks_are_disabled(array $config): void
    {
        $this->container->loadFromExtension('setono_sylius_shipmondo', $config);

        (new SetonoSyliusShipmondoExtension())->prepend($this->container);

        $framework = $this->container->getExtensionConfig('framework');
        self::assertCount(1, $framework);
        self::assertIsArray($framework[0]);
        self::assertSame(['messenger', 'workflows', 'http_client'], array_keys($framework[0]));
    }

    /**
     * e.g. a shop that disables the webhooks in config/packages and enables them again in one environment's folder
     *
     * @test
     */
    public function the_webhook_routing_follows_the_merged_configuration(): void
    {
        $this->container->loadFromExtension('setono_sylius_shipmondo', ['webhooks' => false]);
        $this->container->loadFromExtension('setono_sylius_shipmondo', ['webhooks' => ['enabled' => true]]);

        (new SetonoSyliusShipmondoExtension())->prepend($this->container);

        $framework = $this->container->getExtensionConfig('framework');
        self::assertIsArray($framework[0]);
        self::assertSame(['messenger', 'webhook', 'workflows', 'http_client'], array_keys($framework[0]));
    }

    /**
     * @test
     */
    public function it_hooks_order_cancellation_into_winzou_when_it_is_installed(): void
    {
        $this->registerEmptyExtension('winzou_state_machine');

        (new SetonoSyliusShipmondoExtension())->prepend($this->container);

        self::assertSame([[
            'sylius_order' => [
                'callbacks' => [
                    'after' => [
                        'setono_sylius_shipmondo_delete_sales_order' => [
                            'on' => ['cancel'],
                            'do' => ['@' . OrderCancellationListener::class, '__invoke'],
                            'args' => ['object'],
                        ],
                    ],
                ],
            ],
        ]], $this->container->getExtensionConfig('winzou_state_machine'));
    }

    /**
     * @test
     */
    public function it_does_not_hook_winzou_when_it_is_not_installed(): void
    {
        (new SetonoSyliusShipmondoExtension())->prepend($this->container);

        self::assertSame([], $this->container->getExtensionConfig('winzou_state_machine'));
    }

    /**
     * @test
     */
    public function it_registers_the_plugins_types_with_doctrine_when_it_is_installed(): void
    {
        $this->registerEmptyExtension('doctrine');

        (new SetonoSyliusShipmondoExtension())->prepend($this->container);

        self::assertSame([[
            'dbal' => [
                'types' => [
                    'setono_sylius_shipmondo_pickup_point' => PickupPointType::class,
                    'setono_sylius_shipmondo_recorded_shipmondo_failure' => RecordedShipmondoFailureType::class,
                ],
            ],
        ]], $this->container->getExtensionConfig('doctrine'));
    }

    /**
     * @test
     */
    public function it_does_not_configure_doctrine_when_it_is_not_installed(): void
    {
        (new SetonoSyliusShipmondoExtension())->prepend($this->container);

        self::assertSame([], $this->container->getExtensionConfig('doctrine'));
    }

    private function registerEmptyExtension(string $alias): void
    {
        $this->container->registerExtension(new class($alias) extends Extension {
            public function __construct(private readonly string $alias)
            {
            }

            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getAlias(): string
            {
                return $this->alias;
            }
        });
    }
}
