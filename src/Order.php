<?php
declare(strict_types=1);

namespace Ovs;

/**
 * Read access to a Plenty order as returned by GET /rest/orders/{id}?with[]=addresses.
 */
final class Order
{
    public const ADDRESS_BILLING = 1;
    public const ADDRESS_DELIVERY = 2;

    public const ADDRESS_OPTION_VAT_ID = 1;
    public const ADDRESS_OPTION_PHONE = 4;

    public const PROPERTY_SHIPPING_PROFILE = 2;
    public const PROPERTY_PAYMENT_METHOD = 3;
    public const PROPERTY_PAYMENT_STATUS = 4;

    /** @var array<int, array> addresses by address id */
    private array $addresses = [];

    /**
     * @param array<int, string> $countryIsoCodes Plenty country id => ISO alpha-2 code
     */
    public function __construct(private readonly array $data, private readonly array $countryIsoCodes)
    {
        foreach ($data['addresses'] ?? [] as $address) {
            if (isset($address['id'])) {
                $this->addresses[(int) $address['id']] = $address;
            }
        }
    }

    public function id(): int
    {
        return (int) ($this->data['id'] ?? 0);
    }

    public function raw(): array
    {
        return $this->data;
    }

    public function statusId(): float
    {
        return (float) ($this->data['statusId'] ?? 0);
    }

    /**
     * True if the order is in one of the statuses that call OVS (OVS_STATUS_WAITING, default 4.1 and 5).
     * OVS only changes the status of such orders.
     */
    public function isWaitingForOvs(): bool
    {
        foreach (explode(',', Config::get('OVS_STATUS_WAITING', '4.1,5')) as $status) {
            $status = trim($status);
            if (is_numeric($status) && abs($this->statusId() - (float) $status) < 0.0001) {
                return true;
            }
        }

        return false;
    }

    public static function formatStatus(float $status): string
    {
        return number_format($status, 2, '.', '');
    }

    public function property(int $typeId): ?string
    {
        foreach ($this->data['properties'] ?? [] as $property) {
            if ((int) ($property['typeId'] ?? 0) === $typeId) {
                return (string) $property['value'];
            }
        }

        return null;
    }

    /**
     * The order referrer, e.g. 1 (webshop) or 4.01 (an Amazon marketplace).
     */
    public function referrerId(): float
    {
        return (float) ($this->data['referrerId'] ?? 0);
    }

    /**
     * True if the main referrer (the part before the dot) is in the list, so 4 matches 4.01, 4.21, ...
     *
     * @param list<int> $mainReferrerIds
     */
    public function hasReferrer(array $mainReferrerIds): bool
    {
        return in_array((int) floor($this->referrerId()), $mainReferrerIds, true);
    }

    public function paymentMethodId(): ?int
    {
        $value = $this->property(self::PROPERTY_PAYMENT_METHOD);

        return $value !== null && ctype_digit($value) ? (int) $value : null;
    }

    /**
     * e.g. "unpaid", "partlyPaid", "fullyPaid", "overpaid"
     */
    public function paymentStatus(): ?string
    {
        return $this->property(self::PROPERTY_PAYMENT_STATUS);
    }

    public function shippingProfileId(): ?int
    {
        $value = $this->property(self::PROPERTY_SHIPPING_PROFILE);

        return $value !== null && ctype_digit($value) ? (int) $value : null;
    }

    public function billingAddress(): ?array
    {
        return $this->address(self::ADDRESS_BILLING);
    }

    /**
     * The delivery address, or the billing address if the order has no separate one.
     */
    public function deliveryAddress(): ?array
    {
        return $this->address(self::ADDRESS_DELIVERY) ?? $this->billingAddress();
    }

    /**
     * @return array<string, array> the distinct addresses of the order, keyed "billing" / "delivery"
     */
    public function addresses(): array
    {
        $result = [];
        $billing = $this->address(self::ADDRESS_BILLING);
        $delivery = $this->address(self::ADDRESS_DELIVERY);

        if ($billing !== null) {
            $result['billing'] = $billing;
        }
        if ($delivery !== null && ($billing === null || (int) $delivery['id'] !== (int) $billing['id'])) {
            $result['delivery'] = $delivery;
        }

        return $result;
    }

    public function address(int $relationTypeId): ?array
    {
        foreach ($this->data['addressRelations'] ?? [] as $relation) {
            if ((int) ($relation['typeId'] ?? 0) !== $relationTypeId) {
                continue;
            }

            $address = $this->addresses[(int) ($relation['addressId'] ?? 0)] ?? null;
            if ($address === null) {
                throw new \RuntimeException(sprintf(
                    'Order %d: address %d is missing in the API response (with[]=addresses not loaded?).',
                    $this->id(),
                    (int) ($relation['addressId'] ?? 0)
                ));
            }

            return $address;
        }

        return null;
    }

    public static function addressOption(array $address, int $typeId): ?string
    {
        foreach ($address['options'] ?? [] as $option) {
            if ((int) ($option['typeId'] ?? 0) === $typeId) {
                $value = trim((string) ($option['value'] ?? ''));

                return $value === '' ? null : $value;
            }
        }

        return null;
    }

    public function countryIso(array $address): ?string
    {
        return $this->countryIsoCodes[(int) ($address['countryId'] ?? 0)] ?? null;
    }
}
