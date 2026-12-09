<?php
declare(strict_types=1);

namespace Merconis\Core;

use LeadingSystems\MerconisBundle\Tests\Support\InvoiceMessageTestScriptOutput;

/**
 * Testscript ohne Erklärung als Rechnungsanhang, wie eine nicht umgestellte
 * Kopie der Standard-PDF; liefert eine Datei.
 */
class dynamicAttachment_s7test_undeclared
{
    public function __construct(private array $arrOrder = [], private mixed $counterNr = null, private array $flex_parameters = [])
    {
    }

    public function parse(): ?string
    {
        return InvoiceMessageTestScriptOutput::write('undeclared', $this->counterNr, 'undeclared script');
    }
}
