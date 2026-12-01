<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use Contao\CoreBundle\Monolog\ContaoContext;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SepaMandateFallback;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingCodeLists;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingEntryPoint;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use Psr\Log\LoggerInterface;

/**
 * Rückgriff auf die Mandatsdaten des Mitglieds bei SEPA-Lastschrift
 * (Zahlungsart-Code 59), wenn Mandatsreferenz (BT-89) oder Käufer-IBAN
 * (BT-91) im Snapshot der Bestellung fehlen, sowie das Zurückschreiben
 * des Mitgliedspaars in den Snapshot nach erfolgreicher Erzeugung.
 *
 * Der Snapshot bleibt primäre Quelle: Ein vollständiges Snapshot-Paar
 * wird weder ersetzt noch überschrieben.
 */
final class SepaMandateFallbackResolver
{
    private const LOG_CONTEXT_SOURCE = 'MERCONIS E-INVOICING';

    /**
     * Sprache der Fehlerbeschreibungen in `tl_log`.
     */
    private const SYSTEM_OUTPUT_LANGUAGE = 'en';

    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $contaoLogger,
        private readonly EInvoicingFailureReasonFormatter $failureReasonFormatter,
    ) {
    }

    /**
     * Liefert den Rückgriff auf das Mitgliedspaar oder `null`, wenn der
     * Snapshot gilt (kein Code 59, vollständiges Paar) oder kein Mitglied
     * zugeordnet ist (Gastbestellung, Mitglied nicht mehr vorhanden).
     *
     * @param array<string, mixed> $orderData
     *
     * @throws DbalException Wenn das Mitglied nicht gelesen werden kann
     */
    public function resolve(array $orderData): ?SepaMandateFallback
    {
        $meansCode = EInvoicingCodeLists::normalizeCode(
            $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] ?? null
        );

        if ($meansCode !== EInvoicingCodeLists::SEPA_DIRECT_DEBIT_CODE) {
            return null;
        }

        $snapshotMandateReference = $this->optionalString(
            $orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] ?? null
        );
        $snapshotDebtorIban = $this->optionalString(
            $orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] ?? null
        );

        if ($snapshotMandateReference !== null && $snapshotDebtorIban !== null) {
            return null;
        }

        $memberId = is_numeric($orderData['customerNr'] ?? null) ? (int) $orderData['customerNr'] : 0;

        if ($memberId <= 0) {
            return null;
        }

        $memberRecord = $this->connection->fetchAssociative(
            sprintf(
                'SELECT `%s`, `%s` FROM `tl_member` WHERE `id` = ?',
                EInvoicingSnapshotFields::MEMBER_MANDATE_REFERENCE_FIELD,
                EInvoicingSnapshotFields::MEMBER_DEBTOR_IBAN_FIELD
            ),
            [$memberId]
        );

        if ($memberRecord === false) {
            return null;
        }

        return new SepaMandateFallback(
            (int) ($orderData['id'] ?? 0),
            $this->optionalString($orderData['orderNr'] ?? null)
                ?? $this->optionalString($orderData['id'] ?? null)
                ?? 'n/a',
            $this->optionalString($orderData['orderIdentificationHash'] ?? null),
            $memberId,
            $this->optionalString($memberRecord[EInvoicingSnapshotFields::MEMBER_MANDATE_REFERENCE_FIELD] ?? null),
            $this->optionalString($memberRecord[EInvoicingSnapshotFields::MEMBER_DEBTOR_IBAN_FIELD] ?? null),
            $snapshotMandateReference,
            $snapshotDebtorIban
        );
    }

    /**
     * Schreibt das Mitgliedspaar in den Snapshot der Bestellung und
     * protokolliert es in `tl_log`. Darf nur nach erfolgreicher Erzeugung
     * aufgerufen werden. Ein Fehler beim Schreiben wird protokolliert und
     * verhindert die bereits erzeugte E-Rechnung nicht
     * (`spec/product/27-e-invoicing.md`, Abschnitt 3.6, Regel 2); die
     * Methode wirft daher nicht.
     */
    public function writeBackToOrderSnapshot(SepaMandateFallback $sepaMandateFallback, EInvoicingEntryPoint $entryPoint): void
    {
        if (!$sepaMandateFallback->isMemberPairComplete()) {
            return;
        }

        try {
            $affectedRows = $this->connection->update(
                'tl_ls_shop_orders',
                [
                    EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_COLUMN => $sepaMandateFallback->memberMandateReference,
                    EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_COLUMN => $sepaMandateFallback->memberDebtorIban,
                ],
                ['id' => $sepaMandateFallback->orderId]
            );
        } catch (DbalException $writeBackFailure) {
            $this->logWriteBackFailure(
                $sepaMandateFallback,
                $entryPoint,
                $this->failureReasonFormatter->formatThrowable($writeBackFailure, self::SYSTEM_OUTPUT_LANGUAGE)
            );

            return;
        }

        if ((int) $affectedRows === 0) {
            $this->logWriteBackFailure(
                $sepaMandateFallback,
                $entryPoint,
                [$this->failureReasonFormatter->format(
                    new EInvoicingFailureReason(
                        EInvoicingErrorCode::ORDER_ID_NOT_FOUND,
                        ['orderId' => (string) $sepaMandateFallback->orderId]
                    ),
                    self::SYSTEM_OUTPUT_LANGUAGE
                )]
            );

            return;
        }

        $this->clearCachedOrder($sepaMandateFallback);

        $this->contaoLogger->info(
            sprintf(
                'MERCONIS E-INVOICING: The SEPA mandate data of order "%s" was taken from member %d and written back to the order snapshot. Entry point: %s. Taken over: mandate reference (BT-89) "%s", buyer IBAN (BT-91) "%s". Previous snapshot values: mandate reference "%s", buyer IBAN "%s".',
                $sepaMandateFallback->orderNumber,
                $sepaMandateFallback->memberId,
                $entryPoint->value,
                $sepaMandateFallback->memberMandateReference,
                $sepaMandateFallback->memberDebtorIban,
                $sepaMandateFallback->snapshotMandateReference ?? '',
                $sepaMandateFallback->snapshotDebtorIban ?? ''
            ),
            ['contao' => new ContaoContext(self::LOG_CONTEXT_SOURCE, ContaoContext::GENERAL)]
        );
    }

    /**
     * @param list<string> $formattedFailureReasons
     */
    private function logWriteBackFailure(
        SepaMandateFallback $sepaMandateFallback,
        EInvoicingEntryPoint $entryPoint,
        array $formattedFailureReasons,
    ): void {
        $this->contaoLogger->error(
            sprintf(
                'MERCONIS E-INVOICING: The SEPA mandate data of order "%s" taken from member %d could not be written back to the order snapshot. The generated e-invoice is not affected. Entry point: %s. Values not written: mandate reference (BT-89) "%s", buyer IBAN (BT-91) "%s". Failure reasons: %s',
                $sepaMandateFallback->orderNumber,
                $sepaMandateFallback->memberId,
                $entryPoint->value,
                $sepaMandateFallback->memberMandateReference,
                $sepaMandateFallback->memberDebtorIban,
                implode(' | ', $formattedFailureReasons)
            ),
            ['contao' => new ContaoContext(self::LOG_CONTEXT_SOURCE, ContaoContext::ERROR)]
        );
    }

    /**
     * `ls_shop_generalHelper::getOrder()` hält Bestellungen pro ID und
     * Identifikations-Hash im Speicher; spätere Leser im selben Request
     * sollen den geänderten Snapshot sehen.
     */
    private function clearCachedOrder(SepaMandateFallback $sepaMandateFallback): void
    {
        unset($GLOBALS['merconis_globals']['order'][$sepaMandateFallback->orderId]);

        if ($sepaMandateFallback->orderIdentificationHash !== null) {
            unset($GLOBALS['merconis_globals']['order'][$sepaMandateFallback->orderIdentificationHash]);
        }
    }

    private function optionalString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $normalizedValue = trim((string) $value);

        return $normalizedValue === '' ? null : $normalizedValue;
    }
}
