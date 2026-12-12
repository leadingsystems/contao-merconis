<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Snapshot;

/**
 * Ein Snapshot-Wert der Bestellung oder einer Position im Nachtragsplan.
 */
final class EInvoicingSnapshotBackfillEntry
{
    /**
     * @param string $scope Bezeichnung von Bestellung oder Position, z. B. `order` oder `item 2 (4_ART-1)`
     * @param string $field Spalte von `tl_ls_shop_orders` bzw. Schlüssel in `extendedInfo`
     * @param string $note  Herkunft des Einheitencodes oder Grund für die Aktion (Englisch)
     */
    public function __construct(
        public readonly string $scope,
        public readonly string $field,
        public readonly ?string $existingValue,
        public readonly ?string $derivedValue,
        public readonly EInvoicingSnapshotBackfillAction $action,
        public readonly string $note = '',
    ) {
    }
}
