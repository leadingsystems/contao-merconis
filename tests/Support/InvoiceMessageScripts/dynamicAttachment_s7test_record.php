<?php
declare(strict_types=1);

namespace Merconis\Core;

use Contao\System;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceAttachmentInterface;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceRecordService;
use LeadingSystems\MerconisBundle\Tests\Support\InvoiceMessageTestScriptOutput;

/**
 * Testscript: erklärt sich als Rechnungsanhang, ruft den Rechnungsdatensatz
 * ab und schreibt Rechnungsnummer und Rechnungsdatum in eine Datei.
 */
class dynamicAttachment_s7test_record implements InvoiceAttachmentInterface
{
    /**
     * @var list<SemanticInvoice>
     */
    public static array $receivedInvoiceRecords = [];

    public function __construct(private array $arrOrder = [], private mixed $counterNr = null, private array $flex_parameters = [])
    {
    }

    public function parse(): ?string
    {
        $invoiceRecord = System::getContainer()->get(InvoiceRecordService::class)->getInvoiceRecord(
            $this->arrOrder,
            is_scalar($this->counterNr) ? (string) $this->counterNr : null
        );
        self::$receivedInvoiceRecords[] = $invoiceRecord;

        return InvoiceMessageTestScriptOutput::write(
            'record',
            $this->counterNr,
            $invoiceRecord->invoiceNumber . '|' . $invoiceRecord->invoiceDate->format('Y-m-d H:i:s')
        );
    }
}
