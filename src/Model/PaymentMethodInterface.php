<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Model;

use Sylius\Component\Core\Model\PaymentMethodInterface as BasePaymentMethodInterface;

interface PaymentMethodInterface extends BasePaymentMethodInterface
{
    /**
     * The id of the payment gateway this payment method is mapped to, or null when it is mapped to none
     */
    public function getShipmondoId(): ?int;

    public function setShipmondoId(?int $shipmondoId): void;
}
