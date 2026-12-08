<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';
require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingVisiblePartTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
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
 * Zahlungskonditionen der Erzeugung stammen nur von der Zahlungsmethode;
 * der Generator lädt keine Mitgliedergruppe, auch wenn sie abweichende Werte
 * trägt (Spec 27, Abschnitt 6.2; Impl 0032).
 */
final class OrderEInvoicingDocumentGeneratorPaymentTermsTest extends TestCase
{
    private const FIXTURE_ID = 'S1-EINV-001';

    private const INVOICE_NUMBER = 'RE-2026-1032';

    private string $projectDir;

    /**
     * @var array<string, mixed>
     */
    private array $orderData;

    /**
     * @var list<string>
     */
    private array $executedQueries = [];

    private MockObject&Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = sys_get_temp_dir() . '/merconis-einvoice-payment-terms-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);
        EInvoicingLanguageFileLoaderStub::reset();

        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput(self::FIXTURE_ID);

        $orderData['memberGroupInfo_id'] = '2';
        $this->orderData = $orderData;
        EInvoicingConfigStub::$values = $shopSettings;

        $taxRateRows = [];

        foreach ($taxRates as $taxRateId => $taxRate) {
            $taxRateRows[] = ['id' => (string) $taxRateId] + $taxRate;
        }

        $taxRateResult = $this->createMock(Result::class);
        $taxRateResult->method('fetchAllAssociative')->willReturn($taxRateRows);

        $memberGroupWithPaymentTerms = [
            'id' => '2',
            'lsShopEinvoicingPaymentTermsDays' => '0',
            'lsShopEinvoicingPaymentTermsNote' => 'Sofort fällig.',
            'lsShopEinvoicingPaymentTermsNote_de' => 'Sofort fällig.',
            'lsShopEinvoicingPaymentTermsNote_en' => 'Due immediately.',
        ];

        $this->connection = $this->createMock(Connection::class);
        $this->connection->method('executeQuery')->willReturn($taxRateResult);
        $this->connection->method('fetchOne')->willReturn((string) $orderData['id']);
        $this->connection
            ->method('fetchAssociative')
            ->willReturnCallback(function (string $query) use ($paymentMethod, $shippingMethod, $memberGroupWithPaymentTerms): array|false {
                $this->executedQueries[] = $query;

                return match (true) {
                    str_contains($query, 'tl_ls_shop_payment_methods') => $paymentMethod,
                    str_contains($query, 'tl_ls_shop_shipping_methods') => $shippingMethod,
                    str_contains($query, 'tl_member_group') => $memberGroupWithPaymentTerms,
                    default => false,
                };
            });
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingConfigStub::$values = [];

        parent::tearDown();
    }

    public function testGeneratedDocumentTakesPaymentTermsFromThePaymentMethodOnly(): void
    {
        $generatedDocument = $this->createDocumentGenerator()->generateForOrderId(
            (int) $this->orderData['id'],
            self::INVOICE_NUMBER,
            new DateTimeImmutable('2026-12-03')
        );

        $document = new \DOMDocument();
        $document->loadXML($generatedDocument->xmlContent);
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
        $xpath->registerNamespace('udt', 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100');

        self::assertSame(
            'Zahlbar innerhalb von 14 Tagen netto.',
            $xpath->evaluate('string(//ram:SpecifiedTradePaymentTerms/ram:Description)')
        );
        self::assertSame(
            '20261217',
            $xpath->evaluate('string(//ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime/udt:DateTimeString)')
        );
        self::assertStringNotContainsString('Sofort fällig.', $generatedDocument->xmlContent);
        $this->assertNoMemberGroupQuery();
    }

    public function testSemanticInvoiceTakesPaymentTermsFromThePaymentMethodOnly(): void
    {
        $semanticInvoice = $this->createDocumentGenerator()->buildSemanticInvoiceForOrderId(
            (int) $this->orderData['id'],
            self::INVOICE_NUMBER,
            new DateTimeImmutable('2026-12-03')
        );

        self::assertSame('Zahlbar innerhalb von 14 Tagen netto.', $semanticInvoice->payment['termsNote']);
        self::assertSame('2026-12-17', $semanticInvoice->payment['dueDate']?->format('Y-m-d'));
        $this->assertNoMemberGroupQuery();
    }

    private function assertNoMemberGroupQuery(): void
    {
        self::assertNotSame([], $this->executedQueries);

        foreach ($this->executedQueries as $query) {
            self::assertStringNotContainsString('tl_member_group', $query);
        }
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
