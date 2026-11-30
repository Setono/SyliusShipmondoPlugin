<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\EventSubscriber;

use Setono\SyliusShipmondoPlugin\Model\PaymentMethodInterface;
use Setono\SyliusShipmondoPlugin\Model\ShippingMethodInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * When an admin creates a payment method or a shipping method, an info flash reminds them to map it on the plugin's
 * Shipmondo page, unless it is mapped already. Sylius dispatches these events only from its admin's create action,
 * so a method created by fixtures, the API or the CLI gets no reminder.
 */
final readonly class RemindToMapNewMethodSubscriber implements EventSubscriberInterface
{
    public function __construct(private RequestStack $requestStack)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'sylius.payment_method.post_create' => 'remindToMapPaymentMethod',
            'sylius.shipping_method.post_create' => 'remindToMapShippingMethod',
        ];
    }

    public function remindToMapPaymentMethod(GenericEvent $event): void
    {
        $paymentMethod = $event->getSubject();
        if (!$paymentMethod instanceof PaymentMethodInterface || null !== $paymentMethod->getShipmondoId()) {
            return;
        }

        $this->remind('setono_sylius_shipmondo.payment_method_not_mapped');
    }

    public function remindToMapShippingMethod(GenericEvent $event): void
    {
        $shippingMethod = $event->getSubject();
        if (!$shippingMethod instanceof ShippingMethodInterface || [] !== $shippingMethod->getAllowedShipmentTemplates()) {
            return;
        }

        $this->remind('setono_sylius_shipmondo.shipping_method_not_mapped');
    }

    private function remind(string $message): void
    {
        try {
            $session = $this->requestStack->getSession();
        } catch (SessionNotFoundException) {
            return;
        }

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('info', $message);
        }
    }
}
