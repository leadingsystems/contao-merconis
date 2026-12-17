<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/EInvoicingContaoLanguageTestSupport.php';
require_once __DIR__ . '/../Support/ImportCsvTestSupport.php';

use Contao\System;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingProductImportHook;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingContaoLanguageTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\ImportCsvTestSupport;
use Merconis\Core\ls_shop_importController;
use Merconis\Core\ls_shop_productManagementApiHelper;
use PHPUnit\Framework\TestCase;

/**
 * Hook `import_validateRow` in der Dateivalidierung des CSV-Imports
 * (`spec/product/13-import-export.md`, Abschnitte 1.8 und 6.1;
 * `spec/product/20-cross-domain-integration.md`, Abschnitt 4.12; ADR 0010;
 * Impl 0043): `ls_shop_importController::analyzeImportFile()` läuft
 * unverändert gegen das Testsystem (Steuerklassen, Sprachen, Seiten und
 * Konfiguration werden nur gelesen) mit einer temporären Importdatei. Der
 * Konstruktor des Importers wird nicht ausgeführt, weil er den
 * Importordner des Testsystems liest und gegebenenfalls leert.
 *
 * Globaler Zustand (Impl 0055): `setUp()` setzt `$GLOBALS['objPage']` und den
 * Sprach-Cache von `ls_shop_languageHelper` auf die Startseiten des
 * Testsystems (`de` mit Sprachen-Fallback und `en`, Domain leer);
 * `tearDown()` stellt den vorherigen Zustand wieder her. Der Test hängt
 * nicht davon ab, was vorher gelaufene Tests hinterlassen.
 */
final class ImportValidateRowHookContaoIntegrationTest extends TestCase
{
    private const TEMPLATE_DE = 'Feldwert für "einvoicingUnitCode" ist ungültig (kein Mengeneinheitencode aus der Codeliste der EN 16931): Zeile(n) Nr. %s';

    private string $importFile = '';

    /**
     * @var array<string, mixed>
     */
    private array $languageState;

    private mixed $validateRowHooks;

    private bool $sessionExisted = false;

    private mixed $session;

    private mixed $merconisGlobals;

    private bool $pageExisted = false;

    private mixed $page;

    private string $locale = '';

    protected function setUp(): void
    {
        parent::setUp();

        EInvoicingContaoLanguageTestSupport::bootHostProjectContainer();
        $this->languageState = EInvoicingContaoLanguageTestSupport::captureLanguageState();
        $this->validateRowHooks = $GLOBALS['MERCONIS_HOOKS']['import_validateRow'] ?? null;
        $this->sessionExisted = isset($_SESSION);
        $this->session = $_SESSION ?? null;
        $this->merconisGlobals = $GLOBALS['merconis_globals'] ?? null;
        $this->pageExisted = array_key_exists('objPage', $GLOBALS);
        $this->page = $GLOBALS['objPage'] ?? null;
        $this->locale = (string) setlocale(LC_ALL, '0');

        $GLOBALS['objPage'] = (object) ['language' => 'de', 'domain' => ''];
        $GLOBALS['merconis_globals'] = [
            'arr_cache' => [
                'arr_languages' => [
                    'arr_allLanguages' => ['de' => 'de', 'en' => 'en'],
                    'str_fallbackLanguage' => 'de',
                ],
            ],
        ];
        $_SESSION = [];
        unset($GLOBALS['MERCONIS_HOOKS']['import_validateRow']);
        ImportValidateRowRecordingListener::reset();

        EInvoicingContaoLanguageTestSupport::startRequestInLanguage('de');
        System::loadLanguageFile('default');

        $this->importFile = (string) tempnam(sys_get_temp_dir(), 'merconis-import-test-');
    }

    protected function tearDown(): void
    {
        if (is_file($this->importFile)) {
            unlink($this->importFile);
        }

        if ($this->validateRowHooks === null) {
            unset($GLOBALS['MERCONIS_HOOKS']['import_validateRow']);
        } else {
            $GLOBALS['MERCONIS_HOOKS']['import_validateRow'] = $this->validateRowHooks;
        }

        if ($this->sessionExisted) {
            $_SESSION = $this->session;
        } else {
            unset($_SESSION);
        }

        if ($this->merconisGlobals === null) {
            unset($GLOBALS['merconis_globals']);
        } else {
            $GLOBALS['merconis_globals'] = $this->merconisGlobals;
        }

        if ($this->pageExisted) {
            $GLOBALS['objPage'] = $this->page;
        } else {
            unset($GLOBALS['objPage']);
        }

        foreach (explode(';', $this->locale) as $localeSetting) {
            if (str_contains($localeSetting, '=')) {
                [$category, $value] = explode('=', $localeSetting, 2);
                if (defined($category)) {
                    setlocale(constant($category), $value);
                }
            } elseif ($localeSetting !== '') {
                setlocale(LC_ALL, $localeSetting);
            }
        }

        ImportValidateRowRecordingListener::reset();
        EInvoicingContaoLanguageTestSupport::restoreLanguageState($this->languageState);

        parent::tearDown();
    }

