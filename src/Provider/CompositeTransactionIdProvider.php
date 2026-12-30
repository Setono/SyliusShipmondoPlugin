<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Provider;

use Setono\CompositeCompilerPass\CompositeService;
use Sylius\Component\Payment\Model\PaymentInterface;

/**
 * @extends CompositeService<TransactionIdProviderInterface>
 */
final class CompositeTransactionIdProvider extends CompositeService implements TransactionIdProviderInterface
{
    public function getTransactionId(PaymentInterface $payment): ?string
    {
        foreach ($this->services as $service) {
            $transactionId = $service->getTransactionId($payment);
            if (null !== $transactionId) {
                return $transactionId;
            }
        }

        return null;
    }
}
