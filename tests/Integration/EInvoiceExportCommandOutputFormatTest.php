<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/StandardInvoiceScriptTestSupport.php';

use DateTimeImmutable;
use horstoeko\zugferd\ZugferdDocumentPdfReader;
use LeadingSystems\MerconisBundle\Command\EInvoiceExportCommand;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingDocumentWriter;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\StandardInvoiceScriptTestEnvironment;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Option `--format` des Console-Befehls mit echter Erzeugung aus einem
 * Fixture (`spec/product/27-e-invoicing.md`, Abschnitte 3.2, 3.5 und 3.6;
 * Impl 0035).
 */
final class EInvoiceExportCommandOutputFormatTest extends TestCase
{
    use StandardInvoiceScriptTestEnvironment;

    private const FIXTURE_ID = 'S7-EINV-005';

    private const INVOICE_NUMBER = '2026120330';

    private const NOW = '2026-12-03 10:00:00';

    private const OUTPUT_DIRECTORY = 'files/einvoice-export';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStandardInvoiceScriptEnvironment();
        $this->loadFixture(self::FIXTURE_ID);
        EInvoicingConfigStub::$values['ls_shop_ownEmailAddress'] = 'shop@example.org';
    }

    protected function tearDown(): void
    {
        $this->tearDownStandardInvoiceScriptEnvironment();

        parent::tearDown();
    }

    public function testWithoutFormatBothFilesAreCreatedWithTheSameXml(): void
    {
        [$exitCode, $display] = $this->executeCommand([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(
            ['invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf', 'invoice-' . self::INVOICE_NUMBER . '.xml'],
            $this->fileNamesIn(self::OUTPUT_DIRECTORY)
        );
        self::assertSame(
            trim($this->exportedFile('invoice-' . self::INVOICE_NUMBER . '.xml')),
            trim((string) ZugferdDocumentPdfReader::getXmlFromContent($this->exportedFile('invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf')))
        );
        self::assertStringContainsString('XML: ' . self::OUTPUT_DIRECTORY . '/invoice-' . self::INVOICE_NUMBER . '.xml', $display);
        self::assertStringContainsString('PDF: ' . self::OUTPUT_DIRECTORY . '/invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf', $display);
        self::assertSame([], $this->contaoLogger->records);
    }

    public function testBothIsTheSameAsWithoutFormat(): void
    {
        [$exitCode] = $this->executeCommand(['--format' => 'both']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(
            ['invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf', 'invoice-' . self::INVOICE_NUMBER . '.xml'],
            $this->fileNamesIn(self::OUTPUT_DIRECTORY)
        );
    }

    public function testHybridCreatesOnlyTheHybridDocument(): void
    {
        [$exitCode, $display] = $this->executeCommand(['--format' => 'hybrid']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(['invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf'], $this->fileNamesIn(self::OUTPUT_DIRECTORY));
        self::assertStringStartsWith('%PDF-', $this->exportedFile('invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf'));
        self::assertStringNotContainsString('XML:', $display);
    }

    public function testXmlCreatesOnlyThePureXml(): void
    {
        [$exitCode, $display] = $this->executeCommand(['--format' => 'xml']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(['invoice-' . self::INVOICE_NUMBER . '.xml'], $this->fileNamesIn(self::OUTPUT_DIRECTORY));
        self::assertStringContainsString('<ram:ID>' . self::INVOICE_NUMBER . '</ram:ID>', $this->exportedFile('invoice-' . self::INVOICE_NUMBER . '.xml'));
        self::assertStringNotContainsString('PDF:', $display);
    }

    public function testWithoutInvoiceNumberTheOrderNumberIsTheInvoiceNumber(): void
    {
        $orderNumber = (string) $this->orderData['orderNr'];
        [$exitCode, $display] = $this->executeCommand(['--format' => 'xml'], null);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(['invoice-' . $orderNumber . '.xml'], $this->fileNamesIn(self::OUTPUT_DIRECTORY));
        self::assertStringContainsString('Invoice number: ' . $orderNumber, $display);
    }

    public function testXmlIsCreatedEvenIfTheHybridDocumentCouldNotBeCreated(): void
    {
        $this->blockHybridPdfGeneration();

        [$exitCode] = $this->withSuppressedWarnings(fn () => $this->executeCommand(['--format' => 'xml']));

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(['invoice-' . self::INVOICE_NUMBER . '.xml'], $this->fileNamesIn(self::OUTPUT_DIRECTORY));
    }

    public function testHybridAndBothFailWithoutAnyFileIfTheHybridDocumentCouldNotBeCreated(): void
    {
        $this->blockHybridPdfGeneration();

        foreach (['hybrid', 'both'] as $format) {
            [$exitCode, $display] = $this->withSuppressedWarnings(fn () => $this->executeCommand(['--format' => $format]));

            self::assertSame(Command::FAILURE, $exitCode, $format);
            self::assertStringContainsString('[EINVOICING_RUNTIME_ERROR]', $display, $format);
            self::assertDirectoryDoesNotExist($this->projectDir . '/' . self::OUTPUT_DIRECTORY, $format);
        }
    }

    public function testInvalidFormatCreatesNoFileAndEndsWithAFailure(): void
    {
        [$exitCode, $display] = $this->executeCommand(['--format' => 'pdf']);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('[EINVOICING_INVALID_OUTPUT_FORMAT] The output format "pdf" is invalid.', $display);
        self::assertDirectoryDoesNotExist($this->projectDir . '/' . self::OUTPUT_DIRECTORY);
        self::assertCount(1, $this->contaoLogger->records);
        self::assertStringContainsString('Entry point: manual generation.', $this->contaoLogger->records[0]['message']);
        self::assertSame([], $this->failureReporter->sentEmails);
    }

    public function testExistingFilesAreKeptAndTheNewFilesGetARandomSuffix(): void
    {
        $this->executeCommand([]);
        $firstXml = $this->exportedFile('invoice-' . self::INVOICE_NUMBER . '.xml');
        $firstPdf = $this->exportedFile('invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf');

        [$exitCode, $display] = $this->executeCommand([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $fileNames = $this->fileNamesIn(self::OUTPUT_DIRECTORY);
        self::assertCount(4, $fileNames);
        self::assertCount(1, preg_grep('/^invoice-' . self::INVOICE_NUMBER . '-[0-9a-f]{8}\.xml$/', $fileNames));
        self::assertCount(1, preg_grep('/^invoice-' . self::INVOICE_NUMBER . '-zugferd-[0-9a-f]{8}\.pdf$/', $fileNames));
        self::assertMatchesRegularExpression('/XML: .*invoice-' . self::INVOICE_NUMBER . '-[0-9a-f]{8}\.xml/', $display);
        self::assertSame($firstXml, $this->exportedFile('invoice-' . self::INVOICE_NUMBER . '.xml'));
        self::assertSame($firstPdf, $this->exportedFile('invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf'));
    }

    /**
     * @param array<string, string> $options
     *
     * @return array{0: int, 1: string}
     */
    private function executeCommand(array $options, ?string $invoiceNumber = self::INVOICE_NUMBER): array
    {
        $this->bootScriptContainer(self::NOW);
        $commandTester = new CommandTester(new EInvoiceExportCommand(
            $this->orderDocumentGenerator,
            new EInvoicingDocumentWriter($this->projectDir),
            $this->failureReporter,
            new MockClock(new DateTimeImmutable(self::NOW)),
            $this->issuedEInvoiceFinder
        ));

        $input = ['order-number' => (string) $this->orderData['orderNr']] + $options;

        if ($invoiceNumber !== null) {
            $input['--invoice-number'] = $invoiceNumber;
        }

        $exitCode = $commandTester->execute($input);

        return [$exitCode, $commandTester->getDisplay()];
    }

    private function exportedFile(string $fileName): string
    {
        return (string) file_get_contents($this->projectDir . '/' . self::OUTPUT_DIRECTORY . '/' . $fileName);
    }
}
