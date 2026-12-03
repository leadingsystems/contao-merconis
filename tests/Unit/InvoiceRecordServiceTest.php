<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';
require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingTestServices.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use horstoeko\zugferd\ZugferdDocumentPdfReader;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\InvoiceMessageDispatch;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\InvoiceMessageDispatchContext;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingFailureException;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceRecordService;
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
use Symfony\Component\Clock\MockClock;

/**
 * Abruf des Rechnungsdatensatzes und Erzeugung von Hybrid-Datei und reinem
 * XML aus einem Datensatz (ADR 0008, Entscheidungen 1, 2 und 4;
 * `spec/product/27-e-invoicing.md`, Abschnitt 3.8).
 */
final class InvoiceRecordServiceTest extends TestCase
{
    use EInvoicingTestServices;

    private const FIXTURE_ID = 'S7-EINV-005';

    private const SEPA_FIXTURE_ID = 'S3-EINV-001';

    private const INVOICE_NUMBER = 'RE-2026/0903';

    private const NOW = '2026-12-03 23:59:30';

    /**
     * @var array<string, mixed>
     */
    private array $orderData;

    /**
     * @var array<string, mixed>
     */
    private array $paymentMethod;

    /**
     * @var array<string, mixed>
     */
    private array $shippingMethod;

    /**
     * @var array<int|string, array<string, mixed>>
     */
    private array $taxRates;

    /**
     * @var array<string, mixed>|false
     */
    private array|false $memberRecord = false;

    /**
     * @var list<string>
     */
    private array $snapshotUpdates = [];

    private bool $languageStringsExisted = false;

    private mixed $originalLanguageStrings = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $this->originalLanguageStrings = $GLOBALS['TL_LANG'] ?? null;
        EInvoicingLanguageFileLoaderStub::reset();
        $this->loadFixture(self::FIXTURE_ID);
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

