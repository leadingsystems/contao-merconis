<?php
declare(strict_types=1);

namespace Merconis\Core;

use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceAttachmentInterface;
use LeadingSystems\MerconisBundle\Tests\Support\InvoiceMessageTestScriptOutput;

/**
 * Testscript: erklärt sich als Rechnungsanhang, liefert eine Datei, ruft den
 * Rechnungsdatensatz aber nicht ab.
 */
class dynamicAttachment_s7test_nofetch implements InvoiceAttachmentInterface
{
    public function __construct(private array $arrOrder = [], private mixed $counterNr = null, private array $flex_parameters = [])
    {
    }

    public function parse(): ?string
    {
        return InvoiceMessageTestScriptOutput::write('nofetch', $this->counterNr, 'without invoice record');
    }
}
