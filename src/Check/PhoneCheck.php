<?php
declare(strict_types=1);

namespace Ovs\Check;

use Ovs\Order;

/**
 * Orders shipped by freight forwarder (Spedition) need a valid phone number in the delivery
 * address, so the forwarder can arrange the delivery.
 */
final class PhoneCheck implements CheckInterface
{
    /**
     * @param list<int> $shippingProfileIds shipping profiles that need a phone number
     */
    public function __construct(private readonly array $shippingProfileIds)
    {
    }

    public function name(): string
    {
        return 'phone';
    }

    public function check(Order $order): array
    {
        if (!in_array($order->shippingProfileId(), $this->shippingProfileIds, true)) {
            return [];
        }

        $address = $order->deliveryAddress();
        $phone = $address === null ? null : Order::addressOption($address, Order::ADDRESS_OPTION_PHONE);

        if ($phone === null) {
            return [[
                'field' => 'delivery.phone',
                'message' => 'Speditionsversand ohne Telefonnummer in der Lieferadresse.',
            ]];
        }

        if (!self::isValid($phone)) {
            return [[
                'field' => 'delivery.phone',
                'message' => sprintf('Telefonnummer "%s" der Lieferadresse ist ungültig.', $phone),
            ]];
        }

        return [];
    }

    /**
     * Plausibility check: only digits and the usual separators, optional "+" or "00" in front,
     * 6 to 15 digits (E.164 maximum), not a single repeated digit like 000000.
     */
    public static function isValid(string $phone): bool
    {
        $phone = trim($phone);
        if (!preg_match('/^\+?[\d\s\/\-().]+$/', $phone)) {
            return false;
        }

        $digits = (string) preg_replace('/\D/', '', $phone);
        if (str_starts_with($phone, '+') === false && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        $length = strlen($digits);
        if ($length < 6 || $length > 15) {
            return false;
        }

        return !preg_match('/^(\d)\1+$/', $digits);
    }
}
