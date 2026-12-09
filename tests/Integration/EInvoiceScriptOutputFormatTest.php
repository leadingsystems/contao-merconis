<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/StandardInvoiceScriptTestSupport.php';

use horstoeko\zugferd\ZugferdDocumentPdfReader;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\StandardInvoiceScriptTestEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ausgabeform des mitgelieferten E-Rechnungs-Scripts nach dem flexiblen
 * Parameter `einvoicingOutputFormat` (`spec/product/27-e-invoicing.md`,
 * Abschnitte 3.1, 3.2 und 3.5).
 */
final class EInvoiceScriptOutputFormatTest extends TestCase
{
    use StandardInvoiceScriptTestEnvironment;

    private const FIXTURE_ID = 'S7-EINV-005';

    private const INVOICE_NUMBER = '2026120330';

    private const OUTPUT_DIRECTORY = 'files/merconisfiles/dynamicAttachmentFiles/generatedFiles';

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
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function hybridParameterProvider(): iterable
    {
        yield 'no entry' => [[]];
        yield 'hybrid' => [['einvoicingOutputFormat' => 'hybrid']];
        yield 'other parameter only' => [['einvoicingOutputFormatx' => 'xml']];
    }

    /**
     * @dataProvider hybridParameterProvider
     *
     * @param array<string, mixed> $flexParameters
     */
    #[DataProvider('hybridParameterProvider')]
    public function testWithoutEntryAndWithHybridTheHybridDocumentIsCreated(array $flexParameters): void
    {
        $this->bootScriptContainer();

        $savedFilePath = $this->runEInvoiceScript(self::INVOICE_NUMBER, $flexParameters);

        self::assertSame(self::OUTPUT_DIRECTORY . '/invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf', $savedFilePath);
        self::assertSame(['invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf'], $this->fileNamesIn(self::OUTPUT_DIRECTORY));
        self::assertNotNull(ZugferdDocumentPdfReader::getXmlFromContent((string) file_get_contents($this->projectDir . '/' . $savedFilePath)));
        $this->assertNoFailureReported();
    }

    public function testXmlCreatesOnlyThePureXmlWithTheSameContentAsTheEmbeddedXml(): void
    {
        $this->bootScriptContainer();

        $savedFilePath = $this->runEInvoiceScript(self::INVOICE_NUMBER, ['einvoicingOutputFormat' => 'xml']);
        $hybridFilePath = $this->runEInvoiceScript(self::INVOICE_NUMBER);

        self::assertSame(self::OUTPUT_DIRECTORY . '/invoice-' . self::INVOICE_NUMBER . '.xml', $savedFilePath);
        $xmlContent = (string) file_get_contents($this->projectDir . '/' . $savedFilePath);
        self::assertStringStartsWith('<?xml', $xmlContent);
        self::assertStringContainsString('<ram:ID>' . self::INVOICE_NUMBER . '</ram:ID>', $xmlContent);
        self::assertSame(
            trim($xmlContent),
            trim((string) ZugferdDocumentPdfReader::getXmlFromContent((string) file_get_contents($this->projectDir . '/' . $hybridFilePath)))
        );
        $this->assertNoFailureReported();
    }

    public function testXmlIsCreatedEvenIfTheHybridDocumentCouldNotBeCreated(): void
    {
        $this->blockHybridPdfGeneration();
        $this->bootScriptContainer();

        $savedFilePath = $this->withSuppressedWarnings(
            fn () => $this->runEInvoiceScript(self::INVOICE_NUMBER, ['einvoicingOutputFormat' => 'xml'])
        );

        self::assertSame(self::OUTPUT_DIRECTORY . '/invoice-' . self::INVOICE_NUMBER . '.xml', $savedFilePath);
        self::assertSame(
            (new ZugferdXmlGenerator())->generate($this->invoiceRecordService->getInvoiceRecord($this->orderData, self::INVOICE_NUMBER)),
            file_get_contents($this->projectDir . '/' . $savedFilePath)
        );
        $this->assertNoFailureReported();
    }

    public function testHybridFailsIfTheHybridDocumentCouldNotBeCreated(): void
    {
        $this->blockHybridPdfGeneration();
        $this->bootScriptContainer();

        $savedFilePath = $this->withSuppressedWarnings(fn () => $this->runEInvoiceScript(self::INVOICE_NUMBER));

        self::assertNull($savedFilePath);
        self::assertSame([], $this->fileNamesIn(self::OUTPUT_DIRECTORY));
        self::assertCount(1, $this->contaoLogger->records);
        self::assertStringContainsString('[EINVOICING_RUNTIME_ERROR]', $this->contaoLogger->records[0]['message']);
        self::assertStringContainsString('blocking-file/mpdf', $this->contaoLogger->records[0]['message']);
    }

