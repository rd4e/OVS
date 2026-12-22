<?php
declare(strict_types=1);

namespace Ovs\Check;

use Ovs\Order;

/**
 * The name fields of billing and delivery address must not be longer than the limit.
 */
final class NameLengthCheck implements CheckInterface
{
    /** Plenty address field => label used in the messages. TODO: final list of fields to check */
    private const FIELDS = [
        'name1' => 'Firma',
        'name2' => 'Vorname',
        'name3' => 'Nachname',
        'name4' => 'Namenszusatz',
    ];

    public function __construct(private readonly int $maxLength = 50)
    {
    }

    public function name(): string
    {
        return 'name_length';
    }

    public function check(Order $order): array
    {
        $issues = [];
        foreach ($order->addresses() as $type => $address) {
            foreach (self::FIELDS as $field => $label) {
                $value = trim((string) ($address[$field] ?? ''));
                $length = mb_strlen($value);
                if ($length > $this->maxLength) {
                    $issues[] = [
                        'field' => $type . '.' . $field,
                        'message' => sprintf(
                            '%s (%s) ist %d Zeichen lang, erlaubt sind %d.',
                            $label,
                            $type === 'billing' ? 'Rechnungsadresse' : 'Lieferadresse',
                            $length,
                            $this->maxLength
                        ),
                    ];
                }
            }
        }

        return $issues;
    }
}
