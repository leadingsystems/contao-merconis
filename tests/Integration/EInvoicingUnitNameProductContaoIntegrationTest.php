<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/EInvoicingContaoLanguageTestSupport.php';

use Contao\System;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingUnitNameDataHook;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingContaoLanguageTestSupport;
use Merconis\Core\ls_shop_generalHelper;
use Merconis\Core\ls_shop_product;
use Merconis\Core\ls_shop_variant;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Rangfolge der ausgegebenen Mengeneinheit mit den unveränderten Gettern
 * (`spec/product/03-product-data-model.md`, Abschnitt 1.8.1; Impl 0045,
 * "Tests"): Produkt 6570 und Variante 17231 des Testsystems, Fallback-Sprache
 * `de`, Kundensprache `en`. Freitexte und Codes der Szenarien setzt ein
 * vorgeschalteter Listener am Hook nur im Speicher (Debugging 0025, Eintrag
 * 2026-12-10-O); danach läuft der registrierte Listener der Schicht. Die
 * Snapshot-Felder werden aus denselben Gettern gelesen wie in
 * `ls_shop_checkout` (`quantityUnit`, `extendedInfo['_quantityUnit']`,
 * `_hasQuantityUnit` im Hauptsprachmodus, `_quantityUnit_customerLanguage`
 * danach). Die geprüfte Variante ist die gewählte Variante. Der Request
 * liegt auf dem Container, den Contao über `System::getContainer()` nutzt;
 * die Request-Caches von Merconis (`$GLOBALS['merconis_globals']`) beginnen
 * leer.
 */
final class EInvoicingUnitNameProductContaoIntegrationTest extends TestCase
{
    private const PRODUCT_ID = 6570;
    private const VARIANT_ID = 17231;

    private ContainerInterface $container;

    /**
     * @var array<string, mixed>
     */
    private array $languageState;

    private mixed $productDataHooks;

    private mixed $previousPage;

    private mixed $merconisGlobals;

    protected function setUp(): void
    {
        parent::setUp();

        EInvoicingContaoLanguageTestSupport::bootHostProjectContainer();
        $this->container = System::getContainer();
        $this->languageState = EInvoicingContaoLanguageTestSupport::captureLanguageState();
        $this->productDataHooks = $GLOBALS['MERCONIS_HOOKS']['manipulateProductOrVariantData'] ?? null;
        $this->previousPage = $GLOBALS['objPage'] ?? null;
        $this->merconisGlobals = $GLOBALS['merconis_globals'] ?? null;
        $GLOBALS['merconis_globals'] = [];

        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->container->get('request_stack')->push($request);

        EInvoicingContaoLanguageTestSupport::startRequestInLanguage('de');
        $GLOBALS['objPage'] = (object) ['language' => 'en', 'domain' => ''];
        $GLOBALS['MERCONIS_HOOKS']['manipulateProductOrVariantData'] = [
            [EInvoicingUnitNameScenarioStub::class, 'seed'],
            [EInvoicingUnitNameDataHook::class, 'manipulateProductOrVariantData'],
        ];
    }

    protected function tearDown(): void
    {
        $this->container->get('request_stack')->pop();

        if ($this->merconisGlobals === null) {
            unset($GLOBALS['merconis_globals']);
        } else {
            $GLOBALS['merconis_globals'] = $this->merconisGlobals;
        }

        if ($this->productDataHooks === null) {
            unset($GLOBALS['MERCONIS_HOOKS']['manipulateProductOrVariantData']);
        } else {
            $GLOBALS['MERCONIS_HOOKS']['manipulateProductOrVariantData'] = $this->productDataHooks;
        }

        if ($this->previousPage === null) {
            unset($GLOBALS['objPage']);
        } else {
            $GLOBALS['objPage'] = $this->previousPage;
        }

        EInvoicingUnitNameScenarioStub::$product = [];
        EInvoicingUnitNameScenarioStub::$variant = [];
        EInvoicingContaoLanguageTestSupport::restoreLanguageState($this->languageState);

        parent::tearDown();
    }

    /**
     * Szenarien aus Debugging 0025, Eintrag 2026-12-10-O; Erwartung nach
     * Spec 03, Abschnitt 1.8.1 (Hauptsprache `de`, Kundensprache `en`).
     *
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>|null, string, string}>
     */
    public static function scenarioProvider(): iterable
    {
        yield 'P3 Produkt mit Freitext nur in de und Code' => [['freeText' => ['de' => 'Rolle'], 'code' => 'KGM'], null, 'Rolle', 'Rolle'];
        yield 'P4 Produkt nur mit Code' => [['code' => 'KGM'], null, 'Kilogramm', 'kilogram'];
        yield 'P5 Produkt ohne Angaben' => [[], null, '', ''];
        yield 'V1 Variante mit Freitext und Code, Produkt mit Freitext' => [
            ['freeText' => ['de' => 'Rolle', 'en' => 'roll'], 'code' => 'XRO'],
            ['freeText' => ['de' => 'Meter', 'en' => 'metre'], 'code' => 'MTR'],
            'Meter',
            'metre',
        ];
        yield 'V2 Variante nur mit Code, Produkt mit Freitext' => [
            ['freeText' => ['de' => 'Rolle', 'en' => 'roll'], 'code' => 'XRO'],
            ['code' => 'MTR'],
            'Meter',
            'metre',
        ];
        yield 'V3 Variante erbt, Produkt mit Freitext' => [['freeText' => ['de' => 'Rolle', 'en' => 'roll'], 'code' => 'XRO'], [], 'Rolle', 'roll'];
        yield 'V4 Variante erbt, Produkt nur mit Code' => [['code' => 'KGM'], [], 'Kilogramm', 'kilogram'];
        yield 'V5 Variante und Produkt ohne Angaben' => [[], [], '', ''];
    }

