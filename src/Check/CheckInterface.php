<?php
declare(strict_types=1);

namespace Ovs\Check;

use Ovs\Order;

interface CheckInterface
{
    /**
     * Short technical name, stored with every issue.
     */
    public function name(): string;

    /**
     * @return list<array{field: string, message: string}> empty if the order passes
     */
    public function check(Order $order): array;
}
