<?php

declare(strict_types=1);

namespace Setono\SyliusShipmondoPlugin\Provider;

use Doctrine\ORM\EntityRepository;
use DoctrineBatchUtils\BatchProcessing\SelectBatchIteratorAggregate;
use Psr\EventDispatcher\EventDispatcherInterface;
use Setono\SyliusShipmondoPlugin\Event\PreQualifiedUploadableOrdersQueryBuilderCreatedEvent;
use Setono\SyliusShipmondoPlugin\Model\OrderInterface;
use Sylius\Component\Core\OrderCheckoutStates;
use Sylius\Component\Core\OrderPaymentStates;
use Sylius\Component\Order\Repository\OrderRepositoryInterface;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Shipping\Model\ShipmentInterface;

final readonly class PreQualifiedUploadableOrdersProvider implements PreQualifiedUploadableOrdersProviderInterface
{
    /**
     * @param OrderRepositoryInterface&EntityRepository<OrderInterface> $orderRepository
     */
    public function __construct(
        private OrderRepositoryInterface&EntityRepository $orderRepository,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * @return \Generator<array-key, OrderInterface>
     */
    public function getOrders(): \Generator
    {
        $qb = $this->orderRepository->createQueryBuilder('o');
        $entityManager = $qb->getEntityManager();
        $orderMetadata = $entityManager->getClassMetadata($this->orderRepository->getClassName());

        // Subqueries rather than joins keep one row per order, which the batch iterator needs, and aliases of their own
        // keep them apart from the joins a listener of the event adds. This one reads the shipments, since the order's
        // shipping state can't tell whether anything has shipped: Sylius sets it to shipped for an order without any
        $notReadyShipments = $entityManager->createQueryBuilder()
            ->select('1')
            ->from($orderMetadata->getAssociationTargetClass('shipments'), 'notReadyShipment')
            ->andWhere('notReadyShipment.order = o')
            ->andWhere('notReadyShipment.state <> :readyShipmentState')
        ;

        // Sylius 1.14 leaves the payment state authorized after a payment's cancel or fail, so on top of the payment
        // state, the authorized and completed payments must cover the order's total
        $coveringPaymentsTotal = $entityManager->createQueryBuilder()
            ->select('COALESCE(SUM(coveringPayment.amount), 0)')
            ->from($orderMetadata->getAssociationTargetClass('payments'), 'coveringPayment')
            ->andWhere('coveringPayment.order = o')
            ->andWhere('coveringPayment.state IN (:coveringPaymentStates)')
        ;

        $qb
            ->andWhere('o.shipmondoState = :shipmondoState')
            ->andWhere('o.state = :state')
            ->andWhere('o.checkoutState = :checkoutState')
            ->andWhere('o.paymentState IN (:paymentStates)')
            ->andWhere($qb->expr()->not($qb->expr()->exists($notReadyShipments->getDQL())))
            ->andWhere(sprintf('o.total <= (%s)', $coveringPaymentsTotal->getDQL()))
            ->setParameter('shipmondoState', OrderInterface::SHIPMONDO_STATE_PENDING)
            ->setParameter('state', OrderInterface::STATE_NEW)
            ->setParameter('checkoutState', OrderCheckoutStates::STATE_COMPLETED)
            ->setParameter('paymentStates', [OrderPaymentStates::STATE_PAID, OrderPaymentStates::STATE_AUTHORIZED])
            ->setParameter('readyShipmentState', ShipmentInterface::STATE_READY)
            ->setParameter('coveringPaymentStates', [PaymentInterface::STATE_AUTHORIZED, PaymentInterface::STATE_COMPLETED])
        ;

        $this->eventDispatcher->dispatch(new PreQualifiedUploadableOrdersQueryBuilderCreatedEvent($qb));

        /** @var SelectBatchIteratorAggregate<array-key, OrderInterface> $iterator */
        $iterator = SelectBatchIteratorAggregate::fromQuery($qb->getQuery(), 50);

        yield from $iterator;
    }
}