    public function testWithoutListenerAFileWithUnitCodesOfBothRecordTypesIsAccepted(): void
    {
        $result = $this->analyze([
            ImportCsvTestSupport::productRow('E2005-P1', ['einvoicingUnitCode' => 'ZZZ']),
            ImportCsvTestSupport::variantRow('E2005-V1', 'E2005-P1', ['einvoicingUnitCode' => 'FOO']),
            ImportCsvTestSupport::productRow('E2005-P2', ['einvoicingUnitCode' => 'KGM']),
            ImportCsvTestSupport::variantRow('E2005-V2', 'E2005-P2', ['einvoicingUnitCode' => '']),
        ]);

        self::assertFalse($result['hasError']);
        self::assertSame([], $result['arrMessages']);
        self::assertContains('einvoicingUnitCode', $result['arrKeys'], 'Die Spalte steht in der Kopfzeile.');
        self::assertSame(['products' => 2, 'variants' => 2, 'productLanguages' => 0, 'variantLanguages' => 0], $result['numRecords']);
    }

    public function testWithoutListenerTheCoreMessagesAreUnchanged(): void
    {
        $rows = $this->rowsWithCoreErrors();

        $withoutHook = $this->analyze($rows);

        self::assertTrue($withoutHook['hasError']);
        self::assertSame(
            [
                sprintf($GLOBALS['TL_LANG']['MSC']['ls_shop']['misc']['importErrors']['missingProductcode'], '2'),
                sprintf($GLOBALS['TL_LANG']['MSC']['ls_shop']['misc']['importErrors']['missingTaxClass'], '1, 4'),
            ],
            $withoutHook['arrMessages']
        );

        $GLOBALS['MERCONIS_HOOKS']['import_validateRow'] = [];
        self::assertSame($withoutHook, $this->analyze($rows), 'Leere Listener-Liste');

        $GLOBALS['MERCONIS_HOOKS']['import_validateRow'] = [[ImportValidateRowRecordingListener::class, 'returnNothing']];
        self::assertSame($withoutHook, $this->analyze($rows), 'Listener ohne Meldung');

        $GLOBALS['MERCONIS_HOOKS']['import_validateRow'] = [
            [ImportValidateRowRecordingListener::class, 'returnNoList'],
            [ImportValidateRowRecordingListener::class, 'returnUnusableEntries'],
        ];
        self::assertSame($withoutHook, $this->analyze($rows), 'Listener ohne Liste bzw. mit unbrauchbaren Einträgen');
    }

    public function testListenerReceivesEachDataRowWithItsRowNumberCountedLikeTheCoreChecks(): void
    {
        $GLOBALS['MERCONIS_HOOKS']['import_validateRow'] = [[ImportValidateRowRecordingListener::class, 'returnNothing']];

        $this->analyze([
            ImportCsvTestSupport::productRow('E2005-P1'),
            [],
            ImportCsvTestSupport::variantRow('E2005-V1', 'E2005-P1', ['einvoicingUnitCode' => 'MTR']),
            ImportCsvTestSupport::productRow('E2005-P2', ['language' => 'en']),
        ]);

        self::assertSame([1, 3, 4], array_column(ImportValidateRowRecordingListener::$calls, 'rowNumber'));
        $variantRow = ImportValidateRowRecordingListener::$calls[1]['row'];
        self::assertSame('variant', $variantRow['type']);
        self::assertSame('E2005-V1', $variantRow['productcode']);
        self::assertSame('MTR', $variantRow['einvoicingUnitCode']);
        self::assertSame(ImportCsvTestSupport::columns(['einvoicingUnitCode']), array_keys($variantRow));
    }

