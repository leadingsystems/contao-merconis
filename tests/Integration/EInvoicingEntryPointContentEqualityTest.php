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
 * Inhaltsgleichheit der Einstiegspunkte (`spec/product/27-e-invoicing.md`,
 * Abschnitt 3.6): Für dieselbe Bestellung und Rechnungsnummer, denselben
 * Erzeugungstag, unveränderte Stammdaten und unveränderten Zahlungsstatus
 * erzeugen Nachrichtenversand (Ausgabeform XML) und manuelle Erzeugung
 * (`--format=xml`) ein XML mit demselben Dateinamen und identischem Inhalt.
 */
final class EInvoicingEntryPointContentEqualityTest extends TestCase
{
    use StandardInvoiceScriptTestEnvironment;

    private const INVOICE_NUMBER = '2026120330';

    private const SCRIPT_OUTPUT_DIRECTORY = 'files/merconisfiles/dynamicAttachmentFiles/generatedFiles';

    private const CONSOLE_OUTPUT_DIRECTORY = 'files/einvoice-export';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStandardInvoiceScriptEnvironment();
    }

    protected function tearDown(): void
    {
        $this->tearDownStandardInvoiceScriptEnvironment();

        parent::tearDown();
    }

    /**
     * Netto mit Lieferantennummer und Kundennummer, brutto mit
     * Rundungsbetrag, SEPA-Lastschrift und Gastbestellung mit zwei Konten.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function fixtureProvider(): iterable
    {
        yield 'S7-EINV-005' => ['S7-EINV-005'];
        yield 'S7-EINV-002' => ['S7-EINV-002'];
        yield 'S7-EINV-003' => ['S7-EINV-003'];
        yield 'S3-EINV-001' => ['S3-EINV-001'];
    }

    /**
     * @dataProvider fixtureProvider
     */
    #[DataProvider('fixtureProvider')]
    public function testMessageDispatchAndManualGenerationCreateTheSameXmlOnTheSameDay(string $fixtureId): void
    {
        $this->loadFixture($fixtureId);
        EInvoicingConfigStub::$values['ls_shop_ownEmailAddress'] = 'shop@example.org';

        $this->bootScriptContainer('2026-12-03 08:15:00');
        $scriptFilePath = $this->runEInvoiceScript(self::INVOICE_NUMBER, ['einvoicingOutputFormat' => 'xml']);

        $consoleClockTime = '2026-12-03 23:59:30';
        $this->bootScriptContainer($consoleClockTime);
        $commandTester = new CommandTester(new EInvoiceExportCommand(
            $this->orderDocumentGenerator,
            new EInvoicingDocumentWriter($this->projectDir),
            $this->failureReporter,
            new MockClock(new DateTimeImmutable($consoleClockTime)),
            $this->issuedEInvoiceFinder
        ));
        $exitCode = $commandTester->execute([
            'order-number' => (string) $this->orderData['orderNr'],
            '--invoice-number' => self::INVOICE_NUMBER,
            '--format' => 'xml',
        ]);

        self::assertSame(Command::SUCCESS, $exitCode, $commandTester->getDisplay());
        self::assertSame(self::SCRIPT_OUTPUT_DIRECTORY . '/invoice-' . self::INVOICE_NUMBER . '.xml', $scriptFilePath);
        self::assertSame(['invoice-' . self::INVOICE_NUMBER . '.xml'], $this->fileNamesIn(self::CONSOLE_OUTPUT_DIRECTORY));
        self::assertSame(
            file_get_contents($this->projectDir . '/' . $scriptFilePath),
            file_get_contents($this->projectDir . '/' . self::CONSOLE_OUTPUT_DIRECTORY . '/invoice-' . self::INVOICE_NUMBER . '.xml')
        );
    }

    public function testAnotherGenerationDayChangesTheContent(): void
    {
        $this->loadFixture('S7-EINV-005');

        $this->bootScriptContainer('2026-12-03 23:59:30');
        $firstFilePath = $this->runEInvoiceScript(self::INVOICE_NUMBER, ['einvoicingOutputFormat' => 'xml']);
        $this->bootScriptContainer('2026-12-04 00:00:30');
        $secondFilePath = $this->runEInvoiceScript(self::INVOICE_NUMBER, ['einvoicingOutputFormat' => 'xml']);

        self::assertNotSame(
            file_get_contents($this->projectDir . '/' . $firstFilePath),
            file_get_contents($this->projectDir . '/' . $secondFilePath)
        );
    }
}
