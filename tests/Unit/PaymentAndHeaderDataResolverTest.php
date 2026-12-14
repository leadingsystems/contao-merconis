<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingTestServices.php';

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingShopSettingsCallbacks;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Model\EInvoicingFieldMapping;
use LeadingSystems\MerconisBundle\EInvoicing\Model\PaymentAndHeaderData;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SellerAccount;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFieldMappingResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\PaymentAndHeaderDataResolver;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingTestServices;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zahlungs- und Kopfangaben (Spec 27, Abschnitte 3.8, 6.1, 6.2, 6.8, 6.10 bis
 * 6.12): Zahlungskonditionen nur aus der Zahlungsmethode, Fälligkeit ab dem
 * übergebenen Rechnungsdatum, BT-46 mit `0` als leer, Lieferdatum mit und
 * ohne Händler-Override, Verkäuferkonten je Payment Means Code, BT-29, BT-83
 * aus der Vorlage und Status "bezahlt".
 */
final class PaymentAndHeaderDataResolverTest extends TestCase
{
    use EInvoicingTestServices;

    private const PAYMENT_METHOD_ID = '11';

    private const INVOICE_DATE = '2026-12-03 10:00:00';

    private const INVOICE_NUMBER = 'RE-2026-0815';

    private const PAID_NOTE_DE = 'Der Rechnungsbetrag ist bereits beglichen.';

    private const PAID_NOTE_EN = 'The invoice amount has already been paid.';

    private const TWO_ACCOUNTS = '[["de48 6604 0018 0220 8700 00","bylad em1001","Muster GmbH"],["DE02120300000000202051","",""]]';

    /**
     * Speicherform von Contao 5.3 (`Input::encodeInput()`, Modus `encodeAll`)
     * und `&amp;` aus Altdaten.
     */
    private const STORED_TERMS_NOTE = 'Zahlbar in 14 Tagen &#40;netto&#41; &amp; ohne Abzug. Ihr O&#39;Brien-Team';

    private const DECODED_TERMS_NOTE = "Zahlbar in 14 Tagen (netto) & ohne Abzug. Ihr O'Brien-Team";

    /**
     * @var list<string>
     */
    private array $fetchAssociativeQueries = [];

    private string $projectDir;

    private bool $languageStringsExisted = false;

