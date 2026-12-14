<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingDcaHook;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingShopSettingsCallbacks;
use PHPUnit\Framework\TestCase;

final class EInvoicingDcaHookTest extends TestCase
{
    private const CONFIG_FILE = __DIR__ . '/../../src/Resources/contao/config/config.php';
    private const LANGUAGE_FILE_DE = __DIR__ . '/../../src/Resources/contao/languages/de/einvoicing.php';
    private const LANGUAGE_FILE_EN = __DIR__ . '/../../src/Resources/contao/languages/en/einvoicing.php';
    private const CORE_PAYMENT_METHODS_LANGUAGE_FILE_DE = __DIR__ . '/../../src/Resources/contao/languages/de/tl_ls_shop_payment_methods.php';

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

    public function testShopSettingsDcaAddsAccountsSupplierNumberRemittanceTemplateAndPaidStatusFields(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'de';
        $GLOBALS['TL_DCA']['tl_lsShopSettings'] = [
            'palettes' => [
                'default' => '{basic_legend},ls_shop_country;{euSettings_legend},ls_shop_ownVATID;',
            ],
            'fields' => [],
        ];

        $this->hook->onLoadDataContainer('tl_lsShopSettings');

        $fields = $GLOBALS['TL_DCA']['tl_lsShopSettings']['fields'];

        $accountsField = $fields['ls_shop_einvoicingSellerAccounts'];
        self::assertSame('text', $accountsField['inputType']);
        self::assertSame('Verkäuferkonten', $accountsField['label'][0]);
        self::assertStringContainsString('IBAN (Pflicht), BIC, Kontoinhaber und Bankname (optional)', $accountsField['label'][1]);
        self::assertStringContainsString('Der Bankname erscheint nicht in der E-Rechnung', $accountsField['label'][1]);
        self::assertTrue($accountsField['eval']['decodeEntities']);
        self::assertStringContainsString(
            'merconis-component-autostart--merconisWidgetMultiText',
            $accountsField['eval']['tl_class']
        );
        self::assertSame(
            [
                'arr_fields' => [
                    ['type' => 'text', 'label' => 'IBAN'],
                    ['type' => 'text', 'label' => 'BIC'],
                    ['type' => 'text', 'label' => 'Kontoinhaber'],
                    ['type' => 'text', 'label' => 'Bankname'],
                ],
                'cssClass' => '',
            ],
            json_decode($accountsField['eval']['data-merconis-widget-options'], true, 512, JSON_THROW_ON_ERROR)
        );
        self::assertSame(
            [[EInvoicingShopSettingsCallbacks::class, 'validateSellerAccounts']],
            $accountsField['save_callback']
        );

        $supplierNumberField = $fields['ls_shop_einvoicingSellerIdentifier'];
        self::assertSame('text', $supplierNumberField['inputType']);
        self::assertSame('Lieferantennummer', $supplierNumberField['label'][0]);
        self::assertStringContainsString('BT-29', $supplierNumberField['label'][1]);
        self::assertArrayNotHasKey('save_callback', $supplierNumberField);

        $remittanceTemplateField = $fields['ls_shop_einvoicingRemittanceTemplate'];
        self::assertSame('text', $remittanceTemplateField['inputType']);
        self::assertSame('Vorlage für den Verwendungszweck', $remittanceTemplateField['label'][0]);
        self::assertSame(
            [[EInvoicingShopSettingsCallbacks::class, 'loadRemittanceTemplate']],
            $remittanceTemplateField['load_callback']
        );
        self::assertSame(
            [[EInvoicingShopSettingsCallbacks::class, 'validateRemittanceTemplate']],
            $remittanceTemplateField['save_callback']
        );

        $paidStatusDimensionField = $fields['ls_shop_einvoicingPaidStatusDimension'];
        self::assertSame('select', $paidStatusDimensionField['inputType']);
        self::assertSame(['1', '2', '3', '4', '5'], $paidStatusDimensionField['options']);
        self::assertSame('Status 3', $paidStatusDimensionField['reference']['3']);
        self::assertTrue($paidStatusDimensionField['eval']['includeBlankOption']);
        self::assertSame('keine Festlegung', $paidStatusDimensionField['eval']['blankOptionLabel']);
        self::assertTrue($paidStatusDimensionField['eval']['submitOnChange']);
        self::assertSame(
            [[EInvoicingShopSettingsCallbacks::class, 'resetPaidStatusValuesOnDimensionChange']],
            $paidStatusDimensionField['save_callback']
        );

        $paidStatusValuesField = $fields['ls_shop_einvoicingPaidStatusValues'];
        self::assertSame('checkbox', $paidStatusValuesField['inputType']);
        self::assertTrue($paidStatusValuesField['eval']['multiple']);
        self::assertSame(
            [EInvoicingShopSettingsCallbacks::class, 'getPaidStatusValueOptions'],
            $paidStatusValuesField['options_callback']
        );
        self::assertSame('Statuswerte "bezahlt"', $paidStatusValuesField['label'][0]);
        self::assertStringContainsString(
            'Setzen Sie einen dieser Werte erst nach geprüftem Zahlungseingang; die E-Rechnung weist die Rechnung dann als bezahlt aus.',
            $paidStatusValuesField['label'][1]
        );

        self::assertStringContainsString(
            '{lsShopEinvoicing_legend},ls_shop_einvoicingSellerName,ls_shop_einvoicingSellerStreet,'
            . 'ls_shop_einvoicingSellerPostalCode,ls_shop_einvoicingSellerCity,ls_shop_einvoicingSellerTaxNumber,'
            . 'ls_shop_einvoicingSellerElectronicAddress,ls_shop_einvoicingSellerElectronicAddressScheme,'
            . 'ls_shop_einvoicingSellerAccounts,'
            . 'ls_shop_einvoicingSellerCreditorId,ls_shop_einvoicingSellerIdentifier,'
            . 'ls_shop_einvoicingRemittanceTemplate,ls_shop_einvoicingPaidStatusDimension,'
            . 'ls_shop_einvoicingPaidStatusValues;',
            $GLOBALS['TL_DCA']['tl_lsShopSettings']['palettes']['default']
        );
        self::assertArrayNotHasKey('ls_shop_einvoicingSellerIban', $GLOBALS['TL_DCA']['tl_lsShopSettings']['fields']);
        self::assertArrayNotHasKey('ls_shop_einvoicingSellerBic', $GLOBALS['TL_DCA']['tl_lsShopSettings']['fields']);
    }

