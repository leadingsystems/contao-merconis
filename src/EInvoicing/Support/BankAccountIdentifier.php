<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Support;

/**
 * Normalisierung und Prüfung von IBAN und BIC
 * (`spec/product/27-e-invoicing.md`, Abschnitt 6.1).
 *
 * `normalize()` ist die gemeinsame Normalisierungsfunktion für IBAN und BIC
 * (Impl 0034): Speicherprüfung der Verkäuferkonten, Service für Zahlungs- und
 * Kopfangaben und die Käufer-IBAN (Debugging-Fall 0027) verwenden sie.
 */
final class BankAccountIdentifier
{
    private const IBAN_FORMAT_PATTERN = '/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/';

    /** @var list<int> */
    private const BIC_LENGTHS = [8, 11];

    /**
     * Entfernt Leerraum einschließlich geschützter Leerzeichen und setzt
     * Großbuchstaben. Beispiel: `de48 6604 0018 0220 8700 00` ergibt
     * `DE48660400180220870000`.
     *
     * @throws \InvalidArgumentException Wenn der Wert kein gültiges UTF-8 ist
     */
    public static function normalize(string $identifier): string
    {
        $identifierWithoutSpaces = preg_replace('/[\s\p{Z}]+/u', '', $identifier);

        if ($identifierWithoutSpaces === null) {
            throw new \InvalidArgumentException('The bank account identifier is not valid UTF-8.');
        }

        return mb_strtoupper($identifierWithoutSpaces, 'UTF-8');
    }

    /**
     * Prüft eine normalisierte IBAN auf Format und Prüfziffer (mod 97).
     */
    public static function isValidIban(string $normalizedIban): bool
    {
        if (preg_match(self::IBAN_FORMAT_PATTERN, $normalizedIban) !== 1) {
            return false;
        }

        $rearrangedIban = substr($normalizedIban, 4) . substr($normalizedIban, 0, 4);
        $remainder = 0;

        foreach (str_split($rearrangedIban) as $character) {
            $digits = ctype_digit($character) ? $character : (string) (ord($character) - ord('A') + 10);

            foreach (str_split($digits) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % 97;
            }
        }

        return $remainder === 1;
    }

    /**
     * Prüft einen normalisierten BIC auf 8 oder 11 Zeichen.
     */
    public static function isValidBic(string $normalizedBic): bool
    {
        return in_array(mb_strlen($normalizedBic, 'UTF-8'), self::BIC_LENGTHS, true);
    }
}
