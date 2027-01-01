<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Provider;

use Sylius\Component\Payment\Model\PaymentInterface;

/**
 * A transaction id is the payment provider's id of a payment, which every payment provider keeps in its own way, so
 * the plugin ships no implementation. A shop registers one per payment provider, and the plugin asks them in tag
 * priority order, until one gives an id
 */
interface TransactionIdProviderInterface
{
    /**
     * Returns null when the payment has no id at this payment provider, e.g. because another payment provider handled it
     */
    public function getTransactionId(PaymentInterface $payment): ?string;
}
