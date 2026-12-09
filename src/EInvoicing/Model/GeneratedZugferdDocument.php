<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Model;

/**
 * ZUGFeRD-Hybrid-Datei (PDF/A-3 mit eingebettetem CII-XML,
 * `spec/product/27-e-invoicing.md`, Abschnitt 2) mit dem Dateinamen nach
 * Abschnitt 3.5 und dem eingebetteten XML.
 *
 * Teil der zugesagten Script-Schnittstelle der E-Rechnungs-Schicht
 * (ADR 0008, Entscheidung 1); weitere Angaben kommen nur als zusätzliche
 * Eigenschaften hinzu.
 *
 * @api
 */
final class GeneratedZugferdDocument
{
    public function __construct(
        public readonly string $fileName,
        public readonly string $xmlContent,
        public readonly string $pdfContent,
    ) {
    }
}