    public function testListenerMessagesAreMergedPerTemplateWithRowNumbersAndRejectTheFile(): void
    {
        $GLOBALS['MERCONIS_HOOKS']['import_validateRow'] = [
            [ImportValidateRowRecordingListener::class, 'flagRows'],
            [ImportValidateRowRecordingListener::class, 'flagRows'],
        ];
        ImportValidateRowRecordingListener::$templatesByProductCode = [
            'E2005-P1' => ['Vorlage A: Zeilen %s'],
            'E2005-V1' => ['Vorlage A: Zeilen %s', 'Vorlage B: Zeilen %s'],
            'E2005-V2' => ['Vorlage A: Zeilen %s'],
        ];

        $result = $this->analyze(array_merge($this->rowsWithCoreErrors(), [
            ImportCsvTestSupport::variantRow('E2005-V1', 'E2005-P3'),
            ImportCsvTestSupport::variantRow('E2005-V2', 'E2005-P3'),
        ]));

        self::assertTrue($result['hasError']);
        self::assertSame(
            [
                sprintf($GLOBALS['TL_LANG']['MSC']['ls_shop']['misc']['importErrors']['missingProductcode'], '2'),
                sprintf($GLOBALS['TL_LANG']['MSC']['ls_shop']['misc']['importErrors']['missingTaxClass'], '1, 4'),
                'Vorlage A: Zeilen 1, 5, 6',
                'Vorlage B: Zeilen 5',
            ],
            $result['arrMessages']
        );
    }

    public function testListenerMessagesAloneRejectAnOtherwiseValidFile(): void
    {
        $GLOBALS['MERCONIS_HOOKS']['import_validateRow'] = [[ImportValidateRowRecordingListener::class, 'flagRows']];
        ImportValidateRowRecordingListener::$templatesByProductCode = ['E2005-V1' => ['Vorlage C %s']];

        $result = $this->analyze([
            ImportCsvTestSupport::productRow('E2005-P1'),
            ImportCsvTestSupport::variantRow('E2005-V1', 'E2005-P1'),
        ]);

        self::assertTrue($result['hasError']);
        self::assertSame(['Vorlage C 2'], $result['arrMessages']);
    }

    public function testEInvoicingListenerRejectsInvalidUnitCodesOfProductAndVariantRowsWithTheirRowNumbers(): void
    {
        $GLOBALS['MERCONIS_HOOKS']['import_validateRow'] = [[EInvoicingProductImportHook::class, 'validateRow']];

        $result = $this->analyze([
            ImportCsvTestSupport::productRow('E2005-P1', ['einvoicingUnitCode' => 'ZZZ']),
            ImportCsvTestSupport::variantRow('E2005-V1', 'E2005-P1', ['einvoicingUnitCode' => 'FOO']),
            ImportCsvTestSupport::productRow('E2005-P2', ['einvoicingUnitCode' => ' h87 ']),
            ImportCsvTestSupport::variantRow('E2005-V2', 'E2005-P2', ['einvoicingUnitCode' => 'MTR']),
            ImportCsvTestSupport::variantRow('E2005-V3', 'E2005-P2', ['einvoicingUnitCode' => '']),
            ImportCsvTestSupport::variantRow('E2005-V4', 'E2005-P2', ['einvoicingUnitCode' => 'Stück']),
        ]);

        self::assertTrue($result['hasError']);
        self::assertSame([sprintf(self::TEMPLATE_DE, '1, 2, 6')], $result['arrMessages']);
    }

    public function testEInvoicingListenerAcceptsAFileWithValidOrEmptyCodes(): void
    {
        $GLOBALS['MERCONIS_HOOKS']['import_validateRow'] = [[EInvoicingProductImportHook::class, 'validateRow']];

        $result = $this->analyze([
            ImportCsvTestSupport::productRow('E2005-P1', ['einvoicingUnitCode' => 'KGM']),
            ImportCsvTestSupport::variantRow('E2005-V1', 'E2005-P1', ['einvoicingUnitCode' => 'mtr']),
            ImportCsvTestSupport::variantRow('E2005-V2', 'E2005-P1', ['einvoicingUnitCode' => '']),
        ]);

        self::assertFalse($result['hasError']);
        self::assertSame([], $result['arrMessages']);
    }

    public function testEInvoicingListenerDoesNotRejectAFileBecauseOfInvalidCodesInDeleteRows(): void
    {
        $GLOBALS['MERCONIS_HOOKS']['import_validateRow'] = [[EInvoicingProductImportHook::class, 'validateRow']];

        $result = $this->analyze([
            ImportCsvTestSupport::productRow('E2005-P1', ['delete' => 'x', 'einvoicingUnitCode' => 'ZZZ']),
            ImportCsvTestSupport::variantRow('E2005-V1', 'E2005-P1', ['delete' => 'x', 'einvoicingUnitCode' => 'FOO']),
            ImportCsvTestSupport::productRow('E2005-P2', ['einvoicingUnitCode' => 'KGM']),
        ]);

        self::assertFalse($result['hasError']);
        self::assertSame([], $result['arrMessages']);
        self::assertTrue($result['deletesRecords']);
    }

