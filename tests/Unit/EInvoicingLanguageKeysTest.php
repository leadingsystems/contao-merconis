<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EInvoicingLanguageKeysTest extends TestCase
{
    private const LANGUAGE_FILE_PATTERN = __DIR__ . '/../../src/Resources/contao/languages/%s/einvoicing.php';

    /**
     * Schlüssel der E-Rechnungs-Palette und der Zahlungsmethode aus Run 010,
     * Stage 002 (Impl 0034).
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function stageKeyProvider(): iterable
    {
        $shopSettingsScope = ['tl_lsShopSettings', 'ls_contao-merconis'];
        $paymentMethodsScope = ['tl_ls_shop_payment_methods', 'ls_contao-merconis'];

        foreach ([
            'ls_shop_einvoicingSellerAccounts',
            'ls_shop_einvoicingSellerIdentifier',
            'ls_shop_einvoicingRemittanceTemplate',
            'ls_shop_einvoicingPaidStatusDimension',
            'ls_shop_einvoicingPaidStatusValues',
        ] as $fieldName) {
            yield $fieldName . ' label' => [[...$shopSettingsScope, $fieldName, '0']];
            yield $fieldName . ' description' => [[...$shopSettingsScope, $fieldName, '1']];
        }

        foreach (['iban', 'bic', 'accountName', 'bankName'] as $columnKey) {
            yield 'account column ' . $columnKey => [[...$shopSettingsScope, 'einvoicingSellerAccountColumns', $columnKey]];
        }

        yield 'paid status dimension blank option' => [[...$shopSettingsScope, 'ls_shop_einvoicingPaidStatusDimension', 'blankOption']];

        foreach (['1', '2', '3', '4', '5'] as $dimension) {
            yield 'paid status dimension option ' . $dimension => [
                [...$shopSettingsScope, 'ls_shop_einvoicingPaidStatusDimension', 'options', $dimension],
            ];
        }

        foreach ([
            'sellerAccountsUnreadable',
            'sellerAccountWithoutIban',
            'sellerAccountInvalidIban',
            'sellerAccountInvalidBic',
            'remittanceTemplateUnknownPlaceholder',
        ] as $messageKey) {
            yield 'message ' . $messageKey => [[...$shopSettingsScope, 'einvoicingSettingsErrors', $messageKey]];
        }

        yield 'payment terms note description' => [[...$paymentMethodsScope, 'einvoicingPaymentTermsNote', '1']];
        yield 'additional info label' => [[...$paymentMethodsScope, 'additionalInfoLabel']];
        yield 'additional info explanation' => [[...$paymentMethodsScope, 'additionalInfoExplanation']];
        yield 'paid invoice note' => [['MSC', 'ls_contao-merconis', 'einvoicingPaidInvoiceNote']];
        yield 'missing seller account' => [['MSC', 'ls_contao-merconis', 'einvoicingFailureReasons', 'EINVOICING_MISSING_BT_84']];
    }

    /**
     * Beschriftungen der Standard-PDF-Rechnung für die Werte des
     * Rechnungsdatensatzes (Run 010, Stage 005;
     * `spec/product/11-messaging-system.md`, Abschnitt 6.5).
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function standardInvoiceLabelProvider(): iterable
    {
        foreach ([
            'deliveryDate',
            'sellerIdentifier',
            'prepaidAmount',
            'duePayableAmount',
            'dueDate',
            'sellerAccounts',
            'iban',
            'bic',
            'accountName',
            'remittanceInformation',
            'bankName',
        ] as $labelKey) {
            yield 'standard invoice label ' . $labelKey => [['MSC', 'ls_contao-merconis', 'einvoicingStandardInvoice', $labelKey]];
        }
    }

    /**
     * Klarnamen für Rechnungsscripts zu jedem Mengeneinheitencode, den die
     * Ableitung beim Bestellabschluss erzeugen kann
     * (`spec/product/08-e-invoicing.md`, Abschnitt "Mengeneinheitencode"),
     * sowie `C62`.
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function unitNameProvider(): iterable
    {
        foreach ([
            'H87', 'C62', 'MTR', 'MTK', 'MTQ', 'KGM', 'PR', 'SET', 'XSA', 'XRO',
            'XPA', 'XCT', 'XCX', 'XBJ', 'XPK', 'XBO', 'XCA', 'XTU', 'XBX',
        ] as $unitCode) {
            yield 'unit name ' . $unitCode => [['MSC', 'ls_contao-merconis', 'einvoicingUnitNames', $unitCode]];
        }
    }

    /**
     * @dataProvider unitNameProvider
     *
     * @param list<string> $keyPath
     */
    #[DataProvider('unitNameProvider')]
    public function testUnitNameExistsAsNonEmptyTextInGermanAndEnglish(array $keyPath): void
    {
        $this->testStageKeyExistsAsNonEmptyTextInGermanAndEnglish($keyPath);
    }

    public function testUnitNamesAreClearNamesInTheLanguageOfTheFile(): void
    {
        $germanUnitNames = $this->loadTranslations('de')['MSC']['ls_contao-merconis']['einvoicingUnitNames'];
        $englishUnitNames = $this->loadTranslations('en')['MSC']['ls_contao-merconis']['einvoicingUnitNames'];

        self::assertSame(['Stück', 'Stück', 'Packung', 'Paar'], [
            $germanUnitNames['H87'],
            $germanUnitNames['C62'],
            $germanUnitNames['XPK'],
            $germanUnitNames['PR'],
        ]);
        self::assertSame(['piece', 'piece', 'package', 'pair'], [
            $englishUnitNames['H87'],
            $englishUnitNames['C62'],
            $englishUnitNames['XPK'],
            $englishUnitNames['PR'],
        ]);
    }

    /**
     * Maßeinheiten erscheinen als Kurzform, in `de` und `en` gleich.
     */
    public function testMeasurementUnitsAreShortFormsIdenticalInGermanAndEnglish(): void
    {
        $expectedShortForms = ['MTR' => 'm', 'MTK' => 'm²', 'MTQ' => 'm³', 'KGM' => 'kg'];

        foreach (['de', 'en'] as $language) {
            $unitNames = $this->loadTranslations($language)['MSC']['ls_contao-merconis']['einvoicingUnitNames'];

            self::assertSame(
                $expectedShortForms,
                array_intersect_key($unitNames, $expectedShortForms),
                'Sprache ' . $language
            );
        }
    }

    /**
     * @dataProvider standardInvoiceLabelProvider
     *
     * @param list<string> $keyPath
     */
    #[DataProvider('standardInvoiceLabelProvider')]
    public function testStandardInvoiceLabelExistsAsNonEmptyTextInGermanAndEnglish(array $keyPath): void
    {
        $this->testStageKeyExistsAsNonEmptyTextInGermanAndEnglish($keyPath);
    }

    public function testStandardInvoiceLabelsDifferBetweenGermanAndEnglish(): void
    {
        $germanLabels = $this->loadTranslations('de')['MSC']['ls_contao-merconis']['einvoicingStandardInvoice'];
        $englishLabels = $this->loadTranslations('en')['MSC']['ls_contao-merconis']['einvoicingStandardInvoice'];

        self::assertSame('Leistungsdatum', $germanLabels['deliveryDate']);
        self::assertSame('Delivery date', $englishLabels['deliveryDate']);
        self::assertSame('Verwendungszweck', $germanLabels['remittanceInformation']);
        self::assertSame('Payment reference', $englishLabels['remittanceInformation']);
    }

    public function testPaidInvoiceNoteIsTheFixedTextOfTheSpecification(): void
    {
        self::assertSame(
            'Der Rechnungsbetrag ist bereits beglichen.',
            $this->loadTranslations('de')['MSC']['ls_contao-merconis']['einvoicingPaidInvoiceNote']
        );
        self::assertSame(
            'The invoice amount has already been paid.',
            $this->loadTranslations('en')['MSC']['ls_contao-merconis']['einvoicingPaidInvoiceNote']
        );
    }

    public function testSingleFieldsForSellerIbanAndBicHaveNoLabelsAnyMore(): void
    {
        foreach (['de', 'en'] as $language) {
            $shopSettingsTranslations = $this->loadTranslations($language)['tl_lsShopSettings']['ls_contao-merconis'];

            self::assertArrayNotHasKey('ls_shop_einvoicingSellerIban', $shopSettingsTranslations, $language);
            self::assertArrayNotHasKey('ls_shop_einvoicingSellerBic', $shopSettingsTranslations, $language);
        }
    }

    public function testMissingSellerAccountMessageKeepsTheCodeTokenInBothLanguages(): void
    {
        foreach (['de', 'en'] as $language) {
            self::assertStringContainsString(
                '{paymentMeansCode}',
                $this->loadTranslations($language)['MSC']['ls_contao-merconis']['einvoicingFailureReasons']['EINVOICING_MISSING_BT_84'],
                $language
            );
        }
    }

    /**
     * @dataProvider stageKeyProvider
     *
     * @param list<string> $keyPath
     */
    #[DataProvider('stageKeyProvider')]
    public function testStageKeyExistsAsNonEmptyTextInGermanAndEnglish(array $keyPath): void
    {
        foreach (['de', 'en'] as $language) {
            $translation = $this->translationAt($this->loadTranslations($language), $keyPath);

            self::assertIsString($translation, $language . ': ' . implode(' > ', $keyPath));
            self::assertNotSame('', trim($translation), $language . ': ' . implode(' > ', $keyPath));
        }
    }

    public function testGermanAndEnglishFilesHaveTheSameKeys(): void
    {
        self::assertSame(
            $this->keyPaths($this->loadTranslations('de')),
            $this->keyPaths($this->loadTranslations('en'))
        );
    }

    public function testMessagesKeepTheirReplacementTokensInBothLanguages(): void
    {
        $expectedTokensByMessage = [
            'sellerAccountWithoutIban' => ['{row}'],
            'sellerAccountInvalidIban' => ['{row}', '{iban}'],
            'sellerAccountInvalidBic' => ['{row}', '{bic}'],
            'remittanceTemplateUnknownPlaceholder' => ['{placeholders}', '{invoiceNumber}', '{customerNumber}'],
        ];

        foreach (['de', 'en'] as $language) {
            $messages = $this->loadTranslations($language)['tl_lsShopSettings']['ls_contao-merconis']['einvoicingSettingsErrors'];

            foreach ($expectedTokensByMessage as $messageKey => $expectedTokens) {
                foreach ($expectedTokens as $expectedToken) {
                    self::assertStringContainsString($expectedToken, $messages[$messageKey], $language . ': ' . $messageKey);
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function loadTranslations(string $language): array
    {
        $languageBackup = $GLOBALS['TL_LANG']['lsShopEinvoicing'] ?? null;

        require sprintf(self::LANGUAGE_FILE_PATTERN, $language);
        $translations = $GLOBALS['TL_LANG']['lsShopEinvoicing'];

        if ($languageBackup === null) {
            unset($GLOBALS['TL_LANG']['lsShopEinvoicing']);
        } else {
            $GLOBALS['TL_LANG']['lsShopEinvoicing'] = $languageBackup;
        }

        return $translations;
    }

    /**
     * @param array<string, mixed> $translations
     * @param list<string> $keyPath
     */
    private function translationAt(array $translations, array $keyPath): mixed
    {
        $translationNode = $translations;

        foreach ($keyPath as $key) {
            if (!is_array($translationNode) || !array_key_exists($key, $translationNode)) {
                return null;
            }

            $translationNode = $translationNode[$key];
        }

        return $translationNode;
    }

    /**
     * @param array<mixed> $translations
     *
     * @return list<string>
     */
    private function keyPaths(array $translations, string $parentPath = ''): array
    {
        $keyPaths = [];

        foreach ($translations as $key => $translationNode) {
            $keyPath = $parentPath . '/' . $key;
            $keyPaths[] = $keyPath;

            if (is_array($translationNode)) {
                array_push($keyPaths, ...$this->keyPaths($translationNode, $keyPath));
            }
        }

        return $keyPaths;
    }
}
