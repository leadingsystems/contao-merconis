<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/EInvoicingContaoLanguageTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\System;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingDcaHook;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingUnitNameProvider;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingContaoLanguageTestSupport;
use PHPUnit\Framework\TestCase;

/**
 * Lader der Bezeichnungen (Impl 0045) und Laden im DCA-Hook (Impl 0048) mit
 * dem echten Contao-Sprachdatei-Lader des Testsystems. Ein Eintrag der
 * Theme-Erweiterung wird über den Contao-Hook `loadLanguageFile` geladen,
 * wie ihn Contao nach den Dateien der Bundles einbindet.
 */
final class EInvoicingUnitNameProviderContaoIntegrationTest extends TestCase
{
    private ContaoFramework $framework;

    /**
     * @var array<string, mixed>
     */
    private array $languageState;

    private mixed $loadLanguageFileHooks;

    protected function setUp(): void
    {
        parent::setUp();

        $this->framework = EInvoicingContaoLanguageTestSupport::bootHostProjectContainer()->get('contao.framework');
        $this->languageState = EInvoicingContaoLanguageTestSupport::captureLanguageState();
        $this->loadLanguageFileHooks = $GLOBALS['TL_HOOKS']['loadLanguageFile'] ?? null;
        EInvoicingContaoLanguageTestSupport::startRequestInLanguage('de');
        unset($GLOBALS['TL_DCA']['tl_member'], $GLOBALS['TL_DCA']['tl_ls_shop_product'], $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods']);
    }

    protected function tearDown(): void
    {
        if ($this->loadLanguageFileHooks === null) {
            unset($GLOBALS['TL_HOOKS']['loadLanguageFile']);
        } else {
            $GLOBALS['TL_HOOKS']['loadLanguageFile'] = $this->loadLanguageFileHooks;
        }

        unset($GLOBALS['TL_DCA']['tl_member'], $GLOBALS['TL_DCA']['tl_ls_shop_product'], $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods']);
        EInvoicingContaoLanguageTestSupport::restoreLanguageState($this->languageState);

        parent::tearDown();
    }

    /**
     * Test des Laders: `$GLOBALS['TL_LANG']` ist nach dem Laden einer anderen
     * Sprache unverändert.
     */
    public function testLoadingAnotherLanguageLeavesTheLanguageStringsUnchanged(): void
    {
        System::loadLanguageFile('einvoicing');
        $GLOBALS['TL_LANG']['MSC']['stage004Marker'] = 'vorher';
        $languageStringsBefore = $GLOBALS['TL_LANG'];

        $unitNames = $this->createProvider()->getUnitNames('en');

        self::assertSame('piece', $unitNames['H87']);
        self::assertSame($languageStringsBefore, $GLOBALS['TL_LANG']);
    }

    /**
     * Test des Laders: Ein späterer normaler Aufruf von
     * `loadLanguageFile('einvoicing')` liefert die Datei, auch wenn sie vor
     * dem Lader im Request noch nicht geladen war.
     */
    public function testLaterNormalCallProvidesTheLanguageFile(): void
    {
        foreach (['en', 'de', 'fr'] as $requestedLanguage) {
            EInvoicingContaoLanguageTestSupport::startRequestInLanguage('de');

            $this->createProvider()->getUnitNames($requestedLanguage);
            System::loadLanguageFile('einvoicing');

            self::assertSame('Stück', $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['einvoicingUnitName']['H87'], $requestedLanguage);
        }
    }

    public function testProvidesTheNamesOfTheRequestedLanguageWithEnglishForLanguagesWithoutOwnFile(): void
    {
        $provider = $this->createProvider();

        self::assertSame('Stück', $provider->getUnitNames('de')['H87']);
        self::assertSame('piece', $provider->getUnitNames('en')['H87']);
        self::assertSame('piece', $provider->getUnitNames('fr')['H87']);
        self::assertSame('Kilogramm', $provider->getUnitNames('de')['KGM']);
    }

    /**
     * Reihenfolge nach Impl 0048: `loadLanguageFile('einvoicing')` mit einem
     * zusätzlich geladenen Eintrag (Theme-Erweiterung), danach der DCA-Hook
     * für `tl_member`, danach der Lader. Der Eintrag bleibt in
     * `lsShopEinvoicing`, im Bereich `MSC` und in der Rückgabe des Laders
     * erhalten.
     */
    public function testThemeEntryLoadedBeforeTheDcaHookReachesTheLoader(): void
    {
        $this->registerThemeLanguageEntries();
        System::loadLanguageFile('einvoicing');
        $GLOBALS['TL_DCA']['tl_member'] = ['palettes' => ['default' => '{lsShop_legend},VATID;'], 'fields' => []];

        (new EInvoicingDcaHook())->onLoadDataContainer('tl_member');
        $unitNames = $this->createProvider()->getUnitNames('de');

        self::assertSame('Stk. (Theme de)', $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['einvoicingUnitName']['H87']);
        self::assertSame('Stk. (Theme de)', $GLOBALS['TL_LANG']['MSC']['einvoicingUnitName']['H87']);
        self::assertSame('Stk. (Theme de)', $unitNames['H87']);
        self::assertSame('Kilogramm', $unitNames['KGM']);
        self::assertSame('pc. (Theme en)', $this->createProvider()->getUnitNames('en')['H87']);
        self::assertSame('pc. (Theme fr)', $this->createProvider()->getUnitNames('fr')['H87']);
    }

    /**
     * Überschreiben im Theme (Impl 0048): Die Einträge unter
     * `lsShopEinvoicing` wirken in der Backend-Auswahl an Produkt, Variante
     * und Zahlungsart, in jeder Backend-Sprache; die Ausgabe bleibt getrennt.
     */
    public function testThemeEntriesOverrideTheBackendSelectionInEveryLanguage(): void
    {
        $this->registerThemeLanguageEntries();

        foreach (['de' => 'Theme de', 'en' => 'Theme en', 'fr' => 'Theme fr'] as $language => $themeLabel) {
            EInvoicingContaoLanguageTestSupport::startRequestInLanguage($language);
            unset($GLOBALS['TL_DCA']['tl_ls_shop_product'], $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods']);
            $GLOBALS['TL_DCA']['tl_ls_shop_product'] = ['palettes' => ['default' => '{lsShopUnits_legend},lsShopProductQuantityUnit;'], 'fields' => []];
            $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods'] = ['palettes' => ['default' => '{title_legend},title;{steuersatz_legend},dynamicSteuersatzType;'], 'fields' => []];
            $hook = new EInvoicingDcaHook();

            $hook->onLoadDataContainer('tl_ls_shop_product');
            $hook->onLoadDataContainer('tl_ls_shop_payment_methods');

            self::assertSame('H87 - Stk. Auswahl (' . $themeLabel . ')', $GLOBALS['TL_DCA']['tl_ls_shop_product']['fields']['einvoicingUnitCode']['reference']['H87'], $language);
            self::assertSame('58 - Überweisung (' . $themeLabel . ')', $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods']['fields']['einvoicingPaymentMeansCode']['reference']['58'], $language);
            self::assertNotSame(
                $GLOBALS['TL_LANG']['tl_ls_shop_product']['einvoicingUnitCodeRef']['H87'],
                $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['einvoicingUnitName']['H87'],
                $language
            );
        }
    }

    private function createProvider(): EInvoicingUnitNameProvider
    {
        return new EInvoicingUnitNameProvider($this->framework);
    }

    private function registerThemeLanguageEntries(): void
    {
        $GLOBALS['TL_HOOKS']['loadLanguageFile'][] = [EInvoicingThemeLanguageEntriesStub::class, 'onLoadLanguageFile'];
    }
}

/**
 * Lädt beim Einbinden der Datei `einvoicing` Einträge wie eine
 * Theme-Erweiterung (`contao/languages/<Sprache>/einvoicing.php`), auch für
 * eine Sprache ohne Merconis-Datei.
 */
final class EInvoicingThemeLanguageEntriesStub
{
    private const UNIT_NAMES = ['de' => 'Stk. (Theme de)', 'en' => 'pc. (Theme en)', 'fr' => 'pc. (Theme fr)'];

    public function onLoadLanguageFile(string $name, string $language, string $cacheKey): void
    {
        if ($name !== 'einvoicing' || !isset(self::UNIT_NAMES[$cacheKey])) {
            return;
        }

        $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['einvoicingUnitName']['H87'] = self::UNIT_NAMES[$cacheKey];
        $GLOBALS['TL_LANG']['lsShopEinvoicing']['tl_ls_shop_product']['einvoicingUnitCodeRef']['H87'] = 'H87 - Stk. Auswahl (Theme ' . $cacheKey . ')';
        $GLOBALS['TL_LANG']['lsShopEinvoicing']['tl_ls_shop_payment_methods']['einvoicingPaymentMeansCodeRef']['58'] = '58 - Überweisung (Theme ' . $cacheKey . ')';
    }
}