    public function testRecordIsTheCompleteModelForOrderAndInvoiceNumberWithTheRetrievalTimeAsInvoiceDate(): void
    {
        $invoiceRecord = $this->createService()->getInvoiceRecord(['id' => $this->orderData['id']], self::INVOICE_NUMBER);

        self::assertSame(self::INVOICE_NUMBER, $invoiceRecord->invoiceNumber);
        self::assertSame((string) $this->orderData['orderNr'], $invoiceRecord->orderNumber);
        self::assertSame(self::NOW, $invoiceRecord->invoiceDate->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-03', $invoiceRecord->deliveryDate->format('Y-m-d'));
        self::assertSame('2026-12-17', $invoiceRecord->payment['dueDate']?->format('Y-m-d'));
        self::assertSame('3', $invoiceRecord->buyer['identifier']);
        self::assertSame('8999', $invoiceRecord->seller['identifier']);
        self::assertSame('3 ' . self::INVOICE_NUMBER, $invoiceRecord->payment['remittanceInformation']);
        self::assertNotSame([], $invoiceRecord->payment['sellerAccounts']);
        self::assertNotSame([], $invoiceRecord->lineItems);
        self::assertNotSame([], $invoiceRecord->taxSummaries);
    }

    public function testOrderIdIsTakenFromTheOrderArrayOfTheScript(): void
    {
        $invoiceRecord = $this->createService()->getInvoiceRecord(['id' => (string) $this->orderData['id'], 'orderNr' => 'ignored'], self::INVOICE_NUMBER);

        self::assertSame((string) $this->orderData['orderNr'], $invoiceRecord->orderNumber);
    }

    public function testMissingOrderIdIsAFailureOfTheLayer(): void
    {
        foreach ([[], ['id' => '0'], ['id' => 'abc']] as $order) {
            $failure = $this->captureFailure(fn () => $this->createService()->getInvoiceRecord($order, self::INVOICE_NUMBER));

            self::assertSame(EInvoicingErrorCode::ORDER_ID_MISSING, $failure->failureReasons[0]->code);
        }
    }

    public function testMissingInvoiceNumberIsAFailureOfTheLayer(): void
    {
        foreach ([null, '', '  '] as $invoiceNumber) {
            $failure = $this->captureFailure(fn () => $this->createService()->getInvoiceRecord(['id' => $this->orderData['id']], $invoiceNumber));

            self::assertSame(EInvoicingErrorCode::INVOICE_NUMBER_MISSING, $failure->failureReasons[0]->code);
        }
    }

    public function testInvalidRecordIsReportedWithTheValidationReasons(): void
    {
        EInvoicingConfigStub::$values['ls_shop_einvoicingSellerName'] = '';

        $failure = $this->captureFailure(fn () => $this->createService()->getInvoiceRecord(['id' => $this->orderData['id']], self::INVOICE_NUMBER));

        self::assertSame(EInvoicingErrorCode::MISSING_BT_27, $failure->failureReasons[0]->code);
    }

    public function testHybridDocumentAndXmlDocumentAreGeneratedFromTheSameRecord(): void
    {
        $service = $this->createService();
        $invoiceRecord = $service->getInvoiceRecord(['id' => $this->orderData['id']], self::INVOICE_NUMBER);

        $hybridDocument = $service->generateHybridDocument($invoiceRecord);
        $xmlDocument = $service->generateXmlDocument($invoiceRecord);

        self::assertSame('invoice-RE-2026-0903-zugferd.pdf', $hybridDocument->fileName);
        self::assertSame('invoice-RE-2026-0903.xml', $xmlDocument->fileName);
        self::assertStringStartsWith('%PDF-', $hybridDocument->pdfContent);
        self::assertSame($xmlDocument->xmlContent, $hybridDocument->xmlContent);
        self::assertSame(trim($xmlDocument->xmlContent), trim((string) ZugferdDocumentPdfReader::getXmlFromContent($hybridDocument->pdfContent)));
        self::assertSame((new ZugferdXmlGenerator())->generate($invoiceRecord), $xmlDocument->xmlContent);
        self::assertStringContainsString('<ram:ID>' . self::INVOICE_NUMBER . '</ram:ID>', $xmlDocument->xmlContent);
        self::assertStringContainsString('<udt:DateTimeString format="102">20261203</udt:DateTimeString>', $xmlDocument->xmlContent);
    }

    public function testVisibleHtmlOfTheScriptIsUsedForTheHybridDocument(): void
    {
        $service = $this->createService();
        $invoiceRecord = $service->getInvoiceRecord(['id' => $this->orderData['id']], self::INVOICE_NUMBER);

        $hybridDocument = $service->generateHybridDocument($invoiceRecord, '<p>Sichtbarer Teil des Scripts</p>');

        self::assertStringStartsWith('%PDF-', $hybridDocument->pdfContent);
    }

    public function testMandateFallbackIsWrittenBackOnlyAfterGenerationFromTheRecordAndOnlyOnce(): void
    {
        $this->loadFixture(self::SEPA_FIXTURE_ID);
        $this->orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = '';
        $this->orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = '';
        $this->memberRecord = [
            EInvoicingSnapshotFields::MEMBER_MANDATE_REFERENCE_FIELD => 'MANDATE-2026-0903',
            EInvoicingSnapshotFields::MEMBER_DEBTOR_IBAN_FIELD => 'DE44500105175407324931',
        ];
        $service = $this->createService();

        $invoiceRecord = $service->getInvoiceRecord(['id' => $this->orderData['id']], self::INVOICE_NUMBER);

        self::assertSame('MANDATE-2026-0903', $invoiceRecord->payment['mandateReference']);
        self::assertSame([], $this->snapshotUpdates);

        $service->generateXmlDocument($invoiceRecord);
        self::assertSame(['tl_ls_shop_orders'], $this->snapshotUpdates);

        $service->generateHybridDocument($invoiceRecord);
        self::assertSame(['tl_ls_shop_orders'], $this->snapshotUpdates);
    }

    public function testRecordWithoutGenerationWritesNoMandateDataBack(): void
    {
        $this->loadFixture(self::SEPA_FIXTURE_ID);
        $this->orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = '';
        $this->orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = '';
        $this->memberRecord = [
            EInvoicingSnapshotFields::MEMBER_MANDATE_REFERENCE_FIELD => 'MANDATE-2026-0903',
            EInvoicingSnapshotFields::MEMBER_DEBTOR_IBAN_FIELD => 'DE44500105175407324931',
        ];
        $service = $this->createService();

        $service->getInvoiceRecord(['id' => $this->orderData['id']], self::INVOICE_NUMBER);
        $otherRecord = $service->getInvoiceRecord(['id' => $this->orderData['id']], self::INVOICE_NUMBER);
        $service->generateXmlDocument($otherRecord);

        self::assertSame(['tl_ls_shop_orders'], $this->snapshotUpdates);
    }

    public function testRunningScriptOfADispatchGetsTheInvoiceRecordOfTheDispatchAndEveryAccessIsRegistered(): void
    {
        $dispatchContext = new InvoiceMessageDispatchContext();
        $service = $this->createService($dispatchContext);
        $dispatch = $this->activateDispatch($dispatchContext, $service->getInvoiceRecord(['id' => $this->orderData['id']], self::INVOICE_NUMBER));

        $dispatch->startAttachment('files/script.php');
        $invoiceRecord = $service->getInvoiceRecord(['id' => $this->orderData['id']], 'OTHER-NUMBER');
        $service->generateXmlDocument($invoiceRecord);
        $dispatch->finishAttachment(true);

        self::assertSame($dispatch->getInvoiceRecord(), $invoiceRecord);
        self::assertSame(
            [['scriptFile' => 'files/script.php', 'fileDelivered' => true, 'fingerprints' => [$dispatch->getFingerprint(), $dispatch->getFingerprint()]]],
            $dispatch->getAttachments()
        );
        self::assertStringEndsWith(':' . $dispatch->dispatchId, (string) $dispatch->getFingerprint());
    }

    public function testOwnInvoiceRecordWithTheSameContentHasADifferentFingerprint(): void
    {
        $dispatchContext = new InvoiceMessageDispatchContext();
        $service = $this->createService($dispatchContext);
        $ownInvoiceRecord = $service->getInvoiceRecord(['id' => $this->orderData['id']], self::INVOICE_NUMBER);
        $dispatch = $this->activateDispatch($dispatchContext, $service->getInvoiceRecord(['id' => $this->orderData['id']], self::INVOICE_NUMBER));

        $dispatch->startAttachment('files/script.php');
        $service->generateHybridDocument($ownInvoiceRecord);
        $dispatch->finishAttachment(true);

        $ownFingerprint = $dispatch->getAttachments()[0]['fingerprints'][0];
        self::assertSame(serialize($dispatch->getInvoiceRecord()), serialize($ownInvoiceRecord));
        self::assertNotSame($dispatch->getFingerprint(), $ownFingerprint);
        self::assertSame(strstr((string) $dispatch->getFingerprint(), ':', true), strstr($ownFingerprint, ':', true));
    }

    public function testScriptOfAnotherOrderDuringADispatchDeterminesItsOwnInvoiceRecord(): void
    {
        $dispatchContext = new InvoiceMessageDispatchContext();
        $service = $this->createService($dispatchContext);
        $dispatch = new InvoiceMessageDispatch((int) $this->orderData['id'] + 1, 4, false, new DateTimeImmutable(self::NOW));
        $dispatch->setInvoiceRecord($service->getInvoiceRecord(['id' => $this->orderData['id']], self::INVOICE_NUMBER));
        $dispatchContext->activate($dispatch);

        $dispatch->startAttachment('files/script.php');
        $invoiceRecord = $service->getInvoiceRecord(['id' => $this->orderData['id']], self::INVOICE_NUMBER);
        $dispatch->finishAttachment(true);

        self::assertNotSame($dispatch->getInvoiceRecord(), $invoiceRecord);
        self::assertNotSame([$dispatch->getFingerprint()], $dispatch->getAttachments()[0]['fingerprints']);
    }

    public function testWithoutRunningScriptNothingIsRegisteredAndTheRecordIsDeterminedAsUsual(): void
    {
        $dispatchContext = new InvoiceMessageDispatchContext();
        $service = $this->createService($dispatchContext);
        $dispatch = $this->activateDispatch($dispatchContext, $service->getInvoiceRecord(['id' => $this->orderData['id']], self::INVOICE_NUMBER));

        $invoiceRecord = $service->getInvoiceRecord(['id' => $this->orderData['id']], self::INVOICE_NUMBER);
        $service->generateXmlDocument($invoiceRecord);

        self::assertNotSame($dispatch->getInvoiceRecord(), $invoiceRecord);
        self::assertSame([], $dispatch->getAttachments());
    }

    private function activateDispatch(InvoiceMessageDispatchContext $dispatchContext, SemanticInvoice $invoiceRecord): InvoiceMessageDispatch
    {
        $dispatch = new InvoiceMessageDispatch((int) $this->orderData['id'], 4, false, new DateTimeImmutable(self::NOW));
        $dispatch->setInvoiceRecord($invoiceRecord);
        $dispatch->setInvoiceNumber(self::INVOICE_NUMBER);
        $dispatchContext->activate($dispatch);

        return $dispatch;
    }

    private function loadFixture(string $fixtureId): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);

