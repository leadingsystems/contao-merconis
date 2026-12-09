<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Script;

use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\InvoiceMessageDispatchContext;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingFailureException;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Model\GeneratedXmlDocument;
use LeadingSystems\MerconisBundle\EInvoicing\Model\GeneratedZugferdDocument;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Service\OrderEInvoicingDocumentGenerator;
use Psr\Clock\ClockInterface;

/**
 * Bereitstellung der E-Rechnungs-Daten für Dynamic-Attachment-Scripts
 * (`spec/product/27-e-invoicing.md`, Abschnitt 3.8; ADR 0008,
 * Entscheidungen 1, 2 und 4): Abruf des Rechnungsdatensatzes und Erzeugung
 * von Hybrid-Datei und reinem XML aus einem Datensatz. Die Zahlungs- und
 * Kopfangaben enthält der Datensatz; außerhalb eines Datensatzes liefert
 * sie `PaymentAndHeaderDataResolver`.
 *
 * Scripts beziehen den Service über
 * `System::getContainer()->get(InvoiceRecordService::class)`.
 *
 * Im Nachrichtenversand arbeiten die Methoden auf dem Rechnungsdatensatz
 * des Versandkontexts; jeder Abruf eines laufenden Scripts wird mit einem
 * Fingerabdruck des verwendeten Datensatzes registriert (Abschnitt 3.9;
 * ADR 0008, Entscheidung 4).
 *
 * Zugesagte Script-Schnittstelle der E-Rechnungs-Schicht (ADR 0008,
 * Entscheidung 1): Die öffentlichen Methoden ändern sich nur kompatibel.
 *
 * @api
 */
final class InvoiceRecordService
{
    public function __construct(
        private readonly OrderEInvoicingDocumentGenerator $orderDocumentGenerator,
        private readonly ClockInterface $clock,
        private readonly InvoiceMessageDispatchContext $dispatchContext,
    ) {
    }

    /**
     * Ermittelt den Rechnungsdatensatz für die Bestellung und die
     * Rechnungsnummer; das Rechnungsdatum ist der Zeitpunkt des Abrufs
     * (Abschnitt 5.2). Die Bestellung wird anhand ihrer ID neu geladen.
     *
     * Läuft das Script als Anhang eines Versandvorgangs derselben
     * Bestellung, liefert die Methode den Rechnungsdatensatz dieses
     * Versandvorgangs; Rechnungsnummer und Rechnungsdatum sind dann die des
     * Versandvorgangs.
     *
     * @param array<string, mixed> $order         Bestellung, wie sie das Script im Konstruktor erhält (mindestens `id`)
     * @param string|null          $invoiceNumber Vom Nachrichtenversand vergebene Rechnungsnummer (`counterNr`)
     *
     * @throws EInvoicingFailureException Bestell-ID oder Rechnungsnummer fehlen, oder der Datensatz ist ungültig
     */
    public function getInvoiceRecord(array $order, ?string $invoiceNumber): SemanticInvoice
    {
        $orderId = $order['id'] ?? null;

        if (!is_numeric($orderId) || (int) $orderId <= 0) {
            throw EInvoicingGenerationException::forReason(EInvoicingErrorCode::ORDER_ID_MISSING);
        }

        $dispatch = $this->dispatchContext->getDispatchOfRunningAttachment();
        $dispatchInvoiceRecord = $dispatch?->orderId === (int) $orderId ? $dispatch->getInvoiceRecord() : null;

        $invoiceRecord = $dispatchInvoiceRecord ?? $this->orderDocumentGenerator->buildInvoiceRecordForOrderId(
            (int) $orderId,
            $invoiceNumber ?? '',
            $this->clock->now()
        );
        $dispatch?->registerAccess($invoiceRecord);

        return $invoiceRecord;
    }

    /**
     * Erzeugt die Hybrid-Datei (PDF/A-3 mit eingebettetem CII-XML). Ohne
     * `$visibleHtml` rendert die Schicht den sichtbaren Teil selbst.
     *
     * @throws \Throwable Fehler der Bibliotheken bei der XML- oder PDF-Erzeugung
     */
    public function generateHybridDocument(SemanticInvoice $invoiceRecord, ?string $visibleHtml = null): GeneratedZugferdDocument
    {
        $this->dispatchContext->getDispatchOfRunningAttachment()?->registerAccess($invoiceRecord);

        return $this->orderDocumentGenerator->generateFromInvoiceRecord($invoiceRecord, $visibleHtml);
    }

    /**
     * Erzeugt das reine CII-XML (Ausgabeform XML, Abschnitte 2 und 3.2).
     *
     * @throws \Throwable Fehler der Bibliothek bei der XML-Erzeugung
     */
    public function generateXmlDocument(SemanticInvoice $invoiceRecord): GeneratedXmlDocument
    {
        $this->dispatchContext->getDispatchOfRunningAttachment()?->registerAccess($invoiceRecord);

        return $this->orderDocumentGenerator->generateXmlFromInvoiceRecord($invoiceRecord);
    }
}
