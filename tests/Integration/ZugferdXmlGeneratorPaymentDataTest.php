<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingTestServices.php';

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingShopSettingsCallbacks;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFieldMappingResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingTestServices;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CII-Ausgabe der Zahlungsangaben (Spec 27, Abschnitte 3.3, 6.1, 6.11, 6.12,
 * 9.3): ein BG-16 je Verkäuferkonto bei den Codes 30, 42 und 58, kein Konto
 * bei allen übrigen Codes, BT-29 ohne Kennungsschema, BT-83 einmal je
 * Dokument, BT-113/BT-114/BT-115 offen und bezahlt. BT-20, BT-85, BT-27,
 * BT-89, BT-29 und BT-83 enthalten den eingegebenen Text, nicht die
 * Speicherform von Contao.
 */
final class ZugferdXmlGeneratorPaymentDataTest extends TestCase
{
    use EInvoicingTestServices;

    private const INVOICE_NUMBER = 'RE-2026-0815';

    private const PAYMENT_MEANS_PATH = '//ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementPaymentMeans';

    private const SUMMATION_PATH = '//ram:SpecifiedTradeSettlementHeaderMonetarySummation';

    private const TWO_ACCOUNTS = '[["DE48660400180220870000","BYLADEM1001","Muster GmbH"],["DE02120300000000202051","",""]]';

