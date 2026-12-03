<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Model;

/**
 * Reines CII-XML einer E-Rechnung (`spec/product/27-e-invoicing.md`,
 * Abschnitt 2) mit dem Dateinamen nach Abschnitt 3.5
 * (`invoice-{number}.xml`).
 *
 * Teil der zugesagten Script-Schnittstelle der E-Rechnungs-Schicht
 * (ADR 0008, Entscheidung 1); weitere Angaben kommen nur als zusätzliche
 * Eigenschaften hinzu.
 *
 * @api
 */
final class GeneratedXmlDocument
{
    public function __construct(
        public readonly string $fileName,
        public readonly string $xmlContent,
    ) {
    }
}
