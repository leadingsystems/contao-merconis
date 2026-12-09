<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Script;

/**
 * Erklärung eines Dynamic-Attachment-Scripts als Rechnungsanhang
 * (`spec/product/27-e-invoicing.md`, Abschnitt 3.8; ADR 0008,
 * Entscheidung 3). Die Erklärung ist eine feste Eigenschaft der
 * Script-Klasse und nach dem Laden der Klasse, vor ihrer Instanziierung,
 * über `InvoiceAttachmentDeclaration::isDeclaredBy()` prüfbar.
 *
 * Das Interface verlangt keine Methoden. Die Konstruktor-Signatur
 * `($arrOrder, $counterNr, $flex_parameters)` gibt der Merconis-Core vor;
 * ein erklärtes Script ruft den Rechnungsdatensatz über
 * `InvoiceRecordService::getInvoiceRecord()` ab.
 *
 * Zugesagte Script-Schnittstelle der E-Rechnungs-Schicht (ADR 0008,
 * Entscheidung 1).
 *
 * @api
 */
interface InvoiceAttachmentInterface
{
}
