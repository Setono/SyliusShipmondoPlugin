<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Webhook\Handler;

use Setono\Shipmondo\Enum\WebhookAction;
use Setono\SyliusShipmondoPlugin\Model\OrderInterface;
use Setono\SyliusShipmondoPlugin\Webhook\RemoteEvent;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\OrderPaymentTransitions;
use Sylius\Component\Order\OrderTransitions;
use Sylius\Component\Payment\PaymentTransitions;

/**
 * Applies Shipmondo's payment webhooks to the Sylius order. Orders are uploaded while either `paid` or `authorized`, so
 * Shipmondo may capture an authorized payment later, or void its authorization:
 *
 * - `orders/payment_captured` completes the Sylius payment(s), so the order's payment state becomes `paid`
 * - `orders/payment_voided` cancels the Sylius order, since no payment is left to take (docs/adr/0005). Sylius'
 *   cancellation settles its payments, shipments and stock, and the plugin's deletes the sales order in Shipmondo
 *   ({@see \Setono\SyliusShipmondoPlugin\EventListener\OrderCancellationListener}). Every void counts as a full one,
 *   but `sylius_order` `cancel` would cancel a paid order too, so the order is cancelled only while its payment state
 *   can be cancelled, i.e. nothing of it was captured
 *
 * Every transition is `can()`-guarded, so a webhook for an order that is already paid or cancelled changes nothing.
 */
final readonly class SalesOrderPaymentHandler implements OrderWebhookHandlerInterface
{
    public function __construct(private StateMachineInterface $stateMachine)
    {
    }

    public static function getSubscribedActions(): array
    {
        return [WebhookAction::PaymentCaptured, WebhookAction::PaymentVoided];
    }

    public function handle(OrderInterface $order, RemoteEvent $webhook): void
    {
        if (WebhookAction::PaymentCaptured === $webhook->getAction()) {
            $this->capture($order);

            return;
        }

        $this->void($order);
    }

    private function capture(OrderInterface $order): void
    {
        foreach ($order->getPayments() as $payment) {
            if ($this->stateMachine->can($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_COMPLETE)) {
                $this->stateMachine->apply($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_COMPLETE);
            }
        }
    }

    private function void(OrderInterface $order): void
    {
        if ($this->stateMachine->can($order, OrderPaymentTransitions::GRAPH, OrderPaymentTransitions::TRANSITION_CANCEL) &&
            $this->stateMachine->can($order, OrderTransitions::GRAPH, OrderTransitions::TRANSITION_CANCEL)) {
            $this->stateMachine->apply($order, OrderTransitions::GRAPH, OrderTransitions::TRANSITION_CANCEL);
        }
    }
}
