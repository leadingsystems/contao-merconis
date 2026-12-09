<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Support;

use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;

use function LeadingSystems\Helpers\ls_mul;

/**
 * Abgleich des Rechnungsmodells mit der Bestellung (Spec 27, Abschnitt 3.7).
 * Beide Prüfungen sind unabhängig voneinander; liegen beide Fehler vor,
 * werden beide gemeldet.
 */
final class EInvoicingOrderReconciliation
{
    private const ROUNDING_TOLERANCE_CENTS_PER_LINE = 1;

    /**
     * Gutschein-Ausschluss: `couponsUsed` nicht leer oder
     * `couponsTotalValue` ungleich 0.
     *
     * @param array<string, mixed> $orderData
     *
     * @return list<EInvoicingFailureReason>
     */
    public static function findCouponFailureReasons(array $orderData): array
    {
        $couponsUsed = $orderData['couponsUsed'] ?? null;
        $couponsTotalValue = self::floatValue($orderData['couponsTotalValue'] ?? null);

        $hasCouponsUsed = is_array($couponsUsed) && $couponsUsed !== [];
        $hasCouponsTotalValue = $couponsTotalValue !== null && $couponsTotalValue != 0.0;

        if (!$hasCouponsUsed && !$hasCouponsTotalValue) {
            return [];
        }

        return [new EInvoicingFailureReason(EInvoicingErrorCode::UNSUPPORTED_COUPON)];
    }

    /**
     * Summenprüfung: |BT-114| darf höchstens 0,01 je Position und Zuschlag
     * betragen. Der Vergleich erfolgt in ganzen Cent. Der Fehlergrund nennt
     * den Rechnungsbetrag der Bestellung, nicht den Zahlbetrag (BT-115), der
     * bei "bezahlt" 0,00 ist.
     *
     * @return list<EInvoicingFailureReason>
     */
    public static function findTotalsFailureReasons(SemanticInvoice $invoice): array
    {
        $roundingAmount = (float) $invoice->totals['roundingAmount'];
        $roundingAmountCents = abs((int) round((float) ls_mul($roundingAmount, 100)));
        $toleranceCents = self::ROUNDING_TOLERANCE_CENTS_PER_LINE
            * (count($invoice->lineItems) + count($invoice->documentCharges));

        if ($roundingAmountCents <= $toleranceCents) {
            return [];
        }

        return [
            new EInvoicingFailureReason(
                EInvoicingErrorCode::TOTALS_MISMATCH,
                [
                    'invoicedAmount' => self::formatAmount((float) $invoice->totals['invoicedAmount']),
                    'roundingAmount' => self::formatAmount($roundingAmount),
                ]
            ),
        ];
    }

    private static function formatAmount(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    private static function floatValue(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return (float) str_replace(',', '.', $value);
    }
}
