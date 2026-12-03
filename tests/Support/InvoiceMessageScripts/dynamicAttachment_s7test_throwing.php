<?php
declare(strict_types=1);

namespace Merconis\Core;

use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceAttachmentInterface;

/**
 * Testscript: erklärt sich als Rechnungsanhang und scheitert mit einer
 * Exception, wie ein Bibliotheksfehler in einem Projekt-Script.
 */
class dynamicAttachment_s7test_throwing implements InvoiceAttachmentInterface
{
    public function __construct(private array $arrOrder = [], private mixed $counterNr = null, private array $flex_parameters = [])
    {
    }

    public function parse(): ?string
    {
        throw new \RuntimeException('Library failure in project script');
    }
}
