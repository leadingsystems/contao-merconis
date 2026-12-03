<?php
declare(strict_types=1);

namespace Merconis\Core;

use Contao\Controller;
use Contao\System;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceAttachmentInterface;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceRecordService;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingDocumentWriter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFailureReporter;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingOutputFormat;

/**
 * E-Rechnung als dynamischer Anhang. Die Ausgabeform wählt der flexible
 * Parameter `einvoicingOutputFormat` des Nachrichtenmodells: ohne Eintrag
 * oder `hybrid` die Hybrid-Datei, `xml` das reine CII-XML; jeder andere
 * Wert ergibt keine E-Rechnung (`spec/product/27-e-invoicing.md`,
 * Abschnitt 3.1).
 */
class dynamicAttachment_einvoice_01 extends Controller implements InvoiceAttachmentInterface
{
    private const OUTPUT_DIRECTORY = 'files/merconisfiles/dynamicAttachmentFiles/generatedFiles';

    /**
     * @param array<string, mixed> $arrOrder
     * @param array<int|string, mixed> $flex_parameters
     */
    public function __construct(
        private array $arrOrder = [],
        private mixed $counterNr = null,
        private array $flex_parameters = [],
    ) {
        parent::__construct();
    }

    public function parse(): ?string
    {
        $orderId = (int) ($this->arrOrder['id'] ?? 0);
        $invoiceNumber = is_scalar($this->counterNr) ? trim((string) $this->counterNr) : '';
        $assignedInvoiceNumber = $invoiceNumber !== '' ? $invoiceNumber : null;
        $outputFormat = EInvoicingOutputFormat::tryFromMessageModelParameters($this->flex_parameters);
        $inputFailureReasons = [];

        if ($orderId <= 0) {
            $inputFailureReasons[] = new EInvoicingFailureReason(EInvoicingErrorCode::ORDER_ID_MISSING);
        }

        if ($assignedInvoiceNumber === null) {
            $inputFailureReasons[] = new EInvoicingFailureReason(EInvoicingErrorCode::INVOICE_NUMBER_MISSING);
        }

        if ($outputFormat === null) {
            $inputFailureReasons[] = EInvoicingOutputFormat::invalidMessageModelParameterReason($this->flex_parameters);
        }

        if ($inputFailureReasons !== []) {
            $this->reportFailure(new EInvoicingGenerationException($inputFailureReasons), $assignedInvoiceNumber);

            return null;
        }

        try {
            $container = System::getContainer();
            /** @var InvoiceRecordService $invoiceRecordService */
            $invoiceRecordService = $container->get(InvoiceRecordService::class);
            /** @var EInvoicingDocumentWriter $documentWriter */
            $documentWriter = $container->get(EInvoicingDocumentWriter::class);

            $invoiceRecord = $invoiceRecordService->getInvoiceRecord($this->arrOrder, $assignedInvoiceNumber);

            return match ($outputFormat) {
                EInvoicingOutputFormat::XML => $documentWriter->writeXml(
                    $invoiceRecordService->generateXmlDocument($invoiceRecord),
                    self::OUTPUT_DIRECTORY,
                    true
                ),
                EInvoicingOutputFormat::HYBRID => $documentWriter->writePdf(
                    $invoiceRecordService->generateHybridDocument($invoiceRecord),
                    self::OUTPUT_DIRECTORY,
                    true
                ),
            };
        } catch (\Throwable $throwable) {
            $this->reportFailure($throwable, $assignedInvoiceNumber);

            return null;
        }
    }

    private function reportFailure(\Throwable $throwable, ?string $assignedInvoiceNumber): void
    {
        /** @var EInvoicingFailureReporter $failureReporter */
        $failureReporter = System::getContainer()->get(EInvoicingFailureReporter::class);
        $failureReporter->reportMessageDispatchFailure($this->arrOrder, $throwable, $assignedInvoiceNumber);
    }
}