    /**
     * @dataProvider paymentMeansCodesWithSellerAccountsProvider
     */
    #[DataProvider('paymentMeansCodesWithSellerAccountsProvider')]
    public function testWritesOnePaymentMeansPerSellerAccountInTheOrderOfTheShopSettings(string $paymentMeansCode): void
    {
        $fixtureInput = $this->withPaymentMeansCode(EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001'), $paymentMeansCode);
        $fixtureInput[1][EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] = self::TWO_ACCOUNTS;

        $xpath = $this->generateXpath($fixtureInput);

        self::assertSame([$paymentMeansCode, $paymentMeansCode], $this->xpathStrings($xpath, self::PAYMENT_MEANS_PATH . '/ram:TypeCode'));
        self::assertSame(
            ['DE48660400180220870000', 'DE02120300000000202051'],
            $this->xpathStrings($xpath, self::PAYMENT_MEANS_PATH . '/ram:PayeePartyCreditorFinancialAccount/ram:IBANID')
        );
        self::assertSame('Muster GmbH', $xpath->evaluate('string(' . self::PAYMENT_MEANS_PATH . '[1]/ram:PayeePartyCreditorFinancialAccount/ram:AccountName)'));
        self::assertSame('BYLADEM1001', $xpath->evaluate('string(' . self::PAYMENT_MEANS_PATH . '[1]/ram:PayeeSpecifiedCreditorFinancialInstitution/ram:BICID)'));
        self::assertSame(0.0, $xpath->evaluate('count(' . self::PAYMENT_MEANS_PATH . '[2]/ram:PayeePartyCreditorFinancialAccount/ram:AccountName)'));
        self::assertSame(0.0, $xpath->evaluate('count(' . self::PAYMENT_MEANS_PATH . '[2]/ram:PayeeSpecifiedCreditorFinancialInstitution)'));
        self::assertSame(1.0, $xpath->evaluate('count(//ram:ApplicableHeaderTradeSettlement/ram:PaymentReference)'));
        self::assertSame(self::INVOICE_NUMBER, $xpath->evaluate('string(//ram:ApplicableHeaderTradeSettlement/ram:PaymentReference)'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function paymentMeansCodesWithSellerAccountsProvider(): iterable
    {
        yield 'credit transfer 30' => ['30'];
        yield 'payment to bank account 42' => ['42'];
        yield 'SEPA credit transfer 58' => ['58'];
    }

    /**
     * Der Bankname der Verkäuferkonten ist keine Angabe der E-Rechnung
     * (EN 16931 kennt kein Feld dafür): Das XML mit gepflegten Banknamen ist
     * identisch mit dem XML derselben Konten ohne Banknamen.
     *
     * @dataProvider paymentMeansCodesWithSellerAccountsProvider
     */
    #[DataProvider('paymentMeansCodesWithSellerAccountsProvider')]
    public function testBankNamesOfTheSellerAccountsDoNotChangeTheXml(string $paymentMeansCode): void
    {
        $fixtureInput = $this->withPaymentMeansCode(EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001'), $paymentMeansCode);

        $fixtureInputWithoutBankNames = $fixtureInput;
        $fixtureInputWithoutBankNames[1][EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] = self::TWO_ACCOUNTS;

        $fixtureInputWithBankNames = $fixtureInput;
        $fixtureInputWithBankNames[1][EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] =
            '[["DE48660400180220870000","BYLADEM1001","Muster GmbH","Commerzbank Karlsruhe"],'
            . '["DE02120300000000202051","","","Deutsche Bank Pforzheim"]]';

        $xmlContentWithBankNames = $this->generateXmlContent($fixtureInputWithBankNames);

        self::assertSame($this->generateXmlContent($fixtureInputWithoutBankNames), $xmlContentWithBankNames);
        self::assertStringNotContainsString('Commerzbank', $xmlContentWithBankNames);
        self::assertStringNotContainsString('Deutsche Bank', $xmlContentWithBankNames);
    }

    public function testPaymentToBankAccountWithoutSellerAccountHasPaymentMeansWithoutAccount(): void
    {
        $fixtureInput = $this->withPaymentMeansCode(EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001'), '42');
        unset($fixtureInput[1][EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD]);

        $xpath = $this->generateXpath($fixtureInput);

        self::assertSame(['42'], $this->xpathStrings($xpath, self::PAYMENT_MEANS_PATH . '/ram:TypeCode'));
        self::assertSame(0.0, $xpath->evaluate('count(//ram:PayeePartyCreditorFinancialAccount)'));
    }

    public function testSepaDirectDebitHasNoSellerAccount(): void
    {
        $fixtureInput = $this->withPaymentMeansCode(EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001'), '59');
        $fixtureInput[0][EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = 'MANDATE-2026-0001';
        $fixtureInput[0][EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = 'DE44500105175407324931';
        $fixtureInput[1][EInvoicingSnapshotFields::SHOP_SETTINGS_CREDITOR_ID_FIELD] = 'DE98ZZZ09999999999';
        $fixtureInput[1][EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] = self::TWO_ACCOUNTS;

        $xpath = $this->generateXpath($fixtureInput);

        self::assertSame(['59'], $this->xpathStrings($xpath, self::PAYMENT_MEANS_PATH . '/ram:TypeCode'));
        self::assertSame(0.0, $xpath->evaluate('count(//ram:PayeePartyCreditorFinancialAccount)'));
        self::assertSame(0.0, $xpath->evaluate('count(//ram:PayeeSpecifiedCreditorFinancialInstitution)'));
        self::assertSame('DE44500105175407324931', $xpath->evaluate('string(' . self::PAYMENT_MEANS_PATH . '/ram:PayerPartyDebtorFinancialAccount/ram:IBANID)'));
        self::assertSame('DE98ZZZ09999999999', $xpath->evaluate('string(//ram:ApplicableHeaderTradeSettlement/ram:CreditorReferenceID)'));
        self::assertSame('MANDATE-2026-0001', $xpath->evaluate('string(//ram:SpecifiedTradePaymentTerms/ram:DirectDebitMandateID)'));
        self::assertSame(1.0, $xpath->evaluate('count(//ram:ApplicableHeaderTradeSettlement/ram:PaymentReference)'));
    }

    public function testOnlinePaymentHasNoSellerAccount(): void
    {
        $fixtureInput = $this->withPaymentMeansCode(EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001'), '68');
        $fixtureInput[1][EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] = self::TWO_ACCOUNTS;

        $xpath = $this->generateXpath($fixtureInput);

        self::assertSame(['68'], $this->xpathStrings($xpath, self::PAYMENT_MEANS_PATH . '/ram:TypeCode'));
        self::assertSame(0.0, $xpath->evaluate('count(//ram:PayeePartyCreditorFinancialAccount)'));
        self::assertSame(1.0, $xpath->evaluate('count(//ram:ApplicableHeaderTradeSettlement/ram:PaymentReference)'));
    }

    /**
     * @dataProvider requiredSellerAccountProvider
     */
    #[DataProvider('requiredSellerAccountProvider')]
    public function testMissingSellerAccountIsReportedForCreditTransfers(string $paymentMeansCode): void
    {
        $fixtureInput = $this->withPaymentMeansCode(EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001'), $paymentMeansCode);
        $fixtureInput[1][EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] = '[]';

        try {
            $this->generateXpath($fixtureInput);
        } catch (InvoiceValidationException $validationException) {
            self::assertSame(
                [[EInvoicingErrorCode::MISSING_BT_84, ['paymentMeansCode' => $paymentMeansCode]]],
                array_map(
                    static fn (EInvoicingFailureReason $failureReason): array => [$failureReason->code, $failureReason->parameters],
                    $validationException->failureReasons
                )
            );

            return;
        }

        self::fail('Expected an InvoiceValidationException.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function requiredSellerAccountProvider(): iterable
    {
        yield 'credit transfer 30' => ['30'];
        yield 'SEPA credit transfer 58' => ['58'];
    }

    public function testWritesSellerIdentifierWithoutSchemeAndRemittanceInformationFromTheTemplate(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $fixtureInput[0]['customerNr'] = '4711';
        $fixtureInput[1][EInvoicingShopSettingsCallbacks::SELLER_IDENTIFIER_FIELD] = '8999';
        $fixtureInput[1][EInvoicingShopSettingsCallbacks::REMITTANCE_TEMPLATE_FIELD] = '{customerNumber} {invoiceNumber}';

        $xpath = $this->generateXpath($fixtureInput);

        self::assertSame(['8999'], $this->xpathStrings($xpath, '//ram:SellerTradeParty/ram:ID'));
        self::assertSame(0.0, $xpath->evaluate('count(//ram:SellerTradeParty/ram:ID/@schemeID)'));
        self::assertSame(0.0, $xpath->evaluate('count(//ram:SellerTradeParty/ram:GlobalID)'));
        self::assertSame('4711', $xpath->evaluate('string(//ram:BuyerTradeParty/ram:ID)'));
        self::assertSame(['4711 ' . self::INVOICE_NUMBER], $this->xpathStrings($xpath, '//ram:ApplicableHeaderTradeSettlement/ram:PaymentReference'));
    }

    public function testWritesNoSellerIdentifierWhenItIsEmpty(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $fixtureInput[1][EInvoicingShopSettingsCallbacks::SELLER_IDENTIFIER_FIELD] = '';

        $xpath = $this->generateXpath($fixtureInput);

        self::assertSame(0.0, $xpath->evaluate('count(//ram:SellerTradeParty/ram:ID)'));
    }

    /**
     * Speicherform von Contao 5.3 (`Input::encodeInput()`, Modus `encodeAll`)
     * und `&amp;` aus Altdaten.
     */
    public function testWritesStoredEntitiesOfTermsNoteAccountNameAndSellerNameDecoded(): void
    {
        $fixtureInput = $this->withPaymentMeansCode(EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001'), '58');
        $fixtureInput[1]['ls_shop_einvoicingSellerName'] = 'M&amp;M O&#39;Brien &#40;Handel&#41; GmbH';
        $fixtureInput[1][EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] = '[["DE02120300000000202051","","M&amp;M O&#39;Brien &#40;Treuhand&#41;"]]';
        $fixtureInput[2]['einvoicingPaymentTermsNote'] = 'Zahlbar in 14 Tagen &#40;netto&#41; &amp; ohne Abzug. Ihr O&#39;Brien-Team';

        $xpath = $this->generateXpath($fixtureInput);

        self::assertSame(
            "Zahlbar in 14 Tagen (netto) & ohne Abzug. Ihr O'Brien-Team",
            $xpath->evaluate('string(//ram:SpecifiedTradePaymentTerms/ram:Description)')
        );
        self::assertSame(
            ["M&M O'Brien (Treuhand)"],
            $this->xpathStrings($xpath, self::PAYMENT_MEANS_PATH . '/ram:PayeePartyCreditorFinancialAccount/ram:AccountName')
        );
        self::assertSame(["M&M O'Brien (Handel) GmbH"], $this->xpathStrings($xpath, '//ram:SellerTradeParty/ram:Name'));
    }

    /**
     * Lieferantennummer und Vorlage aus Feldern mit `decodeEntities` (`<` als
     * `&#60;`) und `&amp;` aus Altdaten; Kundennummer mit `&` aus einer
     * Mapping-Datei. Der Serialisierer maskiert die Zeichen; nach dem Parsen
     * ist der Text identisch.
     */
    public function testWritesStoredEntitiesOfSellerIdentifierAndRemittanceInformationDecoded(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $fixtureInput[0]['customerData']['personalData']['kundennummer'] = 'K&amp;M-1001';
        $fixtureInput[1][EInvoicingShopSettingsCallbacks::SELLER_IDENTIFIER_FIELD] = 'L-8999 &#40;Nord&#41; &#60;B&amp;W> O&#39;Brien';
        $fixtureInput[1][EInvoicingShopSettingsCallbacks::REMITTANCE_TEMPLATE_FIELD] = 'Rg. {invoiceNumber} &#40;Kd. {customerNumber}&#41; &#60;B&amp;W>';
        $fixtureInput[5] = EInvoicingFieldMappingResolver::fromMappingContent(['customerNumber' => 'kundennummer']);

        $xmlContent = $this->generateXmlContent($fixtureInput);
        $xpath = $this->createXpath($xmlContent);

        self::assertSame(["L-8999 (Nord) <B&W> O'Brien"], $this->xpathStrings($xpath, '//ram:SellerTradeParty/ram:ID'));
        self::assertSame(['K&M-1001'], $this->xpathStrings($xpath, '//ram:BuyerTradeParty/ram:ID'));
        self::assertSame(
            ['Rg. ' . self::INVOICE_NUMBER . ' (Kd. K&M-1001) <B&W>'],
            $this->xpathStrings($xpath, '//ram:ApplicableHeaderTradeSettlement/ram:PaymentReference')
        );
        self::assertStringContainsString('&lt;B&amp;W&gt;', $xmlContent);
        self::assertStringNotContainsString('&amp;#', $xmlContent);
    }

    public function testWritesTheStoredEntitiesOfTheMandateReferenceDecoded(): void
    {
        $fixtureInput = $this->withPaymentMeansCode(EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001'), '59');
        $fixtureInput[0][EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = 'MANDAT &#40;2026&#41; O&#39;Brien &amp; Co';
        $fixtureInput[0][EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = 'DE44500105175407324931';
        $fixtureInput[1][EInvoicingSnapshotFields::SHOP_SETTINGS_CREDITOR_ID_FIELD] = 'DE98ZZZ09999999999';

        $xpath = $this->generateXpath($fixtureInput);

        self::assertSame(
            "MANDAT (2026) O'Brien & Co",
            $xpath->evaluate('string(//ram:SpecifiedTradePaymentTerms/ram:DirectDebitMandateID)')
        );
    }

    public function testOpenInvoiceHasNoPrepaidAmountAndKeepsTheDueDate(): void
    {
        $xpath = $this->generateXpath(EInvoicingFixtureLoader::loadFixtureInput('S6-EINV-002'));

        self::assertSame(0.0, $xpath->evaluate('count(' . self::SUMMATION_PATH . '/ram:TotalPrepaidAmount)'));
        self::assertSame('45.83', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:GrandTotalAmount)'));
        self::assertSame('0.02', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:RoundingAmount)'));
        self::assertSame('45.85', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:DuePayableAmount)'));
        self::assertSame(1.0, $xpath->evaluate('count(//ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime)'));
    }

    public function testPaidInvoiceWritesPrepaidAmountZeroPayableAmountAndTheFixedText(): void
    {
        $xpath = $this->generateXpath($this->paidInput(EInvoicingFixtureLoader::loadFixtureInput('S2-EINV-010')));

        self::assertSame('28.91', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:GrandTotalAmount)'));
        self::assertSame('28.91', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:TotalPrepaidAmount)'));
        self::assertSame('0.00', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:RoundingAmount)'));
        self::assertSame('0.00', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:DuePayableAmount)'));
        self::assertSame(0.0, $xpath->evaluate('count(//ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime)'));
        self::assertSame(
            'Der Rechnungsbetrag ist bereits beglichen.',
            $xpath->evaluate('string(//ram:SpecifiedTradePaymentTerms/ram:Description)')
        );
        self::assertSame(['58'], $this->xpathStrings($xpath, self::PAYMENT_MEANS_PATH . '/ram:TypeCode'));
        self::assertSame(
            ['DE02120300000000202051'],
            $this->xpathStrings($xpath, self::PAYMENT_MEANS_PATH . '/ram:PayeePartyCreditorFinancialAccount/ram:IBANID')
        );
        self::assertSame(1.0, $xpath->evaluate('count(//ram:ApplicableHeaderTradeSettlement/ram:PaymentReference)'));
    }

    public function testPaidInvoiceWithRoundingAmountFulfilsBrCo16(): void
    {
        $xpath = $this->generateXpath($this->paidInput(EInvoicingFixtureLoader::loadFixtureInput('S6-EINV-002')));

        self::assertSame('45.83', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:GrandTotalAmount)'));
        self::assertSame('45.85', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:TotalPrepaidAmount)'));
        self::assertSame('0.02', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:RoundingAmount)'));
        self::assertSame('0.00', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:DuePayableAmount)'));
        self::assertSame(0.0, $xpath->evaluate('count(//ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime)'));
    }

    /**
     * @param array<int, mixed> $fixtureInput
     *
     * @return array<int, mixed>
     */
    private function withPaymentMeansCode(array $fixtureInput, string $paymentMeansCode): array
    {
        $fixtureInput[0][EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = $paymentMeansCode;
        $fixtureInput[2][EInvoicingSnapshotFields::PAYMENT_METHOD_MEANS_CODE_FIELD] = $paymentMeansCode;

        return $fixtureInput;
    }

    /**
     * Festlegung "bezahlt" auf Statusdimension 2 mit dem Wert `payed`; die
     * Bestellung hat diesen Wert.
     *
     * @param array<int, mixed> $fixtureInput
     *
     * @return array<int, mixed>
     */
    private function paidInput(array $fixtureInput): array
    {
        $fixtureInput[0]['status02'] = 'payed';
        $fixtureInput[1][EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD] = '2';
        $fixtureInput[1][EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD] = serialize(['payed']);

        return $fixtureInput;
    }

    /**
     * @param array<int, mixed> $fixtureInput
     */
    private function generateXpath(array $fixtureInput): DOMXPath
    {
        return $this->createXpath($this->generateXmlContent($fixtureInput));
    }

    /**
     * @param array<int, mixed> $fixtureInput
     */
    private function generateXmlContent(array $fixtureInput): string
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = $fixtureInput;

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            self::INVOICE_NUMBER,
            new DateTimeImmutable('2026-12-02'),
            $fieldMapping
        );

        return (new ZugferdXmlGenerator())->generate($invoice);
    }

    private function createXpath(string $xmlContent): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadXML($xmlContent);

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        return $xpath;
    }

    /**
     * @return list<string>
     */
    private function xpathStrings(DOMXPath $xpath, string $expression): array
    {
        $values = [];

        foreach ($xpath->query($expression) ?: [] as $node) {
            $values[] = $node->textContent;
        }

        return $values;
    }
}
