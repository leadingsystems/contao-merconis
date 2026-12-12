<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Snapshot;

/**
 * Liest die Stammdatensätze, aus denen der E-Rechnungs-Snapshot abgeleitet
 * wird (Zahlungsart, Steuersatz, Produkt, Mitglied).
 */
interface EInvoicingSnapshotRecordLoader
{
    /**
     * @return array<string, mixed> Leer, wenn die ID nicht größer 0 ist oder kein Datensatz existiert
     */
    public function loadRecordById(string $table, int $id): array;
}
