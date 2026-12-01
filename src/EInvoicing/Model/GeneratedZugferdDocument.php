<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Model;

final class GeneratedZugferdDocument
{
    public function __construct(
        public readonly string $fileName,
        public readonly string $xmlContent,
        public readonly string $pdfContent,
    ) {
    }
}
