<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';
require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingTestServices.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Result;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Model\GeneratedZugferdDocument;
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
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * Prüft Rückgriff und Zurückschreiben der Mandatsdaten über beide
 * Einstiegsmethoden des Generators mit der SEPA-Fixture `S3-EINV-001`
 * (Geschäftsfall #13). Nur die Bestellung und die Datenbankzugriffe sind
 * ersetzt; Rechnungsmodell, XML und PDF werden echt erzeugt.
 */
final class OrderEInvoicingDocumentGeneratorSepaMandateFallbackTest extends TestCase
{
    use EInvoicingTestServices;

    private const SEPA_FIXTURE_ID = 'S3-EINV-001';

    private const INVOICE_NUMBER = 'RE-2026-OA13';

    private const SNAPSHOT_MANDATE_REFERENCE = 'MANDATE-2026-0001';

    private const SNAPSHOT_DEBTOR_IBAN = 'DE89370400440532013000';

    private const MEMBER_MANDATE_REFERENCE = 'MANDATE-2026-0002';

    private const MEMBER_DEBTOR_IBAN = 'DE44500105175407324931';

    private bool $languageStringsExisted = false;

    private mixed $originalLanguageStrings = null;

    private string $pdfCacheDirectory;

    /**
     * @var array<string, mixed>
     */
    private array $orderData;

    /**
     * @var array<string, mixed>|false
     */
    private array|false $memberRecord = false;

    /**
     * @var list<string>
     */
    private array $queriedTables = [];

    /**
     * @var list<array{table: string, data: array<string, mixed>, criteria: array<string, mixed>}>
     */
    private array $snapshotUpdates = [];

    private ?DbalException $snapshotUpdateFailure = null;

    /**
     * @var list<array{level: string, message: string}>
     */
    private array $logEntries = [];

    private MockObject&Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $this->originalLanguageStrings = $GLOBALS['TL_LANG'] ?? null;
        $this->pdfCacheDirectory = sys_get_temp_dir() . '/merconis-sepa-mandate-fallback-tests';
        EInvoicingLanguageFileLoaderStub::reset();

        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput(self::SEPA_FIXTURE_ID);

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
                if (str_contains($query, '`tl_member`')) {
                    $this->queriedTables[] = 'tl_member';

                    return $this->memberRecord;
                }

                return match (true) {
                    str_contains($query, 'tl_ls_shop_payment_methods') => $paymentMethod,
                    str_contains($query, 'tl_ls_shop_shipping_methods') => $shippingMethod,
                    default => false,
                };
            });
        $this->connection
            ->method('update')
            ->willReturnCallback(function (string $table, array $data, array $criteria): int {
                if ($this->snapshotUpdateFailure !== null) {
                    throw $this->snapshotUpdateFailure;
                }

                $this->snapshotUpdates[] = ['table' => $table, 'data' => $data, 'criteria' => $criteria];

                return 1;
            });
    }

    protected function tearDown(): void
    {
        if ($this->languageStringsExisted) {
            $GLOBALS['TL_LANG'] = $this->originalLanguageStrings;
        } else {
            unset($GLOBALS['TL_LANG']);
        }

        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingConfigStub::$values = [];

        parent::tearDown();
    }

    public function testCompleteSnapshotPairIsUsedWithoutMemberLookupAndWithoutWriteBack(): void
    {
        $this->memberRecord = $this->createMemberRecord(self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN);

        $generatedDocument = $this->createDocumentGenerator()->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER);

        $this->assertDocumentContainsMandateData($generatedDocument, self::SNAPSHOT_MANDATE_REFERENCE, self::SNAPSHOT_DEBTOR_IBAN);
        self::assertSame([], $this->queriedTables);
        self::assertSame([], $this->snapshotUpdates);
        self::assertSame([], $this->logEntries);
    }

    public function testEmptySnapshotPairIsTakenFromTheMemberAndWrittenBackAfterManualGeneration(): void
    {
        $this->clearSnapshotPair();
        $this->memberRecord = $this->createMemberRecord(self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN);

        $generatedDocument = $this->createDocumentGenerator()->generateForOrderNumber(
            (string) $this->orderData['orderNr'],
            self::INVOICE_NUMBER
        );

        $this->assertDocumentContainsMandateData($generatedDocument, self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN);
        $this->assertMemberPairWrittenBack();
        self::assertCount(1, $this->logEntries);
        self::assertSame(LogLevel::INFO, $this->logEntries[0]['level']);
        self::assertStringContainsString('order "' . $this->orderData['orderNr'] . '"', $this->logEntries[0]['message']);
        self::assertStringContainsString('Entry point: manual generation.', $this->logEntries[0]['message']);
        self::assertStringContainsString(
            'Taken over: mandate reference (BT-89) "' . self::MEMBER_MANDATE_REFERENCE . '", buyer IBAN (BT-91) "' . self::MEMBER_DEBTOR_IBAN . '".',
            $this->logEntries[0]['message']
        );
        self::assertStringContainsString('Previous snapshot values: mandate reference "", buyer IBAN "".', $this->logEntries[0]['message']);
    }

    public function testMessageDispatchIsTheEntryPointOfGenerateForOrderId(): void
    {
        $this->clearSnapshotPair();
        $this->memberRecord = $this->createMemberRecord(self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN);

        $this->createDocumentGenerator()->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER);

        $this->assertMemberPairWrittenBack();
        self::assertCount(1, $this->logEntries);
        self::assertStringContainsString('Entry point: message dispatch.', $this->logEntries[0]['message']);
    }

    public function testHalfSnapshotPairIsReplacedAsAWholeByTheMemberPair(): void
    {
        $this->orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = '';
        $this->memberRecord = $this->createMemberRecord(self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN);

        $generatedDocument = $this->createDocumentGenerator()->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER);

        $this->assertDocumentContainsMandateData($generatedDocument, self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN);
        self::assertStringNotContainsString(self::SNAPSHOT_MANDATE_REFERENCE, $generatedDocument->xmlContent);
        $this->assertMemberPairWrittenBack();
        self::assertStringContainsString(
            'Previous snapshot values: mandate reference "' . self::SNAPSHOT_MANDATE_REFERENCE . '", buyer IBAN "".',
            $this->logEntries[0]['message']
        );
    }

    /**
     * @dataProvider incompleteMemberPairProvider
     *
     * @param list<EInvoicingErrorCode> $expectedMandateErrorCodes
     */
    public function testIncompleteMemberPairReportsTheExistingFailureAndWritesNothing(
        string $memberMandateReference,
        string $memberDebtorIban,
        array $expectedMandateErrorCodes,
    ): void {
        $this->orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = '';
        $this->memberRecord = $this->createMemberRecord($memberMandateReference, $memberDebtorIban);

        $validationException = $this->captureValidationException(
            fn () => $this->createDocumentGenerator()->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER)
        );

        self::assertSame($expectedMandateErrorCodes, $this->collectMandateErrorCodes($validationException));
        self::assertSame(['tl_member'], $this->queriedTables);
        self::assertSame([], $this->snapshotUpdates);
        self::assertSame([], $this->logEntries);
    }

    /**
     * @return iterable<string, array{string, string, list<EInvoicingErrorCode>}>
     */
    public static function incompleteMemberPairProvider(): iterable
    {
        yield 'IBAN fehlt am Mitglied' => [self::MEMBER_MANDATE_REFERENCE, '', [EInvoicingErrorCode::MISSING_BT_91]];
        yield 'Mandatsreferenz fehlt am Mitglied' => ['', self::MEMBER_DEBTOR_IBAN, [EInvoicingErrorCode::MISSING_BT_89]];
        yield 'beide Werte fehlen am Mitglied' => ['', '', [EInvoicingErrorCode::MISSING_BT_89, EInvoicingErrorCode::MISSING_BT_91]];
    }

    /**
     * @dataProvider orderWithoutMemberProvider
     */
    public function testOrderWithoutMemberKeepsTheExistingFailure(string $customerNumber, bool $expectsMemberLookup): void
    {
        $this->clearSnapshotPair();
        $this->orderData['customerNr'] = $customerNumber;

        $validationException = $this->captureValidationException(
            fn () => $this->createDocumentGenerator()->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER)
        );

        self::assertSame(
            [EInvoicingErrorCode::MISSING_BT_89, EInvoicingErrorCode::MISSING_BT_91],
            $this->collectMandateErrorCodes($validationException)
        );
        self::assertSame($expectsMemberLookup ? ['tl_member'] : [], $this->queriedTables);
        self::assertSame([], $this->snapshotUpdates);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function orderWithoutMemberProvider(): iterable
    {
        yield 'Gastbestellung ohne Kundennummer' => ['', false];
        yield 'Gastbestellung mit Kundennummer 0' => ['0', false];
        yield 'Mitglied nicht mehr vorhanden' => ['3', true];
    }

    public function testFailedGenerationWritesNothingBackDespiteACompleteMemberPair(): void
    {
        $this->clearSnapshotPair();
        $this->memberRecord = $this->createMemberRecord(self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN);
        EInvoicingConfigStub::$values['ls_shop_einvoicingSellerName'] = '';

        $validationException = $this->captureValidationException(
            fn () => $this->createDocumentGenerator()->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER)
        );

        self::assertSame([], $this->collectMandateErrorCodes($validationException));
        self::assertSame([], $this->snapshotUpdates);
        self::assertSame([], $this->logEntries);
    }

    public function testWriteBackFailureDoesNotPreventTheGeneratedDocument(): void
    {
        $this->clearSnapshotPair();
        $this->memberRecord = $this->createMemberRecord(self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN);
        $this->snapshotUpdateFailure = new DbalException('Lock wait timeout exceeded');

        $generatedDocument = $this->createDocumentGenerator()->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER);

        $this->assertDocumentContainsMandateData($generatedDocument, self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN);
        self::assertCount(1, $this->logEntries);
        self::assertSame(LogLevel::ERROR, $this->logEntries[0]['level']);
        self::assertStringContainsString('could not be written back to the order snapshot', $this->logEntries[0]['message']);
        self::assertStringContainsString('Lock wait timeout exceeded', $this->logEntries[0]['message']);
    }

    public function testSemanticInvoiceUsesTheMemberPairWithoutWriteBack(): void
    {
        $this->clearSnapshotPair();
        $this->memberRecord = $this->createMemberRecord(self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN);

        $semanticInvoice = $this->createDocumentGenerator()->buildSemanticInvoiceForOrderId(
            (int) $this->orderData['id'],
            self::INVOICE_NUMBER,
            new DateTimeImmutable('2026-12-01')
        );

        self::assertSame(self::MEMBER_MANDATE_REFERENCE, $semanticInvoice->payment['mandateReference']);
        self::assertSame(self::MEMBER_DEBTOR_IBAN, $semanticInvoice->payment['debtorIban']);
        self::assertSame([], $this->snapshotUpdates);
        self::assertSame([], $this->logEntries);
    }

    /**
     * Die Mandatsreferenz des Mitglieds stammt aus einem Textfeld ohne
     * `decodeEntities`; der Rechnungsdatensatz enthält den eingegebenen Text.
     */
    public function testStoredEntitiesOfTheMemberMandateReferenceAreDecodedInTheInvoiceRecord(): void
    {
        $this->clearSnapshotPair();
        $this->memberRecord = $this->createMemberRecord('MANDAT &#40;2026&#41; O&#39;Brien &amp; Co', self::MEMBER_DEBTOR_IBAN);

        $semanticInvoice = $this->createDocumentGenerator()->buildSemanticInvoiceForOrderId(
            (int) $this->orderData['id'],
            self::INVOICE_NUMBER,
            new DateTimeImmutable('2026-12-01')
        );

        self::assertSame("MANDAT (2026) O'Brien & Co", $semanticInvoice->payment['mandateReference']);
        self::assertSame(self::MEMBER_DEBTOR_IBAN, $semanticInvoice->payment['debtorIban']);
    }

    private function clearSnapshotPair(): void
    {
        $this->orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = '';
        $this->orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = '';
    }

    /**
     * @return array<string, string>
     */
    private function createMemberRecord(string $mandateReference, string $debtorIban): array
    {
        return [
            EInvoicingSnapshotFields::MEMBER_MANDATE_REFERENCE_FIELD => $mandateReference,
            EInvoicingSnapshotFields::MEMBER_DEBTOR_IBAN_FIELD => $debtorIban,
        ];
    }

    private function assertDocumentContainsMandateData(
        GeneratedZugferdDocument $generatedDocument,
        string $expectedMandateReference,
        string $expectedDebtorIban,
    ): void {
        self::assertStringContainsString(
            '<ram:DirectDebitMandateID>' . $expectedMandateReference . '</ram:DirectDebitMandateID>',
            $generatedDocument->xmlContent
        );
        self::assertStringContainsString('<ram:IBANID>' . $expectedDebtorIban . '</ram:IBANID>', $generatedDocument->xmlContent);
        self::assertStringStartsWith('%PDF-', $generatedDocument->pdfContent);
    }

    private function assertMemberPairWrittenBack(): void
    {
        self::assertSame(
            [[
                'table' => 'tl_ls_shop_orders',
                'data' => [
                    EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_COLUMN => self::MEMBER_MANDATE_REFERENCE,
                    EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_COLUMN => self::MEMBER_DEBTOR_IBAN,
                ],
                'criteria' => ['id' => (int) $this->orderData['id']],
            ]],
            $this->snapshotUpdates
        );
    }

    /**
     * @return list<EInvoicingErrorCode>
     */
    private function collectMandateErrorCodes(InvoiceValidationException $validationException): array
    {
        return array_values(array_filter(
            array_map(
                static fn (EInvoicingFailureReason $failureReason): EInvoicingErrorCode => $failureReason->code,
                $validationException->failureReasons
            ),
            static fn (EInvoicingErrorCode $errorCode): bool => in_array(
                $errorCode,
                [EInvoicingErrorCode::MISSING_BT_89, EInvoicingErrorCode::MISSING_BT_91],
                true
            )
        ));
    }

    private function captureValidationException(callable $operation): InvoiceValidationException
    {
        try {
            $operation();
        } catch (InvoiceValidationException $validationException) {
            return $validationException;
        }

        self::fail('Expected an InvoiceValidationException.');
    }

    private function createDocumentGenerator(): OrderEInvoicingDocumentGenerator
    {
        $framework = EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class));
        $logEntries = &$this->logEntries;

        $logger = new class($logEntries) extends AbstractLogger {
            /**
             * @param list<array{level: string, message: string}> $logEntries
             */
            public function __construct(private array &$logEntries)
            {
            }

            public function log($level, $message, array $context = []): void
            {
                $this->logEntries[] = ['level' => (string) $level, 'message' => (string) $message];
            }
        };

        return new OrderEInvoicingDocumentGeneratorWithOrderData(
            $this->orderData,
            $framework,
            $this->connection,
            $this->createSemanticInvoiceBuilder(),
            new ZugferdDocumentGenerator(
                new ZugferdXmlGenerator(),
                new VisibleInvoiceHtmlRenderer(),
                new ZugferdHybridPdfGenerator($this->pdfCacheDirectory)
            ),
            new SepaMandateFallbackResolver(
                $this->connection,
                $logger,
                new EInvoicingFailureReasonFormatter($framework)
            ),
            new EInvoicingFieldMappingResolver(sys_get_temp_dir() . '/merconis-sepa-mandate-fallback-without-mapping-file')
        );
    }
}

/**
 * Generator, der die Bestellung aus dem Test statt über
 * `ls_shop_generalHelper::getOrder()` bezieht.
 */
final class OrderEInvoicingDocumentGeneratorWithOrderData extends OrderEInvoicingDocumentGenerator
{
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
}
