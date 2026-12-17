<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';
require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingVisiblePartTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFieldMappingResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingVisibleCommentResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\OrderEInvoicingDocumentGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SepaMandateFallbackResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\VisibleInvoicePartRenderer;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdDocumentGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdHybridPdfGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFailureTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingVisiblePartTestSupport;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Die gemeinsame Schicht lädt die Mapping-Datei und die Kommentar-Datei
 * relativ zum Projektverzeichnis und nutzt sie für beide Einstiegsmethoden;
 * eine ungültige Datei verhindert die Erzeugung ohne Rückfall und ohne
 * Zurückschreiben der Mandatsdaten.
 */
final class OrderEInvoicingDocumentGeneratorFieldMappingTest extends TestCase
{
    private const FIXTURE_ID = 'S3-EINV-001';

    private const INVOICE_NUMBER = 'RE-2026-MAPPING';

    private string $projectDir;

    /**
     * @var array<string, mixed>
     */
    private array $orderData;

    /**
     * @var list<string>
     */
    private array $snapshotUpdates = [];

    private MockObject&Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = sys_get_temp_dir() . '/merconis-einvoice-generator-mapping-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);
        EInvoicingLanguageFileLoaderStub::reset();

        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput(self::FIXTURE_ID);

        $orderData['customerData']['personalData']['kommission'] = 'KOM-4711';
        $orderData['customerData']['personalData']['strasse'] = 'Hauptstraße';
        $orderData['customerData']['personalData']['hausnummer'] = '12a';
        $this->orderData = $orderData;
        EInvoicingConfigStub::$values = $shopSettings;

        $taxRateRows = [];

        foreach ($taxRates as $taxRateId => $taxRate) {
            $taxRateRows[] = ['id' => (string) $taxRateId] + $taxRate;
        }

        $taxRateResult = $this->createMock(Result::class);
        $taxRateResult->method('fetchAllAssociative')->willReturn($taxRateRows);

        $this->connection = $this->createMock(Connection::class);
        $this->connection->method('executeQuery')->willReturn($taxRateResult);
        $this->connection->method('fetchOne')->willReturn((string) $orderData['id']);
        $this->connection
            ->method('fetchAssociative')
            ->willReturnCallback(static fn (string $query): array|false => match (true) {
                str_contains($query, 'tl_ls_shop_payment_methods') => $paymentMethod,
                str_contains($query, 'tl_ls_shop_shipping_methods') => $shippingMethod,
                str_contains($query, '`tl_member`') => [
                    EInvoicingSnapshotFields::MEMBER_MANDATE_REFERENCE_FIELD => 'MANDATE-2026-0002',
                    EInvoicingSnapshotFields::MEMBER_DEBTOR_IBAN_FIELD => 'DE44500105175407324931',
                ],
                default => false,
            });
        $this->connection
            ->method('update')
            ->willReturnCallback(function (string $table): int {
                $this->snapshotUpdates[] = $table;

                return 1;
            });
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingConfigStub::$values = [];

