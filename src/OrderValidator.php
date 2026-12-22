<?php
declare(strict_types=1);

namespace Ovs;

use Ovs\Check\CheckInterface;
use Ovs\Check\NameLengthCheck;
use Ovs\Check\PhoneCheck;
use Ovs\Check\VatIdCheck;

/**
 * Runs all checks on an order. To add a check: implement CheckInterface and add it in create().
 */
final class OrderValidator
{
    /**
     * @param list<CheckInterface> $checks
     */
    public function __construct(private readonly array $checks)
    {
    }

    public static function create(): self
    {
        return new self([
            new NameLengthCheck(Config::int('OVS_NAME_MAX_LENGTH', 50)),
            new VatIdCheck(self::intList(Config::get('OVS_AMAZON_REFERRERS', '4'))),
            new PhoneCheck(self::intList(Config::get('OVS_PHONE_SHIPPING_PROFILES', '12'))),
        ]);
    }

    /**
     * @return list<array{check: string, field: string, message: string}> empty if the order passes all checks
     */
    public function validate(Order $order): array
    {
        $issues = [];
        foreach ($this->checks as $check) {
            foreach ($check->check($order) as $issue) {
                $issues[] = ['check' => $check->name()] + $issue;
            }
        }

        return $issues;
    }

    /**
     * @return list<int>
     */
    private static function intList(string $value): array
    {
        return array_values(array_map('intval', array_filter(
            array_map('trim', explode(',', $value)),
            'ctype_digit'
        )));
    }
}
