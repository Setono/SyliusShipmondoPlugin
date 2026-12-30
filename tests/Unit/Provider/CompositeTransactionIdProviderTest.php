<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Unit\Provider;

use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Setono\SyliusShipmondoPlugin\Provider\CompositeTransactionIdProvider;
use Setono\SyliusShipmondoPlugin\Provider\TransactionIdProviderInterface;
use Sylius\Component\Core\Model\Payment;

final class CompositeTransactionIdProviderTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @test
     */
    public function it_gives_no_transaction_id_without_providers(): void
    {
        self::assertNull((new CompositeTransactionIdProvider())->getTransactionId(new Payment()));
    }

    /**
     * @test
     */
    public function the_first_provider_that_gives_a_transaction_id_wins_over_the_later_ones(): void
    {
        $payment = new Payment();

        $first = $this->prophesize(TransactionIdProviderInterface::class);
        $first->getTransactionId($payment)->willReturn('222');

        $later = $this->prophesize(TransactionIdProviderInterface::class);
        $later->getTransactionId($payment)->shouldNotBeCalled();

        $provider = new CompositeTransactionIdProvider();
        $provider->add($first->reveal());
        $provider->add($later->reveal());

        self::assertSame('222', $provider->getTransactionId($payment));
    }

    /**
     * @test
     */
    public function it_asks_the_next_provider_when_one_gives_no_transaction_id(): void
    {
        $payment = new Payment();

        $otherPaymentProvider = $this->prophesize(TransactionIdProviderInterface::class);
        $otherPaymentProvider->getTransactionId($payment)->willReturn(null);

        $paymentProvider = $this->prophesize(TransactionIdProviderInterface::class);
        $paymentProvider->getTransactionId($payment)->willReturn('222');

        $provider = new CompositeTransactionIdProvider();
        $provider->add($otherPaymentProvider->reveal());
        $provider->add($paymentProvider->reveal());

        self::assertSame('222', $provider->getTransactionId($payment));
    }

    /**
     * @test
     */
    public function it_gives_no_transaction_id_when_no_provider_has_one(): void
    {
        $payment = new Payment();

        $otherPaymentProvider = $this->prophesize(TransactionIdProviderInterface::class);
        $otherPaymentProvider->getTransactionId($payment)->willReturn(null);

        $provider = new CompositeTransactionIdProvider();
        $provider->add($otherPaymentProvider->reveal());

        self::assertNull($provider->getTransactionId($payment));
    }
}
