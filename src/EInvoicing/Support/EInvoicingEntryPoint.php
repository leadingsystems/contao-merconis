<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Support;

/**
 * Einstiegspunkte der E-Rechnungs-Erzeugung (`spec/product/27-e-invoicing.md`,
 * Abschnitt 3.6). Der Wert ist die englische Bezeichnung für `tl_log`.
 */
enum EInvoicingEntryPoint: string
{
    case MESSAGE_DISPATCH = 'message dispatch';
    case MANUAL_GENERATION = 'manual generation';
}
