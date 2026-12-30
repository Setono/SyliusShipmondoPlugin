<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Provider;

use Sylius\Component\Payment\Model\PaymentInterface;

/**
 * Gives the transaction id of a payment: the payment provider's id of it. Every payment provider keeps that id in its
 * own way, so the plugin ships no implementation. A shop registers one per payment provider, and the plugin asks them
 * in tag priority order, until one gives an id
 */
interface TransactionIdProviderInterface
{
    /**
     * Returns null when the payment has no id at this payment provider, e.g. because another payment provider handled it
     */
    public function getTransactionId(PaymentInterface $payment): ?string;
}
