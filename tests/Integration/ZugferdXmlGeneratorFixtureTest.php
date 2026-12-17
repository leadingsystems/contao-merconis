<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Model\EInvoicingFieldMapping;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use PHPUnit\Framework\TestCase;

final class ZugferdXmlGeneratorFixtureTest extends TestCase
{
    /**
     * Zuschläge auf Dokumentebene in der Reihenfolge von `SemanticInvoiceBuilder`.
     */
    private const CHARGE_REASONS_BY_ORDER_PREFIX = [
        'paymentMethod' => 'Zahlungsgebühr',
        'shippingMethod' => 'Versandkosten',
    ];

    /**
     * Das Referenz-XML entsteht über `merconis:einvoice:export <_meta.orderNr>
     * --evaluation` (Impl 0038): Rechnungsnummer (BT-1) ist die Bestellnummer
     * aus Ebene 2, das Rechnungsdatum (BT-2) stammt aus dem Referenz-XML.
     * Fälligkeitsdatum (BT-9, Spec 27, Abschnitt 6.2) und Lieferdatum (BT-72,
     * Abschnitt 6.8) werden aus diesem Datum berechnet.
     *
     * @dataProvider fixtureProvider
     *
     * @param list<string> $expectedTaxRates
     */
    public function testGeneratesCiiXmlForStageFixture(
        string $fixtureId,
        string $expectedGrandTotalAmount,
        int $expectedLineItemCount,
        array $expectedTaxRates,
        string $expectedPaymentMeansCode,
        string $expectedBuyerName = 'LS-Vorname LS-Nachname',
    ): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);
        $referenceXml = EInvoicingFixtureLoader::loadReferenceXml($fixtureId);
        $invoiceNumber = (string) $orderData['orderNr'];
        $invoiceDate = $this->referenceInvoiceDate($referenceXml);

        self::assertSame(
            '',
            trim((string) ($orderData['einvoicingDeliveryDate'] ?? '')),
            'BT-72 follows the invoice date only without a delivery date override.'
        );

        $invoice = (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            $invoiceNumber,
            $invoiceDate,
            $fieldMapping
        );

        $xml = (new ZugferdXmlGenerator())->generate($invoice);

        $document = new DOMDocument();
        $document->loadXML($xml);

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
        $xpath->registerNamespace('udt', 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100');

        $paymentTermsDays = (int) ($paymentMethod['einvoicingPaymentTermsDays'] ?? 0);

        self::assertSame(
            $invoiceDate->modify('+' . $paymentTermsDays . ' days')->format('Ymd'),
            $xpath->evaluate('string(//ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime/udt:DateTimeString)')
        );
        self::assertSame(
            $invoiceDate->format('Ymd'),
            $xpath->evaluate('string(//ram:ApplicableHeaderTradeDelivery/ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime/udt:DateTimeString)')
        );
        self::assertSame('urn:cen.eu:en16931:2017', $xpath->evaluate('string(/rsm:CrossIndustryInvoice/rsm:ExchangedDocumentContext/ram:GuidelineSpecifiedDocumentContextParameter/ram:ID)'));
        self::assertSame($invoiceNumber, $xpath->evaluate('string(/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:ID)'));
        self::assertSame('380', $xpath->evaluate('string(/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:TypeCode)'));
        self::assertSame('Merconis GmbH', $xpath->evaluate('string(/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:Name)'));
        self::assertSame($expectedBuyerName, $xpath->evaluate('string(/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:Name)'));
        self::assertSame($expectedPaymentMeansCode, $xpath->evaluate('string(//ram:SpecifiedTradeSettlementPaymentMeans/ram:TypeCode)'));
        self::assertSame($expectedGrandTotalAmount, $xpath->evaluate('string(//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:GrandTotalAmount)'));
        self::assertSame((float) $expectedLineItemCount, $xpath->evaluate('count(//ram:IncludedSupplyChainTradeLineItem)'));
        self::assertSame(
            array_fill(0, $expectedLineItemCount, 'H87'),
            $this->xpathAttributeValues(
                $xpath,
                '//ram:IncludedSupplyChainTradeLineItem/ram:SpecifiedLineTradeDelivery/ram:BilledQuantity/@unitCode'
            )
        );
        self::assertEqualsCanonicalizing(
            $expectedTaxRates,
            $this->xpathStrings($xpath, '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:RateApplicablePercent')
        );
        self::assertSame(
            $this->canonicalizeXml($referenceXml),
            $this->canonicalizeXml($xml)
        );
    }

    /**
     * Ebene 1 und Ebene 2 stammen aus derselben Bestellung; aus ihr ist das
     * Referenz-XML erzeugt (Impl 0038).
     *
     * @dataProvider fixtureProvider
     */
    public function testFixtureOrderNumberMatchesOrderSnapshotAndReferenceXml(string $fixtureId): void
    {
        [$orderData] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);
        $fixtureMeta = EInvoicingFixtureLoader::loadFixtureMeta($fixtureId);

        $document = new DOMDocument();
        $document->loadXML(EInvoicingFixtureLoader::loadReferenceXml($fixtureId));

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        self::assertIsString($fixtureMeta['orderNr'] ?? null);
        self::assertNotSame('', $fixtureMeta['orderNr']);
        self::assertSame($fixtureMeta['orderNr'], (string) $orderData['orderNr']);
        self::assertSame(
            $fixtureMeta['orderNr'],
            $xpath->evaluate('string(/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:ID)')
        );
    }

    /**
     * Gleicht das Referenz-XML gegen die Bestellung ab (Spec 27, Abschnitt 9.3;
     * Impl 0027, Impl 0028, Impl 0029).
     *
     * @dataProvider fixtureProvider
     */
    public function testReferenceXmlMatchesOrderSnapshot(string $fixtureId): void
    {
        [$orderData] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);

        $document = new DOMDocument();
        $document->loadXML(EInvoicingFixtureLoader::loadReferenceXml($fixtureId));

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
        $summationPath = '//ram:SpecifiedTradeSettlementHeaderMonetarySummation/';

        self::assertSame(0.0, $xpath->evaluate('count(//ram:GrossPriceProductTradePrice)'));
        self::assertSame(1.0, $xpath->evaluate('count(//ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime)'));

        $grandTotalInCents = $this->toCents($xpath->evaluate('string(' . $summationPath . 'ram:GrandTotalAmount)'));
        $duePayableInCents = $this->toCents($xpath->evaluate('string(' . $summationPath . 'ram:DuePayableAmount)'));
        $roundingInCents = $this->toCents($xpath->evaluate('string(' . $summationPath . 'ram:RoundingAmount)'));

        self::assertSame($this->toCents((string) $orderData['invoicedAmount']), $duePayableInCents);
        self::assertSame($duePayableInCents - $grandTotalInCents, $roundingInCents);

        $expectedTaxInCentsByGroup = $this->expectedOrderTaxInCentsByGroup($orderData);
        $actualTaxInCentsByGroup = [];

        foreach ($xpath->query('//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax') ?: [] as $taxNode) {
            $groupKey = $xpath->evaluate('string(ram:CategoryCode)', $taxNode)
                . '|' . $this->toCents($xpath->evaluate('string(ram:RateApplicablePercent)', $taxNode));
            $actualTaxInCentsByGroup[$groupKey] = $this->toCents($xpath->evaluate('string(ram:CalculatedAmount)', $taxNode));
        }

        ksort($expectedTaxInCentsByGroup);
        ksort($actualTaxInCentsByGroup);
        self::assertSame($expectedTaxInCentsByGroup, $actualTaxInCentsByGroup);

        $customerNumber = trim((string) ($orderData['customerNr'] ?? ''));
        $buyerIdentifiers = $this->xpathStrings($xpath, '//ram:BuyerTradeParty/ram:ID');

        self::assertSame(
            $customerNumber === '' || $customerNumber === '0' ? [] : [$customerNumber],
            $buyerIdentifiers
        );
    }

    /**
     * Preisarten-Fixtures: Der Modus folgt der Preisart der Bestellung und dem
     * Befreiungsstatus, nicht dem Preiseingabetyp (Spec 27, Abschnitte 9 und
     * 12.92 bis 12.94; Impl 0027). Im Bruttomodus ist BT-146 = BT-131 / Menge
     * (Abschnitt 9.2). Geprüft werden alle Positionen, alle Einträge von
     * `*_amountTaxedWith` und alle Zuschläge (BG-21), nicht nur der erste
     * (Impl 0053).
     *
     * @dataProvider priceTypeFixtureProvider
     */
    public function testReferenceXmlFollowsPriceTypeOfOrder(
        string $fixtureId,
        string $expectedInputPriceType,
        string $expectedOutputPriceType,
        string $expectedVatExemptionStatus,
        bool $expectGrossMode,
        string $expectedRoundingAmount,
        string $expectedCategoryCode,
    ): void {
        [$orderData] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);

        self::assertSame($expectedInputPriceType, $orderData['inputPriceType']);
        self::assertSame($expectedOutputPriceType, $orderData['userOutputPriceType']);
        self::assertSame($expectedVatExemptionStatus, $orderData['einvoicingVatExemptionStatus']);

        $document = new DOMDocument();
        $document->loadXML(EInvoicingFixtureLoader::loadReferenceXml($fixtureId));

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        self::assertSame(
            $expectedRoundingAmount,
            $xpath->evaluate('string(//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:RoundingAmount)')
        );

        $lineItemNodes = $xpath->query('//ram:IncludedSupplyChainTradeLineItem');
        $orderItems = array_values($orderData['items']);

        self::assertCount(count($orderItems), $lineItemNodes);

        foreach ($orderItems as $index => $orderItem) {
            $lineItemNode = $lineItemNodes->item($index);
            $divisor = $expectGrossMode ? 1 + ((float) $orderItem['taxPercentage']) / 100 : 1;
            $lineNetAmount = round(((float) $orderItem['priceCumulative']) / $divisor, 2);
            $unitNetAmount = $expectGrossMode
                ? round($lineNetAmount / (float) $orderItem['quantity'], 4)
                : round((float) $orderItem['price'], 4);

            self::assertSame(
                number_format($unitNetAmount, 4, '.', ''),
                $xpath->evaluate('string(.//ram:NetPriceProductTradePrice/ram:ChargeAmount)', $lineItemNode)
            );
            self::assertSame(
                number_format($lineNetAmount, 2, '.', ''),
                $xpath->evaluate('string(.//ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount)', $lineItemNode)
            );
            self::assertSame($expectedCategoryCode, $xpath->evaluate('string(.//ram:ApplicableTradeTax/ram:CategoryCode)', $lineItemNode));
        }

        foreach (array_keys(self::CHARGE_REASONS_BY_ORDER_PREFIX) as $chargePrefix) {
            self::assertSame(
                $this->toCents((string) $orderData[$chargePrefix . '_amount']),
                $this->sumTaxedWithEntriesInCents($orderData[$chargePrefix . '_amountTaxedWith']),
                $chargePrefix . '_amountTaxedWith must cover ' . $chargePrefix . '_amount completely.'
            );
        }

        $expectedDocumentCharges = $this->expectedDocumentCharges($orderData, $expectGrossMode, $expectedCategoryCode);

        self::assertSame(
            (float) count($expectedDocumentCharges),
            $xpath->evaluate('count(//ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeAllowanceCharge)')
        );
        self::assertSame($expectedDocumentCharges, $this->documentChargesOfXml($xpath));
    }

    /**
     * Gegenprobe zu `testReferenceXmlFollowsPriceTypeOfOrder` (KR-010 (b) aus
     * Acceptance 001 von Run 009): Der Abgleich der Zuschläge erkennt eine
     * Abweichung außerhalb des ersten Eintrags von `*_amountTaxedWith` und
     * außerhalb des ersten Zuschlags (BG-21).
     */
    public function testDocumentChargeComparisonDetectsDeviationBeyondFirstEntry(): void
    {
        [$orderData] = EInvoicingFixtureLoader::loadFixtureInput('S6-EINV-001');

        $document = new DOMDocument();
        $document->loadXML(EInvoicingFixtureLoader::loadReferenceXml('S6-EINV-001'));

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        $chargeNodes = $xpath->query('//ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeAllowanceCharge');

        self::assertCount(1, $chargeNodes);

        // Zahlungsgebühr ergänzen: Bestellung und XML führen danach zwei Zuschläge.
        $orderData['paymentMethod_amount'] = '2.0000';
        $orderData['paymentMethod_amountTaxedWith'] = ['2' => ['taxRate' => '19', 'amountTaxedHerewith' => 2]];

        $shippingChargeNode = $chargeNodes->item(0);
        $paymentChargeNode = $shippingChargeNode->cloneNode(true);
        $xpath->query('ram:ActualAmount', $paymentChargeNode)->item(0)->nodeValue = '2.00';
        $xpath->query('ram:Reason', $paymentChargeNode)->item(0)->nodeValue = 'Zahlungsgebühr';
        $xpath->query('ram:CategoryTradeTax/ram:RateApplicablePercent', $paymentChargeNode)->item(0)->nodeValue = '19.00';
        $shippingChargeNode->parentNode->insertBefore($paymentChargeNode, $shippingChargeNode);

        $expectedDocumentCharges = $this->expectedDocumentCharges($orderData, false, 'S');

        self::assertCount(2, $expectedDocumentCharges);
        self::assertSame($expectedDocumentCharges, $this->documentChargesOfXml($xpath));

        // Zweiter Zuschlag im XML abweichend, erster unverändert.
        $xpath->query('ram:ActualAmount', $shippingChargeNode)->item(0)->nodeValue = '5.52';
        $actualDocumentCharges = $this->documentChargesOfXml($xpath);

        self::assertSame($expectedDocumentCharges[0], $actualDocumentCharges[0]);
        self::assertNotSame($expectedDocumentCharges[1], $actualDocumentCharges[1]);
        self::assertNotSame($expectedDocumentCharges, $actualDocumentCharges);

        // Zweiter Eintrag von `shippingMethod_amountTaxedWith`, den das XML nicht führt.
        $xpath->query('ram:ActualAmount', $shippingChargeNode)->item(0)->nodeValue = '5.51';
        $orderData['shippingMethod_amountTaxedWith'] = [
            '3' => ['taxRate' => '7', 'amountTaxedHerewith' => 5.51],
            '2' => ['taxRate' => '19', 'amountTaxedHerewith' => 1],
        ];
        $expectedDocumentCharges = $this->expectedDocumentCharges($orderData, false, 'S');
        $actualDocumentCharges = $this->documentChargesOfXml($xpath);

        self::assertCount(3, $expectedDocumentCharges);
        self::assertSame(array_slice($expectedDocumentCharges, 0, 2), $actualDocumentCharges);
        self::assertNotSame($expectedDocumentCharges, $actualDocumentCharges);
        self::assertNotSame(
            $this->toCents((string) $orderData['shippingMethod_amount']),
            $this->sumTaxedWithEntriesInCents($orderData['shippingMethod_amountTaxedWith'])
        );
    }

    /**
     * Negatives Fixture zu Fall #23: Der Abgleich mit der Bestellung bricht vor
     * der XML-Erzeugung ab (Spec 27, Abschnitte 3.7 und 12.96; Impl 0027). Der
     * Gutschein mindert den Rechnungsbetrag der Bestellung, nicht die
     * Positionen; die unabhängige Summenprüfung meldet deshalb zusätzlich die
     * Abweichung in Höhe des Gutscheinwerts.
     */
    public function testCouponFixtureIsRejectedBeforeXmlGeneration(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S6-EINV-005');

        self::assertCount(1, $orderData['couponsUsed']);
        self::assertSame('-10.0000', $orderData['couponsTotalValue']);
        self::assertSame('11.3000', $orderData['invoicedAmount']);

        $xml = null;

        try {
            $invoice = (new SemanticInvoiceBuilder())->build(
                $orderData,
                $shopSettings,
                $paymentMethod,
                $shippingMethod,
                $taxRates,
                'RE-2026-0605',
                new DateTimeImmutable('2026-12-02'),
                $fieldMapping
            );
            $xml = (new ZugferdXmlGenerator())->generate($invoice);
        } catch (InvoiceValidationException $validationException) {
            self::assertSame(
                [
                    [EInvoicingErrorCode::UNSUPPORTED_COUPON, []],
                    [EInvoicingErrorCode::TOTALS_MISMATCH, ['invoicedAmount' => '11.30', 'roundingAmount' => '-10.00']],
                ],
                array_map(
                    static fn (EInvoicingFailureReason $failureReason): array => [$failureReason->code, $failureReason->parameters],
                    $validationException->failureReasons
                )
            );
            self::assertStringEndsWith('/SemanticInvoiceBuilder.php', $validationException->getFile());
        }

        self::assertNull($xml);
    }

    /**
     * Fall #22: Das abweichende Checkout-Formular ergibt die Käuferdaten nur über
     * das Mapping des Fixtures (Spec 27, Abschnitte 6.10 und 12.95; Impl 0028).
     * Die Lieferadresse (BG-13) stammt aus den Feldern der abweichenden
     * Lieferadresse, BT-76 aus deren Adresszusatz (Abschnitt 6.7).
     */
    public function testDeviantCheckoutFormFixtureMapsBuyerData(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S6-EINV-004');
        $personalData = $orderData['customerData']['personalData'];

        self::assertArrayNotHasKey('street', $personalData);
        self::assertSame(['LS-Strasse', '123', 'KOM-2026-0815'], [$personalData['strasse'], $personalData['hausnummer'], $personalData['kommission']]);
        self::assertSame(['LS-Adresszusatz', 'LS-Adresszusatz-Versand'], [$personalData['adresszusatz'], $personalData['adresszusatz_alternative']]);
        self::assertSame(['strasse', 'hausnummer'], $fieldMapping->formFields('street'));
        self::assertSame(['kommission'], $fieldMapping->formFields('buyerReference'));
        self::assertSame(['adresszusatz'], $fieldMapping->formFields('addressLine2'));
        self::assertSame(['adresszusatz_alternative'], $fieldMapping->formFields('addressLine2_alternative'));

        $invoice = (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0604',
            new DateTimeImmutable('2026-12-02'),
            $fieldMapping
        );

        $document = new DOMDocument();
        $document->loadXML((new ZugferdXmlGenerator())->generate($invoice));

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
        $agreementPath = '//ram:ApplicableHeaderTradeAgreement/';
        $buyerPath = $agreementPath . 'ram:BuyerTradeParty/';
        $shipToPath = '//ram:ApplicableHeaderTradeDelivery/ram:ShipToTradeParty/';

        self::assertSame('LS-Strasse 123', $xpath->evaluate('string(' . $buyerPath . 'ram:PostalTradeAddress/ram:LineOne)'));
        self::assertSame('LS-Adresszusatz', $xpath->evaluate('string(' . $buyerPath . 'ram:PostalTradeAddress/ram:LineTwo)'));
        self::assertSame('KOM-2026-0815', $xpath->evaluate('string(' . $agreementPath . 'ram:BuyerReference)'));
        self::assertSame('LS-Firma GmbH', $xpath->evaluate('string(' . $buyerPath . 'ram:Name)'));
        self::assertSame('LS-Vorname LS-Nachname', $xpath->evaluate('string(' . $buyerPath . 'ram:DefinedTradeContact/ram:PersonName)'));
        self::assertSame('+49 711 123456', $xpath->evaluate('string(' . $buyerPath . 'ram:DefinedTradeContact/ram:TelephoneUniversalCommunication/ram:CompleteNumber)'));
        self::assertSame('4', $xpath->evaluate('string(' . $buyerPath . 'ram:ID)'));
        self::assertSame(
            [
                'LS-Vorname-Versand LS-Nachname-Versand',
                'LS-Lagerstrasse 7',
                'LS-Adresszusatz-Versand',
                'LS-Lagerstadt',
                '54321',
                'DE',
            ],
            [
                $xpath->evaluate('string(' . $shipToPath . 'ram:Name)'),
                $xpath->evaluate('string(' . $shipToPath . 'ram:PostalTradeAddress/ram:LineOne)'),
                $xpath->evaluate('string(' . $shipToPath . 'ram:PostalTradeAddress/ram:LineTwo)'),
                $xpath->evaluate('string(' . $shipToPath . 'ram:PostalTradeAddress/ram:CityName)'),
                $xpath->evaluate('string(' . $shipToPath . 'ram:PostalTradeAddress/ram:PostcodeCode)'),
                $xpath->evaluate('string(' . $shipToPath . 'ram:PostalTradeAddress/ram:CountryID)'),
            ]
        );

        try {
            (new SemanticInvoiceBuilder())->build(
                $orderData,
                $shopSettings,
                $paymentMethod,
                $shippingMethod,
                $taxRates,
                'RE-2026-0604',
                new DateTimeImmutable('2026-12-02'),
                EInvoicingFieldMapping::standard()
            );
            self::fail('The standard mapping must not find the street of the deviant checkout form.');
        } catch (InvoiceValidationException $validationException) {
            self::assertSame(
                [EInvoicingErrorCode::MISSING_BT_50],
                array_map(
                    static fn (EInvoicingFailureReason $failureReason): EInvoicingErrorCode => $failureReason->code,
                    $validationException->failureReasons
                )
            );
        }
    }

    public function testGeneratesShipToAddressForDeviantShippingAddress(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S4-EINV-002');

        $invoice = (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0402',
            new DateTimeImmutable('2026-10-14')
        );

        $xml = (new ZugferdXmlGenerator())->generate($invoice);
        $document = new DOMDocument();
        $document->loadXML($xml);

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        self::assertSame(
            'DE',
            $xpath->evaluate(
                'string(/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeDelivery/ram:ShipToTradeParty/ram:PostalTradeAddress/ram:CountryID)'
            )
        );
    }

    public function testGeneratesSeparateSevenPercentTaxSummaryForMinimumDynamicShippingRate(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S2-EINV-010');

        $invoice = (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0210',
            new DateTimeImmutable('2026-10-08')
        );

        $xml = (new ZugferdXmlGenerator())->generate($invoice);
        $document = new DOMDocument();
        $document->loadXML($xml);

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        self::assertSame(
            '7.00',
            $xpath->evaluate(
                'string(//ram:SpecifiedTradeAllowanceCharge/ram:CategoryTradeTax/ram:RateApplicablePercent)'
            )
        );
        self::assertSame(
            '15.90',
            $xpath->evaluate(
                'string(//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax[ram:RateApplicablePercent="7.00"]/ram:BasisAmount)'
            )
        );
        self::assertSame(
            '10.00',
            $xpath->evaluate(
                'string(//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax[ram:RateApplicablePercent="19.00"]/ram:BasisAmount)'
            )
        );
        self::assertSame(
            '3.01',
            $xpath->evaluate('string(//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:TaxTotalAmount)')
        );
    }

    public function testGeneratesDeliveryDateAndExemptionReasonForIntraCommunitySupply(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S4-EINV-001');

        $invoice = (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0401',
            new DateTimeImmutable('2026-10-14')
        );

        $xml = (new ZugferdXmlGenerator())->generate($invoice);
        $document = new DOMDocument();
        $document->loadXML($xml);

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
        $xpath->registerNamespace('udt', 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100');

        self::assertSame(
            '20261014',
            $xpath->evaluate(
                'string(/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeDelivery/ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime/udt:DateTimeString)'
            )
        );
        self::assertSame(
            'Intra-community supply',
            $xpath->evaluate(
                'string(/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:ExemptionReason)'
            )
        );
    }

    public function testGeneratesSepaDirectDebitPaymentMeansWithMandateData(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = '59';
        $orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = 'MANDATE-2026-0001';
        $orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = 'DE44500105175407324931';
        $paymentMethod[EInvoicingSnapshotFields::PAYMENT_METHOD_MEANS_CODE_FIELD] = '59';
        $shopSettings[EInvoicingSnapshotFields::SHOP_SETTINGS_CREDITOR_ID_FIELD] = 'DE98ZZZ09999999999';
        $shopSettings['ls_shop_einvoicingSellerIban'] = 'DE89370400440532013000';
        $shopSettings['ls_shop_einvoicingSellerBic'] = 'COBADEFFXXX';

        $invoice = (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0059',
            new DateTimeImmutable('2026-10-08')
        );

        $xml = (new ZugferdXmlGenerator())->generate($invoice);
        $document = new DOMDocument();
        $document->loadXML($xml);

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        self::assertSame('59', $xpath->evaluate('string(//ram:SpecifiedTradeSettlementPaymentMeans/ram:TypeCode)'));
        self::assertSame('DE98ZZZ09999999999', $xpath->evaluate('string(//ram:ApplicableHeaderTradeSettlement/ram:CreditorReferenceID)'));
        self::assertSame('DE44500105175407324931', $xpath->evaluate('string(//ram:SpecifiedTradeSettlementPaymentMeans/ram:PayerPartyDebtorFinancialAccount/ram:IBANID)'));
        self::assertSame(0.0, $xpath->evaluate('count(//ram:SpecifiedTradeSettlementPaymentMeans/ram:PayeePartyCreditorFinancialAccount)'));
        self::assertSame(0.0, $xpath->evaluate('count(//ram:SpecifiedTradeSettlementPaymentMeans/ram:PayeeSpecifiedCreditorFinancialInstitution)'));
        self::assertStringNotContainsString('DE89370400440532013000', $xml);
        self::assertStringNotContainsString('COBADEFFXXX', $xml);
        self::assertSame('MANDATE-2026-0001', $xpath->evaluate('string(//ram:SpecifiedTradePaymentTerms/ram:DirectDebitMandateID)'));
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

    /**
     * @return list<string>
     */
    private function xpathAttributeValues(DOMXPath $xpath, string $expression): array
    {
        $values = [];

        foreach ($xpath->query($expression) ?: [] as $node) {
            $values[] = trim($node->textContent);
        }

        return $values;
    }

    /**
     * Steuer der Bestellung je Gruppe (Kategorie, Satz): Summe der `tax`-Einträge
     * aller Steuerklassen, deren Positionen oder Zuschläge in die Gruppe fallen.
     *
     * @param array<string, mixed> $orderData
     *
     * @return array<string, int>
     */
    private function expectedOrderTaxInCentsByGroup(array $orderData): array
    {
        $groupKeyByTaxClassId = [];

        foreach ($orderData['items'] as $item) {
            $groupKeyByTaxClassId[(string) $item['taxClass']] = $item['extendedInfo']['einvoicingTaxCategory']
                . '|' . $this->toCents((string) $item['taxPercentage']);
        }

        foreach (['shippingMethod', 'paymentMethod'] as $chargePrefix) {
            if ($this->toCents((string) ($orderData[$chargePrefix . '_amount'] ?? '0')) <= 0) {
                continue;
            }

            foreach ($orderData[$chargePrefix . '_amountTaxedWith'] as $taxClassId => $taxedWith) {
                $groupKeyByTaxClassId[(string) $taxClassId] = $orderData[$chargePrefix . '_einvoicingTaxCategory']
                    . '|' . $this->toCents((string) $taxedWith['taxRate']);
            }
        }

        $taxInCentsByGroup = [];

        foreach ($groupKeyByTaxClassId as $taxClassId => $groupKey) {
            $taxInCentsByGroup[$groupKey] = ($taxInCentsByGroup[$groupKey] ?? 0)
                + $this->toCents((string) ($orderData['tax'][$taxClassId]['taxAmount'] ?? '0'));
        }

        return $taxInCentsByGroup;
    }

    /**
     * Zuschläge (BG-21), die die Bestellung erwarten lässt: je Eintrag von
     * `paymentMethod_amountTaxedWith` und `shippingMethod_amountTaxedWith` mit
     * Betrag > 0 ein Zuschlag. Im Bruttomodus ist der Betrag netto (Spec 27,
     * Abschnitt 9.2).
     *
     * @param array<string, mixed> $orderData
     *
     * @return list<array{reason: string, chargeIndicator: string, amount: string, categoryCode: string, rate: string}>
     */
    private function expectedDocumentCharges(array $orderData, bool $expectGrossMode, string $expectedCategoryCode): array
    {
        $expectedDocumentCharges = [];

        foreach (self::CHARGE_REASONS_BY_ORDER_PREFIX as $chargePrefix => $chargeReason) {
            foreach ($orderData[$chargePrefix . '_amountTaxedWith'] as $taxedWith) {
                $taxedAmount = (float) $taxedWith['amountTaxedHerewith'];

                if ($this->toCents((string) $taxedAmount) <= 0) {
                    continue;
                }

                $taxRate = (float) $taxedWith['taxRate'];
                $divisor = $expectGrossMode ? 1 + $taxRate / 100 : 1;

                $expectedDocumentCharges[] = [
                    'reason' => $chargeReason,
                    'chargeIndicator' => 'true',
                    'amount' => number_format(round($taxedAmount / $divisor, 2), 2, '.', ''),
                    'categoryCode' => $expectedCategoryCode,
                    'rate' => number_format($taxRate, 2, '.', ''),
                ];
            }
        }

        return $expectedDocumentCharges;
    }

    /**
     * Alle Zuschläge auf Dokumentebene (BG-21) in der Reihenfolge des XML.
     *
     * @return list<array{reason: string, chargeIndicator: string, amount: string, categoryCode: string, rate: string}>
     */
    private function documentChargesOfXml(DOMXPath $xpath): array
    {
        $documentCharges = [];

        foreach ($xpath->query('//ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeAllowanceCharge') ?: [] as $chargeNode) {
            $documentCharges[] = [
                'reason' => $xpath->evaluate('string(ram:Reason)', $chargeNode),
                'chargeIndicator' => trim($xpath->evaluate('string(ram:ChargeIndicator/*)', $chargeNode)),
                'amount' => $xpath->evaluate('string(ram:ActualAmount)', $chargeNode),
                'categoryCode' => $xpath->evaluate('string(ram:CategoryTradeTax/ram:CategoryCode)', $chargeNode),
                'rate' => $xpath->evaluate('string(ram:CategoryTradeTax/ram:RateApplicablePercent)', $chargeNode),
            ];
        }

        return $documentCharges;
    }

    /**
     * @param array<string, array<string, mixed>> $taxedWithEntries
     */
    private function sumTaxedWithEntriesInCents(array $taxedWithEntries): int
    {
        $sumInCents = 0;

        foreach ($taxedWithEntries as $taxedWith) {
            $sumInCents += $this->toCents((string) $taxedWith['amountTaxedHerewith']);
        }

        return $sumInCents;
    }

    private function toCents(string $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    /**
     * Rechnungsdatum (BT-2) des Referenz-XML, Format 102 (`JJJJMMTT`).
     */
    private function referenceInvoiceDate(string $referenceXml): DateTimeImmutable
    {
        $document = new DOMDocument();
        $document->loadXML($referenceXml);

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
        $xpath->registerNamespace('udt', 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100');

        $issueDatePath = '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:IssueDateTime/udt:DateTimeString';

        self::assertSame('102', $xpath->evaluate('string(' . $issueDatePath . '/@format)'));

        $issueDateValue = $xpath->evaluate('string(' . $issueDatePath . ')');
        $invoiceDate = DateTimeImmutable::createFromFormat('!Ymd', $issueDateValue);

        self::assertInstanceOf(DateTimeImmutable::class, $invoiceDate);
        self::assertSame($issueDateValue, $invoiceDate->format('Ymd'));

        return $invoiceDate;
    }

    private function canonicalizeXml(string $xml): string
    {
        $document = new DOMDocument();
        $document->preserveWhiteSpace = false;
        $document->loadXML($xml);

        return (string) $document->C14N();
    }

    /**
     * Fixtures mit Referenz-XML; Rechnungsnummer und Rechnungsdatum stehen
     * nicht im Provider (Impl 0038).
     *
     * @return iterable<string, array{0: string, 1: string, 2: int, 3: list<string>, 4: string, 5?: string}>
     */
    public static function fixtureProvider(): iterable
    {
        yield 'fixture-001' => ['S1-EINV-001', '11.90', 1, ['19.00'], '58'];
        yield 'fixture-002' => ['S1-EINV-002', '132.09', 3, ['19.00'], '58'];
        yield 'fixture-003' => ['S1-EINV-003', '22.60', 2, ['19.00', '7.00'], '58'];
        yield 'fixture-004' => ['S2-EINV-006', '18.92', 1, ['19.00'], '58'];
        yield 'fixture-005' => ['S2-EINV-010', '28.91', 2, ['19.00', '7.00'], '58'];
        yield 'fixture-006' => ['S3-EINV-001', '11.90', 1, ['19.00'], '59'];
        yield 'fixture-007' => ['S3-EINV-002', '11.90', 1, ['19.00'], '68'];
        yield 'fixture-008' => ['S4-EINV-001', '10.00', 1, ['0.00'], '58'];
        yield 'fixture-009' => ['S4-EINV-002', '11.90', 1, ['19.00'], '58'];
        yield 'fixture-010' => ['S4-EINV-003', '10.00', 1, ['0.00'], '58'];
        yield 'fixture-011' => ['S4-EINV-004', '10.00', 1, ['0.00'], '58'];
        yield 'fixture-012' => ['S4-EINV-006', '10.00', 1, ['0.00'], '58'];
        yield 'fixture-013' => ['S6-EINV-001', '45.82', 3, ['19.00', '7.00'], '58'];
        yield 'fixture-014' => ['S6-EINV-002', '45.83', 3, ['19.00', '7.00'], '58'];
        yield 'fixture-015' => ['S6-EINV-003', '18.01', 2, ['0.00'], '58'];
        yield 'fixture-016' => ['S6-EINV-004', '11.90', 1, ['19.00'], '58', 'LS-Firma GmbH'];
        yield 'fixture-017' => ['S3-EINV-003', '11.90', 1, ['19.00'], '30'];
        yield 'fixture-018' => ['S3-EINV-004', '11.90', 1, ['19.00'], '42'];
        yield 'fixture-019' => ['S3-EINV-005', '11.90', 1, ['19.00'], '57'];
        yield 'fixture-020' => ['S4-EINV-007', '10.00', 1, ['0.00'], '58', 'LS-Firma GmbH'];
    }

    /**
     * @return iterable<string, array{string, string, string, string, bool, string, string}>
     */
    public static function priceTypeFixtureProvider(): iterable
    {
        yield 'case-19-input-gross-output-net' => ['S6-EINV-001', 'gross', 'net', 'not_exempt_eu', false, '0.00', 'S'];
        yield 'case-20-output-gross' => ['S6-EINV-002', 'gross', 'gross', 'not_exempt_eu', true, '0.02', 'S'];
        yield 'case-21-output-gross-exempt' => ['S6-EINV-003', 'gross', 'gross', 'exempt_eu', false, '0.00', 'K'];
    }
}
