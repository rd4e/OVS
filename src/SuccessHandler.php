<?php
declare(strict_types=1);

namespace Ovs;

/**
 * Releases an order that passed all checks to the following processes and adds a short
 * internal comment:
 *
 *   fully paid                => 5.01
 *   not paid, prepayment      => 3.01
 *   not paid, invoice         => 5.01
 *   not paid, anything else   => 3     (should not happen, logged as warning)
 *
 * Only "fullyPaid" counts as paid; partly paid and overpaid are treated as not paid.
 */
final class SuccessHandler
{
    private const PAYMENT_PREPAYMENT = 6000;
    private const PAYMENT_INVOICE = 2;

    private const STATUS_RELEASED = 5.01;
    private const STATUS_PREPAYMENT = 3.01;
    private const STATUS_UNPAID = 3.0;

    public function __construct(private readonly PlentyClient $plenty)
    {
    }

    /**
     * @return float|null the status that was set, null if the order was not waiting for OVS
     */
    public function handle(Order $order): ?float
    {
        // only release orders that are still waiting: never move an order that was changed meanwhile
        if (!$order->isWaitingForOvs()) {
            Log::info('Order passed, but is not waiting for OVS: status not changed.', [
                'orderId' => $order->id(),
                'status' => $order->statusId(),
            ]);
            $this->plenty->addOrderComment(
                $order->id(),
                '<p>OVS-Prüfung bestanden. Status nicht geändert (aktuell ' . Order::formatStatus($order->statusId()) . ').</p>'
            );

            return null;
        }

        $newStatus = $this->statusFor($order);
        if ($newStatus === self::STATUS_UNPAID) {
            Log::warning('Order passed, but is not paid and neither prepayment nor invoice.', [
                'orderId' => $order->id(),
                'paymentMethodId' => $order->paymentMethodId(),
                'paymentStatus' => $order->paymentStatus(),
            ]);
        }

        // status first: if the comment fails, the retry finds the order released and only comments
        $this->plenty->setOrderStatus($order->id(), $newStatus);
        $this->plenty->addOrderComment(
            $order->id(),
            '<p>OVS-Prüfung bestanden. Status gesetzt auf ' . Order::formatStatus($newStatus) . '.</p>'
        );

        return $newStatus;
    }

    public function statusFor(Order $order): float
    {
        if ($order->paymentStatus() === 'fullyPaid') {
            return self::STATUS_RELEASED;
        }

        return match ($order->paymentMethodId()) {
            self::PAYMENT_PREPAYMENT => self::STATUS_PREPAYMENT,
            self::PAYMENT_INVOICE => self::STATUS_RELEASED,
            default => self::STATUS_UNPAID,
        };
    }
}
