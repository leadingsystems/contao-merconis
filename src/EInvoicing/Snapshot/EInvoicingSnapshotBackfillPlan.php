<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Snapshot;

/**
 * Ergebnis der Ableitung für eine Bestellung: alle Snapshot-Werte mit Aktion
 * sowie die zu schreibenden Werte.
 */
final class EInvoicingSnapshotBackfillPlan
{
    /**
     * @param list<EInvoicingSnapshotBackfillEntry> $entries
     * @param array<string, string>                 $orderColumnsToAdd    Spalte von `tl_ls_shop_orders` => Wert
     * @param array<int, array<string, mixed>>      $itemExtendedInfos    ID der Position => vollständiges `extendedInfo`
     *                                                                    mit den ergänzten Werten
     */
    public function __construct(
        public readonly int $orderId,
        public readonly string $orderNumber,
        public readonly array $entries,
        public readonly array $orderColumnsToAdd,
        public readonly array $itemExtendedInfos,
    ) {
    }

    public function hasValuesToAdd(): bool
    {
        return $this->orderColumnsToAdd !== [] || $this->itemExtendedInfos !== [];
    }

    /**
     * @return list<EInvoicingSnapshotBackfillEntry>
     */
    public function entriesWithAction(EInvoicingSnapshotBackfillAction $action): array
    {
        return array_values(array_filter(
            $this->entries,
            static fn (EInvoicingSnapshotBackfillEntry $entry): bool => $entry->action === $action
        ));
    }
}
