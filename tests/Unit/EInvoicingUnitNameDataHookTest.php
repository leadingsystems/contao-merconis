<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingUnitNameDataHook;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingUnitNameProvider;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFailureTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFallbackLanguageStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Einsetzen der Bezeichnung des Mengeneinheitencodes in den leeren Freitext
 * (`spec/product/03-product-data-model.md`, Abschnitt 1.8.1; ADR 0009;
 * Impl 0045). Die Bezeichnungen stammen aus den Sprachdateien des Bundles
 * (Stub des Contao-Laders); Fallback-Sprache `de`, aktuelle Sprache `de`.
 *
 * Die Szenarien P3 bis P5 und V1 bis V5 folgen Debugging 0025, Eintrag
 * 2026-12-10-O; geprüft wird je Datensatz, was der Listener einsetzt. Die
 * Rangfolge über Produkt und Variante ergibt sich aus den Gettern
 * (`EInvoicingUnitNameProductContaoIntegrationTest`).
 */
final class EInvoicingUnitNameDataHookTest extends TestCase
{
    private const PRODUCT_FIELD = 'lsShopProductQuantityUnit';
    private const VARIANT_FIELD = 'lsShopVariantQuantityUnit';
    private const MARKER = EInvoicingUnitNameDataHook::APPLIED_MARKER_KEY;

    private bool $languageStringsExisted = false;

    private mixed $originalLanguageStrings = null;

