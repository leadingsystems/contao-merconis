<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Support;

use DateInterval;
use DateTimeImmutable;

/**
 * Kaskade der Zahlungskonditionen (Spec 27, Abschnitt 6.2): Die
 * Mitgliedergruppe überschreibt die Zahlungsmethode, pro Feld unabhängig.
 * E-Rechnung (BT-9, BT-20) und Nachrichten-Platzhalter verwenden diese
 * Auflösung gemeinsam, damit beide nicht auseinanderlaufen.
 */
final class PaymentTermsResolver
{
    public const DEFAULT_TERMS_DAYS_VALUE = '0';

    private const MEMBER_GROUP_TERMS_DAYS_FIELD = 'lsShopEinvoicingPaymentTermsDays';
    private const MEMBER_GROUP_TERMS_NOTE_FIELD = 'lsShopEinvoicingPaymentTermsNote';
    private const PAYMENT_METHOD_TERMS_DAYS_FIELD = 'einvoicingPaymentTermsDays';
    private const PAYMENT_METHOD_TERMS_NOTE_FIELD = 'einvoicingPaymentTermsNote';

    /**
     * Liefert die Kaskade kein Zahlungsziel, gilt der Vorgabewert 0.
     *
     * @param array<string, mixed>|null $memberGroup
     * @param array<string, mixed>      $paymentMethod
     */
    public static function resolveTermsDays(?array $memberGroup, array $paymentMethod): int
    {
        $termsDays = self::optionalString($memberGroup[self::MEMBER_GROUP_TERMS_DAYS_FIELD] ?? null)
            ?? self::optionalString($paymentMethod[self::PAYMENT_METHOD_TERMS_DAYS_FIELD] ?? null)
            ?? self::DEFAULT_TERMS_DAYS_VALUE;

        return (int) $termsDays;
    }

    /**
     * @param array<string, mixed>|null $memberGroup
     * @param array<string, mixed>      $paymentMethod
     */
    public static function resolveTermsNote(?array $memberGroup, array $paymentMethod, string $language): ?string
    {
        $memberGroupTermsNote = $memberGroup !== null
            ? LocalizedFieldValueResolver::resolve($memberGroup, self::MEMBER_GROUP_TERMS_NOTE_FIELD, $language)
            : null;

        return $memberGroupTermsNote
            ?? LocalizedFieldValueResolver::resolve($paymentMethod, self::PAYMENT_METHOD_TERMS_NOTE_FIELD, $language);
    }

    public static function resolveDueDate(DateTimeImmutable $invoiceDate, int $termsDays): DateTimeImmutable
    {
        return $invoiceDate->add(new DateInterval('P' . $termsDays . 'D'));
    }

    private static function optionalString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $normalizedValue = trim((string) $value);

        return $normalizedValue === '' ? null : $normalizedValue;
    }
}
