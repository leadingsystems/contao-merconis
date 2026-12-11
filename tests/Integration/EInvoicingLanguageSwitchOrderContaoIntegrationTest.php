<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/EInvoicingContaoLanguageTestSupport.php';
require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingVisiblePartTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingDcaHook;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingContaoLanguageTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingVisiblePartTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reihenfolge beim Sprachwechsel (Impl 0049, "Tests") mit dem echten
 * Contao-Sprachdatei-Lader: `einvoicing` ist im Request noch nicht geladen;
 * der Renderer des sichtbaren Teils bzw. der Formatierer der Fehlergründe
 * läuft, danach der DCA-Hook für `tl_ls_shop_product`. Aktuelle Sprache ist
 * `de`.
 */
final class EInvoicingLanguageSwitchOrderContaoIntegrationTest extends TestCase
{
    private const CURRENT_LANGUAGE = 'de';

    private ContaoFramework $framework;

    private string $projectDir;

    /**
     * @var array<string, mixed>
     */
    private array $languageState;

    protected function setUp(): void
    {
        parent::setUp();

        $this->framework = EInvoicingContaoLanguageTestSupport::bootHostProjectContainer()->get('contao.framework');
        $this->languageState = EInvoicingContaoLanguageTestSupport::captureLanguageState();
        $this->projectDir = sys_get_temp_dir() . '/merconis-language-switch-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);
        EInvoicingContaoLanguageTestSupport::startRequestInLanguage(self::CURRENT_LANGUAGE);
        unset($GLOBALS['TL_DCA']['tl_ls_shop_product']);
    }

    protected function tearDown(): void
    {
        rmdir($this->projectDir);
        unset($GLOBALS['TL_DCA']['tl_ls_shop_product']);
        EInvoicingContaoLanguageTestSupport::restoreLanguageState($this->languageState);

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function orderLanguageProvider(): iterable
    {
        yield 'Sprache der Bestellung gleich der aktuellen Sprache' => ['de'];
        yield 'andere Sprache der Bestellung' => ['en'];
    }

    #[DataProvider('orderLanguageProvider')]
    public function testDcaHookAfterTheRendererProvidesTheTextsOfTheCurrentLanguage(string $orderLanguage): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $invoice = (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-STAGE-004',
            new DateTimeImmutable('2026-12-11'),
            $fieldMapping
        );

        $html = EInvoicingVisiblePartTestSupport::createRenderer($this->framework, $this->projectDir)->render($orderData, $invoice, $orderLanguage);
        $this->runDcaHookForProducts();

        self::assertStringContainsString($orderLanguage === 'de' ? 'RECHNUNG' : 'INVOICE', $html);
        $this->assertTextsOfTheCurrentLanguage();
    }

    #[DataProvider('orderLanguageProvider')]
    public function testDcaHookAfterTheFormatterProvidesTheTextsOfTheCurrentLanguage(string $orderLanguage): void
    {
        $formattedFailureReason = (new EInvoicingFailureReasonFormatter($this->framework))->format(
            new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27),
            $orderLanguage
        );
        $this->runDcaHookForProducts();

        self::assertSame(
            $orderLanguage === 'de'
                ? '[EINVOICING_MISSING_BT_27] Der Verkäufername (BT-27) fehlt.'
                : '[EINVOICING_MISSING_BT_27] The seller name (BT-27) is missing.',
            $formattedFailureReason
        );
        $this->assertTextsOfTheCurrentLanguage();
    }

    private function runDcaHookForProducts(): void
    {
        $GLOBALS['TL_DCA']['tl_ls_shop_product'] = [
            'palettes' => ['default' => '{lsShopUnits_legend},lsShopProductQuantityUnit;'],
            'fields' => [],
        ];

        (new EInvoicingDcaHook())->onLoadDataContainer('tl_ls_shop_product');
    }

    private function assertTextsOfTheCurrentLanguage(): void
    {
        self::assertSame('Stück', $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['einvoicingUnitName']['H87']);
        self::assertSame('H87 - Stück', $GLOBALS['TL_LANG']['lsShopEinvoicing']['tl_ls_shop_product']['einvoicingUnitCodeRef']['H87']);
        self::assertSame('H87 - Stück', $GLOBALS['TL_LANG']['tl_ls_shop_product']['einvoicingUnitCodeRef']['H87']);
        self::assertSame('H87 - Stück', $GLOBALS['TL_DCA']['tl_ls_shop_product']['fields']['einvoicingUnitCode']['reference']['H87']);
        self::assertSame(
            'Mengeneinheitencode (EN 16931)',
            $GLOBALS['TL_DCA']['tl_ls_shop_product']['fields']['einvoicingUnitCode']['label'][0]
        );
    }
}
