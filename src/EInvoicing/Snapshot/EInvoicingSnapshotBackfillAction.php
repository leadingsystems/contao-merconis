<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Snapshot;

/**
 * Aktion des Snapshot-Nachtrags für einen einzelnen Wert; der Wert ist die
 * Bezeichnung auf der Konsole.
 */
enum EInvoicingSnapshotBackfillAction: string
{
    case ADD = 'add';
    case KEEP = 'present, unchanged';
    case UNDETERMINABLE = 'not determinable';
    case NOT_REQUIRED = 'not required';
}