    private mixed $originalLanguageStrings = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = sys_get_temp_dir() . '/merconis-payment-and-header-data-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);
        $this->languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $this->originalLanguageStrings = $GLOBALS['TL_LANG'] ?? null;
        EInvoicingConfigStub::$values = [];
        EInvoicingLanguageFileLoaderStub::reset();
    }

    protected function tearDown(): void
    {
        $mappingFilePath = $this->projectDir . '/' . EInvoicingFieldMappingResolver::MAPPING_FILE_PATH;

        if (is_file($mappingFilePath)) {
            unlink($mappingFilePath);
        }

        for ($directory = dirname($mappingFilePath); str_starts_with($directory, $this->projectDir); $directory = dirname($directory)) {
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }

        if ($this->languageStringsExisted) {
            $GLOBALS['TL_LANG'] = $this->originalLanguageStrings;
        } else {
            unset($GLOBALS['TL_LANG']);
        }

        EInvoicingConfigStub::$values = [];
        EInvoicingLanguageFileLoaderStub::reset();

        parent::tearDown();
    }

    public function testPaymentTermsDaysZeroMakesTheInvoiceDateTheDueDate(): void
    {
        $paymentTerms = $this->resolveWithPaymentMethod(['einvoicingPaymentTermsDays' => '0'])->paymentTerms;

        self::assertSame(0, $paymentTerms->termsDays);
        self::assertSame('2026-12-03', $paymentTerms->dueDate?->format('Y-m-d'));
    }

    /**
     * @dataProvider emptyPaymentTermsDaysProvider
     *
     * @param array<string, mixed> $paymentMethod
     */
    #[DataProvider('emptyPaymentTermsDaysProvider')]
    public function testEmptyPaymentTermsDaysUsesTheDefaultValueZero(array $paymentMethod): void
    {
        $paymentTerms = $this->resolveWithPaymentMethod($paymentMethod)->paymentTerms;

        self::assertSame(0, $paymentTerms->termsDays);
        self::assertSame('2026-12-03', $paymentTerms->dueDate?->format('Y-m-d'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function emptyPaymentTermsDaysProvider(): iterable
    {
        yield 'empty string' => [['einvoicingPaymentTermsDays' => '']];
        yield 'whitespace' => [['einvoicingPaymentTermsDays' => '  ']];
        yield 'null' => [['einvoicingPaymentTermsDays' => null]];
        yield 'missing field' => [[]];
    }

    public function testDueDateIsCountedFromTheGivenInvoiceDate(): void
    {
        $resolver = $this->createPaymentAndHeaderDataResolver();
        $paymentMethod = ['einvoicingPaymentTermsDays' => '14'];

        $firstData = $resolver->resolveWithRecords([], new DateTimeImmutable('2026-01-20'), 'de', $paymentMethod, EInvoicingFieldMapping::standard(), [], null);
        $secondData = $resolver->resolveWithRecords([], new DateTimeImmutable('2026-12-31 23:59:59'), 'de', $paymentMethod, EInvoicingFieldMapping::standard(), [], null);

        self::assertSame(14, $firstData->paymentTerms->termsDays);
        self::assertSame('2026-02-03', $firstData->paymentTerms->dueDate?->format('Y-m-d'));
        self::assertSame('2027-01-14', $secondData->paymentTerms->dueDate?->format('Y-m-d'));
    }

    /**
     * @dataProvider termsNoteLanguageProvider
     */
    #[DataProvider('termsNoteLanguageProvider')]
    public function testPaymentTermsNoteIsTakenInTheGivenLanguage(string $language, string $expectedTermsNote): void
    {
        $paymentAndHeaderData = $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            [],
            new DateTimeImmutable(self::INVOICE_DATE),
            $language,
            [
                'einvoicingPaymentTermsDays' => '14',
                'einvoicingPaymentTermsNote' => 'Standardtext',
                'einvoicingPaymentTermsNote_de' => 'Zahlbar in 14 Tagen.',
                'einvoicingPaymentTermsNote_en' => 'Payable within 14 days.',
            ],
            EInvoicingFieldMapping::standard(),
            [],
            null
        );

        self::assertSame($expectedTermsNote, $paymentAndHeaderData->paymentTerms->termsNote);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function termsNoteLanguageProvider(): iterable
    {
        yield 'german' => ['de', 'Zahlbar in 14 Tagen.'];
        yield 'english' => ['en', 'Payable within 14 days.'];
        yield 'region code' => ['en_GB', 'Payable within 14 days.'];
        yield 'language without own text' => ['fr', 'Standardtext'];
    }

    public function testMissingPaymentTermsNoteIsNull(): void
    {
        $paymentTerms = $this->resolveWithPaymentMethod([
            'einvoicingPaymentTermsDays' => '14',
            'einvoicingPaymentTermsNote' => '',
            'einvoicingPaymentTermsNote_de' => ' ',
        ])->paymentTerms;

        self::assertNull($paymentTerms->termsNote);
        self::assertSame('2026-12-17', $paymentTerms->dueDate?->format('Y-m-d'));
    }

    public function testStoredEntitiesOfThePaymentTermsNoteAreDecodedForRecordPlaceholdersAndScripts(): void
    {
        $resolver = $this->createResolverWithDatabase(
            ['einvoicingPaymentTermsDays' => '14', 'einvoicingPaymentTermsNote_de' => self::STORED_TERMS_NOTE],
            $this->projectDir
        );
        $order = ['paymentMethod_id' => self::PAYMENT_METHOD_ID];
        $invoiceDate = new DateTimeImmutable(self::INVOICE_DATE);

        self::assertSame(self::DECODED_TERMS_NOTE, $resolver->resolve($order, $invoiceDate, 'de')->paymentTerms->termsNote);
        self::assertSame(self::DECODED_TERMS_NOTE, $resolver->resolvePaymentTerms($order, $invoiceDate, 'de')->termsNote);
        self::assertSame(
            self::DECODED_TERMS_NOTE,
            $resolver->resolvePaymentTermsWithPaidStatus($order, $invoiceDate, 'de', false)->termsNote
        );
    }

    public function testPaymentTermsNoteThatIsEmptyAfterDecodingIsNull(): void
    {
        $paymentTerms = $this->resolveWithPaymentMethod(['einvoicingPaymentTermsNote_de' => '&#32;&#9;&#32;'])->paymentTerms;

        self::assertNull($paymentTerms->termsNote);
    }

    /**
     * @dataProvider orderCustomerNumberProvider
     *
     * @param array<string, mixed> $order
     */
    #[DataProvider('orderCustomerNumberProvider')]
    public function testCustomerNumberComesFromTheOrderWithoutMappingEntry(array $order, ?string $expectedCustomerNumber): void
    {
        $order['customerData']['personalData']['customerNumber'] = 'K-NOT-USED';

        $paymentAndHeaderData = $this->resolveWithOrder($order);

        self::assertSame($expectedCustomerNumber, $paymentAndHeaderData->customerNumber);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string}>
     */
    public static function orderCustomerNumberProvider(): iterable
    {
        yield 'customer number' => [['customerNr' => '4711'], '4711'];
        yield 'numeric customer number' => [['customerNr' => 4711], '4711'];
        yield 'zero for guest orders' => [['customerNr' => '0'], null];
        yield 'integer zero' => [['customerNr' => 0], null];
        yield 'zero with whitespace' => [['customerNr' => ' 0 '], null];
        yield 'empty' => [['customerNr' => ''], null];
        yield 'missing' => [[], null];
    }

    /**
     * @dataProvider mappedCustomerNumberProvider
     *
     * @param array<string, mixed> $personalData
     * @param array<string, mixed> $mappingFileContent
     */
    #[DataProvider('mappedCustomerNumberProvider')]
    public function testCustomerNumberComesFromTheMappedFormFieldWithMappingEntry(
        array $personalData,
        array $mappingFileContent,
        ?string $expectedCustomerNumber,
    ): void {
        $paymentAndHeaderData = $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            ['customerNr' => '4711', 'customerData' => ['personalData' => $personalData]],
            new DateTimeImmutable(self::INVOICE_DATE),
            'de',
            [],
            EInvoicingFieldMappingResolver::fromMappingContent($mappingFileContent),
            [],
            null
        );

        self::assertSame($expectedCustomerNumber, $paymentAndHeaderData->customerNumber);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, ?string}>
     */
    public static function mappedCustomerNumberProvider(): iterable
    {
        yield 'mapped field' => [['kundennummer' => 'K-1001'], ['customerNumber' => 'kundennummer'], 'K-1001'];
        yield 'mapped zero' => [['kundennummer' => '0'], ['customerNumber' => 'kundennummer'], null];
        yield 'mapped empty' => [['kundennummer' => ''], ['customerNumber' => 'kundennummer'], null];
        yield 'mapped field missing in order' => [[], ['customerNumber' => 'kundennummer'], null];
        yield 'composite mapped fields' => [
            ['praefix' => 'K', 'kundennummer' => '1001'],
            ['customerNumber' => ['praefix', 'kundennummer']],
            'K 1001',
        ];
        yield 'not transferred' => [['kundennummer' => 'K-1001'], ['customerNumber' => null], null];
        yield 'mapped field with stored entities' => [
            ['kundennummer' => 'K&amp;M-&#40;1001&#41; O&#39;B &#123;&#123;x&#125;&#125;'],
            ['customerNumber' => 'kundennummer'],
            "K&M-(1001) O'B {{x}}",
        ];
        yield 'mapped field empty after decoding' => [['kundennummer' => '&#32;&#9;'], ['customerNumber' => 'kundennummer'], null];
        yield 'composite mapped fields with stored entities' => [
            ['praefix' => '&#40;K&#41;', 'leer' => '&#32;', 'kundennummer' => '1001'],
            ['customerNumber' => ['praefix', 'leer', 'kundennummer']],
            '(K) 1001',
        ];
    }

    /**
     * Die gemappte Kundennummer erscheint im Verwendungszweck (BT-83) als
     * eingegebener Text.
     */
    public function testRemittanceInformationContainsTheDecodedMappedCustomerNumber(): void
    {
        $paymentAndHeaderData = $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            ['customerNr' => '4711', 'customerData' => ['personalData' => ['kundennummer' => 'K&amp;M-&#40;1001&#41;']]],
            new DateTimeImmutable(self::INVOICE_DATE),
            'de',
            [],
            EInvoicingFieldMappingResolver::fromMappingContent(['customerNumber' => 'kundennummer']),
            [EInvoicingShopSettingsCallbacks::REMITTANCE_TEMPLATE_FIELD => '{customerNumber} {invoiceNumber}'],
            self::INVOICE_NUMBER
        );

        self::assertSame('K&M-(1001)', $paymentAndHeaderData->customerNumber);
        self::assertSame('K&M-(1001) RE-2026-0815', $paymentAndHeaderData->remittanceInformation);
    }

    /**
     * @dataProvider deliveryDateOverrideProvider
     */
    #[DataProvider('deliveryDateOverrideProvider')]
    public function testDeliveryDateUsesTheMerchantOverride(mixed $deliveryDateOverride): void
    {
        $paymentAndHeaderData = $this->resolveWithOrder(['einvoicingDeliveryDate' => $deliveryDateOverride]);

        self::assertSame('2026-11-28', $paymentAndHeaderData->deliveryDate->format('Y-m-d'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function deliveryDateOverrideProvider(): iterable
    {
        yield 'date string' => ['2026-11-28'];
        yield 'date time string' => ['2026-11-28 00:00:00'];
        yield 'timestamp' => [(new DateTimeImmutable('2026-11-28 12:00:00'))->getTimestamp()];
        yield 'timestamp string' => [(string) (new DateTimeImmutable('2026-11-28 12:00:00'))->getTimestamp()];
    }

    /**
     * @dataProvider missingDeliveryDateOverrideProvider
     *
     * @param array<string, mixed> $order
     */
    #[DataProvider('missingDeliveryDateOverrideProvider')]
    public function testDeliveryDateFallsBackToTheInvoiceDateWithoutOverride(array $order): void
    {
        $invoiceDate = new DateTimeImmutable(self::INVOICE_DATE);

        $paymentAndHeaderData = $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            $order,
            $invoiceDate,
            'de',
            [],
            EInvoicingFieldMapping::standard(),
            [],
            null
        );

        self::assertSame($invoiceDate, $paymentAndHeaderData->deliveryDate);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function missingDeliveryDateOverrideProvider(): iterable
    {
        yield 'empty string' => [['einvoicingDeliveryDate' => '']];
        yield 'zero' => [['einvoicingDeliveryDate' => 0]];
        yield 'null' => [['einvoicingDeliveryDate' => null]];
        yield 'unparseable' => [['einvoicingDeliveryDate' => 'demnächst']];
        yield 'missing' => [[]];
    }

    /**
     * @dataProvider paidStatusProvider
     *
     * @param array<string, mixed> $shopSettings
     */
    #[DataProvider('paidStatusProvider')]
    public function testPaidStatusFollowsTheDefinitionInTheShopSettings(array $shopSettings, bool $expectedPaid): void
    {
        $paymentAndHeaderData = $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            ['status01' => 'open', 'status02' => 'payedAndShipped'],
            new DateTimeImmutable(self::INVOICE_DATE),
            'de',
            ['einvoicingPaymentTermsDays' => '14', 'einvoicingPaymentTermsNote_de' => 'Zahlbar in 14 Tagen.'],
            EInvoicingFieldMapping::standard(),
            $shopSettings,
            self::INVOICE_NUMBER
        );

        self::assertSame($expectedPaid, $paymentAndHeaderData->paid);

        if ($expectedPaid) {
            self::assertNull($paymentAndHeaderData->paymentTerms->termsDays);
            self::assertNull($paymentAndHeaderData->paymentTerms->dueDate);
            self::assertSame(self::PAID_NOTE_DE, $paymentAndHeaderData->paymentTerms->termsNote);

            return;
        }

        self::assertSame(14, $paymentAndHeaderData->paymentTerms->termsDays);
        self::assertSame('2026-12-17', $paymentAndHeaderData->paymentTerms->dueDate?->format('Y-m-d'));
        self::assertSame('Zahlbar in 14 Tagen.', $paymentAndHeaderData->paymentTerms->termsNote);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function paidStatusProvider(): iterable
    {
        $dimensionField = EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD;
        $valuesField = EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD;

        yield 'no definition' => [[], false];
        yield 'no dimension, values set' => [[$dimensionField => '', $valuesField => serialize(['payedAndShipped'])], false];
        yield 'dimension without values' => [[$dimensionField => '2', $valuesField => ''], false];
        yield 'one value, order has it' => [[$dimensionField => '2', $valuesField => serialize(['payedAndShipped'])], true];
        yield 'several values, order has the second' => [
            [$dimensionField => '2', $valuesField => serialize(['payed', 'payedAndShipped'])],
            true,
        ];
        yield 'order status not among the values' => [[$dimensionField => '2', $valuesField => serialize(['payed'])], false];
        yield 'value of another dimension' => [[$dimensionField => '1', $valuesField => serialize(['payedAndShipped'])], false];
        yield 'dimension stored as number' => [[$dimensionField => 2, $valuesField => serialize(['payedAndShipped'])], true];
        yield 'values as array' => [[$dimensionField => '2', $valuesField => ['payedAndShipped']], true];
        yield 'invalid dimension' => [[$dimensionField => '6', $valuesField => serialize(['payedAndShipped'])], false];
    }

    /**
     * @dataProvider paidNoteLanguageProvider
     */
    #[DataProvider('paidNoteLanguageProvider')]
    public function testPaidNoteIsTheFixedTextInTheGivenLanguage(string $language, string $expectedTermsNote): void
    {
        $paymentAndHeaderData = $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            ['status02' => 'payed'],
            new DateTimeImmutable(self::INVOICE_DATE),
            $language,
            ['einvoicingPaymentTermsNote_de' => 'Zahlbar in 14 Tagen.', 'einvoicingPaymentTermsNote_en' => 'Payable within 14 days.'],
            EInvoicingFieldMapping::standard(),
            $this->paidDefinition(),
            self::INVOICE_NUMBER
        );

        self::assertSame($expectedTermsNote, $paymentAndHeaderData->paymentTerms->termsNote);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function paidNoteLanguageProvider(): iterable
    {
        yield 'german' => ['de', self::PAID_NOTE_DE];
        yield 'english' => ['en', self::PAID_NOTE_EN];
        yield 'region code' => ['de_CH', self::PAID_NOTE_DE];
    }

    public function testPaidNoteKeepsTheGloballyLoadedLanguage(): void
    {
        $GLOBALS['TL_LANG'] = ['MSC' => ['textDirection' => 'ltr']];

        $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            ['status02' => 'payed'],
            new DateTimeImmutable(self::INVOICE_DATE),
            'en',
            [],
            EInvoicingFieldMapping::standard(),
            $this->paidDefinition(),
            self::INVOICE_NUMBER
        );

        self::assertSame(['MSC' => ['textDirection' => 'ltr']], $GLOBALS['TL_LANG']);
    }

    public function testResolvePaymentTermsReadsThePaidDefinitionFromTheShopSettings(): void
    {
        EInvoicingConfigStub::$values = $this->paidDefinition();
        $resolver = $this->createResolverWithDatabase(
            ['einvoicingPaymentTermsDays' => '14', 'einvoicingPaymentTermsNote_en' => 'Payable within 14 days.'],
            $this->projectDir
        );
        $invoiceDate = new DateTimeImmutable(self::INVOICE_DATE);

        $paidTerms = $resolver->resolvePaymentTerms(['paymentMethod_id' => self::PAYMENT_METHOD_ID, 'status02' => 'payed'], $invoiceDate, 'en');
        $openTerms = $resolver->resolvePaymentTerms(['paymentMethod_id' => self::PAYMENT_METHOD_ID, 'status02' => 'notPayed'], $invoiceDate, 'en');

        self::assertNull($paidTerms->termsDays);
        self::assertNull($paidTerms->dueDate);
        self::assertSame(self::PAID_NOTE_EN, $paidTerms->termsNote);
        self::assertSame(14, $openTerms->termsDays);
        self::assertSame('2026-12-17', $openTerms->dueDate?->format('Y-m-d'));
        self::assertSame('Payable within 14 days.', $openTerms->termsNote);
    }

    /**
     * @dataProvider sellerAccountRuleProvider
     */
    #[DataProvider('sellerAccountRuleProvider')]
    public function testSellerAccountsFollowThePaymentMeansCode(
        string $paymentMeansCode,
        bool $expectedAccountsWithConfiguredAccounts,
        bool $expectedRequired,
    ): void {
        $resolver = $this->createPaymentAndHeaderDataResolver();
        $order = ['paymentMethod_einvoicingPaymentMeansCode' => $paymentMeansCode];

        $withAccounts = $resolver->resolveWithRecords(
            $order,
            new DateTimeImmutable(self::INVOICE_DATE),
            'de',
            [],
            EInvoicingFieldMapping::standard(),
            [EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD => self::TWO_ACCOUNTS],
            self::INVOICE_NUMBER
        );
        $withoutAccounts = $resolver->resolveWithRecords(
            $order,
            new DateTimeImmutable(self::INVOICE_DATE),
            'de',
            [],
            EInvoicingFieldMapping::standard(),
            [],
            self::INVOICE_NUMBER
        );

        self::assertCount($expectedAccountsWithConfiguredAccounts ? 2 : 0, $withAccounts->sellerAccounts);
        self::assertSame([], $withoutAccounts->sellerAccounts);
        self::assertSame($expectedRequired, $withAccounts->sellerAccountRequired);
        self::assertSame($expectedRequired, $withoutAccounts->sellerAccountRequired);
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function sellerAccountRuleProvider(): iterable
    {
        yield 'credit transfer 30' => ['30', true, true];
        yield 'payment to bank account 42' => ['42', true, false];
        yield 'SEPA credit transfer 58' => ['58', true, true];
        yield 'SEPA direct debit 59' => ['59', false, false];
        yield 'online payment 68' => ['68', false, false];
        yield 'not listed code 10' => ['10', false, false];
    }

    public function testSellerAccountsUseTheCodeOfThePaymentMethodWithoutSnapshot(): void
    {
        $paymentAndHeaderData = $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            [],
            new DateTimeImmutable(self::INVOICE_DATE),
            'de',
            ['einvoicingPaymentMeansCode' => '58'],
            EInvoicingFieldMapping::standard(),
            [EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD => self::TWO_ACCOUNTS],
            self::INVOICE_NUMBER
        );

        self::assertCount(2, $paymentAndHeaderData->sellerAccounts);
        self::assertTrue($paymentAndHeaderData->sellerAccountRequired);
    }

    public function testSellerAccountsAreNormalizedInTheOrderOfTheShopSettings(): void
    {
        $paymentAndHeaderData = $this->resolveSellerAccounts(
            "[[\"de48 6604\u{00A0}0018 0220 8700 00\",\"bylad em1001\",\" Muster GmbH \"],"
            . '["","",""],["DE02120300000000202051","",""],["","COBADEFFXXX","Ohne IBAN"]]'
        );

        self::assertEquals(
            [
                new SellerAccount('DE48660400180220870000', 'BYLADEM1001', 'Muster GmbH'),
                new SellerAccount('DE02120300000000202051', null, null),
            ],
            $paymentAndHeaderData->sellerAccounts
        );
    }

    public function testStoredEntitiesOfTheAccountNameAreDecoded(): void
    {
        $paymentAndHeaderData = $this->resolveSellerAccounts(
            '[["DE02120300000000202051",""," M&amp;M O&#39;Brien &#40;Treuhand&#41; "],["DE48660400180220870000","","&#32;"]]'
        );

        self::assertEquals(
            [
                new SellerAccount('DE02120300000000202051', null, "M&M O'Brien (Treuhand)"),
                new SellerAccount('DE48660400180220870000', null, null),
            ],
            $paymentAndHeaderData->sellerAccounts
        );
    }

    public function testBankNameOfTheSellerAccountsIsDecodedAndMissingForRowsWithoutBankNameColumn(): void
    {
        $paymentAndHeaderData = $this->resolveSellerAccounts(
            '[["DE48660400180220870000","COBADEFFXXX","SHK eG"," Commerzbank Karlsruhe "],'
            . '["DE71666700060014542500","DEUTDESM666","","B&amp;W Bank &#40;Pforzheim&#41;"],'
            . '["DE02120300000000202051","","",""],'
            . '["GB82WEST12345698765432","WESTGB2L",""]]'
        );

        self::assertEquals(
            [
                new SellerAccount('DE48660400180220870000', 'COBADEFFXXX', 'SHK eG', 'Commerzbank Karlsruhe'),
                new SellerAccount('DE71666700060014542500', 'DEUTDESM666', null, 'B&W Bank (Pforzheim)'),
                new SellerAccount('DE02120300000000202051', null, null, null),
                new SellerAccount('GB82WEST12345698765432', 'WESTGB2L', null, null),
            ],
            $paymentAndHeaderData->sellerAccounts
        );
    }

    /**
     * @dataProvider unreadableSellerAccountsProvider
     */
    #[DataProvider('unreadableSellerAccountsProvider')]
    public function testUnreadableSellerAccountsYieldNoAccount(mixed $storedAccounts): void
    {
        $paymentAndHeaderData = $this->resolveSellerAccounts($storedAccounts);

        self::assertSame([], $paymentAndHeaderData->sellerAccounts);
        self::assertTrue($paymentAndHeaderData->sellerAccountRequired);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unreadableSellerAccountsProvider(): iterable
    {
        yield 'not set' => [null];
        yield 'empty' => [''];
        yield 'empty list' => ['[]'];
        yield 'no json' => ['DE02120300000000202051'];
        yield 'row is no list' => ['["DE02120300000000202051"]'];
    }

    /**
     * @dataProvider remittanceTemplateProvider
     *
     * @param array<string, mixed> $order
     */
    #[DataProvider('remittanceTemplateProvider')]
    public function testRemittanceInformationIsResolvedFromTheTemplate(mixed $template, array $order, string $expectedRemittanceInformation): void
    {
        $shopSettings = $template === null ? [] : [EInvoicingShopSettingsCallbacks::REMITTANCE_TEMPLATE_FIELD => $template];

        $paymentAndHeaderData = $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            $order,
            new DateTimeImmutable(self::INVOICE_DATE),
            'de',
            [],
            EInvoicingFieldMapping::standard(),
            $shopSettings,
            self::INVOICE_NUMBER
        );

        self::assertSame($expectedRemittanceInformation, $paymentAndHeaderData->remittanceInformation);
    }

    /**
     * @return iterable<string, array{mixed, array<string, mixed>, string}>
     */
    public static function remittanceTemplateProvider(): iterable
    {
        $customer = ['customerNr' => '42'];
        $guest = ['customerNr' => '0'];

        yield 'no template stored: default' => [null, $customer, 'RE-2026-0815'];
        yield 'default template' => ['{invoiceNumber}', $customer, 'RE-2026-0815'];
        yield 'with customer number' => ['{customerNumber} {invoiceNumber}', $customer, '42 RE-2026-0815'];
        yield 'without customer number' => ['{customerNumber} {invoiceNumber}', $guest, 'RE-2026-0815'];
        yield 'customer number missing in order' => ['{customerNumber} {invoiceNumber}', [], 'RE-2026-0815'];
        yield 'only customer number for guest order' => ['{customerNumber}', $guest, 'RE-2026-0815'];
        yield 'only customer number for registered customer' => ['{customerNumber}', $customer, '42'];
        yield 'empty template' => ['', $customer, 'RE-2026-0815'];
        yield 'empty placeholder in the middle' => ['Re {invoiceNumber} Kd {customerNumber} Danke', $guest, 'Re RE-2026-0815 Kd Danke'];
        yield 'empty placeholder at the end' => ['Rechnung {invoiceNumber} Kunde {customerNumber}', $guest, 'Rechnung RE-2026-0815 Kunde'];
        yield 'text without placeholder' => ['Bestellung Muster', $customer, 'Bestellung Muster'];
        yield 'surrounding whitespace' => ['  {invoiceNumber}  ', $customer, 'RE-2026-0815'];
        yield 'stored entities of the template' => [
            'Rg. {invoiceNumber} &#40;Kd. {customerNumber}&#41; &#60;B&amp;W> O&#39;Brien',
            $customer,
            "Rg. RE-2026-0815 (Kd. 42) <B&W> O'Brien",
        ];
        yield 'stored entities of the template with empty placeholder' => [
            'Rg. {invoiceNumber} &#40;Kd. {customerNumber}&#41;',
            $guest,
            'Rg. RE-2026-0815 (Kd.)',
        ];
        yield 'template empty after decoding' => ['&#32;&#9;&#32;', $customer, 'RE-2026-0815'];
    }

    /**
     * Speicherform der Vorlage (Feld mit `decodeEntities`: `<` als `&#60;`,
     * `&amp;` aus Altdaten) und der gemappten Kundennummer aus dem
     * Checkout-Formular; BT-83 ist der eingegebene Text.
     */
    public function testStoredEntitiesOfTheRemittanceTemplateAreDecodedBeforeThePlaceholdersAreInserted(): void
    {
        $paymentAndHeaderData = $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            ['customerNr' => '4711', 'customerData' => ['personalData' => ['kundennummer' => 'K&amp;M-&#40;1001&#41;']]],
            new DateTimeImmutable(self::INVOICE_DATE),
            'de',
            [],
            EInvoicingFieldMappingResolver::fromMappingContent(['customerNumber' => 'kundennummer']),
            [EInvoicingShopSettingsCallbacks::REMITTANCE_TEMPLATE_FIELD => 'Rg. {invoiceNumber} &#40;Kd. {customerNumber}&#41; &#60;Shop&amp;Co>'],
            self::INVOICE_NUMBER
        );

        self::assertSame('K&M-(1001)', $paymentAndHeaderData->customerNumber);
        self::assertSame('Rg. RE-2026-0815 (Kd. K&M-(1001)) <Shop&Co>', $paymentAndHeaderData->remittanceInformation);
    }

    /**
     * Gegenprobe: Der eingegebene Text der Kundennummer enthält selbst eine
     * Entity-Folge (Speicherform `K&amp;amp;1`, eingegebener Text `K&amp;1`).
     * Kundennummer und Rechnungsnummer werden nicht ein zweites Mal dekodiert.
     */
    public function testCustomerNumberAndInvoiceNumberAreInsertedWithoutSecondDecoding(): void
    {
        $paymentAndHeaderData = $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            ['customerData' => ['personalData' => ['kundennummer' => 'K&amp;amp;1 &amp;#40;A&amp;#41;']]],
            new DateTimeImmutable(self::INVOICE_DATE),
            'de',
            [],
            EInvoicingFieldMappingResolver::fromMappingContent(['customerNumber' => 'kundennummer']),
            [EInvoicingShopSettingsCallbacks::REMITTANCE_TEMPLATE_FIELD => '{customerNumber} &#40;{invoiceNumber}&#41;'],
            'RE&amp;1'
        );

        self::assertSame('K&amp;1 &#40;A&#41;', $paymentAndHeaderData->customerNumber);
        self::assertSame('K&amp;1 &#40;A&#41; (RE&amp;1)', $paymentAndHeaderData->remittanceInformation);
    }

    public function testRemittanceInformationIsNullWithoutInvoiceNumber(): void
    {
        self::assertNull($this->resolveWithOrder(['customerNr' => '42'])->remittanceInformation);
    }

    /**
     * @dataProvider sellerIdentifierProvider
     */
    #[DataProvider('sellerIdentifierProvider')]
    public function testSellerIdentifierComesFromTheShopSettings(mixed $storedSellerIdentifier, ?string $expectedSellerIdentifier): void
    {
        $paymentAndHeaderData = $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            [],
            new DateTimeImmutable(self::INVOICE_DATE),
            'de',
            [],
            EInvoicingFieldMapping::standard(),
            [EInvoicingShopSettingsCallbacks::SELLER_IDENTIFIER_FIELD => $storedSellerIdentifier],
            self::INVOICE_NUMBER
        );

        self::assertSame($expectedSellerIdentifier, $paymentAndHeaderData->sellerIdentifier);
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function sellerIdentifierProvider(): iterable
    {
        yield 'set' => [' 8999 ', '8999'];
        yield 'empty' => ['', null];
        yield 'not set' => [null, null];
        yield 'stored entities' => [' L-8999 &#40;Nord&#41; &#60;B&amp;W> O&#39;Brien ', "L-8999 (Nord) <B&W> O'Brien"];
        yield 'empty after decoding' => ['&#32;&#9;&#32;', null];
    }

    public function testResolveReadsAccountsSellerIdentifierTemplateAndPaidDefinitionFromTheShopSettings(): void
    {
        EInvoicingConfigStub::$values = [
            EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD => self::TWO_ACCOUNTS,
            EInvoicingShopSettingsCallbacks::SELLER_IDENTIFIER_FIELD => '8999',
            EInvoicingShopSettingsCallbacks::REMITTANCE_TEMPLATE_FIELD => '{customerNumber} {invoiceNumber}',
            ...$this->paidDefinition(),
        ];
        $resolver = $this->createResolverWithDatabase(['einvoicingPaymentMeansCode' => '58'], $this->projectDir);

        $paymentAndHeaderData = $resolver->resolve(
            ['paymentMethod_id' => self::PAYMENT_METHOD_ID, 'customerNr' => '42', 'status02' => 'payed'],
            new DateTimeImmutable(self::INVOICE_DATE),
            'de',
            self::INVOICE_NUMBER
        );

        self::assertCount(2, $paymentAndHeaderData->sellerAccounts);
        self::assertSame('8999', $paymentAndHeaderData->sellerIdentifier);
        self::assertSame('42 RE-2026-0815', $paymentAndHeaderData->remittanceInformation);
        self::assertTrue($paymentAndHeaderData->paid);
        self::assertSame(self::PAID_NOTE_DE, $paymentAndHeaderData->paymentTerms->termsNote);
    }

    public function testResolveLoadsThePaymentMethodOfTheOrderAndIgnoresMemberGroupValues(): void
    {
        $resolver = $this->createResolverWithDatabase(
            [
                'einvoicingPaymentTermsDays' => '14',
                'einvoicingPaymentTermsNote' => 'Zahlungsmethode',
                'einvoicingPaymentTermsNote_de' => 'Zahlungsmethode de',
                'einvoicingPaymentTermsNote_en' => 'Payment method en',
            ],
            $this->projectDir
        );
        $order = [
            'paymentMethod_id' => self::PAYMENT_METHOD_ID,
            'memberGroupInfo_id' => '2',
            'customerNr' => '4711',
        ];

        foreach (['de' => 'Zahlungsmethode de', 'en' => 'Payment method en'] as $language => $expectedTermsNote) {
            $paymentAndHeaderData = $resolver->resolve($order, new DateTimeImmutable(self::INVOICE_DATE), $language);

            self::assertSame(14, $paymentAndHeaderData->paymentTerms->termsDays);
            self::assertSame($expectedTermsNote, $paymentAndHeaderData->paymentTerms->termsNote);
            self::assertSame('2026-12-17', $paymentAndHeaderData->paymentTerms->dueDate?->format('Y-m-d'));
            self::assertSame('4711', $paymentAndHeaderData->customerNumber);
        }

        self::assertNotSame([], $this->fetchAssociativeQueries);

        foreach ($this->fetchAssociativeQueries as $query) {
            self::assertStringContainsString('tl_ls_shop_payment_methods', $query);
            self::assertStringNotContainsString('tl_member_group', $query);
        }
    }

    public function testResolvePaymentTermsReturnsTheSameTermsAsResolve(): void
    {
        $resolver = $this->createResolverWithDatabase(
            ['einvoicingPaymentTermsDays' => '30', 'einvoicingPaymentTermsNote_de' => 'Zahlbar in 30 Tagen.'],
            $this->projectDir
        );
        $order = ['paymentMethod_id' => self::PAYMENT_METHOD_ID];
        $invoiceDate = new DateTimeImmutable(self::INVOICE_DATE);

        self::assertEquals(
            $resolver->resolve($order, $invoiceDate, 'de')->paymentTerms,
            $resolver->resolvePaymentTerms($order, $invoiceDate, 'de')
        );
    }

    public function testOrderWithoutPaymentMethodGetsTheDefaultTermsWithoutDatabaseQuery(): void
    {
        $resolver = $this->createResolverWithDatabase(['einvoicingPaymentTermsDays' => '30'], $this->projectDir);

        $paymentTerms = $resolver->resolvePaymentTerms(['paymentMethod_id' => '0'], new DateTimeImmutable(self::INVOICE_DATE), 'de');

        self::assertSame(0, $paymentTerms->termsDays);
        self::assertNull($paymentTerms->termsNote);
        self::assertSame('2026-12-03', $paymentTerms->dueDate?->format('Y-m-d'));
        self::assertSame([], $this->fetchAssociativeQueries);
    }

    public function testResolveUsesTheMappingFileOfTheMerchant(): void
    {
        $this->writeMappingFile("<?php\n\nreturn ['customerNumber' => 'kundennummer'];\n");
        $resolver = $this->createResolverWithDatabase([], $this->projectDir);

        $paymentAndHeaderData = $resolver->resolve(
            ['customerNr' => '4711', 'customerData' => ['personalData' => ['kundennummer' => 'K-1001']]],
            new DateTimeImmutable(self::INVOICE_DATE),
            'de'
        );

        self::assertSame('K-1001', $paymentAndHeaderData->customerNumber);
    }

    public function testResolveRejectsAnInvalidMappingFileButResolvePaymentTermsDoesNotReadIt(): void
    {
        $this->writeMappingFile("<?php\n\nreturn ['kundennummer' => 'customerNumber'];\n");
        $resolver = $this->createResolverWithDatabase(['einvoicingPaymentTermsDays' => '14'], $this->projectDir);
        $order = ['paymentMethod_id' => self::PAYMENT_METHOD_ID];

        $paymentTerms = $resolver->resolvePaymentTerms($order, new DateTimeImmutable(self::INVOICE_DATE), 'de');

        self::assertSame(14, $paymentTerms->termsDays);

        try {
            $resolver->resolve($order, new DateTimeImmutable(self::INVOICE_DATE), 'de');
        } catch (EInvoicingGenerationException $generationException) {
            self::assertSame(EInvoicingErrorCode::FIELD_MAPPING_INVALID, $generationException->failureReasons[0]->code);

            return;
        }

        self::fail('Expected an EInvoicingGenerationException.');
    }

    /**
     * Statusdimension 2 mit den Werten `payed` und `payedAndShipped`.
     *
     * @return array<string, mixed>
     */
    private function paidDefinition(): array
    {
        return [
            EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD => '2',
            EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD => serialize(['payed', 'payedAndShipped']),
        ];
    }

    /**
     * @param array<string, mixed> $paymentMethod
     */
    private function resolveWithPaymentMethod(array $paymentMethod): PaymentAndHeaderData
    {
        return $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            [],
            new DateTimeImmutable(self::INVOICE_DATE),
            'de',
            $paymentMethod,
            EInvoicingFieldMapping::standard(),
            [],
            null
        );
    }

    /**
     * @param array<string, mixed> $order
     */
    private function resolveWithOrder(array $order): PaymentAndHeaderData
    {
        return $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            $order,
            new DateTimeImmutable(self::INVOICE_DATE),
            'de',
            [],
            EInvoicingFieldMapping::standard(),
            [],
            null
        );
    }

    private function resolveSellerAccounts(mixed $storedAccounts): PaymentAndHeaderData
    {
        return $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            ['paymentMethod_einvoicingPaymentMeansCode' => '30'],
            new DateTimeImmutable(self::INVOICE_DATE),
            'de',
            [],
            EInvoicingFieldMapping::standard(),
            [EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD => $storedAccounts],
            self::INVOICE_NUMBER
        );
    }

    /**
     * Die Mitgliedergruppe trägt eigene Werte, damit ein Lesen auffiele.
     *
     * @param array<string, mixed> $paymentMethod
     */
    private function createResolverWithDatabase(array $paymentMethod, string $projectDir): PaymentAndHeaderDataResolver
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAssociative')
            ->willReturnCallback(function (string $query, array $parameters = []) use ($paymentMethod): array|false {
                $this->fetchAssociativeQueries[] = $query;

                return match (true) {
                    str_contains($query, 'tl_ls_shop_payment_methods') && $parameters === [(int) self::PAYMENT_METHOD_ID] => $paymentMethod,
                    str_contains($query, 'tl_member_group') => [
                        'lsShopEinvoicingPaymentTermsDays' => '60',
                        'lsShopEinvoicingPaymentTermsNote' => 'Gruppe',
                        'lsShopEinvoicingPaymentTermsNote_de' => 'Gruppe de',
                        'lsShopEinvoicingPaymentTermsNote_en' => 'Group en',
                    ],
                    default => false,
                };
            });

        return $this->createPaymentAndHeaderDataResolver($connection, new EInvoicingFieldMappingResolver($projectDir));
    }

    private function writeMappingFile(string $content): void
    {
        $mappingFilePath = $this->projectDir . '/' . EInvoicingFieldMappingResolver::MAPPING_FILE_PATH;

        if (!is_dir(dirname($mappingFilePath))) {
            mkdir(dirname($mappingFilePath), 0775, true);
        }

        file_put_contents($mappingFilePath, $content);
    }
}
