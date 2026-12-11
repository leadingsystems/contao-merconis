<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/EInvoicingContaoLanguageTestSupport.php';

use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingDcaHook;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingCodeLists;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingContaoLanguageTestSupport;
use PHPUnit\Framework\TestCase;

/**
 * Der DCA-Hook lädt die Texte über den echten Contao-Sprachdatei-Lader
 * (Impl 0048); jeder Test beginnt wie ein Request ohne geladene Sprachdatei.
 */
final class EInvoicingDcaHookTest extends TestCase
{
    private const CONFIG_FILE = __DIR__ . '/../../src/Resources/contao/config/config.php';
    private const LANGUAGE_FILE_DE = __DIR__ . '/../../src/Resources/contao/languages/de/einvoicing.php';
    private const LANGUAGE_FILE_EN = __DIR__ . '/../../src/Resources/contao/languages/en/einvoicing.php';

    private EInvoicingDcaHook $hook;

    /**
     * @var array<string, mixed>
     */
    private array $languageState;

    protected function setUp(): void
    {
        parent::setUp();

        EInvoicingContaoLanguageTestSupport::bootHostProjectContainer();
        $this->languageState = EInvoicingContaoLanguageTestSupport::captureLanguageState();
        EInvoicingContaoLanguageTestSupport::startRequestInLanguage('de');

        $this->hook = new EInvoicingDcaHook();

        unset(
            $GLOBALS['TL_DCA']['tl_lsShopSettings'],
            $GLOBALS['TL_DCA']['tl_member'],
            $GLOBALS['TL_DCA']['tl_member_group'],
            $GLOBALS['TL_DCA']['tl_ls_shop_orders'],
            $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods'],
            $GLOBALS['TL_DCA']['tl_ls_shop_product'],
            $GLOBALS['TL_DCA']['tl_ls_shop_variant'],
            $GLOBALS['TL_DCA']['tl_ls_shop_steuersaetze']
        );
    }

