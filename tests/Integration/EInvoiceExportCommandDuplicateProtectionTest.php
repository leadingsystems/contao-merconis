<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/StandardInvoiceScriptTestSupport.php';

use DateTimeImmutable;
use LeadingSystems\MerconisBundle\Command\EInvoiceExportCommand;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingDocumentWriter;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\StandardInvoiceScriptTestEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Duplikatschutz des Console-Befehls mit echter Erzeugung aus einem Fixture
 * (`spec/product/27-e-invoicing.md`, Abschnitt 3.6, "Bereits ausgestellte
 * Rechnung"; Impl 0035).
 */
final class EInvoiceExportCommandDuplicateProtectionTest extends TestCase
{
    use StandardInvoiceScriptTestEnvironment;

    private const FIXTURE_ID = 'S7-EINV-005';

    private const INVOICE_NUMBER = '2026120330';

    private const NOW = '2026-12-03 10:00:00';

    private const OUTPUT_DIRECTORY = 'files/einvoice-export';

    private const GENERATED_FILES = 'files/merconisfiles/dynamicAttachmentFiles/generatedFiles/';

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

    /**
     * @return iterable<string, array{0: list<string>, 1: array<string, string>}>
     */
    public static function issuedEInvoiceProvider(): iterable
    {
        $hybrid = [self::GENERATED_FILES . 'invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf', self::GENERATED_FILES . 'invoice_' . self::INVOICE_NUMBER . '.pdf'];
        $xml = [self::GENERATED_FILES . 'invoice-' . self::INVOICE_NUMBER . '.xml', self::GENERATED_FILES . 'invoice_' . self::INVOICE_NUMBER . '.pdf'];
        $hybridWithSuffix = [self::GENERATED_FILES . 'invoice-' . self::INVOICE_NUMBER . '-zugferd-0a1b2c3d.pdf'];
        $xmlWithSuffix = [self::GENERATED_FILES . 'invoice-' . self::INVOICE_NUMBER . '-9f8e7d6c.xml'];

        yield 'hybrid, same number' => [$hybrid, ['--invoice-number' => self::INVOICE_NUMBER]];
        yield 'hybrid, other number' => [$hybrid, ['--invoice-number' => '2026120399']];
        yield 'hybrid, without number' => [$hybrid, []];
        yield 'xml, same number, format xml' => [$xml, ['--invoice-number' => self::INVOICE_NUMBER, '--format' => 'xml']];
        yield 'xml, other number, format hybrid' => [$xml, ['--invoice-number' => '2026120399', '--format' => 'hybrid']];
        yield 'xml, without number, format both' => [$xml, ['--format' => 'both']];
        yield 'hybrid with collision suffix' => [$hybridWithSuffix, ['--invoice-number' => self::INVOICE_NUMBER]];
        yield 'xml with collision suffix' => [$xmlWithSuffix, ['--format' => 'xml']];
    }

    /**
     * @dataProvider issuedEInvoiceProvider
     *
     * @param list<string>          $sentAttachmentPaths
     * @param array<string, string> $options
     */
    #[DataProvider('issuedEInvoiceProvider')]
    public function testSentEInvoiceFileBlocksEveryGeneration(array $sentAttachmentPaths, array $options): void
    {
        $this->sentMessageAttachmentPaths = [$sentAttachmentPaths];
        $issuedEInvoicePath = $sentAttachmentPaths[0];

        [$exitCode, $display] = $this->executeCommand($options);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString(
            '[EINVOICING_ALREADY_ISSUED] An e-invoice has already been sent for this order: ' . $issuedEInvoicePath . '. ',
            $display
        );
        self::assertDirectoryDoesNotExist($this->projectDir . '/' . self::OUTPUT_DIRECTORY);
        self::assertCount(1, $this->contaoLogger->records);
        self::assertStringContainsString('Entry point: manual generation.', $this->contaoLogger->records[0]['message']);
        self::assertStringContainsString('[EINVOICING_ALREADY_ISSUED]', $this->contaoLogger->records[0]['message']);
        self::assertSame([], $this->failureReporter->sentEmails);
    }

    public function testFailureReasonNamesTheFilesOfAllSentMessages(): void
    {
        $this->sentMessageAttachmentPaths = [
            [self::GENERATED_FILES . 'invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf', self::GENERATED_FILES . 'invoice_' . self::INVOICE_NUMBER . '.pdf'],
            [],
            [self::GENERATED_FILES . 'invoice-2026120331.xml'],
        ];

        [$exitCode, $display] = $this->executeCommand([]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString(
            'An e-invoice has already been sent for this order: '
            . self::GENERATED_FILES . 'invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf, '
            . self::GENERATED_FILES . 'invoice-2026120331.xml. The stored file serves as the duplicate.',
            $display
        );
        self::assertStringNotContainsString('invoice_' . self::INVOICE_NUMBER . '.pdf', $display);
    }

    /**
     * Eine nach Abschnitt 3.9 ohne Rechnungsanhänge versendete Nachricht und
     * eine Nachricht nur mit klassischer PDF-Rechnung haben keine
     * E-Rechnungs-Datei abgelegt.
     */
    public function testMessagesWithoutEInvoiceFileLeaveTheGenerationPossible(): void
    {
        $this->sentMessageAttachmentPaths = [[], [self::GENERATED_FILES . 'invoice_' . self::INVOICE_NUMBER . '.pdf']];

        [$exitCode] = $this->executeCommand(['--invoice-number' => self::INVOICE_NUMBER]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(
            ['invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf', 'invoice-' . self::INVOICE_NUMBER . '.xml'],
            $this->fileNamesIn(self::OUTPUT_DIRECTORY)
        );
        self::assertSame([], $this->contaoLogger->records);
    }

    /**
     * Die Dateien der manuellen Erzeugung im Ausgabeverzeichnis sind nicht
     * versendet und blockieren eine weitere manuelle Erzeugung nicht.
     */
    public function testFilesOfAnEarlierManualGenerationDoNotBlock(): void
    {
        [$firstExitCode] = $this->executeCommand(['--invoice-number' => self::INVOICE_NUMBER]);
        [$secondExitCode] = $this->executeCommand(['--invoice-number' => self::INVOICE_NUMBER]);

        self::assertSame(Command::SUCCESS, $firstExitCode);
        self::assertSame(Command::SUCCESS, $secondExitCode);
        self::assertCount(4, $this->fileNamesIn(self::OUTPUT_DIRECTORY));
    }

    /**
     * @param array<string, string> $options
     *
     * @return array{0: int, 1: string}
     */
    private function executeCommand(array $options): array
    {
        $this->bootScriptContainer(self::NOW);
        $commandTester = new CommandTester(new EInvoiceExportCommand(
            $this->orderDocumentGenerator,
            new EInvoicingDocumentWriter($this->projectDir),
            $this->failureReporter,
            new MockClock(new DateTimeImmutable(self::NOW)),
            $this->issuedEInvoiceFinder
        ));

        $exitCode = $commandTester->execute(['order-number' => (string) $this->orderData['orderNr']] + $options);

        return [$exitCode, $commandTester->getDisplay()];
    }
}