    private mixed $originalLanguage = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $this->originalLanguageStrings = $GLOBALS['TL_LANG'] ?? null;
        $this->originalLanguage = $GLOBALS['TL_LANGUAGE'] ?? null;
        $GLOBALS['TL_LANG'] = [];
        $GLOBALS['TL_LANGUAGE'] = 'de';
        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingFallbackLanguageStub::reset();
        $this->resetUnitNameCache();
    }

    protected function tearDown(): void
    {
        if ($this->languageStringsExisted) {
            $GLOBALS['TL_LANG'] = $this->originalLanguageStrings;
        } else {
            unset($GLOBALS['TL_LANG']);
        }

        if ($this->originalLanguage === null) {
            unset($GLOBALS['TL_LANGUAGE']);
        } else {
            $GLOBALS['TL_LANGUAGE'] = $this->originalLanguage;
        }

        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingFallbackLanguageStub::reset();
        $this->resetUnitNameCache();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string, array<string, string>, array<string, string|null>}>
     */
    public static function scenarioProvider(): iterable
    {
        yield 'P3 Produkt mit Freitext nur in der Fallback-Sprache und Code' => [
            'product', ['de' => 'Rolle', 'en' => ''], 'KGM',
            ['de' => 'Rolle', 'en' => ''],
            ['de' => null, 'en' => null],
        ];
        yield 'P4 Produkt nur mit Code' => [
            'product', ['de' => '', 'en' => ''], 'KGM',
            ['de' => 'Kilogramm', 'en' => 'kilogram'],
            ['de' => 'KGM', 'en' => 'KGM'],
        ];
        yield 'P5 Produkt ohne Freitext und ohne Code' => [
            'product', ['de' => '', 'en' => ''], '',
            ['de' => '', 'en' => ''],
            ['de' => null, 'en' => null],
        ];
        yield 'V1 Variante mit Freitext und Code' => [
            'variant', ['de' => 'Meter', 'en' => 'metre'], 'MTR',
            ['de' => 'Meter', 'en' => 'metre'],
            ['de' => null, 'en' => null],
        ];
        yield 'V1 Produkt dazu (Freitext und Code)' => [
            'product', ['de' => 'Rolle', 'en' => 'roll'], 'XRO',
            ['de' => 'Rolle', 'en' => 'roll'],
            ['de' => null, 'en' => null],
        ];
        yield 'V2 Variante nur mit Code' => [
            'variant', ['de' => '', 'en' => ''], 'MTR',
            ['de' => 'Meter', 'en' => 'metre'],
            ['de' => 'MTR', 'en' => 'MTR'],
        ];
        yield 'V3 und V4 Variante erbt (ohne Freitext und ohne Code)' => [
            'variant', ['de' => '', 'en' => ''], '',
            ['de' => '', 'en' => ''],
            ['de' => null, 'en' => null],
        ];
        yield 'V4 Produkt dazu (nur Code)' => [
            'product', ['de' => '', 'en' => ''], 'KGM',
            ['de' => 'Kilogramm', 'en' => 'kilogram'],
            ['de' => 'KGM', 'en' => 'KGM'],
        ];
        yield 'V5 Variante ohne Angaben' => [
            'variant', ['de' => '', 'en' => ''], '',
            ['de' => '', 'en' => ''],
            ['de' => null, 'en' => null],
        ];
        yield 'Freitext nur in einer anderen Sprache' => [
            'product', ['de' => '', 'en' => 'pcs'], 'H87',
            ['de' => 'Stück', 'en' => 'pcs'],
            ['de' => 'H87', 'en' => null],
        ];
        yield 'Variante mit Freitext nur in der Fallback-Sprache' => [
            'variant', ['de' => 'Bund', 'en' => ''], 'MTR',
            ['de' => 'Bund', 'en' => ''],
            ['de' => null, 'en' => null],
        ];
        yield 'Code außerhalb der Codeliste' => [
            'product', ['de' => '', 'en' => ''], 'ZZZZ',
            ['de' => '', 'en' => ''],
            ['de' => null, 'en' => null],
        ];
        yield 'Code in Kleinschreibung mit Leerraum wird normalisiert' => [
            'product', ['de' => '', 'en' => ''], ' h87 ',
            ['de' => 'Stück', 'en' => 'piece'],
            ['de' => 'H87', 'en' => 'H87'],
        ];
    }

    /**
     * @param array<string, string> $freeTexts
     * @param array<string, string> $expectedFreeTexts
     * @param array<string, string|null> $expectedMarkers
     */
    #[DataProvider('scenarioProvider')]
    public function testInsertsTheUnitNameOnlyWhereNoFreeTextApplies(
        string $type,
        array $freeTexts,
        string $unitCode,
        array $expectedFreeTexts,
        array $expectedMarkers,
    ): void {
        $field = $type === 'product' ? self::PRODUCT_FIELD : self::VARIANT_FIELD;

        $data = $this->createHook()->manipulateProductOrVariantData($this->createData($field, $freeTexts, $unitCode), $type);

        foreach ($expectedFreeTexts as $language => $expectedFreeText) {
            self::assertSame($expectedFreeText, $data[$language][$field], 'Freitext ' . $language);
            self::assertSame($unitCode, $data[$language]['einvoicingUnitCode'], 'Code ' . $language);
            self::assertSame('unverändert ' . $language, $data[$language]['title'], 'weitere Felder ' . $language);

            if ($expectedMarkers[$language] === null) {
                self::assertArrayNotHasKey(self::MARKER, $data[$language], 'Markierung ' . $language);
            } else {
                self::assertSame($expectedMarkers[$language], $data[$language][self::MARKER], 'Markierung ' . $language);
            }
        }
    }

    public function testDataWithoutAnythingToInsertIsReturnedUnchanged(): void
    {
        $hook = $this->createHook();

        foreach ([
            [$this->createData(self::PRODUCT_FIELD, ['de' => '', 'en' => ''], ''), 'product'],
            [$this->createData(self::PRODUCT_FIELD, ['de' => 'Rolle', 'en' => ''], 'KGM'), 'product'],
            [$this->createData(self::VARIANT_FIELD, ['de' => '', 'en' => ''], 'ZZZZ'), 'variant'],
        ] as [$data, $type]) {
            self::assertSame($data, $hook->manipulateProductOrVariantData($data, $type));
        }

        self::assertSame([], EInvoicingLanguageFileLoaderStub::$calls, 'Ohne Code in der Codeliste wird nichts geladen.');
    }

    /**
     * Eine weitere Sprache des Shops ohne eigene Merconis-Datei erhält die
     * englischen Bezeichnungen (Contao-Rückfall).
     */
    public function testLanguageWithoutOwnLanguageFileReceivesTheEnglishName(): void
    {
        $data = $this->createHook()->manipulateProductOrVariantData(
            $this->createData(self::PRODUCT_FIELD, ['de' => '', 'en' => '', 'fr' => ''], 'H87'),
            'product'
        );

        self::assertSame('Stück', $data['de'][self::PRODUCT_FIELD]);
        self::assertSame('piece', $data['en'][self::PRODUCT_FIELD]);
        self::assertSame('piece', $data['fr'][self::PRODUCT_FIELD]);
        self::assertSame('H87', $data['fr'][self::MARKER]);
    }

    /**
     * Der Freitext der Fallback-Sprache wird vor dem Einsetzen festgehalten:
     * Steht die Fallback-Sprache im Array vor einer anderen Sprache, erhält
     * diese trotzdem ihre eigene Bezeichnung. Das Ergebnis hängt nicht von der
     * Reihenfolge der Sprachen ab.
     */
    public function testResultDoesNotDependOnTheOrderOfTheLanguages(): void
    {
        $hook = $this->createHook();
        $fallbackFirst = $hook->manipulateProductOrVariantData($this->createData(self::PRODUCT_FIELD, ['de' => '', 'en' => ''], 'KGM'), 'product');
        $fallbackLast = $hook->manipulateProductOrVariantData($this->createData(self::PRODUCT_FIELD, ['en' => '', 'de' => ''], 'KGM'), 'product');

        self::assertSame(['de', 'en'], array_keys($fallbackFirst));
        self::assertSame(['en', 'de'], array_keys($fallbackLast));

        foreach ([$fallbackFirst, $fallbackLast] as $data) {
            self::assertSame('Kilogramm', $data['de'][self::PRODUCT_FIELD]);
            self::assertSame('kilogram', $data['en'][self::PRODUCT_FIELD]);
            self::assertSame('KGM', $data['de'][self::MARKER]);
            self::assertSame('KGM', $data['en'][self::MARKER]);
        }
    }

    public function testFollowsTheFallbackLanguageOfTheShop(): void
    {
        EInvoicingFallbackLanguageStub::$fallbackLanguage = 'en';

        $data = $this->createHook()->manipulateProductOrVariantData(
            $this->createData(self::PRODUCT_FIELD, ['de' => 'Rolle', 'en' => ''], 'KGM'),
            'product'
        );

        self::assertSame('Rolle', $data['de'][self::PRODUCT_FIELD]);
        self::assertSame('kilogram', $data['en'][self::PRODUCT_FIELD]);
        self::assertArrayNotHasKey(self::MARKER, $data['de']);
        self::assertSame('KGM', $data['en'][self::MARKER]);
    }

    /**
     * @return iterable<string, array{string, bool, mixed}>
     */
    public static function fallbackLanguageEntryWithoutRecordProvider(): iterable
    {
        foreach (['product' => 'Produkt', 'variant' => 'Variante'] as $type => $label) {
            yield $label . ' ohne Eintrag der Fallback-Sprache' => [$type, false, null];
            yield $label . ' mit Eintrag null' => [$type, true, null];
            yield $label . ' mit Eintrag als Zeichenkette' => [$type, true, 'Rolle'];
            yield $label . ' mit Eintrag als leere Zeichenkette' => [$type, true, ''];
            yield $label . ' mit Eintrag als Zahl' => [$type, true, 1];
        }
    }

    /**
     * Fehlt der Eintrag der Fallback-Sprache oder ist er kein Array, gilt der
     * Freitext der Fallback-Sprache als nicht gepflegt (Impl 0054): Sprachen
     * ohne Freitext erhalten die Bezeichnung des Codes und die Markierung,
     * eine Sprache mit Freitext bleibt unverändert, der Eintrag der
     * Fallback-Sprache ebenso. Kein `TypeError`, keine Warnung.
     */
    #[DataProvider('fallbackLanguageEntryWithoutRecordProvider')]
    public function testFallbackLanguageEntryWithoutRecordCountsAsFreeTextNotMaintained(
        string $type,
        bool $hasFallbackLanguageEntry,
        mixed $fallbackLanguageEntry,
    ): void {
        EInvoicingFallbackLanguageStub::$fallbackLanguage = 'fr';
        $field = $type === 'product' ? self::PRODUCT_FIELD : self::VARIANT_FIELD;
        $inputData = $this->createData($field, ['de' => 'Rolle', 'en' => '', 'it' => ''], 'KGM');

        if ($hasFallbackLanguageEntry) {
            $inputData['fr'] = $fallbackLanguageEntry;
        }

        $data = $this->invokeHookTreatingWarningsAsErrors($inputData, $type);

        self::assertSame('Rolle', $data['de'][$field]);
        self::assertArrayNotHasKey(self::MARKER, $data['de']);
        self::assertSame('kilogram', $data['en'][$field]);
        self::assertSame('KGM', $data['en'][self::MARKER]);
        self::assertSame('kilogram', $data['it'][$field], 'Sprache ohne eigene Datei');
        self::assertSame('KGM', $data['it'][self::MARKER]);
        self::assertSame(array_keys($inputData), array_keys($data));

        if ($hasFallbackLanguageEntry) {
            self::assertSame($fallbackLanguageEntry, $data['fr']);
        }
    }

    /**
     * Seed-Szenario zu Impl 0054: Freitext nur in `de`, `en` leer, kein
     * Datensatz der Fallback-Sprache: `de` behält den Freitext, `en` erhält
     * die Bezeichnung des Codes. Mit Fallback-Sprache `de` gilt weiter der
     * Freitext in allen Sprachen (Spec 03, Abschnitt 1.8.1).
     */
    public function testSeedScenarioWithFreeTextOnlyInGermanAndNoRecordOfTheFallbackLanguage(): void
    {
        foreach (['product' => self::PRODUCT_FIELD, 'variant' => self::VARIANT_FIELD] as $type => $field) {
            $inputData = $this->createData($field, ['de' => 'Rolle', 'en' => ''], 'H87');

            EInvoicingFallbackLanguageStub::$fallbackLanguage = 'fr';
            $data = $this->invokeHookTreatingWarningsAsErrors($inputData, $type);

            self::assertSame('Rolle', $data['de'][$field], $type);
            self::assertArrayNotHasKey(self::MARKER, $data['de'], $type);
            self::assertSame('piece', $data['en'][$field], $type);
            self::assertSame('H87', $data['en'][self::MARKER], $type);

            EInvoicingFallbackLanguageStub::$fallbackLanguage = 'de';
            self::assertSame($inputData, $this->invokeHookTreatingWarningsAsErrors($inputData, $type), $type);
        }
    }

    /**
     * Konfiguration aus KR-003 (Acceptance 001 von Run 012): Merconis liefert
     * `en` als Fallback-Sprache, die einzige Sprache der Startseiten ist `de`.
     */
    public function testDefaultFallbackLanguageOutsideTheLanguagesOfTheShop(): void
    {
        EInvoicingFallbackLanguageStub::$fallbackLanguage = 'en';

        foreach (['product' => self::PRODUCT_FIELD, 'variant' => self::VARIANT_FIELD] as $type => $field) {
            $withFreeText = $this->createData($field, ['de' => 'Rolle'], 'H87');
            $withCodeOnly = $this->invokeHookTreatingWarningsAsErrors($this->createData($field, ['de' => ''], 'H87'), $type);

            self::assertSame($withFreeText, $this->invokeHookTreatingWarningsAsErrors($withFreeText, $type), $type);
            self::assertSame(['de'], array_keys($withCodeOnly), $type);
            self::assertSame('Stück', $withCodeOnly['de'][$field], $type);
            self::assertSame('H87', $withCodeOnly['de'][self::MARKER], $type);
        }
    }

    /**
     * Weitere Einträge, die kein Array sind, bleiben unverändert und lösen
     * weder einen `TypeError` noch eine Warnung aus.
     */
    public function testOtherEntriesWithoutRecordAreLeftUnchanged(): void
    {
        foreach (['product' => self::PRODUCT_FIELD, 'variant' => self::VARIANT_FIELD] as $type => $field) {
            $withoutFallbackFreeText = $this->createData($field, ['de' => '', 'en' => ''], 'KGM') + ['fr' => null, 'it' => 'Rolle'];
            $withFallbackFreeText = $this->createData($field, ['de' => 'Rolle', 'en' => ''], 'KGM') + ['fr' => null, 'it' => 'Rolle'];

            $data = $this->invokeHookTreatingWarningsAsErrors($withoutFallbackFreeText, $type);

            self::assertSame('Kilogramm', $data['de'][$field], $type);
            self::assertSame('KGM', $data['de'][self::MARKER], $type);
            self::assertSame('kilogram', $data['en'][$field], $type);
            self::assertSame('KGM', $data['en'][self::MARKER], $type);
            self::assertNull($data['fr'], $type);
            self::assertSame('Rolle', $data['it'], $type);
            self::assertSame($withFallbackFreeText, $this->invokeHookTreatingWarningsAsErrors($withFallbackFreeText, $type), $type);
        }
    }

    public function testMissingRecordAndUnknownTypeAreReturnedUnchanged(): void
    {
        $hook = $this->createHook();
        $data = $this->createData(self::PRODUCT_FIELD, ['de' => '', 'en' => ''], 'KGM');

        self::assertNull($hook->manipulateProductOrVariantData(null, 'product'));
        self::assertSame($data, $hook->manipulateProductOrVariantData($data, 'configurator'));
    }

    /**
     * Die Bezeichnungen werden je Sprache einmal im Request geladen: die
     * aktuelle Sprache über den normalen Aufruf, jede andere Sprache danach
     * mit `$noCache` (Impl 0045, Impl 0049).
     */
    public function testLoadsTheUnitNamesOncePerLanguageAndRequest(): void
    {
        $hook = $this->createHook();

        foreach (['product', 'variant'] as $type) {
            $field = $type === 'product' ? self::PRODUCT_FIELD : self::VARIANT_FIELD;
            $hook->manipulateProductOrVariantData($this->createData($field, ['de' => '', 'en' => ''], 'H87'), $type);
            $hook->manipulateProductOrVariantData($this->createData($field, ['de' => '', 'en' => ''], 'KGM'), $type);
        }

        self::assertSame(
            [['einvoicing', null, false], ['einvoicing', null, false], ['einvoicing', 'en', true]],
            EInvoicingLanguageFileLoaderStub::$calls
        );
        self::assertSame('Stück', $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['einvoicingUnitName']['H87']);
    }

    public function testHookIsRegisteredInTheEInvoicingBlockOfTheConfiguration(): void
    {
        $configContents = (string) file_get_contents(__DIR__ . '/../../src/Resources/contao/config/config.php');
        $blockStart = strpos($configContents, '// [E-Invoicing] BEGIN');
        $blockEnd = strpos($configContents, '// [E-Invoicing] END');
        $registration = "\$GLOBALS['MERCONIS_HOOKS']['manipulateProductOrVariantData'][] = array(\n"
            . "    \\" . EInvoicingUnitNameDataHook::class . "::class,\n"
            . "    'manipulateProductOrVariantData'\n"
            . ');';
        $registrationPosition = strpos($configContents, $registration);

        self::assertIsInt($blockStart);
        self::assertIsInt($blockEnd);
        self::assertIsInt($registrationPosition);
        self::assertGreaterThan($blockStart, $registrationPosition);
        self::assertLessThan($blockEnd, $registrationPosition);
        self::assertSame(1, substr_count($configContents, "['manipulateProductOrVariantData'][]"), 'Nur dieser Listener ist im Bundle registriert.');
    }

    /**
     * Ruft den Listener mit einem Error-Handler auf, der jede Warnung und
     * jeden Hinweis in eine Exception wandelt.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function invokeHookTreatingWarningsAsErrors(array $data, string $type): array
    {
        $hook = $this->createHook();

        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            $manipulatedData = $hook->manipulateProductOrVariantData($data, $type);
        } finally {
            restore_error_handler();
        }

        self::assertIsArray($manipulatedData);

        return $manipulatedData;
    }

    private function createHook(): EInvoicingUnitNameDataHook
    {
        return new EInvoicingUnitNameDataHook(
            EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class))
        );
    }

    /**
     * Datenarrays je Sprache wie `ls_shop_languageHelper::getMultiLanguage()`
     * mit allen Feldern: der einsprachige Code steht in jeder Sprache.
     *
     * @param array<string, string> $freeTexts
     *
     * @return array<string, array<string, string>>
     */
    private function createData(string $freeTextField, array $freeTexts, string $unitCode): array
    {
        $data = [];

        foreach ($freeTexts as $language => $freeText) {
            $data[$language] = [
                'title' => 'unverändert ' . $language,
                $freeTextField => $freeText,
                'einvoicingUnitCode' => $unitCode,
            ];
        }

        return $data;
    }

    private function resetUnitNameCache(): void
    {
        (new \ReflectionProperty(EInvoicingUnitNameProvider::class, 'unitNamesByLanguage'))->setValue(null, []);
    }
}
