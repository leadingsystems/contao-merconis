<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Support;

use DateInterval;
use DateTimeImmutable;

/**
 * Zahlungskonditionen (Spec 27, Abschnitt 6.2) stammen ausschließlich von der
 * Zahlungsmethode der Bestellung. E-Rechnung (BT-9, BT-20) und
 * Nachrichten-Platzhalter verwenden diese Auflösung gemeinsam, damit beide
 * nicht auseinanderlaufen.
 */
final class PaymentTermsResolver
{
    public const DEFAULT_TERMS_DAYS_VALUE = '0';

    private const PAYMENT_METHOD_TERMS_DAYS_FIELD = 'einvoicingPaymentTermsDays';
    private const PAYMENT_METHOD_TERMS_NOTE_FIELD = 'einvoicingPaymentTermsNote';

    /**
     * Ein leeres Zahlungsziel an der Zahlungsmethode (Bestandsdaten) wirkt
     * wie der Vorgabewert 0.
     *
     * @param array<string, mixed> $paymentMethod
     */
    public static function resolveTermsDays(array $paymentMethod): int
    {
        $termsDays = self::optionalString($paymentMethod[self::PAYMENT_METHOD_TERMS_DAYS_FIELD] ?? null)
            ?? self::DEFAULT_TERMS_DAYS_VALUE;

        return (int) $termsDays;
    }

    /**
     * Liefert `null`, wenn an der Zahlungsmethode kein Text gepflegt ist;
     * BT-20 entfällt dann.
     *
     * @param array<string, mixed> $paymentMethod
     */
    public static function resolveTermsNote(array $paymentMethod, string $language): ?string
    {
        return LocalizedFieldValueResolver::resolve($paymentMethod, self::PAYMENT_METHOD_TERMS_NOTE_FIELD, $language);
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
