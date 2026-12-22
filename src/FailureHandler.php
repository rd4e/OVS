<?php
declare(strict_types=1);

namespace Ovs;

/**
 * Reports a failed validation back to Plenty: sets the order to "OVS to be checked" (4.2) and adds
 * one internal comment that lists all issues. After fixing the order, the user sets it to 4.1,
 * which calls the hook again.
 */
final class FailureHandler
{
    private const STATUS_FAILED = 4.2;

    public function __construct(private readonly PlentyClient $plenty)
    {
    }

    /**
     * @param list<array{check: string, field: string, message: string}> $issues not empty
     *
     * @return float|null the status that was set, null if the status was left unchanged
     */
    public function handle(Order $order, array $issues): ?float
    {
        $newStatus = null;
        if ($order->isWaitingForOvs()) {
            // status first: if the comment fails, the retry sets the same status again without harm
            $newStatus = self::STATUS_FAILED;
            $this->plenty->setOrderStatus($order->id(), $newStatus);
            $statusText = 'Status gesetzt auf ' . Order::formatStatus($newStatus) . '.';
        } else {
            $statusText = 'Status nicht geändert (aktuell ' . Order::formatStatus($order->statusId()) . ').';
        }

        $items = '';
        foreach ($issues as $issue) {
            $items .= '<li>' . htmlspecialchars($issue['message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</li>';
        }

        $this->plenty->addOrderComment(
            $order->id(),
            '<p><strong>OVS-Prüfung fehlgeschlagen</strong></p><ul>' . $items . '</ul><p>' . $statusText . '</p>'
        );

        return $newStatus;
    }
}
