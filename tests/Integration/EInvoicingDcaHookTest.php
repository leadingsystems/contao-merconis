<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingDcaHook;
use PHPUnit\Framework\TestCase;

final class EInvoicingDcaHookTest extends TestCase
{
    private const CONFIG_FILE = __DIR__ . '/../../src/Resources/contao/config/config.php';
    private const LANGUAGE_FILE_DE = __DIR__ . '/../../src/Resources/contao/languages/de/einvoicing.php';
    private const LANGUAGE_FILE_EN = __DIR__ . '/../../src/Resources/contao/languages/en/einvoicing.php';

    private EInvoicingDcaHook $hook;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hook = new EInvoicingDcaHook();

        unset(
            $GLOBALS['TL_DCA']['tl_lsShopSettings'],
            $GLOBALS['TL_DCA']['tl_member'],
            $GLOBALS['TL_DCA']['tl_member_group'],
            $GLOBALS['TL_DCA']['tl_ls_shop_orders'],
            $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods'],
            $GLOBALS['TL_DCA']['tl_ls_shop_product'],
            $GLOBALS['TL_DCA']['tl_ls_shop_steuersaetze'],
            $GLOBALS['TL_LANG']['lsShopEinvoicing'],
            $GLOBALS['TL_LANG']['tl_lsShopSettings'],
            $GLOBALS['TL_LANG']['tl_member'],
            $GLOBALS['TL_LANG']['tl_member_group'],
            $GLOBALS['TL_LANG']['tl_ls_shop_orders'],
            $GLOBALS['TL_LANG']['tl_ls_shop_payment_methods'],
            $GLOBALS['TL_LANG']['tl_ls_shop_product'],
            $GLOBALS['TL_LANG']['tl_ls_shop_steuersaetze']
        );
    }

    public function testShopSettingsDcaAddsConfiguredFieldsAndLegend(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'de';
        $GLOBALS['TL_DCA']['tl_lsShopSettings'] = [
            'palettes' => [
                'default' => '{basic_legend},ls_shop_country;{euSettings_legend},ls_shop_ownVATID;',
            ],
            'fields' => [
                'ls_shop_euCountrycodes' => [
                    'eval' => [],
                ],
            ],
        ];

        $this->hook->onLoadDataContainer('tl_lsShopSettings');

        self::assertArrayHasKey(
            'ls_shop_einvoicingSellerElectronicAddressScheme',
            $GLOBALS['TL_DCA']['tl_lsShopSettings']['fields']
        );
        self::assertArrayNotHasKey(
            'einvoicingPaymentTermsDays',
            $GLOBALS['TL_DCA']['tl_lsShopSettings']['fields']
        );
        self::assertArrayNotHasKey(
            'einvoicingPaymentTermsNote',
            $GLOBALS['TL_DCA']['tl_lsShopSettings']['fields']
        );
        self::assertArrayHasKey(
            'ls_shop_einvoicingSellerCreditorId',
            $GLOBALS['TL_DCA']['tl_lsShopSettings']['fields']
        );
        self::assertSame(
            ['Firmenname/Händlername', 'Bitte tragen Sie hier den Firmennamen, Händlernamen oder persönlichen Namen ein, der in der E-Rechnung als Verkäufername verwendet werden soll.'],
            $GLOBALS['TL_DCA']['tl_lsShopSettings']['fields']['ls_shop_einvoicingSellerName']['label']
        );
        self::assertTrue($GLOBALS['TL_DCA']['tl_lsShopSettings']['fields']['ls_shop_einvoicingSellerName']['eval']['mandatory']);
        self::assertTrue($GLOBALS['TL_DCA']['tl_lsShopSettings']['fields']['ls_shop_euCountrycodes']['eval']['mandatory']);

        $easField = $GLOBALS['TL_DCA']['tl_lsShopSettings']['fields']['ls_shop_einvoicingSellerElectronicAddressScheme'];
        self::assertSame('text', $easField['inputType']);
        self::assertTrue($easField['eval']['mandatory']);
        self::assertSame(16, $easField['eval']['maxlength']);
        self::assertArrayNotHasKey('options', $easField);
        self::assertArrayNotHasKey('reference', $easField);
        self::assertArrayHasKey('save_callback', $easField);

        $creditorIdField = $GLOBALS['TL_DCA']['tl_lsShopSettings']['fields']['ls_shop_einvoicingSellerCreditorId'];
        self::assertSame('text', $creditorIdField['inputType']);
        self::assertSame(35, $creditorIdField['eval']['maxlength']);

        $palette = $GLOBALS['TL_DCA']['tl_lsShopSettings']['palettes']['default'];
        self::assertStringContainsString('{lsShopEinvoicing_legend}', $palette);
        self::assertLessThan(
            strpos($palette, '{euSettings_legend}'),
            strpos($palette, '{lsShopEinvoicing_legend}')
        );
        self::assertStringContainsString(
            'ls_shop_einvoicingSellerCreditorId',
            $palette
        );
    }

    /**
     * Die Hilfetexte dürfen Spec 27, Abschnitt 6.1, nicht widersprechen: IBAN
     * Pflicht und Übertragung nur bei den Codes 30 und 58, BIC optional.
     *
     * @dataProvider sellerBankAccountHelpTextProvider
     */
    public function testSellerBankAccountHelpTextsNameTheCreditTransferCodes(
        string $language,
        string $expectedIbanHelpText,
        string $expectedBicHelpText,
    ): void {
        $GLOBALS['TL_LANGUAGE'] = $language;
        $GLOBALS['TL_DCA']['tl_lsShopSettings'] = [
            'palettes' => [
                'default' => '{basic_legend},ls_shop_country;{euSettings_legend},ls_shop_ownVATID;',
            ],
            'fields' => [],
        ];

        $this->hook->onLoadDataContainer('tl_lsShopSettings');

        $fields = $GLOBALS['TL_DCA']['tl_lsShopSettings']['fields'];
        self::assertSame($expectedIbanHelpText, $fields['ls_shop_einvoicingSellerIban']['label'][1]);
        self::assertSame($expectedBicHelpText, $fields['ls_shop_einvoicingSellerBic']['label'][1]);
        self::assertArrayNotHasKey('mandatory', $fields['ls_shop_einvoicingSellerIban']['eval']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function sellerBankAccountHelpTextProvider(): iterable
    {
        yield 'de' => [
            'de',
            'Bitte tragen Sie hier die IBAN des Verkäufers ein. Sie ist Pflicht bei Zahlungsarten mit dem Zahlungsart-Code 30 oder 58 (Überweisung) und wird nur bei diesen Codes in die E-Rechnung übertragen.',
            'Bitte tragen Sie hier optional den BIC des Verkäufers ein. Er wird nur bei Zahlungsarten mit dem Zahlungsart-Code 30 oder 58 (Überweisung) in die E-Rechnung übertragen.',
        ];
        yield 'en' => [
            'en',
            'Please enter the seller IBAN here. It is mandatory for payment methods with payment means code 30 or 58 (credit transfer) and is only transferred to the e-invoice for these codes.',
            'Please optionally enter the seller BIC here. It is only transferred to the e-invoice for payment methods with payment means code 30 or 58 (credit transfer).',
        ];
    }

    public function testMemberDcaAddsSepaFieldsInDedicatedLegend(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'de';
        $GLOBALS['TL_DCA']['tl_member'] = [
            'palettes' => [
                'default' => '{contact_legend},firstname,lastname;{lsShop_legend},VATID;',
            ],
            'fields' => [],
        ];

        $this->hook->onLoadDataContainer('tl_member');

        self::assertSame(
            "varchar(35) NOT NULL default ''",
            $GLOBALS['TL_DCA']['tl_member']['fields']['lsShopEinvoicingMandateReference']['sql']
        );
        self::assertSame(
            "varchar(34) NOT NULL default ''",
            $GLOBALS['TL_DCA']['tl_member']['fields']['lsShopEinvoicingDebtorIban']['sql']
        );
        self::assertSame(
            ['Mandatsreferenz', 'Bitte tragen Sie hier optional die SEPA-Mandatsreferenz dieses Mitglieds ein.'],
            $GLOBALS['TL_DCA']['tl_member']['fields']['lsShopEinvoicingMandateReference']['label']
        );
        self::assertSame(
            ['Käufer-IBAN', 'Bitte tragen Sie hier optional die dem SEPA-Mandat zugeordnete IBAN dieses Mitglieds ein.'],
            $GLOBALS['TL_DCA']['tl_member']['fields']['lsShopEinvoicingDebtorIban']['label']
        );
        self::assertStringContainsString(
            '{lsShopEinvoicing_legend},lsShopEinvoicingMandateReference,lsShopEinvoicingDebtorIban',
            $GLOBALS['TL_DCA']['tl_member']['palettes']['default']
        );
    }

    /**
     * Zahlungskonditionen stammen nur von der Zahlungsmethode (Spec 27,
     * Abschnitt 6.2); die Mitgliedergruppe erhält keine E-Rechnungs-Felder.
     */
    public function testMemberGroupDcaRemainsWithoutEInvoicingFields(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'de';
        $memberGroupDca = [
            'config' => [],
            'palettes' => [
                'default' => '{redirect_legend},disable,start,stop;{lsShop_legend},lsShopStandardPaymentMethod;',
            ],
            'fields' => [],
        ];
        $GLOBALS['TL_DCA']['tl_member_group'] = $memberGroupDca;

        $this->hook->onLoadDataContainer('tl_member_group');

        self::assertSame($memberGroupDca, $GLOBALS['TL_DCA']['tl_member_group']);
        self::assertArrayNotHasKey('tl_member_group', $GLOBALS['TL_LANG']['lsShopEinvoicing'] ?? []);
    }

    public function testLanguageFilesContainNoMemberGroupPaymentTerms(): void
    {
        foreach ([self::LANGUAGE_FILE_DE, self::LANGUAGE_FILE_EN] as $languageFile) {
            unset($GLOBALS['TL_LANG']['lsShopEinvoicing']);
            require $languageFile;

            self::assertArrayNotHasKey('tl_member_group', $GLOBALS['TL_LANG']['lsShopEinvoicing']);
            self::assertStringNotContainsString('lsShopEinvoicingPaymentTerms', (string) file_get_contents($languageFile));
        }
    }

    public function testOrdersDcaAddsOptionalDeliveryDateOverrideField(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'de';
        $GLOBALS['TL_DCA']['tl_ls_shop_orders'] = [
            'palettes' => [
                'default' => '{paymentInfo_legend},paymentMethod_moduleReturnData;{shippingTracking_legend},shippingTrackingNr;',
            ],
            'fields' => [],
        ];

        $this->hook->onLoadDataContainer('tl_ls_shop_orders');

        $field = $GLOBALS['TL_DCA']['tl_ls_shop_orders']['fields']['einvoicingDeliveryDate'];

        self::assertSame('text', $field['inputType']);
        self::assertSame("varchar(10) NOT NULL default ''", $field['sql']);
        self::assertSame('date', $field['eval']['rgxp']);
        self::assertTrue($field['eval']['datepicker']);
        self::assertSame('w50 wizard', $field['eval']['tl_class']);
        self::assertSame('Lieferdatum (BT-72)', $field['label'][0]);
        self::assertSame(
            'Optionales Händler-Override für das tatsächliche Lieferdatum. Leer bedeutet: Rechnungsdatum verwenden.',
            $field['label'][1]
        );
        self::assertStringContainsString(
            '{lsShopEinvoicing_legend},einvoicingDeliveryDate',
            $GLOBALS['TL_DCA']['tl_ls_shop_orders']['palettes']['default']
        );
    }

    public function testPaymentMethodsDcaAddsPaymentMeansCodeSelectWithoutDefault(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'de';
        $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods'] = [
            'palettes' => [
                'default' => '{title_legend},title;{type_legend},type;{steuersatz_legend},dynamicSteuersatzType;{published_legend},published;',
            ],
            'fields' => [],
        ];

        $this->hook->onLoadDataContainer('tl_ls_shop_payment_methods');

        $field = $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods']['fields']['einvoicingPaymentMeansCode'];

        self::assertSame('select', $field['inputType']);
        self::assertArrayNotHasKey('default', $field);
        self::assertSame("varchar(16) NOT NULL default ''", $field['sql']);
        self::assertSame('Zahlungsart-Code (EN 16931)', $field['label'][0]);
        self::assertSame(
            'Wählen Sie den EN-16931-Code, der diese Zahlungsart identifiziert.',
            $field['label'][1]
        );
        self::assertCount(84, $field['options']);
        self::assertContains('58', $field['options']);
        self::assertContains('ZZZ', $field['options']);
        self::assertSame('58 - SEPA credit transfer', $field['reference']['58']);
        self::assertSame('ZZZ - Mutually defined', $field['reference']['ZZZ']);
        self::assertSame(
            $GLOBALS['TL_LANG']['tl_ls_shop_payment_methods']['einvoicingPaymentMeansCodeRef'],
            $field['reference']
        );
        self::assertTrue($field['eval']['chosen']);
        self::assertTrue($field['eval']['includeBlankOption']);
        self::assertTrue($field['eval']['mandatory']);
        self::assertTrue(
            $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods']['fields']['einvoicingPaymentTermsNote']['eval']['merconis_multilanguage']
        );

        $palette = $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods']['palettes']['default'];
        self::assertStringContainsString(
            '{lsShopEinvoicing_legend},einvoicingPaymentMeansCode,einvoicingPaymentTermsDays,einvoicingPaymentTermsNote',
            $palette
        );
        self::assertGreaterThan(
            strpos($palette, '{type_legend}'),
            strpos($palette, '{lsShopEinvoicing_legend}')
        );
        self::assertLessThan(
            strpos($palette, '{steuersatz_legend}'),
            strpos($palette, '{lsShopEinvoicing_legend}')
        );
    }

    public function testPaymentMethodsDcaAddsMandatoryPaymentTermsDaysWithDefaultZero(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'de';
        $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods'] = [
            'palettes' => [
                'default' => '{title_legend},title;{steuersatz_legend},dynamicSteuersatzType;',
            ],
            'fields' => [],
        ];

        $this->hook->onLoadDataContainer('tl_ls_shop_payment_methods');

        $field = $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods']['fields']['einvoicingPaymentTermsDays'];

        self::assertSame('text', $field['inputType']);
        self::assertSame("varchar(16) NOT NULL default '0'", $field['sql']);
        self::assertSame('0', $field['default']);
        self::assertTrue($field['eval']['mandatory']);
        self::assertSame('digit', $field['eval']['rgxp']);
        self::assertSame(5, $field['eval']['maxlength']);
        self::assertSame('w50', $field['eval']['tl_class']);
    }

    public function testProductDcaAddsUnitCodeSelectAfterQuantityUnit(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'de';
        $GLOBALS['TL_DCA']['tl_ls_shop_product'] = [
            'palettes' => [
                'default' => '{lsShopUnits_legend},lsShopProductQuantityUnit,lsShopProductMengenvergleichUnit;',
            ],
            'fields' => [],
        ];

        $this->hook->onLoadDataContainer('tl_ls_shop_product');

        $field = $GLOBALS['TL_DCA']['tl_ls_shop_product']['fields']['einvoicingUnitCode'];

        self::assertSame('select', $field['inputType']);
        self::assertSame('H87', $field['default']);
        self::assertSame("varchar(16) NOT NULL default 'H87'", $field['sql']);
        self::assertSame('Mengeneinheitencode (EN 16931)', $field['label'][0]);
        self::assertSame('H87 - piece', $field['reference']['H87']);
        self::assertSame(
            $GLOBALS['TL_LANG']['tl_ls_shop_product']['einvoicingUnitCodeRef'],
            $field['reference']
        );
        self::assertTrue($field['eval']['chosen']);
        self::assertTrue($field['eval']['mandatory']);
        self::assertStringContainsString(
            'lsShopProductQuantityUnit,einvoicingUnitCode,lsShopProductMengenvergleichUnit',
            $GLOBALS['TL_DCA']['tl_ls_shop_product']['palettes']['default']
        );
    }

    public function testTaxRatesDcaAddsTaxCategorySelectWithTranslatedOptions(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'de';
        $GLOBALS['TL_DCA']['tl_ls_shop_steuersaetze'] = [
            'palettes' => [
                'default' => '{title_legend},title;{steuerPeriod1_legend},steuerProzentPeriod1;{steuerPeriod2_legend},steuerProzentPeriod2;',
            ],
            'fields' => [],
        ];

        $this->hook->onLoadDataContainer('tl_ls_shop_steuersaetze');

        $field = $GLOBALS['TL_DCA']['tl_ls_shop_steuersaetze']['fields']['einvoicingTaxCategory'];

        self::assertSame(['auto', 'S', 'Z', 'E', 'AE', 'K', 'G'], $field['options']);
        self::assertSame('auto', $field['default']);
        self::assertSame('Steuersatz wie angegeben', $field['reference']['auto']);
        self::assertSame('Reverse Charge (AE)', $field['reference']['AE']);
        self::assertStringContainsString(
            '{lsShopEinvoicing_legend},einvoicingTaxCategory',
            $GLOBALS['TL_DCA']['tl_ls_shop_steuersaetze']['palettes']['default']
        );
    }

    public function testEnglishTranslationsAreLoaded(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'en';
        $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods'] = [
            'palettes' => [
                'default' => '{title_legend},title;{type_legend},type;{steuersatz_legend},dynamicSteuersatzType;{published_legend},published;',
            ],
            'fields' => [],
        ];

        $this->hook->onLoadDataContainer('tl_ls_shop_payment_methods');

        self::assertSame(
            'Payment means code (EN 16931)',
            $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods']['fields']['einvoicingPaymentMeansCode']['label'][0]
        );
    }

    public function testElectronicAddressSchemeValidationNormalizesAndRejectsUnknownCodes(): void
    {
        $GLOBALS['TL_LANG']['tl_lsShopSettings']['einvoicingEasValidationError'] =
            'Please enter a valid EN 16931 electronic address scheme code from the official code list.';

        self::assertSame('0204', EInvoicingDcaHook::validateElectronicAddressScheme('0204'));
        self::assertSame('EM', EInvoicingDcaHook::validateElectronicAddressScheme('em'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'Please enter a valid EN 16931 electronic address scheme code from the official code list.'
        );
        EInvoicingDcaHook::validateElectronicAddressScheme('unknown');
    }

    public function testHookRegistrationFileRegistersLoadDataContainerHook(): void
    {
        $configContents = (string) file_get_contents(self::CONFIG_FILE);

        self::assertStringContainsString("'loadDataContainer'", $configContents);
        self::assertStringContainsString(EInvoicingDcaHook::class, $configContents);
        self::assertStringContainsString("'onLoadDataContainer'", $configContents);
    }

    public function testReferenceLanguageFilesDeclareNumericKeysAsStrings(): void
    {
        foreach ([self::LANGUAGE_FILE_DE, self::LANGUAGE_FILE_EN] as $languageFile) {
            $contents = (string) file_get_contents($languageFile);

            foreach ([
                'ls_shop_einvoicingSellerElectronicAddressSchemeRef',
                'einvoicingPaymentMeansCodeRef',
                'einvoicingUnitCodeRef',
            ] as $arrayKey) {
                self::assertMatchesRegularExpression(
                    "/'" . preg_quote($arrayKey, '/') . "'\\s*=>\\s*array\\s*\\((.*?)\\n\\s*\\),/s",
                    $contents
                );
                preg_match(
                    "/'" . preg_quote($arrayKey, '/') . "'\\s*=>\\s*array\\s*\\((.*?)\\n\\s*\\),/s",
                    $contents,
                    $matches
                );
                self::assertArrayHasKey(1, $matches);
                self::assertDoesNotMatchRegularExpression('/^\\s+\\d+\\s=>/m', $matches[1]);
            }
        }
    }
}