        parent::tearDown();
    }

    public function testWithoutMappingFileTheStandardMappingIsUsed(): void
    {
        $generatedDocument = $this->createDocumentGenerator()->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER);

        self::assertStringContainsString('<ram:LineOne>LS-Strasse 123</ram:LineOne>', $generatedDocument->xmlContent);
        self::assertStringContainsString('<ram:ID>3</ram:ID>', $generatedDocument->xmlContent);
        self::assertStringNotContainsString('<ram:BuyerReference>', $generatedDocument->xmlContent);
    }

    public function testMappingFileIsUsedByBothEntryMethods(): void
    {
        $this->writeMappingFile("<?php\n\nreturn ['street' => ['strasse', 'hausnummer'], 'buyerReference' => 'kommission'];\n");
        $documentGenerator = $this->createDocumentGenerator();

        $documents = [
            $documentGenerator->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER),
            $documentGenerator->generateForOrderNumber((string) $this->orderData['orderNr'], self::INVOICE_NUMBER),
        ];

        foreach ($documents as $generatedDocument) {
            self::assertStringContainsString('<ram:BuyerReference>KOM-4711</ram:BuyerReference>', $generatedDocument->xmlContent);
            self::assertStringContainsString('<ram:LineOne>Hauptstraße 12a</ram:LineOne>', $generatedDocument->xmlContent);
        }

        $semanticInvoice = $documentGenerator->buildSemanticInvoiceForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER);

        self::assertSame('KOM-4711', $semanticInvoice->buyerReference);
        self::assertSame('Hauptstraße 12a', $semanticInvoice->buyer['street']);
    }

    /**
     * Beide Einstiegsmethoden erzeugen den sichtbaren Teil in der Schicht und
     * laden dafür die Sprachdateien in der Sprache der Bestellung (ADR 0008).
     */
    public function testBothEntryMethodsRenderTheVisiblePartInTheOrderLanguage(): void
    {
        $documentGenerator = $this->createDocumentGenerator();
        $expectedLanguageFileCalls = [
            ['default', null, false],
            ['einvoicing', null, false],
            ['default', 'de', true],
            ['einvoicing', 'de', true],
        ];

        $documentGenerator->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER);

        self::assertSame($expectedLanguageFileCalls, EInvoicingLanguageFileLoaderStub::$calls);

        EInvoicingLanguageFileLoaderStub::reset();
        $documentGenerator->generateForOrderNumber((string) $this->orderData['orderNr'], self::INVOICE_NUMBER);

        self::assertSame($expectedLanguageFileCalls, EInvoicingLanguageFileLoaderStub::$calls);
    }

    public function testOrderWithoutCustomerLanguageRendersTheVisiblePartInEnglish(): void
    {
        $this->orderData['customerLanguage'] = '';

        $this->createDocumentGenerator()->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER);

        self::assertSame(
            [['default', null, false], ['einvoicing', null, false], ['default', 'en', true], ['einvoicing', 'en', true]],
            EInvoicingLanguageFileLoaderStub::$calls
        );
    }

    public function testInvalidMappingFilePreventsGenerationWithoutFallbackOnBothEntryMethods(): void
    {
        $this->writeMappingFile("<?php\n\nreturn ['strasse' => 'street'];\n");
        $documentGenerator = $this->createDocumentGenerator();

        $operations = [
            fn () => $documentGenerator->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER),
            fn () => $documentGenerator->generateForOrderNumber((string) $this->orderData['orderNr'], self::INVOICE_NUMBER),
        ];

        foreach ($operations as $operation) {
            $generationException = $this->captureGenerationException($operation);

            self::assertCount(1, $generationException->failureReasons);
            self::assertSame(EInvoicingErrorCode::FIELD_MAPPING_INVALID, $generationException->failureReasons[0]->code);
            self::assertSame(['key' => 'strasse'], $generationException->failureReasons[0]->parameters);
        }
    }

    public function testInvalidMappingFileWritesNoMandateDataBack(): void
    {
        $this->orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = '';
        $this->orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = '';
        $this->writeMappingFile("<?php\n\nreturn ['street' => null];\n");

        $this->captureGenerationException(
            fn () => $this->createDocumentGenerator()->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER)
        );

        self::assertSame([], $this->snapshotUpdates);
    }

    /**
     * Die Kommentar-Datei wirkt wie die Mapping-Datei in beiden
     * Einstiegsmethoden; ihr Text erscheint nur im sichtbaren Teil, nicht im
     * XML (Spec 27, Abschnitt 3.9).
     */
    public function testCommentFileIsUsedByBothEntryMethodsButNotTakenIntoTheXml(): void
    {
        $this->writeCommentFile("<?php\n\nreturn static fn (array \$orderData, string \$language): string => '<p>Kommentar-Marker-4711</p>';\n");
        $documentGenerator = $this->createDocumentGenerator();

        $documents = [
            $documentGenerator->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER),
            $documentGenerator->generateForOrderNumber((string) $this->orderData['orderNr'], self::INVOICE_NUMBER),
        ];

        foreach ($documents as $generatedDocument) {
            self::assertStringStartsWith('%PDF-', $generatedDocument->pdfContent);
            self::assertStringNotContainsString('Kommentar-Marker-4711', $generatedDocument->xmlContent);
        }
    }

    public function testInvalidCommentFilePreventsGenerationOnBothEntryMethodsWithoutMandateWriteBack(): void
    {
        $this->orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = '';
        $this->orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = '';
        $this->writeCommentFile("<?php\n\nreturn static function (array \$orderData, string \$language): string {\n    throw new \\RuntimeException('Kommentar kaputt');\n};\n");
        $documentGenerator = $this->createDocumentGenerator();

        $operations = [
            fn () => $documentGenerator->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER),
            fn () => $documentGenerator->generateForOrderNumber((string) $this->orderData['orderNr'], self::INVOICE_NUMBER),
        ];

        foreach ($operations as $operation) {
            $generationException = $this->captureGenerationException($operation);

            self::assertCount(1, $generationException->failureReasons);
            self::assertSame(EInvoicingErrorCode::VISIBLE_COMMENT_INVALID, $generationException->failureReasons[0]->code);
            self::assertSame(
                ['file' => EInvoicingVisibleCommentResolver::COMMENT_FILE_PATH, 'failureType' => EInvoicingVisibleCommentResolver::FAILURE_TYPE_CALL_FAILED],
                $generationException->failureReasons[0]->parameters
            );
        }

        self::assertSame([], $this->snapshotUpdates);
    }

    private function writeCommentFile(string $content): void
    {
        $commentFilePath = $this->projectDir . '/' . EInvoicingVisibleCommentResolver::COMMENT_FILE_PATH;

        if (!is_dir(dirname($commentFilePath))) {
            mkdir(dirname($commentFilePath), 0775, true);
        }

        file_put_contents($commentFilePath, $content);
    }

    private function writeMappingFile(string $content): void
    {
        $mappingFilePath = $this->projectDir . '/' . EInvoicingFieldMappingResolver::MAPPING_FILE_PATH;

        mkdir(dirname($mappingFilePath), 0775, true);
        file_put_contents($mappingFilePath, $content);
    }

    private function captureGenerationException(callable $operation): EInvoicingGenerationException
    {
        try {
            $operation();
        } catch (EInvoicingGenerationException $generationException) {
            return $generationException;
        }

        self::fail('Expected an EInvoicingGenerationException.');
    }

    private function createDocumentGenerator(): OrderEInvoicingDocumentGenerator
    {
        $framework = EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class));
        $orderData = $this->orderData;

        return new class(
            $orderData,
            $framework,
            $this->connection,
            new SemanticInvoiceBuilder(),
            new ZugferdDocumentGenerator(
                new ZugferdXmlGenerator(),
                new ZugferdHybridPdfGenerator($this->projectDir . '/var/cache')
            ),
            EInvoicingVisiblePartTestSupport::createRenderer($framework, $this->projectDir),
            new SepaMandateFallbackResolver($this->connection, new NullLogger(), new EInvoicingFailureReasonFormatter($framework)),
            new EInvoicingFieldMappingResolver($this->projectDir)
        ) extends OrderEInvoicingDocumentGenerator {
            /**
             * @param array<string, mixed> $orderData
             */
            public function __construct(
                private readonly array $orderData,
                ContaoFramework $framework,
                Connection $connection,
                SemanticInvoiceBuilder $semanticInvoiceBuilder,
                ZugferdDocumentGenerator $documentGenerator,
                VisibleInvoicePartRenderer $visiblePartRenderer,
                SepaMandateFallbackResolver $sepaMandateFallbackResolver,
                EInvoicingFieldMappingResolver $fieldMappingResolver,
            ) {
                parent::__construct(
                    $framework,
                    $connection,
                    $semanticInvoiceBuilder,
                    $documentGenerator,
                    $visiblePartRenderer,
                    $sepaMandateFallbackResolver,
                    $fieldMappingResolver
                );
            }

            protected function loadOrderData(int $orderId): array
            {
                return $this->orderData;
            }
        };
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
                continue;
            }

            unlink($item->getPathname());
        }

        rmdir($path);
    }
}
