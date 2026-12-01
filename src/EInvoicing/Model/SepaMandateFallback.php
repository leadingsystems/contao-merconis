<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Model;

use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;

/**
 * Rückgriff auf die Mandatsdaten (BT-89, BT-91) des Mitglieds, weil das
 * Paar im Snapshot der Bestellung unvollständig ist. Enthält das Paar des
 * Mitglieds und die vorherigen Snapshot-Werte für das Protokoll.
 */
final readonly class SepaMandateFallback
{
    public function __construct(
        public int $orderId,
        public string $orderNumber,
        public ?string $orderIdentificationHash,
        public int $memberId,
        public ?string $memberMandateReference,
        public ?string $memberDebtorIban,
        public ?string $snapshotMandateReference,
        public ?string $snapshotDebtorIban,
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
