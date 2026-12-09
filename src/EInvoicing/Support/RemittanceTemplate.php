<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Support;

/**
 * Vorlage für den Verwendungszweck (BT-83,
 * `spec/product/27-e-invoicing.md`, Abschnitt 6.11).
 */
final class RemittanceTemplate
{
    public const PLACEHOLDER_INVOICE_NUMBER = '{invoiceNumber}';
    public const PLACEHOLDER_CUSTOMER_NUMBER = '{customerNumber}';

    /**
     * Vorgabewert, solange in den Grundeinstellungen keine Vorlage
     * gespeichert ist (`localconfig.php` ohne Eintrag).
     */
    public const DEFAULT_TEMPLATE = self::PLACEHOLDER_INVOICE_NUMBER;

    /** @var list<string> */
    public const KNOWN_PLACEHOLDERS = [
        self::PLACEHOLDER_INVOICE_NUMBER,
        self::PLACEHOLDER_CUSTOMER_NUMBER,
    ];

    /**
     * Liefert die Platzhalter der Vorlage, die weder `{invoiceNumber}` noch
     * `{customerNumber}` sind, in der Reihenfolge ihres ersten Auftretens.
     * Platzhalter ist jede Zeichenfolge in geschweiften Klammern.
     *
     * @return list<string>
     */
    public static function findUnknownPlaceholders(string $template): array
    {
        preg_match_all('/\{[^{}]*\}/', $template, $placeholderMatches);

        $unknownPlaceholders = array_diff(array_unique($placeholderMatches[0]), self::KNOWN_PLACEHOLDERS);

        return array_values($unknownPlaceholders);
    }
}