    public function testEInvoicingListenerStillChecksIgnoreRowsAndRowsWithoutOwnDeleteFlag(): void
    {
        $GLOBALS['MERCONIS_HOOKS']['import_validateRow'] = [[EInvoicingProductImportHook::class, 'validateRow']];

        $result = $this->analyze([
            ImportCsvTestSupport::productRow('E2005-P1', ['delete' => 'x', 'einvoicingUnitCode' => 'ZZZ']),
            ImportCsvTestSupport::variantRow('E2005-V1', 'E2005-P1', ['einvoicingUnitCode' => 'FOO']),
            ImportCsvTestSupport::productRow('E2005-P2', ['ignore' => 'x', 'einvoicingUnitCode' => 'ZZZ']),
            ImportCsvTestSupport::variantRow('E2005-V2', 'E2005-P2', ['delete' => '0', 'einvoicingUnitCode' => 'Stück']),
        ]);

        self::assertTrue($result['hasError']);
        self::assertSame([sprintf(self::TEMPLATE_DE, '2, 3, 4')], $result['arrMessages']);
    }

    /**
     * Zeile 1 und 4: Steuerklasse unbekannt; Zeile 2: Artikelnummer fehlt.
     *
     * @return list<array<string, string>>
     */
    private function rowsWithCoreErrors(): array
    {
        return [
            ImportCsvTestSupport::productRow('E2005-P1', ['taxclass' => 'gibt-es-nicht']),
            ImportCsvTestSupport::productRow('', ['name' => 'ohne Artikelnummer']),
            ImportCsvTestSupport::productRow('E2005-P3'),
            ImportCsvTestSupport::productRow('E2005-P4', ['taxclass' => 'gibt-es-nicht']),
        ];
    }

    /**
     * @param list<array<string, string>> $rows
     *
     * @return array<string, mixed> Dateiinformationen nach der Validierung
     */
    private function analyze(array $rows): array
    {
        ImportCsvTestSupport::writeFile($this->importFile, ImportCsvTestSupport::columns(['einvoicingUnitCode']), $rows);

        $_SESSION['lsShop']['importFileInfo'] = [
            'fullFilename' => $this->importFile,
            'numRecords' => ['products' => 0, 'variants' => 0, 'productLanguages' => 0, 'variantLanguages' => 0],
            'changesStock' => false,
            'deletesRecords' => false,
            'arrKeys' => [],
            'arrAnalyzingInfo' => ['product_productcodes' => [], 'variant_productcodes' => []],
            'hasError' => false,
            'arrMessages' => [],
            'lastFilePointerPosition' => 0,
        ];

        $importerClass = new \ReflectionClass(ls_shop_importController::class);
        $importer = $importerClass->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ls_shop_importController::class, 'dataRowTypesInOrderToProcess'))
            ->setValue($importer, ls_shop_productManagementApiHelper::$dataRowTypesInOrderToProcess);
        (new \ReflectionProperty(ls_shop_importController::class, 'bln_importFileHasRowForVersionAndSpecialChars'))
            ->setValue($importer, true);

        (new \ReflectionMethod(ls_shop_importController::class, 'analyzeImportFile'))->invoke($importer);
        unset($importer);

        $result = $_SESSION['lsShop']['importFileInfo'];
        unset($result['lastFilePointerPosition'], $result['intCurrentlyReadImportFileRow']);

        return $result;
    }
}

/**
 * Listener am Hook `import_validateRow` für die Tests: protokolliert jeden
 * Aufruf und gibt je Artikelnummer konfigurierte Meldungsvorlagen zurück.
 */
final class ImportValidateRowRecordingListener
{
    /**
     * @var list<array{row: array<string, mixed>, rowNumber: int}>
     */
    public static array $calls = [];

    /**
     * @var array<string, list<string>>
     */
    public static array $templatesByProductCode = [];

    public static function reset(): void
    {
        self::$calls = [];
        self::$templatesByProductCode = [];
    }

    /**
     * @param array<string, mixed> $row
     */
    public function returnNothing(array $row, int $rowNumber): array
    {
        self::$calls[] = ['row' => $row, 'rowNumber' => $rowNumber];

        return [];
    }

    /**
     * @param array<string, mixed> $row
     */
    public function returnNoList(array $row, int $rowNumber): mixed
    {
        self::$calls[] = ['row' => $row, 'rowNumber' => $rowNumber];

        return null;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<mixed>
     */
    public function returnUnusableEntries(array $row, int $rowNumber): array
    {
        self::$calls[] = ['row' => $row, 'rowNumber' => $rowNumber];

        return ['', null, 5, ['verschachtelt %s']];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<string>
     */
    public function flagRows(array $row, int $rowNumber): array
    {
        self::$calls[] = ['row' => $row, 'rowNumber' => $rowNumber];

        return self::$templatesByProductCode[(string) $row['productcode']] ?? [];
    }
}
