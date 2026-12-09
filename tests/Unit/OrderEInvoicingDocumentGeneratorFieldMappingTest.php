<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';
require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingTestServices.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFieldMappingResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\OrderEInvoicingDocumentGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SepaMandateFallbackResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\VisibleInvoiceHtmlRenderer;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdDocumentGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdHybridPdfGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFailureTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingTestServices;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Die gemeinsame Schicht lädt die Mapping-Datei relativ zum Projektverzeichnis
 * und nutzt sie für beide Einstiegsmethoden; eine ungültige Datei verhindert
 * die Erzeugung ohne Rückfall und ohne Zurückschreiben der Mandatsdaten.
 */
final class OrderEInvoicingDocumentGeneratorFieldMappingTest extends TestCase
{
    use EInvoicingTestServices;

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

    /**
     * @var list<string>
     */
    private array $fetchAssociativeQueries = [];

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
            ->willReturnCallback(function (string $query) use ($paymentMethod, $shippingMethod): array|false {
                $this->fetchAssociativeQueries[] = $query;

                return match (true) {
                    str_contains($query, 'tl_ls_shop_payment_methods') => $paymentMethod,
                    str_contains($query, 'tl_ls_shop_shipping_methods') => $shippingMethod,
                    str_contains($query, 'tl_member_group') => [
                        'lsShopEinvoicingPaymentTermsDays' => '30',
                        'lsShopEinvoicingPaymentTermsNote' => 'Gruppe',
                        'lsShopEinvoicingPaymentTermsNote_de' => 'Gruppe de',
                        'lsShopEinvoicingPaymentTermsNote_en' => 'Group en',
                    ],
                    str_contains($query, '`tl_member`') => [
                        EInvoicingSnapshotFields::MEMBER_MANDATE_REFERENCE_FIELD => 'MANDATE-2026-0002',
                        EInvoicingSnapshotFields::MEMBER_DEBTOR_IBAN_FIELD => 'DE44500105175407324931',
                    ],
                    default => false,
                };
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

    public function testGenerationTakesPaymentTermsFromThePaymentMethodAndDoesNotReadTheMemberGroup(): void
    {
        $this->orderData['memberGroupInfo_id'] = '1';
        $this->orderData['customerLanguage'] = 'de';

        $semanticInvoice = $this->createDocumentGenerator()->buildSemanticInvoiceForOrderId(
            (int) $this->orderData['id'],
            self::INVOICE_NUMBER,
            new \DateTimeImmutable('2026-12-03')
        );

        self::assertSame('Zahlbar in 12 Tagen.', $semanticInvoice->payment['termsNote']);
        self::assertSame(0, $semanticInvoice->payment['termsDays']);
        self::assertSame('2026-12-03', $semanticInvoice->payment['dueDate']?->format('Y-m-d'));
        self::assertSame(
            [],
            array_values(array_filter(
                $this->fetchAssociativeQueries,
                static fn (string $query): bool => str_contains($query, 'tl_member_group')
            ))
        );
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
            $this->createSemanticInvoiceBuilder(),
            new ZugferdDocumentGenerator(
                new ZugferdXmlGenerator(),
                new VisibleInvoiceHtmlRenderer(),
                new ZugferdHybridPdfGenerator($this->projectDir . '/var/cache')
            ),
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
                SepaMandateFallbackResolver $sepaMandateFallbackResolver,
                EInvoicingFieldMappingResolver $fieldMappingResolver,
            ) {
                parent::__construct(
                    $framework,
                    $connection,
                    $semanticInvoiceBuilder,
                    $documentGenerator,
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
