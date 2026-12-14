<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingDcaHook;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingShopSettingsCallbacks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EInvoicingShopSettingsCallbacksTest extends TestCase
{
    private const CONFIG_KEYS = [
        'ls_shop_einvoicingPaidStatusDimension',
        'ls_shop_orderStatusValues01',
        'ls_shop_orderStatusValues02',
        'ls_shop_orderStatusValues03',
        'ls_shop_orderStatusValues04',
        'ls_shop_orderStatusValues05',
    ];

    /** @var array<string, mixed> */
    private array $configBackup = [];

    private mixed $languageBackup = null;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::CONFIG_KEYS as $configKey) {
            if (array_key_exists($configKey, $GLOBALS['TL_CONFIG'] ?? [])) {
                $this->configBackup[$configKey] = $GLOBALS['TL_CONFIG'][$configKey];
            }

            unset($GLOBALS['TL_CONFIG'][$configKey]);
        }

        $this->languageBackup = $GLOBALS['TL_LANGUAGE'] ?? null;
        $this->loadShopSettingsTranslations('de');
        unset($_POST['ls_shop_einvoicingPaidStatusValues']);
    }

    protected function tearDown(): void
    {
        foreach (self::CONFIG_KEYS as $configKey) {
            unset($GLOBALS['TL_CONFIG'][$configKey]);
        }

        foreach ($this->configBackup as $configKey => $configValue) {
            $GLOBALS['TL_CONFIG'][$configKey] = $configValue;
        }

        $GLOBALS['TL_LANGUAGE'] = $this->languageBackup;
        unset($_POST['ls_shop_einvoicingPaidStatusValues']);

        parent::tearDown();
    }

    public function testSellerAccountsDiscardCompletelyEmptyRows(): void
    {
        $postedAccounts = json_encode([
            ['', '', '', ''],
            ['DE02120300000000202051', 'BYLADEM1001', 'Muster GmbH', ''],
            [' ', "\u{00A0}", '  ', ' '],
        ]);

        self::assertSame(
            '[["DE02120300000000202051","BYLADEM1001","Muster GmbH",""]]',
            EInvoicingShopSettingsCallbacks::validateSellerAccounts($postedAccounts)
        );
    }

    public function testSellerAccountsWithOnlyEmptyRowsStoreEmptyList(): void
    {
        self::assertSame('[]', EInvoicingShopSettingsCallbacks::validateSellerAccounts('[["","","",""]]'));
        self::assertSame('[]', EInvoicingShopSettingsCallbacks::validateSellerAccounts('[]'));
    }

    public function testSellerAccountsKeepEmptyValueEmpty(): void
    {
        self::assertSame('', EInvoicingShopSettingsCallbacks::validateSellerAccounts(''));
        self::assertSame('', EInvoicingShopSettingsCallbacks::validateSellerAccounts(null));
    }

    public function testSellerAccountsRejectBicWithoutIbanAndNameTheRow(): void
    {
        $postedAccounts = json_encode([
            ['DE02120300000000202051', '', ''],
            ['', 'BYLADEM1001', ''],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'Zeile 2: Bitte tragen Sie eine IBAN ein. BIC, Kontoinhaber und Bankname sind nur zusammen mit einer IBAN möglich.'
        );

        EInvoicingShopSettingsCallbacks::validateSellerAccounts($postedAccounts);
    }

    public function testSellerAccountsRejectAccountNameWithoutIban(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Zeile 1: Bitte tragen Sie eine IBAN ein.');

        EInvoicingShopSettingsCallbacks::validateSellerAccounts(json_encode([['', '', 'Muster GmbH']]));
    }

    public function testSellerAccountsRejectBankNameWithoutIban(): void
    {
        $postedAccounts = json_encode([
            ['DE48660400180220870000', 'COBADEFFXXX', '', 'Commerzbank Karlsruhe'],
            ['', '', '', 'Deutsche Bank Pforzheim'],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'Zeile 2: Bitte tragen Sie eine IBAN ein. BIC, Kontoinhaber und Bankname sind nur zusammen mit einer IBAN möglich.'
        );

        EInvoicingShopSettingsCallbacks::validateSellerAccounts($postedAccounts);
    }

    public function testSellerAccountsStoreTheTrimmedBankNameAsFourthColumn(): void
    {
        $postedAccounts = json_encode([
            ['DE48660400180220870000', 'COBADEFFXXX', 'SHK eG', '  Commerzbank Karlsruhe '],
            ['DE71666700060014542500', 'DEUTDESM666', '', 'Deutsche Bank Pforzheim'],
            ['DE02120300000000202051', '', '', ''],
        ]);

        self::assertSame(
            '[["DE48660400180220870000","COBADEFFXXX","SHK eG","Commerzbank Karlsruhe"],'
            . '["DE71666700060014542500","DEUTDESM666","","Deutsche Bank Pforzheim"],'
            . '["DE02120300000000202051","","",""]]',
            EInvoicingShopSettingsCallbacks::validateSellerAccounts($postedAccounts)
        );
    }

    /**
     * Gespeicherte Kontenlisten aus der Zeit vor der Spalte Bankname haben
     * drei Zellen je Zeile; sie bleiben gültig und erhalten einen leeren
     * Banknamen.
     */
    public function testSellerAccountsAcceptStoredRowsWithoutBankNameColumn(): void
    {
        self::assertSame(
            '[["DE48660400180220870000","COBADEFFXXX","",""],["DE71666700060014542500","DEUTDESM666","",""]]',
            EInvoicingShopSettingsCallbacks::validateSellerAccounts(
                '[["DE48660400180220870000","COBADEFFXXX",""],["DE71666700060014542500","DEUTDESM666",""]]'
            )
        );
    }

    public function testSellerAccountsRejectInvalidCheckDigits(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Zeile 1: Die IBAN DE49660400180220870000 ist ungültig (Format oder Prüfziffer).');

        EInvoicingShopSettingsCallbacks::validateSellerAccounts(json_encode([['de49 6604 0018 0220 8700 00', '', '']]));
    }

    /**
     * @dataProvider invalidBicLengthProvider
     */
    #[DataProvider('invalidBicLengthProvider')]
    public function testSellerAccountsRejectBicWithWrongLength(string $postedBic, string $expectedMessage): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($expectedMessage);

        EInvoicingShopSettingsCallbacks::validateSellerAccounts(
            json_encode([['DE02120300000000202051', $postedBic, '']])
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidBicLengthProvider(): iterable
    {
        yield '7 characters' => ['byla dem', 'Zeile 1: Der BIC BYLADEM ist ungültig. Ein BIC hat 8 oder 11 Zeichen.'];
        yield '12 characters' => ['BYLADEM10011', 'Zeile 1: Der BIC BYLADEM10011 ist ungültig. Ein BIC hat 8 oder 11 Zeichen.'];
    }

    public function testSellerAccountsReportEveryFaultyRow(): void
    {
        $postedAccounts = json_encode([
            ['DE49660400180220870000', 'BYLADEM', ''],
            ['', '', 'Muster GmbH'],
        ]);

        try {
            EInvoicingShopSettingsCallbacks::validateSellerAccounts($postedAccounts);
            self::fail('Expected the seller accounts to be rejected.');
        } catch (\RuntimeException $exception) {
            self::assertSame(
                'Zeile 1: Die IBAN DE49660400180220870000 ist ungültig (Format oder Prüfziffer). '
                . 'Zeile 1: Der BIC BYLADEM ist ungültig. Ein BIC hat 8 oder 11 Zeichen. '
                . 'Zeile 2: Bitte tragen Sie eine IBAN ein. BIC, Kontoinhaber und Bankname sind nur zusammen mit einer IBAN möglich.',
                $exception->getMessage()
            );
        }
    }

    public function testSellerAccountsNormalizeIbanAndBicIncludingProtectedSpaces(): void
    {
        $postedAccounts = json_encode([
            ["de48\u{00A0}6604 0018\u{202F}0220 8700 00", "byla dem1\u{00A0}001", '  Muster GmbH  '],
        ]);

        self::assertSame(
            '[["DE48660400180220870000","BYLADEM1001","Muster GmbH",""]]',
            EInvoicingShopSettingsCallbacks::validateSellerAccounts($postedAccounts)
        );
    }

    public function testSellerAccountsKeepSeveralValidRowsInOrder(): void
    {
        $postedAccounts = json_encode([
            ['DE48660400180220870000', '', 'Zweitkonto & Co. KG'],
            ['GB82WEST12345698765432', 'WESTGB2L', ''],
            ['DE02120300000000202051', 'BYLADEM1001', 'Muster GmbH'],
        ]);

        self::assertSame(
            '[["DE48660400180220870000","","Zweitkonto & Co. KG",""],["GB82WEST12345698765432","WESTGB2L","",""],'
            . '["DE02120300000000202051","BYLADEM1001","Muster GmbH",""]]',
            EInvoicingShopSettingsCallbacks::validateSellerAccounts($postedAccounts)
        );
    }

    public function testSellerAccountsFillMissingColumnsOfShortRows(): void
    {
        self::assertSame(
            '[["DE02120300000000202051","","",""]]',
            EInvoicingShopSettingsCallbacks::validateSellerAccounts('[["DE02120300000000202051"]]')
        );
    }

    /**
     * @dataProvider unreadableAccountsProvider
     */
    #[DataProvider('unreadableAccountsProvider')]
    public function testSellerAccountsRejectUnreadableValue(string $postedAccounts): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Die Verkäuferkonten konnten nicht gelesen werden. Bitte erfassen Sie die Konten erneut.');

        EInvoicingShopSettingsCallbacks::validateSellerAccounts($postedAccounts);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableAccountsProvider(): iterable
    {
        yield 'no json' => ['DE02120300000000202051'];
        yield 'json object' => ['{"iban":"DE02120300000000202051"}'];
        yield 'row is no list' => ['["DE02120300000000202051"]'];
        yield 'cell is no text' => ['[[["DE02120300000000202051"]]]'];
    }

    public function testSellerAccountsUseEnglishMessages(): void
    {
        $this->loadShopSettingsTranslations('en');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Row 1: Please enter an IBAN. BIC, account holder and bank name are only possible together with an IBAN.');

        EInvoicingShopSettingsCallbacks::validateSellerAccounts(json_encode([['', 'BYLADEM1001', '']]));
    }

    public function testRemittanceTemplateRejectsUnknownPlaceholder(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'Die Vorlage enthält unbekannte Platzhalter: {orderNumber}, {InvoiceNumber}. Erlaubt sind {invoiceNumber} und {customerNumber}.'
        );

        EInvoicingShopSettingsCallbacks::validateRemittanceTemplate('{orderNumber} {invoiceNumber} {InvoiceNumber} {orderNumber}');
    }

    public function testRemittanceTemplateRejectsUnknownPlaceholderInEnglish(): void
    {
        $this->loadShopSettingsTranslations('en');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'The template contains unknown placeholders: {}. Allowed are {invoiceNumber} and {customerNumber}.'
        );

        EInvoicingShopSettingsCallbacks::validateRemittanceTemplate('RE {}');
    }

    /**
     * @dataProvider acceptedRemittanceTemplateProvider
     */
    #[DataProvider('acceptedRemittanceTemplateProvider')]
    public function testRemittanceTemplateAcceptsKnownPlaceholdersAndFreeText(string $template): void
    {
        self::assertSame($template, EInvoicingShopSettingsCallbacks::validateRemittanceTemplate($template));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedRemittanceTemplateProvider(): iterable
    {
        yield 'both known placeholders' => ['{customerNumber} {invoiceNumber}'];
        yield 'default' => ['{invoiceNumber}'];
        yield 'free text without placeholder' => ['Rechnung / Kunde'];
        yield 'empty' => [''];
        yield 'long text with slashes is not checked' => ['/' . str_repeat('A', 200) . '//{invoiceNumber}/'];
        yield 'single brace is no placeholder' => ['RE-{invoiceNumber} {'];
    }

    public function testRemittanceTemplateLoadCallbackShowsDefaultOnlyWithoutStoredValue(): void
    {
        self::assertSame('{invoiceNumber}', EInvoicingShopSettingsCallbacks::loadRemittanceTemplate(null));
        self::assertSame('', EInvoicingShopSettingsCallbacks::loadRemittanceTemplate(''));
        self::assertSame('{customerNumber}', EInvoicingShopSettingsCallbacks::loadRemittanceTemplate('{customerNumber}'));
    }

    public function testPaidStatusValueOptionsListValuesOfSelectedDimension(): void
    {
        $GLOBALS['TL_CONFIG']['ls_shop_orderStatusValues01'] = 'open,reviewed,shipped,canceled';
        $GLOBALS['TL_CONFIG']['ls_shop_orderStatusValues02'] = 'notPayed, payed ,payed and shipped,,payed';
        $GLOBALS['TL_CONFIG']['ls_shop_einvoicingPaidStatusDimension'] = '2';

        self::assertSame(
            ['notPayed' => 'notPayed', 'payed' => 'payed', 'payed and shipped' => 'payed and shipped'],
            EInvoicingShopSettingsCallbacks::getPaidStatusValueOptions()
        );
    }

    /**
     * @dataProvider noPaidStatusDimensionProvider
     */
    #[DataProvider('noPaidStatusDimensionProvider')]
    public function testPaidStatusValueOptionsAreEmptyWithoutDimension(?string $paidStatusDimension): void
    {
        $GLOBALS['TL_CONFIG']['ls_shop_orderStatusValues01'] = 'open,reviewed,shipped,canceled';

        if ($paidStatusDimension !== null) {
            $GLOBALS['TL_CONFIG']['ls_shop_einvoicingPaidStatusDimension'] = $paidStatusDimension;
        }

        self::assertSame([], EInvoicingShopSettingsCallbacks::getPaidStatusValueOptions());
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function noPaidStatusDimensionProvider(): iterable
    {
        yield 'not stored' => [null];
        yield 'no definition' => [''];
        yield 'unknown dimension' => ['6'];
    }

    public function testPaidStatusValueOptionsAreEmptyForDimensionWithoutValues(): void
    {
        $GLOBALS['TL_CONFIG']['ls_shop_einvoicingPaidStatusDimension'] = '3';

        self::assertSame([], EInvoicingShopSettingsCallbacks::getPaidStatusValueOptions());
    }

    public function testChangingPaidStatusDimensionClearsPostedStatusValues(): void
    {
        $GLOBALS['TL_CONFIG']['ls_shop_einvoicingPaidStatusDimension'] = '1';
        $_POST['ls_shop_einvoicingPaidStatusValues'] = ['shipped'];

        self::assertSame('2', EInvoicingShopSettingsCallbacks::resetPaidStatusValuesOnDimensionChange('2'));
        self::assertSame('', $_POST['ls_shop_einvoicingPaidStatusValues']);
    }

    public function testRemovingPaidStatusDimensionClearsPostedStatusValues(): void
    {
        $GLOBALS['TL_CONFIG']['ls_shop_einvoicingPaidStatusDimension'] = '2';
        $_POST['ls_shop_einvoicingPaidStatusValues'] = ['payed'];

        self::assertSame('', EInvoicingShopSettingsCallbacks::resetPaidStatusValuesOnDimensionChange(''));
        self::assertSame('', $_POST['ls_shop_einvoicingPaidStatusValues']);
    }

    public function testUnchangedPaidStatusDimensionKeepsPostedStatusValues(): void
    {
        $GLOBALS['TL_CONFIG']['ls_shop_einvoicingPaidStatusDimension'] = '2';
        $_POST['ls_shop_einvoicingPaidStatusValues'] = ['payed'];

        self::assertSame('2', EInvoicingShopSettingsCallbacks::resetPaidStatusValuesOnDimensionChange('2'));
        self::assertSame(['payed'], $_POST['ls_shop_einvoicingPaidStatusValues']);
    }

    private function loadShopSettingsTranslations(string $language): void
    {
        unset($GLOBALS['TL_LANG']['lsShopEinvoicing'], $GLOBALS['TL_LANG']['tl_lsShopSettings'], $GLOBALS['TL_DCA']['tl_lsShopSettings']);

        $GLOBALS['TL_LANGUAGE'] = $language;
        $GLOBALS['TL_DCA']['tl_lsShopSettings'] = [
            'palettes' => ['default' => '{basic_legend},ls_shop_country;{euSettings_legend},ls_shop_ownVATID;'],
            'fields' => [],
        ];

        (new EInvoicingDcaHook())->onLoadDataContainer('tl_lsShopSettings');
    }
}