    /**
     * @param array<string, mixed> $productScenario
     * @param array<string, mixed>|null $variantScenario
     */
    #[DataProvider('scenarioProvider')]
    public function testGettersAndSnapshotFieldsFollowTheRanking(
        array $productScenario,
        ?array $variantScenario,
        string $expectedShopLanguageUnit,
        string $expectedCustomerLanguageUnit,
    ): void {
        EInvoicingUnitNameScenarioStub::$product = $productScenario;
        EInvoicingUnitNameScenarioStub::$variant = $variantScenario ?? [];
        $product = $this->loadProduct($variantScenario !== null);
        $isVariant = $variantScenario !== null;

        $product->ls_setMainLanguageMode(true);
        $snapshotQuantityUnit = $isVariant ? $product->_selectedVariant->_quantityUnit : $product->_quantityUnit;
        $snapshotExtendedQuantityUnit = $product->_quantityUnit;
        $snapshotHasQuantityUnit = $product->_hasQuantityUnit;
        $product->ls_setMainLanguageMode(false);
        $snapshotCustomerLanguageQuantityUnit = $product->_quantityUnit;
        $customerLanguageVariantQuantityUnit = $isVariant ? $product->_selectedVariant->_quantityUnit : null;

        self::assertSame($expectedShopLanguageUnit, (string) $snapshotQuantityUnit, 'quantityUnit');
        self::assertSame($expectedShopLanguageUnit, (string) $snapshotExtendedQuantityUnit, "extendedInfo['_quantityUnit']");
        self::assertSame($expectedShopLanguageUnit !== '', $snapshotHasQuantityUnit, "extendedInfo['_hasQuantityUnit']");
        self::assertSame($expectedCustomerLanguageUnit, (string) $snapshotCustomerLanguageQuantityUnit, "extendedInfo['_quantityUnit_customerLanguage']");

        if ($isVariant) {
            self::assertSame($expectedCustomerLanguageUnit, (string) $customerLanguageVariantQuantityUnit, 'Varianten-Getter in Kundensprache');
        }
    }

    /**
     * Markierung im Datenarray genau dort, wo eingesetzt wurde (V2: Variante
     * mit Code, Produkt mit Freitext).
     */
    public function testMarkerIsSetOnlyWhereTheUnitNameWasInserted(): void
    {
        EInvoicingUnitNameScenarioStub::$product = ['freeText' => ['de' => 'Rolle', 'en' => 'roll'], 'code' => 'XRO'];
        EInvoicingUnitNameScenarioStub::$variant = ['code' => 'MTR'];
        $product = $this->loadProduct(true);
        $product->ls_setMainLanguageMode(false);
        $variant = $product->_selectedVariant;

        self::assertSame('MTR', $variant->mainData[EInvoicingUnitNameDataHook::APPLIED_MARKER_KEY]);
        self::assertSame('MTR', $variant->currentLanguageData[EInvoicingUnitNameDataHook::APPLIED_MARKER_KEY]);
        self::assertFalse(isset($product->mainData[EInvoicingUnitNameDataHook::APPLIED_MARKER_KEY]));
        self::assertFalse(isset($product->currentLanguageData[EInvoicingUnitNameDataHook::APPLIED_MARKER_KEY]));
    }

    private function loadProduct(bool $selectVariant): ls_shop_product
    {
        $product = ls_shop_generalHelper::getObjProduct(self::PRODUCT_ID . '-0', 'stage-004-test', true);

        if ($selectVariant) {
            $product->ls_variants[self::VARIANT_ID] = new ls_shop_variant(self::VARIANT_ID, self::PRODUCT_ID, $product);
            $product->ls_setVariantID(self::VARIANT_ID);
        }

        return $product;
    }
}

/**
 * Setzt Freitext und Code eines Szenarios im Speicher in die Datenarrays
 * von Produkt bzw. Variante (vor dem Listener der Schicht).
 */
final class EInvoicingUnitNameScenarioStub
{
    /**
     * @var array{freeText?: array<string, string>, code?: string}
     */
    public static array $product = [];

    /**
     * @var array{freeText?: array<string, string>, code?: string}
     */
    public static array $variant = [];

    /**
     * @param array<string, array<string, mixed>>|null $data
     *
     * @return array<string, array<string, mixed>>|null
     */
    public function seed(?array $data, string $type): ?array
    {
        $scenario = $type === 'product' ? self::$product : self::$variant;
        $freeTextField = $type === 'product' ? 'lsShopProductQuantityUnit' : 'lsShopVariantQuantityUnit';

        foreach (array_keys($data ?? []) as $language) {
            $data[$language][$freeTextField] = $scenario['freeText'][$language] ?? '';
            $data[$language]['einvoicingUnitCode'] = $scenario['code'] ?? '';
        }

        return $data;
    }
}
