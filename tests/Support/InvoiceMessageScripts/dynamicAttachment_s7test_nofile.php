<?php
declare(strict_types=1);

namespace Merconis\Core;

use Contao\System;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceAttachmentInterface;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceRecordService;

/**
 * Testscript: erklärt sich als Rechnungsanhang, ruft den Rechnungsdatensatz
 * ab und liefert keine Datei.
 */
class dynamicAttachment_s7test_nofile implements InvoiceAttachmentInterface
{
    public function __construct(private array $arrOrder = [], private mixed $counterNr = null, private array $flex_parameters = [])
    {
    }

    public function parse(): ?string
    {
        System::getContainer()->get(InvoiceRecordService::class)->getInvoiceRecord($this->arrOrder, (string) $this->counterNr);

        return null;
    }
}
