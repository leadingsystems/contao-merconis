<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use PHPUnit\Framework\TestCase;

/**
 * Bankverbindung des Verkäufers (BT-84, BT-86) nur bei den Codes 30 und 58
 * (Spec 27, Abschnitt 6.1); bei 59 enthält BG-16 nur die Lastschriftdaten
 * (BT-89 bis BT-91), bei allen übrigen Codes keine Bankverbindung.
 */
final class ZugferdXmlGeneratorSellerBankAccountTest extends TestCase
{
    private const PAYMENT_MEANS = '//ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementPaymentMeans';
    private const SELLER_IBAN = 'DE02120300000000202051';
    private const SELLER_BIC = 'BYLADEM1001';

    /**
     * @dataProvider creditTransferPaymentMeansProvider
     */
    public function testCreditTransferCodesTransferSellerIbanAndBic(string $meansCode): void
    {
        [$xpath] = $this->generateForCreditTransferFixture($meansCode, self::SELLER_BIC);

        self::assertSame($meansCode, $xpath->evaluate('string(' . self::PAYMENT_MEANS . '/ram:TypeCode)'));
        self::assertSame(self::SELLER_IBAN, $xpath->evaluate('string(' . self::PAYMENT_MEANS . '/ram:PayeePartyCreditorFinancialAccount/ram:IBANID)'));
        self::assertSame(self::SELLER_BIC, $xpath->evaluate('string(' . self::PAYMENT_MEANS . '/ram:PayeeSpecifiedCreditorFinancialInstitution/ram:BICID)'));
        self::assertSame(0.0, $xpath->evaluate('count(' . self::PAYMENT_MEANS . '/ram:PayerPartyDebtorFinancialAccount)'));
    }

    /**
     * @dataProvider creditTransferPaymentMeansProvider
     */
    public function testCreditTransferCodesTransferSellerIbanWithoutBicWhenBicIsNotMaintained(string $meansCode): void
    {
        [$xpath] = $this->generateForCreditTransferFixture($meansCode, '');

        self::assertSame(self::SELLER_IBAN, $xpath->evaluate('string(' . self::PAYMENT_MEANS . '/ram:PayeePartyCreditorFinancialAccount/ram:IBANID)'));
        self::assertSame(0.0, $xpath->evaluate('count(' . self::PAYMENT_MEANS . '/ram:PayeeSpecifiedCreditorFinancialInstitution)'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function creditTransferPaymentMeansProvider(): iterable
    {
        yield 'credit transfer' => ['30'];
        yield 'SEPA credit transfer' => ['58'];
    }

    public function testSepaDirectDebitTransfersMandateDataButNoSellerBankAccount(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S3-EINV-001');
        $shopSettings['ls_shop_einvoicingSellerIban'] = self::SELLER_IBAN;
        $shopSettings['ls_shop_einvoicingSellerBic'] = self::SELLER_BIC;

        [$xpath, $xml] = $this->generate($orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, '2026102677');

        self::assertSame('59', $xpath->evaluate('string(' . self::PAYMENT_MEANS . '/ram:TypeCode)'));
        self::assertSame(
            (string) $orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY],
            $xpath->evaluate('string(' . self::PAYMENT_MEANS . '/ram:PayerPartyDebtorFinancialAccount/ram:IBANID)')
        );
        self::assertSame(
            (string) $orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY],
            $xpath->evaluate('string(//ram:SpecifiedTradePaymentTerms/ram:DirectDebitMandateID)')
        );
        self::assertNotSame('', $xpath->evaluate('string(//ram:ApplicableHeaderTradeSettlement/ram:CreditorReferenceID)'));
        $this->assertNoSellerBankAccount($xpath, $xml);
    }

    public function testSepaDirectDebitWithoutSellerIbanIsValid(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S3-EINV-001');
        unset($shopSettings['ls_shop_einvoicingSellerIban'], $shopSettings['ls_shop_einvoicingSellerBic']);

        [$xpath, $xml] = $this->generate($orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, '2026102677');

        self::assertSame('59', $xpath->evaluate('string(' . self::PAYMENT_MEANS . '/ram:TypeCode)'));
        $this->assertNoSellerBankAccount($xpath, $xml);
    }

    public function testOnlinePaymentDoesNotTransferAMaintainedSellerBankAccount(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S3-EINV-002');
        $shopSettings['ls_shop_einvoicingSellerIban'] = self::SELLER_IBAN;
        $shopSettings['ls_shop_einvoicingSellerBic'] = self::SELLER_BIC;

        [$xpath, $xml] = $this->generate($orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, '2026102678');

        self::assertSame('68', $xpath->evaluate('string(' . self::PAYMENT_MEANS . '/ram:TypeCode)'));
        self::assertSame(0.0, $xpath->evaluate('count(' . self::PAYMENT_MEANS . '/ram:PayerPartyDebtorFinancialAccount)'));
        $this->assertNoSellerBankAccount($xpath, $xml);
    }

    /**
     * @return array{0: DOMXPath, 1: string}
     */
    private function generateForCreditTransferFixture(string $meansCode, string $sellerBic): array
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = $meansCode;
        $paymentMethod[EInvoicingSnapshotFields::PAYMENT_METHOD_MEANS_CODE_FIELD] = $meansCode;
        $shopSettings['ls_shop_einvoicingSellerIban'] = self::SELLER_IBAN;
        $shopSettings['ls_shop_einvoicingSellerBic'] = $sellerBic;

        return $this->generate($orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, 'RE-2026-' . $meansCode);
    }

    /**
     * @param array<string, mixed>                    $orderData
     * @param array<string, mixed>                    $shopSettings
     * @param array<string, mixed>                    $paymentMethod
     * @param array<string, mixed>                    $shippingMethod
     * @param array<int|string, array<string, mixed>> $taxRates
     *
     * @return array{0: DOMXPath, 1: string}
     */
    private function generate(
        array $orderData,
        array $shopSettings,
        array $paymentMethod,
        array $shippingMethod,
        array $taxRates,
        string $invoiceNumber,
    ): array {
        $invoice = (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            $invoiceNumber,
            new DateTimeImmutable('2026-12-03')
        );

        $xml = (new ZugferdXmlGenerator())->generate($invoice);
        $document = new DOMDocument();
        $document->loadXML($xml);

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        return [$xpath, $xml];
    }

    private function assertNoSellerBankAccount(DOMXPath $xpath, string $xml): void
    {
        self::assertSame(0.0, $xpath->evaluate('count(' . self::PAYMENT_MEANS . '/ram:PayeePartyCreditorFinancialAccount)'));
        self::assertSame(0.0, $xpath->evaluate('count(' . self::PAYMENT_MEANS . '/ram:PayeeSpecifiedCreditorFinancialInstitution)'));
        self::assertStringNotContainsString(self::SELLER_IBAN, $xml);
        self::assertStringNotContainsString(self::SELLER_BIC, $xml);
    }
}
