<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use PHPUnit\Framework\TestCase;

/**
 * CII-Ausgabe der Beträge aus der Bestellung (Spec 27, Abschnitt 9.3):
 * kein Bruttopreis (BT-148), kein bereits gezahlter Betrag (BT-113),
 * Rundungsbetrag (BT-114) nur im Zahlbetrag.
 */
final class ZugferdXmlGeneratorOrderAmountsTest extends TestCase
{
    private const SUMMATION_PATH = '//ram:SpecifiedTradeSettlementHeaderMonetarySummation';

    public function testGrossModeWritesRoundingAmountOnlyIntoThePayableAmount(): void
    {
        $xpath = $this->generateXpath($this->grossOrderInput());

        self::assertSame('35.35', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:TaxBasisTotalAmount)'));
        self::assertSame('5.50', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:TaxTotalAmount)'));
        self::assertSame('0.01', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:RoundingAmount)'));
        self::assertSame('40.85', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:GrandTotalAmount)'));
        self::assertSame('40.86', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:DuePayableAmount)'));
        self::assertSame(0.0, $xpath->evaluate('count(' . self::SUMMATION_PATH . '/ram:TotalPrepaidAmount)'));
    }

    public function testGrossModeWritesNetPriceWithFourDecimalsAndNoGrossPrice(): void
    {
        $xpath = $this->generateXpath($this->grossOrderInput());

        self::assertSame(0.0, $xpath->evaluate('count(//ram:GrossPriceProductTradePrice)'));
        self::assertSame(
            ['8.3933', '4.6600'],
            $this->xpathStrings($xpath, '//ram:NetPriceProductTradePrice/ram:ChargeAmount')
        );
        self::assertSame(
            ['25.18', '4.66'],
            $this->xpathStrings($xpath, '//ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount')
        );
        self::assertSame('5.51', $xpath->evaluate('string(//ram:SpecifiedTradeAllowanceCharge/ram:ActualAmount)'));
    }

    public function testNetModeWritesNoGrossPriceAndNoPrepaidAmount(): void
    {
        $xpath = $this->generateXpath(EInvoicingFixtureLoader::loadFixtureInput('S2-EINV-010'));

        self::assertSame(0.0, $xpath->evaluate('count(//ram:GrossPriceProductTradePrice)'));
        self::assertSame(0.0, $xpath->evaluate('count(' . self::SUMMATION_PATH . '/ram:TotalPrepaidAmount)'));
        self::assertSame('0.00', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:RoundingAmount)'));
        self::assertSame('28.91', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:GrandTotalAmount)'));
        self::assertSame('28.91', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:DuePayableAmount)'));
    }

    /**
     * Einzelpreise mit vier Nachkommastellen auch im Nettomodus (Impl 0033).
     */
    public function testNetModeWritesNetPriceWithFourDecimals(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S2-EINV-010');
        $firstItemKey = array_key_first($fixtureInput[0]['items']);
        $fixtureInput[0]['items'][$firstItemKey]['price'] = '8.3950';
        $fixtureInput[0]['items'][$firstItemKey]['quantity'] = '10.0000';
        $fixtureInput[0]['items'][$firstItemKey]['priceCumulative'] = '83.9500';
        $fixtureInput[0]['tax']['2']['taxAmount'] = 15.95;
        $fixtureInput[0]['invoicedAmount'] = '116.9100';

        $xpath = $this->generateXpath($fixtureInput);

        self::assertSame(
            ['8.3950', '10.0000'],
            $this->xpathStrings($xpath, '//ram:NetPriceProductTradePrice/ram:ChargeAmount')
        );
        self::assertSame(
            ['83.95', '10.00'],
            $this->xpathStrings($xpath, '//ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount')
        );
    }

