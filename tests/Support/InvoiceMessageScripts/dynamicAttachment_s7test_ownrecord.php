<?php
declare(strict_types=1);

namespace Merconis\Core;

use Contao\System;
use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceAttachmentInterface;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceRecordService;
use LeadingSystems\MerconisBundle\EInvoicing\Service\OrderEInvoicingDocumentGenerator;
use LeadingSystems\MerconisBundle\Tests\Support\InvoiceMessageTestScriptOutput;

/**
 * Testscript: erklärt sich als Rechnungsanhang, ermittelt aber einen eigenen
 * Rechnungsdatensatz mit derselben Nummer und demselben Rechnungsdatum und
 * erzeugt daraus über die Schicht das reine XML.
 */
class dynamicAttachment_s7test_ownrecord implements InvoiceAttachmentInterface
{
    public static ?DateTimeImmutable $invoiceDate = null;

    public function __construct(private array $arrOrder = [], private mixed $counterNr = null, private array $flex_parameters = [])
    {
    }

    public function parse(): ?string
    {
        $container = System::getContainer();
        $ownInvoiceRecord = $container->get(OrderEInvoicingDocumentGenerator::class)->buildInvoiceRecordForOrderId(
            (int) $this->arrOrder['id'],
            (string) $this->counterNr,
            self::$invoiceDate ?? new DateTimeImmutable()
        );
        $xmlDocument = $container->get(InvoiceRecordService::class)->generateXmlDocument($ownInvoiceRecord);

        return InvoiceMessageTestScriptOutput::write('ownrecord', $this->counterNr, $xmlDocument->xmlContent);
    }
}
