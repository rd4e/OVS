<?php
declare(strict_types=1);

namespace Ovs\Check;

use Ovs\Order;

/**
 * If the address with the VAT ID (USt-IdNr.) is in an EU country other than Germany, the VAT ID
 * must have the format of that country, including its country prefix.
 *
 * The VAT ID is taken from the delivery address. If that has none, the billing address is used,
 * except for Amazon orders: Amazon sends Luxembourg as billing address for all orders.
 * Only the format is checked, not whether the number exists (that would be a VIES check).
 */
final class VatIdCheck implements CheckInterface
{
    /** Formats without prefix, as published for VIES. Key: VAT prefix (Greece uses EL). */
    private const FORMATS = [
        'AT' => 'U\d{8}',
        'BE' => '[01]\d{9}',
        'BG' => '\d{9,10}',
        'CY' => '\d{8}[A-Z]',
        'CZ' => '\d{8,10}',
        'DE' => '\d{9}',
        'DK' => '\d{8}',
        'EE' => '\d{9}',
        'EL' => '\d{9}',
        'ES' => '[A-Z0-9]\d{7}[A-Z0-9]',
        'FI' => '\d{8}',
        'FR' => '[A-HJ-NP-Z0-9]{2}\d{9}',
        'HR' => '\d{11}',
        'HU' => '\d{8}',
        'IE' => '\d{7}[A-WY][A-I]?|\d[A-Z+*]\d{5}[A-W]',
        'IT' => '\d{11}',
        'LT' => '\d{9}|\d{12}',
        'LU' => '\d{8}',
        'LV' => '\d{11}',
        'MT' => '\d{8}',
        'NL' => '\d{9}B\d{2}',
        'PL' => '\d{10}',
        'PT' => '\d{9}',
        'RO' => '[1-9]\d{1,9}',
        'SE' => '\d{10}01',
        'SI' => '\d{8}',
        'SK' => '\d{10}',
    ];

    private const HOME_COUNTRY = 'DE';

    /**
     * @param list<int> $amazonReferrerIds main referrer ids of Amazon orders (4 matches 4.01, 4.21, ...)
     */
    public function __construct(private readonly array $amazonReferrerIds = [4])
    {
    }

    public function name(): string
    {
        return 'vat_id';
    }

    public function check(Order $order): array
    {
        [$type, $address, $vatId] = $this->findVatId($order) ?? [null, null, null];
        if ($address === null) {
            return [];
        }

        $addressLabel = $type === 'billing' ? 'Rechnungsadresse' : 'Lieferadresse';

        $country = $order->countryIso($address);
        if ($country === null) {
            return [[
                'field' => $type . '.countryId',
                'message' => sprintf('Land der %s (ID %d) ist unbekannt, USt-IdNr. nicht geprüft.', $addressLabel, (int) ($address['countryId'] ?? 0)),
            ]];
        }

        $prefix = self::vatPrefix($country);
        if ($country === self::HOME_COUNTRY || !isset(self::FORMATS[$prefix])) {
            return [];
        }

        $normalized = self::normalize($vatId);
        $issue = static fn (string $message): array => [['field' => $type . '.vatId', 'message' => $message]];

        if (!preg_match('/^[A-Z]{2}/', $normalized)) {
            return $issue(sprintf('USt-IdNr. "%s" hat kein Länderkürzel, erwartet wird %s.', $vatId, $prefix));
        }

        $givenPrefix = substr($normalized, 0, 2);
        if ($givenPrefix !== $prefix && $givenPrefix === $country) {
            return $issue(sprintf('USt-IdNr. "%s" muss mit %s statt %s beginnen.', $vatId, $prefix, $givenPrefix));
        }

        if ($givenPrefix !== $prefix) {
            return $issue(sprintf('USt-IdNr. "%s" beginnt mit %s, die %s liegt aber in %s (erwartet %s).', $vatId, $givenPrefix, $addressLabel, $country, $prefix));
        }

        if (!preg_match('/^(?:' . self::FORMATS[$prefix] . ')$/', substr($normalized, 2))) {
            return $issue(sprintf('USt-IdNr. "%s" hat nicht das Format für %s.', $vatId, $country));
        }

        return [];
    }

    /**
     * The address that carries the VAT ID: the delivery address, otherwise the billing address
     * (not for Amazon orders).
     *
     * @return array{0: string, 1: array, 2: string}|null address type, address, VAT ID
     */
    private function findVatId(Order $order): ?array
    {
        $candidates = ['delivery' => $order->address(Order::ADDRESS_DELIVERY)];
        if (!$order->hasReferrer($this->amazonReferrerIds)) {
            $candidates['billing'] = $order->billingAddress();
        }

        foreach ($candidates as $type => $address) {
            $vatId = $address === null ? null : Order::addressOption($address, Order::ADDRESS_OPTION_VAT_ID);
            if ($vatId !== null) {
                return [$type, $address, $vatId];
            }
        }

        return null;
    }

    /**
     * Removes spaces, dots, dashes and similar, and uppercases the VAT ID.
     */
    public static function normalize(string $vatId): string
    {
        return strtoupper((string) preg_replace('/[\s.\-\/_,]+/u', '', $vatId));
    }

    private static function vatPrefix(string $countryIso): string
    {
        return $countryIso === 'GR' ? 'EL' : $countryIso;
    }
}