    /**
     * BT-129 in der gespeicherten Genauigkeit ohne Rundung (Spec 27,
     * Abschnitt 9.3; Impl 0043, "Menge BT-129"): 1,125 ergibt `1.1250`,
     * BT-146 und BT-131 bleiben unverändert.
     */
    public function testBilledQuantityWithThreeDecimalsIsWrittenWithFourDecimalsWithoutRounding(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $firstItemKey = array_key_first($fixtureInput[0]['items']);
        $fixtureInput[0]['items'][$firstItemKey]['quantity'] = '1.1250';
        $fixtureInput[0]['items'][$firstItemKey]['priceCumulative'] = '11.2500';
        $fixtureInput[0]['tax']['2']['taxAmount'] = 2.14;
        $fixtureInput[0]['invoicedAmount'] = '13.3900';

        $xpath = $this->generateXpath($fixtureInput);

        self::assertSame(['1.1250'], $this->xpathStrings($xpath, '//ram:SpecifiedLineTradeDelivery/ram:BilledQuantity'));
        self::assertSame(['10.0000'], $this->xpathStrings($xpath, '//ram:NetPriceProductTradePrice/ram:ChargeAmount'));
        self::assertSame(['11.25'], $this->xpathStrings($xpath, '//ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount'));
        self::assertSame('13.39', $xpath->evaluate('string(' . self::SUMMATION_PATH . '/ram:DuePayableAmount)'));
    }

    public function testWholeBilledQuantityIsWrittenWithFourDecimals(): void
    {
        $netXpath = $this->generateXpath(EInvoicingFixtureLoader::loadFixtureInput('S2-EINV-010'));
        $grossXpath = $this->generateXpath($this->grossOrderInput());

        self::assertSame(['1.0000', '1.0000'], $this->xpathStrings($netXpath, '//ram:SpecifiedLineTradeDelivery/ram:BilledQuantity'));
        self::assertSame(['3.0000', '1.0000'], $this->xpathStrings($grossXpath, '//ram:SpecifiedLineTradeDelivery/ram:BilledQuantity'));
        self::assertSame(['H87', 'H87'], $this->xpathStrings($netXpath, '//ram:SpecifiedLineTradeDelivery/ram:BilledQuantity/@unitCode'));
    }

    /**
     * @param array<int, mixed> $fixtureInput
     */
    private function generateXpath(array $fixtureInput): DOMXPath
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = $fixtureInput;

        $invoice = (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0904',
            new DateTimeImmutable('2026-12-02')
        );

        $document = new DOMDocument();
        $document->loadXML((new ZugferdXmlGenerator())->generate($invoice));

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        return $xpath;
    }

    /**
     * Bruttomodus auf Basis von S2-EINV-010 wie in
     * `SemanticInvoiceBuilderOrderAmountsTest`.
     *
     * @return array<int, mixed>
     */
    private function grossOrderInput(): array
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S2-EINV-010');
        [$firstItemKey, $secondItemKey] = array_keys($fixtureInput[0]['items']);

        $fixtureInput[0]['userOutputPriceType'] = 'gross';
        $fixtureInput[0]['items'][$firstItemKey]['price'] = '9.9900';
        $fixtureInput[0]['items'][$firstItemKey]['quantity'] = '3.0000';
        $fixtureInput[0]['items'][$firstItemKey]['priceCumulative'] = '29.9700';
        $fixtureInput[0]['items'][$secondItemKey]['price'] = '4.9900';
        $fixtureInput[0]['items'][$secondItemKey]['priceCumulative'] = '4.9900';
        $fixtureInput[0]['tax'] = [
            '2' => ['taxRate' => '19', 'taxAmount' => 4.79],
            '3' => ['taxRate' => '7', 'taxAmount' => 0.71],
        ];
        $fixtureInput[0]['invoicedAmount'] = '40.8600';

        return $fixtureInput;
    }

    /**
     * @return list<string>
     */
    private function xpathStrings(DOMXPath $xpath, string $expression): array
    {
        $values = [];

        foreach ($xpath->query($expression) ?: [] as $node) {
            $values[] = trim($node->textContent);
        }

        return $values;
    }
}
