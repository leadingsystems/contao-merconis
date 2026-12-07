<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/InvoiceMessageDispatchTestSupport.php';

use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingShopSettingsCallbacks;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\MessageDispatchOutcome;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceAttachmentDeclaration;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\PdfTextRecorder;
use LeadingSystems\MerconisBundle\Tests\Support\RecordingOrderMessages;
use LeadingSystems\MerconisBundle\Tests\Support\RecordingTcpdf;
use LeadingSystems\MerconisBundle\Tests\Support\StandardInvoiceScriptTestEnvironment;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * Das Codebeispiel für ein projekteigenes Rechnungsscript in
 * `pcf-migrations/003-einvoicing-invoice-messages-and-payment-data.md`
 * (POST-DEPLOY 4) ist lauffähig: Es erklärt sich als Rechnungsanhang, ruft
 * im Nachrichtenversand den Rechnungsdatensatz des Versandvorgangs ab und
 * druckt dessen Werte (Impl 0037; ADR 0008, Entscheidungen 1, 3 und 4). Das
 * Beispiel wird aus der Migration gelesen, damit Dokumentation und Test
 * nicht auseinanderlaufen.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ManualMigration003ProjectInvoiceExampleTest extends TestCase
{
    use StandardInvoiceScriptTestEnvironment;

    private const MIGRATION_FILE = __DIR__ . '/../../pcf-migrations/003-einvoicing-invoice-messages-and-payment-data.md';

    private const EXAMPLE_CLASS = 'Merconis\\Core\\dynamicAttachment_projectInvoice_01';

    private const EXAMPLE_SCRIPT = 'files/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_projectInvoice_01.php';

    private const STANDARD_INVOICE_SCRIPT = 'files/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_invoice_01.php';

    private const EINVOICE_SCRIPT = 'files/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_einvoice_01.php';

    private const MESSAGE_TYPE_ID = 4;

    private const INVOICE_NUMBER = 'RE-2026-0815';

    /**
     * Zwei Verkäuferkonten, Gastbestellung, Zahlungsziel 14 Tage.
     */
    private const FIXTURE_ID = 'S7-EINV-003';

    protected function setUp(): void
    {
        parent::setUp();

        RecordingOrderMessages::defineLogConstants();
        $this->setUpStandardInvoiceScriptEnvironment();
        $this->loadFixture(self::FIXTURE_ID);
        EInvoicingConfigStub::$values['ls_shop_ownEmailAddress'] = 'shop@example.org';
        $GLOBALS['TL_LANGUAGE'] = 'de';
        unset($GLOBALS['MERCONIS_HOOKS']);

        $examplePath = $this->projectDir . '/' . self::EXAMPLE_SCRIPT;
        mkdir(dirname($examplePath), 0775, true);
        file_put_contents($examplePath, self::extractProjectInvoiceExample());
        $this->linkFile(self::STANDARD_INVOICE_SCRIPT, __DIR__ . '/../../src/Resources/contao/installerResources/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_invoice_01.php');
        $this->linkFile(self::EINVOICE_SCRIPT, __DIR__ . '/../../pcf-migrations/002-deploy-dynamic-attachment-einvoice-script/dynamicAttachment_einvoice_01.php');
        $this->linkFile(
            'files/merconisfiles/theme/dynamicAttachmentFiles/images/invoice_background_01.gif',
            __DIR__ . '/../../src/Resources/contao/installerResources/merconisfiles/dynamicAttachmentFiles/images/invoice_background_01.gif'
        );
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TL_LANGUAGE']);
        $this->tearDownStandardInvoiceScriptEnvironment();

        parent::tearDown();
    }

    public function testTheExampleDeclaresItselfAsInvoiceAttachment(): void
    {
        require_once $this->projectDir . '/' . self::EXAMPLE_SCRIPT;

        self::assertTrue(InvoiceAttachmentDeclaration::isDeclaredBy(self::EXAMPLE_CLASS));
    }

    public function testInAnInvoiceMessageTheExampleIsSentTogetherWithTheStandardInvoiceAndTheEInvoice(): void
    {
        $this->bootScriptContainer();
        $orderMessages = RecordingOrderMessages::create(
            $this->orderData,
            [self::MESSAGE_TYPE_ID => ['id' => self::MESSAGE_TYPE_ID, 'alias' => 'invoice', 'sendWhen' => 'manual', 'useCounter' => '1']],
            [41 => $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::EINVOICE_SCRIPT, self::EXAMPLE_SCRIPT])]
        );

        $orderMessages->sendMessages();

        $results = $orderMessages->getDispatchResults();
        self::assertCount(1, $results);
        self::assertSame(MessageDispatchOutcome::SENT, $results[0]->outcome);
        self::assertTrue($results[0]->invoiceMessage);
        self::assertSame([], $results[0]->failureReasons);
        self::assertCount(1, $orderMessages->deliveredMessages);
        self::assertCount(3, $orderMessages->deliveredMessages[0]['attachedFiles']);

        $dynamicAttachmentPaths = $orderMessages->savedMessages[0]['dynamicAttachmentPaths'];
        self::assertCount(3, $dynamicAttachmentPaths);
        self::assertMatchesRegularExpression(
            '~^files/merconisfiles/dynamicAttachmentFiles/generatedFiles/project-invoice_' . self::INVOICE_NUMBER . '_[0-9a-f]{8}\.pdf$~',
            $dynamicAttachmentPaths[2]
        );
        self::assertStringStartsWith('%PDF-', (string) file_get_contents($this->projectDir . '/' . $dynamicAttachmentPaths[2]));
        self::assertSame([], $this->errorLogger->records);
        self::assertSame([], array_values(array_filter(
            $this->contaoLogger->records,
            static fn (array $record): bool => $record['level'] === LogLevel::ERROR
        )));
        self::assertSame([], $this->failureReporter->sentEmails);
    }

    public function testTheExamplePrintsTheValuesOfAKnownOpenInvoiceRecord(): void
    {
        $this->bootScriptContainer();
        $invoiceRecord = $this->invoiceRecordService->getInvoiceRecord($this->orderData, self::INVOICE_NUMBER);

        self::assertSame(
            [
                'LS-Vorname LS-Nachname',
                'LS-Strasse 123',
                '12345 LS-Stadt',
                'Nummer: ' . self::INVOICE_NUMBER,
                'Datum: 03.12.2026',
                'Leistungsdatum: 03.12.2026',
                'Kunden-Nr.: -',
                'Zahlbar innerhalb von 14 Tagen netto.',
                'Fällig am: 17.12.2026',
                'Bankverbindung',
                'IBAN: DE02120300000000202051, BIC: BYLADEM1001, Kontoinhaber: Merconis GmbH',
                'IBAN: DE48660400180220870000, BIC: COBADEFFXXX, Kontoinhaber: Merconis GmbH Zweitkonto',
                'Verwendungszweck: ' . self::INVOICE_NUMBER,
            ],
            $this->printedTexts($invoiceRecord)
        );
    }

    public function testTheExamplePrintsCompanyAndContactNameOfTheBuyerAsEnteredText(): void
    {
        $this->orderData['customerData']['personalData']['company'] = 'M&amp;M O&#39;Brien &#40;Handel&#41; GmbH';
        $this->bootScriptContainer();
        $invoiceRecord = $this->invoiceRecordService->getInvoiceRecord($this->orderData, self::INVOICE_NUMBER);

        self::assertSame(
            ["M&M O'Brien (Handel) GmbH", 'LS-Vorname LS-Nachname', 'LS-Strasse 123', '12345 LS-Stadt'],
            array_slice($this->printedTexts($invoiceRecord), 0, 4)
        );
    }

    public function testTheExamplePrintsPaidAmountsAndTheFixedTextOfAPaidInvoiceRecordWithoutDueDate(): void
    {
        EInvoicingConfigStub::$values[EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD] = '2';
        EInvoicingConfigStub::$values[EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD] = serialize(['payed']);
        EInvoicingConfigStub::$values[EInvoicingShopSettingsCallbacks::SELLER_IDENTIFIER_FIELD] = 'LIEF-0815';
        $this->orderData['status02'] = 'payed';
        $this->orderData['customerNr'] = '42';
        $this->bootScriptContainer();
        $invoiceRecord = $this->invoiceRecordService->getInvoiceRecord($this->orderData, self::INVOICE_NUMBER);

        $printedTexts = $this->printedTexts($invoiceRecord);

        self::assertContains('Kunden-Nr.: 42', $printedTexts);
        self::assertContains('Lieferanten-Nr.: LIEF-0815', $printedTexts);
        self::assertContains('Bereits bezahlt: ' . str_replace('.', ',', sprintf('%.2f', $invoiceRecord->totals['prepaidAmount'])) . ' €', $printedTexts);
        self::assertContains('Zahlbetrag: 0,00 €', $printedTexts);
        self::assertContains('Der Rechnungsbetrag ist bereits beglichen.', $printedTexts);
        self::assertSame([], array_values(array_filter(
            $printedTexts,
            static fn (string $printedText): bool => str_starts_with($printedText, 'Fällig am')
        )));
        self::assertContains('Verwendungszweck: ' . self::INVOICE_NUMBER, $printedTexts);
    }

    public function testWithoutInvoiceNumberTheExampleCreatesNoFileAndLogsTheReason(): void
    {
        $this->bootScriptContainer();
        require_once $this->projectDir . '/' . self::EXAMPLE_SCRIPT;
        $exampleClass = self::EXAMPLE_CLASS;

        self::assertNull((new $exampleClass($this->orderData, null, []))->parse());
        self::assertCount(1, $this->errorLogger->records);
        self::assertStringContainsString('EINVOICING_INVOICE_NUMBER_MISSING', $this->errorLogger->records[0]['message']);
        self::assertSame([], glob($this->projectDir . '/files/merconisfiles/dynamicAttachmentFiles/generatedFiles/project-invoice_*') ?: []);
    }

    /**
     * Der einzige PHP-Block der Migration, der das Projekt-Script definiert.
     */
    private static function extractProjectInvoiceExample(): string
    {
        $migration = (string) file_get_contents(self::MIGRATION_FILE);
        preg_match_all('/^```php\n(.*?)^```$/ms', $migration, $phpBlocks);

        $exampleBlocks = array_values(array_filter(
            $phpBlocks[1],
            static fn (string $phpBlock): bool => str_contains($phpBlock, 'class dynamicAttachment_projectInvoice_01 ')
        ));

        self::assertCount(1, $exampleBlocks);

        return $exampleBlocks[0];
    }

    /**
     * Ausgabe des Beispiels für einen übergebenen Datensatz über
     * `createInvoiceFile()`, mit einer aufzeichnenden TCPDF-Instanz wie in
     * den Hinweisen der Migration beschrieben.
     *
     * @return list<string>
     */
    private function printedTexts(object $invoiceRecord): array
    {
        require_once $this->projectDir . '/' . self::EXAMPLE_SCRIPT;

        $recorder = new PdfTextRecorder();
        $script = new class($this->orderData, self::INVOICE_NUMBER, [], $recorder) extends \Merconis\Core\dynamicAttachment_projectInvoice_01 {
            public function __construct($arrOrder, $counterNr, $flex_parameters, private PdfTextRecorder $recorder)
            {
                parent::__construct($arrOrder, $counterNr, $flex_parameters);
            }

            protected function createPdf()
            {
                return new RecordingTcpdf($this->recorder);
            }
        };

        $filePath = $script->createInvoiceFile($invoiceRecord);

        self::assertFileExists($this->projectDir . '/' . $filePath);

        // TCPDF schreibt den eigenen Hinweis beim Abschluss der letzten Seite.
        return array_values(array_filter(
            $recorder->texts(),
            static fn (string $printedText): bool => $printedText !== 'Powered by TCPDF (www.tcpdf.org)'
        ));
    }

    /**
     * @param list<string> $dynamicAttachments
     *
     * @return array<string, mixed>
     */
    private function messageModel(int $id, array $dynamicAttachments): array
    {
        return [
            'id' => $id,
            'pid' => self::MESSAGE_TYPE_ID,
            'flex_parameters' => '',
            'senderAddress' => 'shop@example.org',
            'useHTML' => '',
            'useRawtext' => '1',
            'externalImages' => '',
            'sendToCustomerAddress1' => '',
            'customerDataType1' => '',
            'customerDataField1' => '',
            'sendToCustomerAddress2' => '',
            'customerDataType2' => '',
            'customerDataField2' => '',
            'sendToMemberAddress' => '',
            'sendToSpecificAddress' => '1',
            'specificAddress' => 'customer@example.org',
            'messageLanguage' => 'de',
            'multilanguage' => [
                'subject' => 'Rechnung ##counterNr##',
                'content_rawtext' => 'Rechnung',
                'dynamicAttachments' => serialize($dynamicAttachments),
                'attachments' => serialize([]),
            ],
        ];
    }

    private function linkFile(string $relativePath, string $sourceFile): void
    {
        $targetPath = $this->projectDir . '/' . $relativePath;

        if (!is_dir(dirname($targetPath))) {
            mkdir(dirname($targetPath), 0775, true);
        }

        symlink((string) realpath($sourceFile), $targetPath);
    }
}