    /**
     * @return iterable<string, array{0: mixed, 1: string}>
     */
    public static function invalidParameterValueProvider(): iterable
    {
        yield 'console value both' => ['both', 'both'];
        yield 'upper case' => ['XML', 'XML'];
        yield 'other value' => ['pdf', 'pdf'];
        yield 'empty value' => ['', ''];
    }

    /**
     * @dataProvider invalidParameterValueProvider
     */
    #[DataProvider('invalidParameterValueProvider')]
    public function testEveryOtherValueCreatesNoEInvoiceAndReportsTheInvalidOutputFormat(mixed $parameterValue, string $reportedValue): void
    {
        $this->bootScriptContainer();

        $savedFilePath = $this->runEInvoiceScript(self::INVOICE_NUMBER, ['einvoicingOutputFormat' => $parameterValue]);

        $expectedReasonEn = '[EINVOICING_INVALID_OUTPUT_FORMAT] The output format "' . $reportedValue . '" is invalid.';
        $expectedReasonDe = '[EINVOICING_INVALID_OUTPUT_FORMAT] Die Ausgabeform "' . $reportedValue . '" ist ungültig.';

        self::assertNull($savedFilePath);
        self::assertDirectoryDoesNotExist($this->projectDir . '/' . self::OUTPUT_DIRECTORY);
        self::assertCount(1, $this->contaoLogger->records);
        self::assertStringContainsString('Entry point: message dispatch.', $this->contaoLogger->records[0]['message']);
        self::assertStringContainsString($expectedReasonEn, $this->contaoLogger->records[0]['message']);
        self::assertCount(1, $this->failureReporter->sentEmails);
        self::assertStringContainsString($expectedReasonDe, $this->failureReporter->sentEmails[0]['text']);
        self::assertStringContainsString('Rechnungsnummer: ' . self::INVOICE_NUMBER, $this->failureReporter->sentEmails[0]['text']);
    }

    public function testInvalidOutputFormatIsReportedTogetherWithOtherMissingInputs(): void
    {
        $this->bootScriptContainer();

        self::assertNull($this->runEInvoiceScript(null, ['einvoicingOutputFormat' => 'pdf']));

        self::assertCount(1, $this->contaoLogger->records);
        self::assertStringContainsString(
            '[EINVOICING_INVOICE_NUMBER_MISSING] No invoice number was provided. | [EINVOICING_INVALID_OUTPUT_FORMAT] The output format "pdf" is invalid.',
            $this->contaoLogger->records[0]['message']
        );
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: string, 2: string}>
     */
    public static function collisionProvider(): iterable
    {
        yield 'hybrid' => [[], 'invoice-' . self::INVOICE_NUMBER . '-zugferd', 'pdf'];
        yield 'xml' => [['einvoicingOutputFormat' => 'xml'], 'invoice-' . self::INVOICE_NUMBER, 'xml'];
    }

    /**
     * @dataProvider collisionProvider
     *
     * @param array<string, string> $flexParameters
     */
    #[DataProvider('collisionProvider')]
    public function testExistingFileIsKeptAndTheNewFileGetsARandomSuffix(array $flexParameters, string $baseName, string $extension): void
    {
        $this->bootScriptContainer();
        $existingFilePath = $this->projectDir . '/' . self::OUTPUT_DIRECTORY . '/' . $baseName . '.' . $extension;
        mkdir(dirname($existingFilePath), 0775, true);
        file_put_contents($existingFilePath, 'existing');

        $savedFilePath = $this->runEInvoiceScript(self::INVOICE_NUMBER, $flexParameters);

        self::assertMatchesRegularExpression(
            '/^' . preg_quote(self::OUTPUT_DIRECTORY . '/' . $baseName, '/') . '-[0-9a-f]{8}\.' . $extension . '$/',
            (string) $savedFilePath
        );
        self::assertSame('existing', file_get_contents($existingFilePath));
        self::assertNotSame('existing', file_get_contents($this->projectDir . '/' . $savedFilePath));
    }

    private function assertNoFailureReported(): void
    {
        self::assertSame([], $this->contaoLogger->records);
        self::assertSame([], $this->failureReporter->sentEmails);
    }
}
