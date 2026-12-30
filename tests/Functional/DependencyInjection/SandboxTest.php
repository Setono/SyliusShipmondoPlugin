<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Functional\DependencyInjection;

use Setono\Shipmondo\Client\Client;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Setono\SyliusShipmondoPlugin\Functional\Support\HttpTransportStub;
use Webmozart\Assert\Assert;

/**
 * Which Shipmondo API the test application's Client calls by SHIPMONDO_SANDBOX, which the `api.sandbox` option
 * defaults to. The container reads the variable when it builds the Client, so each test sets it before it boots the
 * kernel
 */
final class SandboxTest extends KernelTestCase
{
    private const SANDBOX = 'SHIPMONDO_SANDBOX';

    /** @var array{env: mixed, server: mixed} */
    private array $sandbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sandbox = ['env' => $_ENV[self::SANDBOX] ?? null, 'server' => $_SERVER[self::SANDBOX] ?? null];
        unset($_ENV[self::SANDBOX], $_SERVER[self::SANDBOX]);
        self::assertFalse(getenv(self::SANDBOX), 'The test application\'s .env files put SHIPMONDO_SANDBOX in $_ENV and $_SERVER only');
    }

    protected function tearDown(): void
    {
        unset($_ENV[self::SANDBOX], $_SERVER[self::SANDBOX]);

        if (null !== $this->sandbox['env']) {
            $_ENV[self::SANDBOX] = $this->sandbox['env'];
        }

        if (null !== $this->sandbox['server']) {
            $_SERVER[self::SANDBOX] = $this->sandbox['server'];
        }

        parent::tearDown();
    }

    /**
     * @test
     */
    public function the_client_calls_the_production_api_when_shipmondo_sandbox_is_missing(): void
    {
        self::assertSame('app.shipmondo.com', $this->hostTheClientCalls());
    }

    /**
     * @test
     *
     * @dataProvider sandboxValues
     */
    public function the_client_calls_the_api_shipmondo_sandbox_selects(string $value, string $host): void
    {
        $_ENV[self::SANDBOX] = $_SERVER[self::SANDBOX] = $value;

        self::assertSame($host, $this->hostTheClientCalls());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sandboxValues(): iterable
    {
        yield 'empty' => ['', 'app.shipmondo.com'];
        yield 'false' => ['false', 'app.shipmondo.com'];
        yield '0' => ['0', 'app.shipmondo.com'];
        yield 'true' => ['true', 'sandbox.shipmondo.com'];
    }

    private function hostTheClientCalls(): string
    {
        self::bootKernel();

        $transport = self::getContainer()->get(HttpTransportStub::class);
        Assert::isInstanceOf($transport, HttpTransportStub::class);
        $transport->answerWith(new MockResponse('[]', ['response_headers' => ['Content-Type' => 'application/json', 'X-Total-Pages' => '1']]));

        $client = self::getContainer()->get(Client::class);
        Assert::isInstanceOf($client, Client::class);
        $client->paymentGateways()->getPage();

        $requests = $transport->requests();
        self::assertCount(1, $requests);

        return (string) parse_url($requests[0]['url'], \PHP_URL_HOST);
    }
}