        $this->orderData = $orderData;
        $this->paymentMethod = $paymentMethod;
        $this->shippingMethod = $shippingMethod;
        $this->taxRates = $taxRates;
        EInvoicingConfigStub::$values = $shopSettings;
    }

    private function captureFailure(callable $operation): EInvoicingFailureException
    {
        try {
            $operation();
        } catch (EInvoicingFailureException $failure) {
            return $failure;
        }

        self::fail('Expected an EInvoicingFailureException.');
    }

    private function createService(?InvoiceMessageDispatchContext $dispatchContext = null): InvoiceRecordService
    {
        return new InvoiceRecordService(
            $this->createOrderDocumentGenerator(),
            new MockClock(new DateTimeImmutable(self::NOW)),
            $dispatchContext ?? new InvoiceMessageDispatchContext()
        );
    }

    private function createOrderDocumentGenerator(): OrderEInvoicingDocumentGenerator
    {
        $framework = EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class));
        $taxRateRows = [];

        foreach ($this->taxRates as $taxRateId => $taxRate) {
            $taxRateRows[] = ['id' => (string) $taxRateId] + $taxRate;
        }

        $taxRateResult = $this->createMock(Result::class);
        $taxRateResult->method('fetchAllAssociative')->willReturn($taxRateRows);

        /** @var MockObject&Connection $connection */
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willReturn($taxRateResult);
        $connection
            ->method('fetchAssociative')
            ->willReturnCallback(fn (string $query): array|false => match (true) {
                str_contains($query, '`tl_member`') => $this->memberRecord,
                str_contains($query, 'tl_ls_shop_payment_methods') => $this->paymentMethod,
                str_contains($query, 'tl_ls_shop_shipping_methods') => $this->shippingMethod,
                default => false,
            });
        $connection
            ->method('update')
            ->willReturnCallback(function (string $table): int {
                $this->snapshotUpdates[] = $table;

                return 1;
            });

        return new class(
            $this->orderData,
            $framework,
            $connection,
            $this->createSemanticInvoiceBuilder(),
            new ZugferdDocumentGenerator(
                new ZugferdXmlGenerator(),
                new VisibleInvoiceHtmlRenderer(),
                new ZugferdHybridPdfGenerator(sys_get_temp_dir() . '/merconis-invoice-record-service-tests')
            ),
            new SepaMandateFallbackResolver($connection, new NullLogger(), new EInvoicingFailureReasonFormatter($framework)),
            new EInvoicingFieldMappingResolver(sys_get_temp_dir() . '/merconis-invoice-record-service-no-project')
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
}
