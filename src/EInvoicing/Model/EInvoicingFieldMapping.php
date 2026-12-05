<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Model;

use Contao\StringUtil;

/**
 * Wirksames Feldmapping der Käuferdaten (`spec/product/27-e-invoicing.md`,
 * Abschnitt 6.10): ordnet jedem Mapping-Schlüssel die Formularfelder aus
 * `customerData.personalData` der Bestellung zu.
 */
final class EInvoicingFieldMapping
{
    public const COMPANY = 'company';
    public const FIRSTNAME = 'firstname';
    public const LASTNAME = 'lastname';
    public const STREET = 'street';
    public const ADDRESS_LINE_2 = 'addressLine2';
    public const POSTAL = 'postal';
    public const CITY = 'city';
    public const EMAIL = 'email';
    public const PHONE = 'phone';
    public const BUYER_REFERENCE = 'buyerReference';
    public const CUSTOMER_NUMBER = 'customerNumber';
    public const COMPANY_ALTERNATIVE = 'company_alternative';
    public const FIRSTNAME_ALTERNATIVE = 'firstname_alternative';
    public const LASTNAME_ALTERNATIVE = 'lastname_alternative';
    public const STREET_ALTERNATIVE = 'street_alternative';
    public const ADDRESS_LINE_2_ALTERNATIVE = 'addressLine2_alternative';
    public const POSTAL_ALTERNATIVE = 'postal_alternative';
    public const CITY_ALTERNATIVE = 'city_alternative';

    /**
     * Standardmapping für das Merconis-Kundenerfassungsformular. `null`
     * bedeutet: kein Standardfeld. `customerNumber` greift ohne Eintrag auf
     * die Kundennummer der Bestellung zurück.
     *
     * @var array<string, list<string>|null>
     */
    private const STANDARD_FORM_FIELDS = [
        self::COMPANY => ['company'],
        self::FIRSTNAME => ['firstname'],
        self::LASTNAME => ['lastname'],
        self::STREET => ['street'],
        self::ADDRESS_LINE_2 => null,
        self::POSTAL => ['postal'],
        self::CITY => ['city'],
        self::EMAIL => ['email'],
        self::PHONE => ['phone'],
        self::BUYER_REFERENCE => null,
        self::CUSTOMER_NUMBER => null,
        self::COMPANY_ALTERNATIVE => ['company_alternative'],
        self::FIRSTNAME_ALTERNATIVE => ['firstname_alternative'],
        self::LASTNAME_ALTERNATIVE => ['lastname_alternative'],
        self::STREET_ALTERNATIVE => ['street_alternative'],
        self::ADDRESS_LINE_2_ALTERNATIVE => null,
        self::POSTAL_ALTERNATIVE => ['postal_alternative'],
        self::CITY_ALTERNATIVE => ['city_alternative'],
    ];

    /**
     * Schlüssel, für die `null` in der Mapping-Datei "nicht übertragen" bedeutet.
     */
    private const OPTIONAL_KEYS = [
        self::ADDRESS_LINE_2,
        self::EMAIL,
        self::PHONE,
        self::BUYER_REFERENCE,
        self::CUSTOMER_NUMBER,
        self::ADDRESS_LINE_2_ALTERNATIVE,
    ];

    /**
     * @param array<string, list<string>|null> $formFieldsByKey
     */
    private function __construct(
        private readonly array $formFieldsByKey,
        private readonly bool $customerNumberFromOrder,
    ) {
    }

    public static function standard(): self
    {
        return new self(self::STANDARD_FORM_FIELDS, true);
    }

    /**
     * Standardmapping plus die bereits validierten Einträge einer
     * Mapping-Datei; Schlüssel ohne Eintrag behalten den Standard.
     *
     * @param array<string, list<string>|null> $entries
     */
    public static function withEntries(array $entries): self
    {
        return new self(
            array_merge(self::STANDARD_FORM_FIELDS, $entries),
            !array_key_exists(self::CUSTOMER_NUMBER, $entries)
        );
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::STANDARD_FORM_FIELDS);
    }

    public static function isKnownKey(string $key): bool
    {
        return array_key_exists($key, self::STANDARD_FORM_FIELDS);
    }

    public static function isOptionalKey(string $key): bool
    {
        return in_array($key, self::OPTIONAL_KEYS, true);
    }

    /**
     * Formularfelder, deren Werte in dieser Reihenfolge verbunden werden;
     * `null`, wenn der Schlüssel nicht übertragen wird.
     *
     * @return list<string>|null
     */
    public function formFields(string $key): ?array
    {
        return $this->formFieldsByKey[$key] ?? null;
    }

    /**
     * Wert eines Mapping-Schlüssels: Die Formularfelder werden in der
     * angegebenen Reihenfolge mit Leerzeichen verbunden, leere und in der
     * Bestellung fehlende Felder übersprungen.
     *
     * Das Checkout-Formular speichert die Eingaben mit HTML-Entities (z. B.
     * `&#40;`, `&#39;`, `&#123;`, `&amp;`). Jedes Formularfeld wird vor dem
     * Trimmen dekodiert; der Wert ist der eingegebene Text, ein danach leeres
     * Feld wird übersprungen.
     *
     * @param array<string, mixed> $personalData `customerData.personalData` der Bestellung
     */
    public function resolveValue(array $personalData, string $key): ?string
    {
        $formFields = $this->formFields($key);

        if ($formFields === null) {
            return null;
        }

        $values = [];

        foreach ($formFields as $formField) {
            $value = $personalData[$formField] ?? null;

            if (!is_scalar($value)) {
                continue;
            }

            $value = trim(StringUtil::decodeEntities((string) $value));

            if ($value !== '') {
                $values[] = $value;
            }
        }

        return $values === [] ? null : implode(' ', $values);
    }

    /**
     * BT-46 stammt aus der Kundennummer der Bestellung, solange die
     * Mapping-Datei keinen Eintrag für `customerNumber` enthält.
     */
    public function usesOrderCustomerNumber(): bool
    {
        return $this->customerNumberFromOrder;
    }
}
