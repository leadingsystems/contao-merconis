<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Model;

use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;

/**
 * Rückgriff auf die Mandatsdaten (BT-89, BT-91) des Mitglieds, weil das
 * Paar im Snapshot der Bestellung unvollständig ist. Enthält das Paar des
 * Mitglieds und die vorherigen Snapshot-Werte für das Protokoll.
 */
final class SepaMandateFallback
{
    public function __construct(
        public readonly int $orderId,
        public readonly string $orderNumber,
        public readonly ?string $orderIdentificationHash,
        public readonly int $memberId,
        public readonly ?string $memberMandateReference,
        public readonly ?string $memberDebtorIban,
        public readonly ?string $snapshotMandateReference,
        public readonly ?string $snapshotDebtorIban,
    ) {
    }

    /**
     * Nur ein vollständiges Paar des Mitglieds darf in den Snapshot
     * zurückgeschrieben werden.
     */
    public function isMemberPairComplete(): bool
    {
        return $this->memberMandateReference !== null && $this->memberDebtorIban !== null;
    }

    /**
     * Ersetzt das Snapshot-Paar als Ganzes durch das Paar des Mitglieds.
     * Fehlende Werte des Mitglieds bleiben leer, damit die Erzeugung den
     * zugehörigen Fehlercode meldet; Snapshot- und Mitgliedswerte werden
     * nie gemischt.
     *
     * @param array<string, mixed> $orderData
     *
     * @return array<string, mixed>
     */
    public function applyToOrderData(array $orderData): array
    {
        $orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = $this->memberMandateReference ?? '';
        $orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = $this->memberDebtorIban ?? '';

        return $orderData;
    }
}
