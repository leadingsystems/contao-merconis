<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';

use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Database;
use Contao\System;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingProductImportHook;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pflege des Mengeneinheitencodes über den CSV-Import
 * (`spec/product/13-import-export.md`, Abschnitte 1.5, 1.6 und 1.8; ADR 0010;
 * Impl 0043, "Pflege über den CSV-Import" und "Tests"): Listener für
 * `import_validateRow`, Absicherung vor dem Schreiben und Schreiben nach dem
 * Einfügen bzw. Aktualisieren von Produkt und Variante. Die Meldungsvorlage
 * stammt aus den Sprachdateien des Bundles (Stub des Contao-Laders), die
 * Schreibzugriffe protokolliert ein Datenbank-Stub.
 */
final class EInvoicingProductImportHookTest extends TestCase
{
    private const TEMPLATE_DE = 'Feldwert für "einvoicingUnitCode" ist ungültig (kein Mengeneinheitencode aus der Codeliste der EN 16931): Zeile(n) Nr. %s';
    private const TEMPLATE_EN = 'Field value for "einvoicingUnitCode" is invalid (not a unit code from the EN 16931 code list): Line(s) no. %s';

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
        EInvoicingImportRecordingDatabaseStub::reset();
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
        EInvoicingImportRecordingDatabaseStub::reset();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidRowProvider(): iterable
    {
        yield 'Produktzeile mit unbekanntem Code' => ['product', 'ZZZ'];
        yield 'Variantenzeile mit unbekanntem Code' => ['variant', 'FOO'];
        yield 'Produktzeile mit Bezeichnung statt Code' => ['product', 'Stück'];
        yield 'Variantenzeile mit Code und Leerzeichen innen' => ['variant', 'H 87'];
    }

    #[DataProvider('invalidRowProvider')]
    public function testValidateRowReturnsTheTemplateOfTheCurrentLanguageForAnInvalidCode(string $type, string $unitCode): void
    {
        $messages = $this->createHook()->validateRow($this->createRow($type, $unitCode), 7);

        self::assertSame([self::TEMPLATE_DE], $messages);
        self::assertSame(1, substr_count($messages[0], '%s'));
        self::assertSame([['einvoicing', null, false]], EInvoicingLanguageFileLoaderStub::$calls);
    }

