<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use LeadingSystems\MerconisBundle\EInvoicing\Model\GeneratedXmlDocument;
use LeadingSystems\MerconisBundle\EInvoicing\Model\GeneratedZugferdDocument;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingDocumentWriter;
use PHPUnit\Framework\TestCase;

/**
 * Dateinamen und Kollisionssuffix beider Ausgabeformen
 * (`spec/product/27-e-invoicing.md`, Abschnitt 3.5).
 */
final class EInvoicingDocumentWriterTest extends TestCase
{
    /**
     * Muster des Duplikatschutzes der Console (Impl 0035).
     */
    private const HYBRID_FILE_NAME_PATTERN = '/^invoice-.+-zugferd(-[0-9a-f]{8})?\.pdf$/';

    private const XML_FILE_NAME_PATTERN = '/^invoice-.+(-[0-9a-f]{8})?\.xml$/';

    private string $projectDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = sys_get_temp_dir() . '/merconis-einvoice-writer-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->projectDir . '/export/*') ?: [] as $filePath) {
            unlink($filePath);
        }

        if (is_dir($this->projectDir . '/export')) {
            rmdir($this->projectDir . '/export');
        }

        rmdir($this->projectDir);

        parent::tearDown();
    }

    public function testXmlIsWrittenUnderItsOwnFileNameNotDerivedFromThePdfName(): void
    {
        $xmlPath = (new EInvoicingDocumentWriter($this->projectDir))->writeXml(
            new GeneratedXmlDocument('invoice-RE-1.xml', '<xml>payload</xml>'),
            'export'
        );

        self::assertSame('export/invoice-RE-1.xml', $xmlPath);
        self::assertSame('<xml>payload</xml>', file_get_contents($this->projectDir . '/' . $xmlPath));
        self::assertSame(['invoice-RE-1.xml'], $this->exportedFileNames());
    }

    public function testExistingXmlIsKeptAndTheNewXmlGetsARandomSuffix(): void
    {
        $writer = new EInvoicingDocumentWriter($this->projectDir);

        $firstPath = $writer->writeXml(new GeneratedXmlDocument('invoice-RE-1.xml', '<xml>first</xml>'), 'export');
        $secondPath = $writer->writeXml(new GeneratedXmlDocument('invoice-RE-1.xml', '<xml>second</xml>'), 'export');

        self::assertSame('export/invoice-RE-1.xml', $firstPath);
        self::assertMatchesRegularExpression('/^export\/invoice-RE-1-[0-9a-f]{8}\.xml$/', $secondPath);
        self::assertSame('<xml>first</xml>', file_get_contents($this->projectDir . '/' . $firstPath));
        self::assertSame('<xml>second</xml>', file_get_contents($this->projectDir . '/' . $secondPath));
        self::assertMatchesRegularExpression(self::XML_FILE_NAME_PATTERN, basename($secondPath));
    }

    public function testExistingHybridDocumentIsKeptAndTheNewOneGetsARandomSuffix(): void
    {
        $writer = new EInvoicingDocumentWriter($this->projectDir);

        $firstPath = $writer->writePdf(new GeneratedZugferdDocument('invoice-RE-1-zugferd.pdf', '<xml/>', '%PDF-first'), 'export');
        $secondPath = $writer->writePdf(new GeneratedZugferdDocument('invoice-RE-1-zugferd.pdf', '<xml/>', '%PDF-second'), 'export');

        self::assertSame('export/invoice-RE-1-zugferd.pdf', $firstPath);
        self::assertMatchesRegularExpression('/^export\/invoice-RE-1-zugferd-[0-9a-f]{8}\.pdf$/', $secondPath);
        self::assertSame('%PDF-first', file_get_contents($this->projectDir . '/' . $firstPath));
        self::assertSame('%PDF-second', file_get_contents($this->projectDir . '/' . $secondPath));
        self::assertMatchesRegularExpression(self::HYBRID_FILE_NAME_PATTERN, basename($secondPath));
    }

    public function testBothFormsOfTheSameInvoiceDoNotCollide(): void
    {
        $writer = new EInvoicingDocumentWriter($this->projectDir);

        $writer->writePdf(new GeneratedZugferdDocument('invoice-RE-1-zugferd.pdf', '<xml/>', '%PDF'), 'export');
        $writer->writeXml(new GeneratedXmlDocument('invoice-RE-1.xml', '<xml/>'), 'export');

        self::assertSame(['invoice-RE-1-zugferd.pdf', 'invoice-RE-1.xml'], $this->exportedFileNames());
    }

    /**
     * @return list<string>
     */
    private function exportedFileNames(): array
    {
        $fileNames = array_map('basename', glob($this->projectDir . '/export/*') ?: []);
        sort($fileNames);

        return $fileNames;
    }
}
