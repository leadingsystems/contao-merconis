<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';
require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingVisiblePartTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFieldMappingResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\OrderEInvoicingDocumentGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SepaMandateFallbackResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\VisibleInvoicePartRenderer;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdDocumentGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdHybridPdfGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFailureTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingVisiblePartTestSupport;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Der Abgleich mit der Bestellung läuft in der gemeinsamen Schicht vor der
 * XML-Erzeugung; beide Einstiegsmethoden brechen ab, ohne XML oder PDF zu
 * erzeugen (Spec 27, Abschnitte 3.2 und 3.7).
 */
final class OrderEInvoicingDocumentGeneratorOrderReconciliationTest extends TestCase
{
    private const FIXTURE_ID = 'S1-EINV-003';

    private const INVOICE_NUMBER = 'RE-2026-0923';

    private string $projectDir;

    /**
     * @var array<string, mixed>
     */
    private array $orderData;

    private MockObject&Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = sys_get_temp_dir() . '/merconis-einvoice-order-reconciliation-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);
        EInvoicingLanguageFileLoaderStub::reset();

        $this->useFixture(self::FIXTURE_ID);
    }

    private function useFixture(string $fixtureId): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);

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
                default => false,
            });
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingConfigStub::$values = [];

        parent::tearDown();
    }

    public function testConsistentOrderIsGeneratedByBothEntryMethods(): void
    {
        $documentGenerator = $this->createDocumentGenerator();

        $documents = [
            $documentGenerator->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER),
            $documentGenerator->generateForOrderNumber((string) $this->orderData['orderNr'], self::INVOICE_NUMBER),
        ];

        foreach ($documents as $generatedDocument) {
            self::assertStringContainsString('<ram:DuePayableAmount>22.60</ram:DuePayableAmount>', $generatedDocument->xmlContent);
            self::assertStringStartsWith('%PDF', $generatedDocument->pdfContent);
        }
    }

    public function testCouponOrderIsRejectedByBothEntryMethodsBeforeXmlGeneration(): void
    {
        $this->orderData['couponsUsed'] = [2 => ['title' => 'EINV-Testgutschein 10 EUR', 'amount' => -10]];
        $this->orderData['couponsTotalValue'] = '-10.0000';
        $this->orderData['invoicedAmount'] = '11.3000';

        $this->assertBothEntryMethodsFailBeforeXmlGeneration([
            [EInvoicingErrorCode::UNSUPPORTED_COUPON, []],
            [EInvoicingErrorCode::TOTALS_MISMATCH, ['invoicedAmount' => '11.30', 'roundingAmount' => '-11.30']],
        ]);
    }

    /**
     * Fall #23 mit der authentischen Bestellung des Fixtures S6-EINV-005
     * (Spec 27, Abschnitt 12.96).
     */
    public function testCouponFixtureIsRejectedByBothEntryMethodsBeforeXmlGeneration(): void
    {
        $this->useFixture('S6-EINV-005');

        $this->assertBothEntryMethodsFailBeforeXmlGeneration([
            [EInvoicingErrorCode::UNSUPPORTED_COUPON, []],
            [EInvoicingErrorCode::TOTALS_MISMATCH, ['invoicedAmount' => '11.30', 'roundingAmount' => '-10.00']],
        ]);
    }

    public function testTotalsMismatchIsRejectedByBothEntryMethodsBeforeXmlGeneration(): void
    {
        $this->orderData['invoicedAmount'] = '22.6500';

        $this->assertBothEntryMethodsFailBeforeXmlGeneration([
            [EInvoicingErrorCode::TOTALS_MISMATCH, ['invoicedAmount' => '22.65', 'roundingAmount' => '0.05']],
        ]);
    }

    /**
     * @param list<array{0: EInvoicingErrorCode, 1: array<string, string>}> $expectedFailureReasons
     */
    private function assertBothEntryMethodsFailBeforeXmlGeneration(array $expectedFailureReasons): void
    {
        $documentGenerator = $this->createDocumentGenerator();

        $operations = [
            fn () => $documentGenerator->generateForOrderId((int) $this->orderData['id'], self::INVOICE_NUMBER),
            fn () => $documentGenerator->generateForOrderNumber((string) $this->orderData['orderNr'], self::INVOICE_NUMBER),
        ];

        foreach ($operations as $operation) {
            $validationException = $this->captureValidationException($operation);

            self::assertSame(
                $expectedFailureReasons,
                array_map(
                    static fn (EInvoicingFailureReason $failureReason): array => [$failureReason->code, $failureReason->parameters],
                    $validationException->failureReasons
                )
            );
            self::assertStringEndsWith('/SemanticInvoiceBuilder.php', $validationException->getFile());
        }

        self::assertDirectoryDoesNotExist($this->projectDir . '/var/cache/mpdf');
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