    public function testValidateRowUsesTheEnglishTemplateWhenTheImportRunsInEnglish(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'en';

        $messages = $this->createHook()->validateRow($this->createRow('variant', 'ZZZ'), 2);

        self::assertSame([self::TEMPLATE_EN], $messages);
        self::assertSame([['einvoicing', null, false]], EInvoicingLanguageFileLoaderStub::$calls);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function acceptedRowProvider(): iterable
    {
        yield 'Produkt mit gültigem Code' => [['type' => 'product', 'einvoicingUnitCode' => 'KGM']];
        yield 'Variante mit gültigem Code' => [['type' => 'variant', 'einvoicingUnitCode' => 'MTR']];
        yield 'Code in Kleinschreibung mit Leerzeichen am Rand' => [['type' => 'product', 'einvoicingUnitCode' => ' h87 ']];
        yield 'Verpackungsart aus Rec. 21' => [['type' => 'variant', 'einvoicingUnitCode' => 'XRO']];
        yield 'leere Zelle' => [['type' => 'product', 'einvoicingUnitCode' => '']];
        yield 'Zelle nur mit Leerzeichen' => [['type' => 'variant', 'einvoicingUnitCode' => '   ']];
        yield 'Spalte fehlt' => [['type' => 'product']];
        yield 'Produktsprachzeile mit ungültigem Wert' => [['type' => 'productLanguage', 'einvoicingUnitCode' => 'ZZZ']];
        yield 'Variantensprachzeile mit ungültigem Wert' => [['type' => 'variantLanguage', 'einvoicingUnitCode' => 'ZZZ']];
        yield 'unbekannter Datensatztyp mit ungültigem Wert' => [['type' => 'unknown', 'einvoicingUnitCode' => 'ZZZ']];
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('acceptedRowProvider')]
    public function testValidateRowReturnsNoMessageAndLoadsNoLanguageFileForAcceptedRows(array $row): void
    {
        self::assertSame([], $this->createHook()->validateRow($row, 3));
        self::assertSame([], EInvoicingLanguageFileLoaderStub::$calls);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function deleteRowProvider(): iterable
    {
        yield 'Produktzeile mit Löschkennzeichen' => ['product', 'x'];
        yield 'Variantenzeile mit Löschkennzeichen' => ['variant', 'x'];
        yield 'Variantenzeile mit Löschkennzeichen 1' => ['variant', '1'];
    }

    #[DataProvider('deleteRowProvider')]
    public function testValidateRowSkipsDeleteRowsWithAnInvalidCode(string $type, string $deleteFlag): void
    {
        $row = $this->createRow($type, 'ZZZ');
        $row['delete'] = $deleteFlag;

        self::assertSame([], $this->createHook()->validateRow($row, 4));
        self::assertSame([], EInvoicingLanguageFileLoaderStub::$calls);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function stillValidatedRowProvider(): iterable
    {
        yield 'Produktzeile mit ignore' => ['product', 'ignore', 'x'];
        yield 'Variantenzeile mit ignore' => ['variant', 'ignore', 'x'];
        yield 'Produktzeile mit leerem Löschkennzeichen' => ['product', 'delete', ''];
        yield 'Variantenzeile mit Löschkennzeichen 0' => ['variant', 'delete', '0'];
    }

    #[DataProvider('stillValidatedRowProvider')]
    public function testValidateRowStillRejectsAnInvalidCodeInIgnoreRowsAndRowsWithoutDeleteFlag(string $type, string $column, string $value): void
    {
        $row = $this->createRow($type, 'ZZZ');
        $row[$column] = $value;

        self::assertSame([self::TEMPLATE_DE], $this->createHook()->validateRow($row, 4));
    }

    public function testValidateRowDoesNotAssignTheSharedLanguageAreaItself(): void
    {
        $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['ls_contao-merconis']['einvoicingImport']['invalidUnitCode'] = 'Theme-Vorlage %s';
        (new \ReflectionProperty(EInvoicingLanguageFileLoaderStub::class, 'lastLoadedLanguages'))->setValue(null, ['einvoicing' => 'de']);

        $messages = $this->createHook()->validateRow($this->createRow('product', 'ZZZ'), 1);

        self::assertSame(['Theme-Vorlage %s'], $messages, 'Die bereits geladene Vorlage (z. B. aus dem Theme) bleibt erhalten.');
        self::assertSame([['einvoicing', null, false]], EInvoicingLanguageFileLoaderStub::$calls);
    }

    #[DataProvider('invalidRowProvider')]
    public function testBeforeWritingRejectsAnInvalidCodeBeforeAnythingIsWritten(string $type, string $unitCode): void
    {
        $hook = $this->createHook();
        $row = $this->createRow($type, $unitCode);

        try {
            if ($type === 'product') {
                $hook->beforeWritingProductData($row, false);
            } else {
                $hook->beforeWritingVariantData($row, false, 6600);
            }
            self::fail('Exception erwartet.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('"' . $unitCode . '"', $exception->getMessage());
            self::assertStringContainsString('"' . $row['productcode'] . '"', $exception->getMessage());
        }

        if ($type === 'variant') {
            $hook->afterInsertingVariantData(17400);
        }

        self::assertSame([], EInvoicingImportRecordingDatabaseStub::$executions);
    }

    public function testBeforeWritingReturnsTheRowUnchangedForAValidOrMissingCode(): void
    {
        $hook = $this->createHook();
        $productRow = $this->createRow('product', ' kgm ');
        $variantRow = ['type' => 'variant', 'productcode' => 'V-1'];

        self::assertSame($productRow, $hook->beforeWritingProductData($productRow, '6569'));
        self::assertSame($variantRow, $hook->beforeWritingVariantData($variantRow, false, 6569));
        self::assertSame([], EInvoicingImportRecordingDatabaseStub::$executions);
    }

    public function testProductCodeIsWrittenNormalizedAfterInsertingAndUpdating(): void
    {
        $hook = $this->createHook();

        $hook->afterInsertingProductData(6601, $this->createRow('product', ' kgm '));
        $hook->afterUpdatingProductData(6569, $this->createRow('product', 'MTR'));

        self::assertSame(
            [
                ['UPDATE `tl_ls_shop_product` SET `einvoicingUnitCode` = ? WHERE `id` = ?', ['KGM', 6601]],
                ['UPDATE `tl_ls_shop_product` SET `einvoicingUnitCode` = ? WHERE `id` = ?', ['MTR', 6569]],
            ],
            EInvoicingImportRecordingDatabaseStub::$executions
        );
    }

    public function testEmptyOrMissingProductColumnOrMissingIdWritesNothing(): void
    {
        $hook = $this->createHook();

        $hook->afterInsertingProductData(6601, $this->createRow('product', ''));
        $hook->afterUpdatingProductData(6569, $this->createRow('product', '  '));
        $hook->afterUpdatingProductData(6570, ['type' => 'product', 'productcode' => 'P-2']);
        $hook->afterUpdatingProductData(6571);
        $hook->afterInsertingProductData(0, $this->createRow('product', 'KGM'));
        $hook->beforeWritingVariantData($this->createRow('variant', 'MTR'), false, 6601);
        $hook->afterInsertingVariantData(0);

        self::assertSame([], EInvoicingImportRecordingDatabaseStub::$executions);
    }

    public function testVariantCodeIsWrittenAfterInsertingTheVariant(): void
    {
        $hook = $this->createHook();

        $hook->beforeWritingVariantData($this->createRow('variant', ' mtr '), false, 6601);
        $hook->afterInsertingVariantData(17301);

        self::assertSame(
            [['UPDATE `tl_ls_shop_variant` SET `einvoicingUnitCode` = ? WHERE `id` = ?', ['MTR', 17301]]],
            EInvoicingImportRecordingDatabaseStub::$executions
        );
    }

    public function testVariantCodeIsWrittenAfterUpdatingTheVariant(): void
    {
        $hook = $this->createHook();

        $hook->beforeWritingVariantData($this->createRow('variant', 'XRO'), '17231', '6570');
        $hook->afterUpdatingVariantData(17231);

        self::assertSame(
            [['UPDATE `tl_ls_shop_variant` SET `einvoicingUnitCode` = ? WHERE `id` = ?', ['XRO', 17231]]],
            EInvoicingImportRecordingDatabaseStub::$executions
        );
    }

    public function testEmptyOrMissingVariantColumnLeavesTheStoredCodeUnchanged(): void
    {
        $hook = $this->createHook();

        $hook->beforeWritingVariantData($this->createRow('variant', ''), false, 6601);
        $hook->afterInsertingVariantData(17301);
        $hook->beforeWritingVariantData(['type' => 'variant', 'productcode' => 'V-2'], '17231', '6570');
        $hook->afterUpdatingVariantData(17231);

        self::assertSame([], EInvoicingImportRecordingDatabaseStub::$executions);
    }

    public function testEachVariantRowWritesOnlyItsOwnCode(): void
    {
        $hook = $this->createHook();

        $hook->beforeWritingVariantData($this->createRow('variant', 'MTR'), false, 6601);
        $hook->afterInsertingVariantData(17301);
        $hook->beforeWritingVariantData($this->createRow('variant', ''), false, 6601);
        $hook->afterInsertingVariantData(17302);
        $hook->beforeWritingVariantData($this->createRow('variant', 'LTR'), '17303', '6601');
        $hook->afterUpdatingVariantData(17303);

        self::assertSame(
            [
                ['UPDATE `tl_ls_shop_variant` SET `einvoicingUnitCode` = ? WHERE `id` = ?', ['MTR', 17301]],
                ['UPDATE `tl_ls_shop_variant` SET `einvoicingUnitCode` = ? WHERE `id` = ?', ['LTR', 17303]],
            ],
            EInvoicingImportRecordingDatabaseStub::$executions
        );
    }

    public function testVariantHookAfterWritingWithoutMatchingPreparationWritesNothing(): void
    {
        $hook = $this->createHook();

        $hook->afterInsertingVariantData(17301);
        $hook->beforeWritingVariantData($this->createRow('variant', 'MTR'), '17231', '6570');
        $hook->afterInsertingVariantData(17302);
        $hook->afterUpdatingVariantData(17231);
        $hook->beforeWritingVariantData($this->createRow('variant', 'MTR'), '17231', '6570');
        $hook->afterUpdatingVariantData(17999);
        $hook->beforeWritingVariantData($this->createRow('variant', 'MTR'), false, 6601);
        $hook->afterUpdatingVariantData(17301);

        self::assertSame([], EInvoicingImportRecordingDatabaseStub::$executions);
    }

    public function testListenersAreRegisteredInTheEInvoicingBlockOfTheConfiguration(): void
    {
        $configContents = (string) file_get_contents(__DIR__ . '/../../src/Resources/contao/config/config.php');
        $blockStart = strpos($configContents, '// [E-Invoicing] BEGIN');
        $blockEnd = strpos($configContents, '// [E-Invoicing] END');

        self::assertIsInt($blockStart);
        self::assertIsInt($blockEnd);

        $listeners = [
            'import_validateRow' => 'validateRow',
            'import_beforeWritingProductData' => 'beforeWritingProductData',
            'import_afterInsertingProductData' => 'afterInsertingProductData',
            'import_afterUpdatingProductData' => 'afterUpdatingProductData',
            'import_beforeWritingVariantData' => 'beforeWritingVariantData',
            'import_afterInsertingVariantData' => 'afterInsertingVariantData',
            'import_afterUpdatingVariantData' => 'afterUpdatingVariantData',
        ];

        foreach ($listeners as $hookName => $method) {
            $registration = "\$GLOBALS['MERCONIS_HOOKS']['" . $hookName . "'][] = array(\n"
                . "    \\" . EInvoicingProductImportHook::class . "::class,\n"
                . "    '" . $method . "'\n"
                . ');';
            $registrationPosition = strpos($configContents, $registration);

            self::assertIsInt($registrationPosition, $hookName);
            self::assertGreaterThan($blockStart, $registrationPosition, $hookName);
            self::assertLessThan($blockEnd, $registrationPosition, $hookName);
            self::assertSame(1, substr_count($configContents, "['" . $hookName . "'][]"), $hookName);
        }
    }

    public function testTemplateExistsInGermanAndEnglishWithExactlyOnePlaceholder(): void
    {
        foreach (['de' => self::TEMPLATE_DE, 'en' => self::TEMPLATE_EN] as $language => $expectedTemplate) {
            $GLOBALS['TL_LANG'] = [];
            require __DIR__ . '/../../src/Resources/contao/languages/' . $language . '/einvoicing.php';
            $template = $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['ls_contao-merconis']['einvoicingImport']['invalidUnitCode'];

            self::assertSame($expectedTemplate, $template);
            self::assertSame(1, substr_count($template, '%'), $language);
            self::assertSame(1, substr_count($template, '%s'), $language);
            self::assertStringEndsWith(' 1, 3', sprintf($template, '1, 3'), $language);
        }
    }

    private function createHook(): EInvoicingProductImportHook
    {
        $framework = $this->createMock(ContaoFramework::class);
        $framework
            ->method('getAdapter')
            ->willReturnCallback(static fn (string $class): Adapter => match ($class) {
                System::class => new Adapter(EInvoicingLanguageFileLoaderStub::class),
                Database::class => new Adapter(EInvoicingImportRecordingDatabaseStub::class),
            });

        return new EInvoicingProductImportHook($framework);
    }

    /**
     * @return array<string, string>
     */
    private function createRow(string $type, string $unitCode): array
    {
        return [
            'type' => $type,
            'productcode' => 'E2005-' . $type,
            'name' => 'Testdatensatz',
            'einvoicingUnitCode' => $unitCode,
        ];
    }
}

/**
 * Ersetzt `Database::getInstance()` und protokolliert jede ausgeführte
 * Anweisung mit ihren Parametern.
 */
final class EInvoicingImportRecordingDatabaseStub
{
    /**
     * @var list<array{0: string, 1: list<mixed>}>
     */
    public static array $executions = [];

    public static function reset(): void
    {
        self::$executions = [];
    }

    public static function getInstance(): object
    {
        return new class () {
            public function prepare(string $query): object
            {
                return new class ($query) {
                    public function __construct(private readonly string $query)
                    {
                    }

                    public function execute(mixed ...$parameters): void
                    {
                        EInvoicingImportRecordingDatabaseStub::$executions[] = [$this->query, $parameters];
                    }
                };
            }
        };
    }
}