    protected function tearDown(): void
    {
        EInvoicingContaoLanguageTestSupport::restoreLanguageState($this->languageState);

        parent::tearDown();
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
     * Verkäuferstammdaten nach Spec 27, Abschnitt 6.1: Die USt-IdNr. bleibt
     * das bestehende Feld der EU-Einstellungen; eine Steuernummer gibt es
     * weder als Feld noch in der Palette (Impl 0041).
     */
    public function testShopSettingsEinvoicingLegendListsTheSellerFieldsWithoutTaxNumber(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'de';
        $GLOBALS['TL_DCA']['tl_lsShopSettings'] = [
            'palettes' => [
                'default' => '{basic_legend},ls_shop_country;{euSettings_legend},ls_shop_ownVATID;',
            ],
            'fields' => [],
        ];

        $this->hook->onLoadDataContainer('tl_lsShopSettings');

        $expectedSellerFields = [
            'ls_shop_einvoicingSellerName',
            'ls_shop_einvoicingSellerStreet',
            'ls_shop_einvoicingSellerPostalCode',
            'ls_shop_einvoicingSellerCity',
            'ls_shop_einvoicingSellerElectronicAddress',
            'ls_shop_einvoicingSellerElectronicAddressScheme',
            'ls_shop_einvoicingSellerIban',
            'ls_shop_einvoicingSellerBic',
            'ls_shop_einvoicingSellerCreditorId',
        ];

        self::assertSame($expectedSellerFields, array_keys($GLOBALS['TL_DCA']['tl_lsShopSettings']['fields']));
        self::assertSame(
            1,
            preg_match('/\{lsShopEinvoicing_legend\},([^;]*);/', $GLOBALS['TL_DCA']['tl_lsShopSettings']['palettes']['default'], $legendMatch)
        );
        self::assertSame($expectedSellerFields, explode(',', $legendMatch[1]));
        self::assertStringContainsString('{euSettings_legend},ls_shop_ownVATID', $GLOBALS['TL_DCA']['tl_lsShopSettings']['palettes']['default']);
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
        self::assertSame('58 - SEPA-Überweisung', $field['reference']['58']);
        self::assertSame('ZZZ - Gegenseitig vereinbart', $field['reference']['ZZZ']);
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

    /**
     * Spec 03, Abschnitt 1.8: optional, ohne Vorgabewert; leer = kein Code.
     */
    public function testProductDcaAddsUnitCodeSelectWithoutDefaultAfterQuantityUnit(): void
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
        self::assertArrayNotHasKey('default', $field);
        self::assertSame("varchar(16) NOT NULL default ''", $field['sql']);
        self::assertSame('Mengeneinheitencode (EN 16931)', $field['label'][0]);
        self::assertSame('H87 - Stück', $field['reference']['H87']);
        self::assertSame(
            $GLOBALS['TL_LANG']['tl_ls_shop_product']['einvoicingUnitCodeRef'],
            $field['reference']
        );
        self::assertCount(count(EInvoicingCodeLists::getUnitCodeOptions()), $field['options']);
        self::assertTrue($field['eval']['chosen']);
        self::assertTrue($field['eval']['includeBlankOption']);
        self::assertArrayNotHasKey('mandatory', $field['eval']);
        self::assertArrayNotHasKey('blankOptionLabel', $field['eval']);
        self::assertStringContainsString(
            'lsShopProductQuantityUnit,einvoicingUnitCode,lsShopProductMengenvergleichUnit',
            $GLOBALS['TL_DCA']['tl_ls_shop_product']['palettes']['default']
        );
    }

    /**
     * Spec 03, Abschnitt 2.6: eigener Code der Variante, Vorgabe "Erben vom
     * Hauptprodukt" (leer); Optionen und Anzeigetexte des Produktfelds.
     *
     * @dataProvider variantInheritOptionProvider
     */
    public function testVariantDcaAddsUnitCodeSelectWithInheritOptionAfterQuantityUnit(
        string $language,
        string $expectedInheritOptionLabel,
        string $expectedH87Reference,
    ): void {
        $GLOBALS['TL_LANGUAGE'] = $language;
        $GLOBALS['TL_DCA']['tl_ls_shop_variant'] = [
            'palettes' => [
                'default' => '{lsShopUnits_legend},lsShopVariantQuantityUnit,lsShopVariantMengenvergleichUnit;{lsShopTitleAndDescriptions_legend},title;',
            ],
            'fields' => [],
        ];

        $this->hook->onLoadDataContainer('tl_ls_shop_variant');

        $field = $GLOBALS['TL_DCA']['tl_ls_shop_variant']['fields']['einvoicingUnitCode'];

        self::assertSame('select', $field['inputType']);
        self::assertArrayNotHasKey('default', $field);
        self::assertSame("varchar(16) NOT NULL default ''", $field['sql']);
        self::assertSame(EInvoicingCodeLists::getUnitCodeOptions(), $field['options']);
        self::assertSame(
            $GLOBALS['TL_LANG']['tl_ls_shop_product']['einvoicingUnitCodeRef'],
            $field['reference']
        );
        self::assertSame($expectedH87Reference, $field['reference']['H87']);
        self::assertTrue($field['eval']['chosen']);
        self::assertTrue($field['eval']['includeBlankOption']);
        self::assertSame($expectedInheritOptionLabel, $field['eval']['blankOptionLabel']);
        self::assertArrayNotHasKey('mandatory', $field['eval']);
        self::assertStringContainsString(
            '{lsShopUnits_legend},lsShopVariantQuantityUnit,einvoicingUnitCode,lsShopVariantMengenvergleichUnit;',
            $GLOBALS['TL_DCA']['tl_ls_shop_variant']['palettes']['default']
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function variantInheritOptionProvider(): iterable
    {
        yield 'de' => ['de', 'Erben vom Hauptprodukt', 'H87 - Stück'];
        yield 'en' => ['en', 'Inherit from main product', 'H87 - piece'];
    }

    /**
     * Spec 27, Abschnitt 6.11: Die Auswahl zeigt die Texte in der Sprache des
     * Backend-Benutzers; eine Sprache ohne eigene Datei (z. B. `fr`) erhält in
     * `tl_ls_shop_product` und `tl_ls_shop_payment_methods` die englischen
     * Auswahltexte (Impl 0048, "Tests").
     *
     * @dataProvider codeListReferenceLanguageProvider
     */
    public function testCodeListSelectionsShowTheTextsOfTheBackendLanguage(
        string $language,
        string $expectedPaymentMeansReference,
        string $expectedUnitReference,
    ): void {
        $GLOBALS['TL_LANGUAGE'] = $language;
        $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods'] = [
            'palettes' => ['default' => '{title_legend},title;{steuersatz_legend},dynamicSteuersatzType;'],
            'fields' => [],
        ];
        $GLOBALS['TL_DCA']['tl_ls_shop_product'] = [
            'palettes' => ['default' => '{lsShopUnits_legend},lsShopProductQuantityUnit;'],
            'fields' => [],
        ];

        $this->hook->onLoadDataContainer('tl_ls_shop_payment_methods');
        $this->hook->onLoadDataContainer('tl_ls_shop_product');

        self::assertSame(
            $expectedPaymentMeansReference,
            $GLOBALS['TL_DCA']['tl_ls_shop_payment_methods']['fields']['einvoicingPaymentMeansCode']['reference']['58']
        );
        self::assertSame(
            $expectedUnitReference,
            $GLOBALS['TL_DCA']['tl_ls_shop_product']['fields']['einvoicingUnitCode']['reference']['H87']
        );
        self::assertSame($expectedPaymentMeansReference, $GLOBALS['TL_LANG']['tl_ls_shop_payment_methods']['einvoicingPaymentMeansCodeRef']['58']);
        self::assertSame($expectedUnitReference, $GLOBALS['TL_LANG']['tl_ls_shop_product']['einvoicingUnitCodeRef']['H87']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function codeListReferenceLanguageProvider(): iterable
    {
        yield 'de' => ['de', '58 - SEPA-Überweisung', 'H87 - Stück'];
        yield 'en' => ['en', '58 - SEPA credit transfer', 'H87 - piece'];
        yield 'fr ohne eigene Datei' => ['fr', '58 - SEPA credit transfer', 'H87 - piece'];
    }

    /**
     * Spec 03, Abschnitt 1.8.1: Der Feldhinweis empfiehlt den Code und einen
     * leeren Freitext; an der Variante zusätzlich die Vererbung.
     *
     * @dataProvider unitCodeHelpTextProvider
     */
    public function testUnitCodeHelpTextsRecommendTheCodeInsteadOfTheFreeText(
        string $language,
        string $expectedProductHelpText,
        string $expectedVariantHelpText,
    ): void {
        $GLOBALS['TL_LANGUAGE'] = $language;
        $GLOBALS['TL_DCA']['tl_ls_shop_product'] = [
            'palettes' => ['default' => '{lsShopUnits_legend},lsShopProductQuantityUnit;'],
            'fields' => [],
        ];
        $GLOBALS['TL_DCA']['tl_ls_shop_variant'] = [
            'palettes' => ['default' => '{lsShopUnits_legend},lsShopVariantQuantityUnit;'],
            'fields' => [],
        ];

        $this->hook->onLoadDataContainer('tl_ls_shop_product');
        $this->hook->onLoadDataContainer('tl_ls_shop_variant');

        self::assertSame(
            $expectedProductHelpText,
            $GLOBALS['TL_DCA']['tl_ls_shop_product']['fields']['einvoicingUnitCode']['label'][1]
        );
        self::assertSame(
            $expectedVariantHelpText,
            $GLOBALS['TL_DCA']['tl_ls_shop_variant']['fields']['einvoicingUnitCode']['label'][1]
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function unitCodeHelpTextProvider(): iterable
    {
        yield 'de' => [
            'de',
            'Code der Mengeneinheit aus der Codeliste der EN 16931 (UN/ECE Rec. 20 und 21), den die E-Rechnung überträgt (BT-130). Pflegen Sie die Einheit über diesen Code und lassen Sie das Freitextfeld "Mengeneinheit" leer. Ohne Code wird für Bestellungen dieses Produkts keine E-Rechnung erzeugt.',
            'Code der Mengeneinheit aus der Codeliste der EN 16931 (UN/ECE Rec. 20 und 21), den die E-Rechnung überträgt (BT-130). Leer lassen, damit die Variante den Code des Hauptprodukts erbt; einen eigenen Code nur wählen, wenn die Einheit der Variante abweicht. Pflegen Sie die Einheit über diesen Code und lassen Sie das Freitextfeld "abweichende Mengeneinheit" leer.',
        ];
        yield 'en' => [
            'en',
            'Code of the unit of measure from the EN 16931 code list (UN/ECE Rec. 20 and 21) that the e-invoice transfers (BT-130). Maintain the unit via this code and leave the free text field "Quantity unit" empty. Without a code, no e-invoice is generated for orders of this product.',
            'Code of the unit of measure from the EN 16931 code list (UN/ECE Rec. 20 and 21) that the e-invoice transfers (BT-130). Leave empty so that the variant inherits the code of the main product; only select a code of its own if the unit of the variant differs. Maintain the unit via this code and leave the free text field "Deviant quantity unit" empty.',
        ];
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

        self::assertSame(['auto', 'Z', 'AE'], $field['options']);
        self::assertSame('auto', $field['default']);
        self::assertSame('Steuersatz wie angegeben', $field['reference']['auto']);
        self::assertSame('Nullsatz (Z)', $field['reference']['Z']);
        self::assertSame('Reverse Charge (AE)', $field['reference']['AE']);

        foreach (['S', 'E', 'K', 'G'] as $storedCategory) {
            self::assertNotContains($storedCategory, $field['options']);
            self::assertArrayHasKey($storedCategory, $field['reference'], 'Label for stored value ' . $storedCategory);
        }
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
        self::assertSame('9960', EInvoicingDcaHook::validateElectronicAddressScheme(' 9960 '));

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
