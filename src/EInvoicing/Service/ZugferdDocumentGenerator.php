<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use LeadingSystems\MerconisBundle\EInvoicing\Model\GeneratedXmlDocument;
use LeadingSystems\MerconisBundle\EInvoicing\Model\GeneratedZugferdDocument;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;

final class ZugferdDocumentGenerator
{
    public function __construct(
        private readonly ZugferdXmlGenerator $xmlGenerator,
        private readonly VisibleInvoiceHtmlRenderer $htmlRenderer,
        private readonly ZugferdHybridPdfGenerator $hybridPdfGenerator,
    ) {
    }

    public function generate(SemanticInvoice $invoice, ?string $visibleHtml = null): GeneratedZugferdDocument
    {
        $visibleHtml ??= $this->htmlRenderer->render($invoice);
        $xmlContent = $this->xmlGenerator->generate($invoice);
        $pdfContent = $this->hybridPdfGenerator->generate($invoice, $visibleHtml, $xmlContent);

        return new GeneratedZugferdDocument(
            'invoice-' . $this->sanitizeInvoiceNumber($invoice->invoiceNumber) . '-zugferd.pdf',
            $xmlContent,
            $pdfContent,
        );
    }

    /**
     * Ausgabeform XML: Die Erzeugung endet mit dem CII-XML und braucht keine
     * PDF-Voraussetzungen (`spec/product/27-e-invoicing.md`, Abschnitt 3.2).
     */
    public function generateXml(SemanticInvoice $invoice): GeneratedXmlDocument
    {
        return new GeneratedXmlDocument(
            'invoice-' . $this->sanitizeInvoiceNumber($invoice->invoiceNumber) . '.xml',
            $this->xmlGenerator->generate($invoice),
        );
    }

    private function sanitizeInvoiceNumber(string $invoiceNumber): string
    {
        $sanitizedInvoiceNumber = preg_replace('/[^A-Za-z0-9._-]+/', '-', $invoiceNumber) ?? $invoiceNumber;

        return trim($sanitizedInvoiceNumber, '-');
    }
}
