<?php

declare(strict_types=1);

namespace Tests\Setono\SyliusShipmondoPlugin\Functional\Support;

use Setono\SyliusShipmondoPlugin\Provider\TransactionIdProviderInterface;
use Sylius\Component\Payment\Model\PaymentInterface;

/**
 * A shop's transaction id provider, registered in the test environment only with `autoconfigure: true`, as a shop
 * registers its own. It reads the payment provider's id of the payment from the payment's details, where a payment
 * provider's gateway writes it. The baseline's payments have no such detail, so the other tests upload what a shop
 * without a provider does
 */
final class PaymentDetailsTransactionIdProvider implements TransactionIdProviderInterface
{
    public const DETAIL = 'transaction_id';

    public function getTransactionId(PaymentInterface $payment): ?string
    {
        $transactionId = $payment->getDetails()[self::DETAIL] ?? null;

        return is_int($transactionId) ? (string) $transactionId : null;
    }
}