    public function testShopSettingsDcaUsesEnglishAccountColumnLabels(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'en';
        $GLOBALS['TL_DCA']['tl_lsShopSettings'] = [
            'palettes' => [
                'default' => '{basic_legend},ls_shop_country;{euSettings_legend},ls_shop_ownVATID;',
            ],
            'fields' => [],
        ];

        $this->hook->onLoadDataContainer('tl_lsShopSettings');

        $widgetOptions = json_decode(
            $GLOBALS['TL_DCA']['tl_lsShopSettings']['fields']['ls_shop_einvoicingSellerAccounts']['eval']['data-merconis-widget-options'],
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame(['IBAN', 'BIC', 'Account holder', 'Bank name'], array_column($widgetOptions['arr_fields'], 'label'));
        self::assertSame(
            'no definition',
            $GLOBALS['TL_DCA']['tl_lsShopSettings']['fields']['ls_shop_einvoicingPaidStatusDimension']['eval']['blankOptionLabel']
        );
    }

    public function testPaymentMethodsDcaSetsExplanationTextsAndLabelOfAdditionalInfo(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'de';
        $GLOBALS['TL_LANG']['tl_ls_shop_payment_methods']['additionalInfo'] = ['Zusätzliche Information (z. B. Zahlungsbedingung)'];
        $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods'] = [
            'palettes' => [
                'default' => '{title_legend},title;{steuersatz_legend},dynamicSteuersatzType;{afterCheckout_legend},infoAfterCheckout,additionalInfo;',
            ],
            'fields' => [
                'additionalInfo' => [
                    'label' => &$GLOBALS['TL_LANG']['tl_ls_shop_payment_methods']['additionalInfo'],
                    'inputType' => 'textarea',
                ],
            ],
        ];
        $languageFileBefore = (string) file_get_contents(self::CORE_PAYMENT_METHODS_LANGUAGE_FILE_DE);

        $this->hook->onLoadDataContainer('tl_ls_shop_payment_methods');

        $additionalInfoLabel = $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods']['fields']['additionalInfo']['label'];
        self::assertSame('Zusätzliche Information', $additionalInfoLabel[0]);
        self::assertSame(
            'Erscheint auf der Standard-PDF-Rechnung. Bitte machen Sie hier keine Angaben zu Zahlungsziel, Fälligkeit oder Bankverbindung; diese kommen aus den E-Rechnungsfeldern dieser Zahlungsart und den Verkäuferkonten in den Grundeinstellungen.',
            $additionalInfoLabel[1]
        );
        self::assertStringContainsString(
            'Der Rechnungsbetrag wird über PayPal beglichen. Ist die Zahlung abgeschlossen, ist keine weitere Zahlung erforderlich.',
            $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods']['fields']['einvoicingPaymentTermsNote']['label'][1]
        );
        self::assertStringContainsString(
            'Zahlungsziel bei 0 Tagen',
            $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods']['fields']['einvoicingPaymentTermsNote']['label'][1]
        );
        self::assertSame($languageFileBefore, (string) file_get_contents(self::CORE_PAYMENT_METHODS_LANGUAGE_FILE_DE));
        self::assertStringNotContainsString('additionalInfoExplanation', $languageFileBefore);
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

    public function testMemberGroupDcaIsNotExtendedAndHasNoLanguageKeys(): void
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

        foreach ([self::LANGUAGE_FILE_DE, self::LANGUAGE_FILE_EN] as $languageFile) {
            $contents = (string) file_get_contents($languageFile);

            self::assertStringNotContainsString("'tl_member_group'", $contents);
            self::assertStringNotContainsString('lsShopEinvoicingPaymentTerms', $contents);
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
