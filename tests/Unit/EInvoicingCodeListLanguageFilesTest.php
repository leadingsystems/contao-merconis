<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingCodeLists;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Bezeichnungen der drei Codelisten in den E-Rechnungs-Sprachdateien
 * (Spec 27, Abschnitt 6.11; Spec 03, Abschnitt 1.8.1).
 */
final class EInvoicingCodeListLanguageFilesTest extends TestCase
{
    private const LANGUAGE_DIRECTORY = __DIR__ . '/../../src/Resources/contao/languages/';

    /**
     * @return array<string, array{string}>
     */
    public static function languageProvider(): array
    {
        return [
            'de' => ['de'],
            'en' => ['en'],
        ];
    }

    #[DataProvider('languageProvider')]
    public function testUnitNameExistsAndIsNotEmptyForEveryUnitCode(string $language): void
    {
        $unitNames = $this->loadLanguageStrings($language)['MSC']['einvoicingUnitName'];
        $unitCodes = array_map('strval', array_keys(EInvoicingCodeLists::getUnitCodes()));

        self::assertSame($unitCodes, array_map('strval', array_keys($unitNames)));

        foreach ($unitCodes as $unitCode) {
            self::assertIsString($unitNames[$unitCode], $language . ': ' . $unitCode);
            self::assertNotSame('', trim($unitNames[$unitCode]), $language . ': ' . $unitCode);
        }
    }

    /**
     * @return iterable<string, array{string, string, string, list<string>}>
     */
    public static function referenceListProvider(): iterable
    {
        $referenceLists = [
            'EAS' => ['tl_lsShopSettings', 'ls_shop_einvoicingSellerElectronicAddressSchemeRef', EInvoicingCodeLists::getEasCodeOptions()],
            'Payment Means' => ['tl_ls_shop_payment_methods', 'einvoicingPaymentMeansCodeRef', EInvoicingCodeLists::getPaymentMeansCodeOptions()],
            'Einheiten' => ['tl_ls_shop_product', 'einvoicingUnitCodeRef', EInvoicingCodeLists::getUnitCodeOptions()],
        ];

        foreach (['de', 'en'] as $language) {
            foreach ($referenceLists as $listName => [$table, $referenceKey, $codes]) {
                yield $listName . ' ' . $language => [$language, $table, $referenceKey, $codes];
            }
        }
    }

    /**
     * @param list<string> $codes
     */
    #[DataProvider('referenceListProvider')]
    public function testReferenceListContainsExactlyTheCodesOfTheCodeList(
        string $language,
        string $table,
        string $referenceKey,
        array $codes,
    ): void {
        $references = $this->loadLanguageStrings($language)[$table][$referenceKey];

        self::assertSame($codes, array_map('strval', array_keys($references)));

        foreach ($references as $code => $reference) {
            $prefix = $code . ' - ';
            self::assertStringStartsWith($prefix, $reference, $language . ': ' . $code);
            self::assertNotSame('', trim(substr($reference, strlen($prefix))), $language . ': ' . $code);
        }
    }

    public function testGermanFileContainsGermanLabelsAndEnglishFileTheCodeListNames(): void
    {
        $germanStrings = $this->loadLanguageStrings('de');
        $englishStrings = $this->loadLanguageStrings('en');

        self::assertSame('Stück', $germanStrings['MSC']['einvoicingUnitName']['H87']);
        self::assertSame('Kilogramm', $germanStrings['MSC']['einvoicingUnitName']['KGM']);
        self::assertSame('piece', $englishStrings['MSC']['einvoicingUnitName']['H87']);
        self::assertSame('kilogram', $englishStrings['MSC']['einvoicingUnitName']['KGM']);

        self::assertSame('H87 - Stück', $germanStrings['tl_ls_shop_product']['einvoicingUnitCodeRef']['H87']);
        self::assertSame('H87 - piece', $englishStrings['tl_ls_shop_product']['einvoicingUnitCodeRef']['H87']);
        self::assertSame('58 - SEPA-Überweisung', $germanStrings['tl_ls_shop_payment_methods']['einvoicingPaymentMeansCodeRef']['58']);
        self::assertSame('58 - SEPA credit transfer', $englishStrings['tl_ls_shop_payment_methods']['einvoicingPaymentMeansCodeRef']['58']);
        self::assertSame('EM - E-Mail (SMTP)', $germanStrings['tl_lsShopSettings']['ls_shop_einvoicingSellerElectronicAddressSchemeRef']['EM']);
        self::assertSame('EM - Electronic mail (SMPT)', $englishStrings['tl_lsShopSettings']['ls_shop_einvoicingSellerElectronicAddressSchemeRef']['EM']);
    }

    public function testElectronicAddressSchemeListFollowsCodeListsV18(): void
    {
        self::assertCount(103, EInvoicingCodeLists::getElectronicAddressSchemes());
        self::assertTrue(EInvoicingCodeLists::hasElectronicAddressScheme('9960'));
        self::assertSame('Taiwan Unified Business Number (UBN)', EInvoicingCodeLists::getElectronicAddressSchemes()['9960']);

        foreach (['de', 'en'] as $language) {
            self::assertSame(
                '9960 - Taiwan Unified Business Number (UBN)',
                $this->loadLanguageStrings($language)['tl_lsShopSettings']['ls_shop_einvoicingSellerElectronicAddressSchemeRef']['9960'],
                $language
            );
        }
    }

    /**
     * Weitere Sprachen erhalten die englischen Texte über den Rückfall auf
     * `en`; Merconis liefert keine weiteren E-Rechnungs-Sprachdateien.
     */
    public function testOnlyGermanAndEnglishLanguageFilesExist(): void
    {
        $languageFiles = glob(self::LANGUAGE_DIRECTORY . '*/einvoicing.php');
        self::assertIsArray($languageFiles);

        $languages = array_map(
            static fn (string $languageFile): string => basename(dirname($languageFile)),
            $languageFiles
        );
        sort($languages);

        self::assertSame(['de', 'en'], $languages);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadLanguageStrings(string $language): array
    {
        $languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $previousLanguageStrings = $GLOBALS['TL_LANG'] ?? null;

        try {
            require self::LANGUAGE_DIRECTORY . $language . '/einvoicing.php';

            return $GLOBALS['TL_LANG']['lsShopEinvoicing'];
        } finally {
            if ($languageStringsExisted) {
                $GLOBALS['TL_LANG'] = $previousLanguageStrings;
            } else {
                unset($GLOBALS['TL_LANG']);
            }
        }
    }
}
