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
use LeadingSystems\MerconisBundle\EInvoicing\Model\EInvoicingFieldMapping;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingTestServices;
use PHPUnit\Framework\TestCase;

final class ZugferdXmlGeneratorFixtureTest extends TestCase
{
    use EInvoicingTestServices;

    /**
     * @dataProvider fixtureProvider
     *
     * @param list<string> $expectedTaxRates
     */
    public function testGeneratesCiiXmlForStageFixture(
        string $fixtureId,
        string $invoiceNumber,
        string $expectedGrandTotalAmount,
        int $expectedLineItemCount,
        array $expectedTaxRates,
        string $expectedPaymentMeansCode,
        string $invoiceDate,
        string $expectedBuyerName = 'LS-Vorname LS-Nachname',
    ): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            $invoiceNumber,
            new DateTimeImmutable($invoiceDate),
            $fieldMapping
        );

        $xml = (new ZugferdXmlGenerator())->generate($invoice);

        $document = new DOMDocument();
        $document->loadXML($xml);

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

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
            [(string) $orderData['orderNr']],
            $this->xpathStrings($xpath, '//ram:ApplicableHeaderTradeAgreement/ram:SellerOrderReferencedDocument/ram:IssuerAssignedID')
        );
        self::assertSame(0.0, $xpath->evaluate('count(//ram:BuyerOrderReferencedDocument)'));
        self::assertSame(
            array_values(array_map(static fn (array $orderItem): string => (string) $orderItem['artNr'], $orderData['items'])),
            $this->xpathStrings($xpath, '//ram:IncludedSupplyChainTradeLineItem/ram:SpecifiedTradeProduct/ram:SellerAssignedID')
        );
        self::assertSame(0.0, $xpath->evaluate('count(//ram:ApplicableProductCharacteristic)'));
        self::assertSame(
            $this->canonicalizeXmlWithoutSellerOrderReference(EInvoicingFixtureLoader::loadReferenceXml($fixtureId)),
            $this->canonicalizeXmlWithoutSellerOrderReference($xml)
        );
    }

    /**
     * Gleicht das Referenz-XML gegen die Bestellung ab (Spec 27, Abschnitte 6.12
     * und 9.3; Impl 0027, Impl 0028, Impl 0029, Impl 0033): BT-113 nur bei einer
     * als bezahlt ausgewiesenen Rechnung und dann gleich dem Rechnungsbetrag,
     * BT-115 = Rechnungsbetrag - BT-113, BT-114 = Rechnungsbetrag - BT-112,
     * BT-9 nur bei offener Rechnung.
     *
     * @dataProvider fixtureProvider
     */
    public function testReferenceXmlMatchesOrderSnapshot(string $fixtureId): void
    {
        [$orderData, $shopSettings] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);
        $isPaid = $this->isPaidFixture($orderData, $shopSettings);

        $xpath = $this->referenceXpath($fixtureId);
        $summationPath = '//ram:SpecifiedTradeSettlementHeaderMonetarySummation/';

        self::assertSame(0.0, $xpath->evaluate('count(//ram:GrossPriceProductTradePrice)'));
        self::assertSame($isPaid ? 0.0 : 1.0, $xpath->evaluate('count(//ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime)'));
        self::assertSame($isPaid ? 1.0 : 0.0, $xpath->evaluate('count(' . $summationPath . 'ram:TotalPrepaidAmount)'));

        $invoicedAmountInCents = $this->toCents((string) $orderData['invoicedAmount']);
        $grandTotalInCents = $this->toCents($xpath->evaluate('string(' . $summationPath . 'ram:GrandTotalAmount)'));
        $prepaidInCents = $this->toCents($xpath->evaluate('string(' . $summationPath . 'ram:TotalPrepaidAmount)'));
        $duePayableInCents = $this->toCents($xpath->evaluate('string(' . $summationPath . 'ram:DuePayableAmount)'));
        $roundingInCents = $this->toCents($xpath->evaluate('string(' . $summationPath . 'ram:RoundingAmount)'));

        self::assertSame($isPaid ? $invoicedAmountInCents : 0, $prepaidInCents);
        self::assertSame($invoicedAmountInCents - $prepaidInCents, $duePayableInCents);
        self::assertSame($invoicedAmountInCents - $grandTotalInCents, $roundingInCents);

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
     * Zahlungsangaben des Referenz-XML nach Ebene 1 und Bestellung (Spec 27,
     * Abschnitte 6.1, 6.2, 6.11 und 6.12; Directive 0025): je Verkäuferkonto ein
     * BG-16 nur bei 30, 42 und 58 in der Reihenfolge der Grundeinstellungen,
     * BT-83 genau einmal aus der Vorlage, BT-29 nur mit Lieferantennummer, BT-20
     * bei "bezahlt" der feste Text, sonst der Text der Zahlungsmethode.
     *
     * @dataProvider fixtureProvider
     */
    public function testReferenceXmlFollowsPaymentDataRules(string $fixtureId, string $invoiceNumber): void
    {
        [$orderData, $shopSettings, $paymentMethod] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);
        $xpath = $this->referenceXpath($fixtureId);

        $paymentMeansCode = (string) $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY];
        $storedSellerAccounts = json_decode((string) ($shopSettings[EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] ?? ''), true);
        $sellerAccountIbans = is_array($storedSellerAccounts) ? array_column($storedSellerAccounts, 0) : [];
        $expectedIbans = in_array($paymentMeansCode, ['30', '42', '58'], true) ? $sellerAccountIbans : [];
        $expectedPaymentMeansCount = max(1, count($expectedIbans));

        self::assertSame(
            $expectedIbans,
            $this->xpathStrings($xpath, '//ram:SpecifiedTradeSettlementPaymentMeans/ram:PayeePartyCreditorFinancialAccount/ram:IBANID')
        );
        self::assertSame(
            array_fill(0, $expectedPaymentMeansCount, $paymentMeansCode),
            $this->xpathStrings($xpath, '//ram:SpecifiedTradeSettlementPaymentMeans/ram:TypeCode')
        );

        $customerNumber = trim((string) ($orderData['customerNr'] ?? ''));
        $remittanceTemplate = (string) ($shopSettings[EInvoicingShopSettingsCallbacks::REMITTANCE_TEMPLATE_FIELD] ?? '{invoiceNumber}');
        $expectedRemittanceInformation = trim((string) preg_replace('/\s+/', ' ', strtr($remittanceTemplate, [
            '{invoiceNumber}' => $invoiceNumber,
            '{customerNumber}' => $customerNumber === '0' ? '' : $customerNumber,
        ])));

        self::assertSame(
            [$expectedRemittanceInformation === '' ? $invoiceNumber : $expectedRemittanceInformation],
            $this->xpathStrings($xpath, '//ram:ApplicableHeaderTradeSettlement/ram:PaymentReference')
        );

        $sellerIdentifier = trim((string) ($shopSettings[EInvoicingShopSettingsCallbacks::SELLER_IDENTIFIER_FIELD] ?? ''));

        self::assertSame($sellerIdentifier === '' ? [] : [$sellerIdentifier], $this->xpathStrings($xpath, '//ram:SellerTradeParty/ram:ID'));

        $paymentTermsNote = trim((string) ($paymentMethod['einvoicingPaymentTermsNote_de'] ?? ''));

        if ($paymentTermsNote === '') {
            $paymentTermsNote = trim((string) ($paymentMethod['einvoicingPaymentTermsNote'] ?? ''));
        }

        if ($this->isPaidFixture($orderData, $shopSettings)) {
            $paymentTermsNote = 'Der Rechnungsbetrag ist bereits beglichen.';
        }

        self::assertSame(
            $paymentTermsNote === '' ? [] : [$paymentTermsNote],
            $this->xpathStrings($xpath, '//ram:SpecifiedTradePaymentTerms/ram:Description')
        );
    }

    /**
     * Negatives Fixture zu Fall #27: Überweisung (Code 30) ohne Verkäuferkonto
     * ergibt keine E-Rechnung (Spec 27, Abschnitte 3.3, 6.11 und 12.991;
     * Directive 0025, Abschnitt 6).
     */
    public function testBankTransferWithoutSellerAccountFixtureIsRejected(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S7-EINV-004');

        self::assertSame('30', $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY]);
        self::assertSame('', $shopSettings[EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD]);

        $xml = null;

        try {
            $invoice = $this->createSemanticInvoiceBuilder()->build(
                $orderData,
                $shopSettings,
                $paymentMethod,
                $shippingMethod,
                $taxRates,
                'RE-2026-0704',
                new DateTimeImmutable('2026-12-03'),
                $fieldMapping
            );
            $xml = (new ZugferdXmlGenerator())->generate($invoice);
        } catch (InvoiceValidationException $validationException) {
            self::assertSame(
                [[EInvoicingErrorCode::MISSING_BT_84, ['paymentMeansCode' => '30']]],
                array_map(
                    static fn (EInvoicingFailureReason $failureReason): array => [$failureReason->code, $failureReason->parameters],
                    $validationException->failureReasons
                )
            );
        }

        self::assertNull($xml);
    }

    /**
     * Preisarten-Fixtures: Der Modus folgt der Preisart der Bestellung und dem
     * Befreiungsstatus, nicht dem Preiseingabetyp (Spec 27, Abschnitte 9 und
     * 12.92 bis 12.94; Impl 0027).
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

            self::assertSame(
                number_format(round(((float) $orderItem['price']) / $divisor, 4), 4, '.', ''),
                $xpath->evaluate('string(.//ram:NetPriceProductTradePrice/ram:ChargeAmount)', $lineItemNode)
            );
            self::assertSame(
                number_format(round(((float) $orderItem['priceCumulative']) / $divisor, 2), 2, '.', ''),
                $xpath->evaluate('string(.//ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount)', $lineItemNode)
            );
            self::assertSame($expectedCategoryCode, $xpath->evaluate('string(.//ram:ApplicableTradeTax/ram:CategoryCode)', $lineItemNode));
        }

        $shippingTaxRate = (float) (array_values($orderData['shippingMethod_amountTaxedWith'])[0]['taxRate'] ?? 0);
        $shippingDivisor = $expectGrossMode ? 1 + $shippingTaxRate / 100 : 1;

        self::assertSame(
            number_format(round(((float) $orderData['shippingMethod_amount']) / $shippingDivisor, 2), 2, '.', ''),
            $xpath->evaluate('string(//ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeAllowanceCharge/ram:ActualAmount)')
        );
        self::assertSame(
            $expectedCategoryCode,
            $xpath->evaluate('string(//ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeAllowanceCharge/ram:CategoryTradeTax/ram:CategoryCode)')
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
            $invoice = $this->createSemanticInvoiceBuilder()->build(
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
     */
    public function testDeviantCheckoutFormFixtureMapsBuyerData(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S6-EINV-004');
        $personalData = $orderData['customerData']['personalData'];

        self::assertArrayNotHasKey('street', $personalData);
        self::assertSame(['LS-Strasse', '123', 'KOM-2026-0815'], [$personalData['strasse'], $personalData['hausnummer'], $personalData['kommission']]);
        self::assertSame(['strasse', 'hausnummer'], $fieldMapping->formFields('street'));
        self::assertSame(['kommission'], $fieldMapping->formFields('buyerReference'));

        $invoice = $this->createSemanticInvoiceBuilder()->build(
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

        self::assertSame('LS-Strasse 123', $xpath->evaluate('string(' . $buyerPath . 'ram:PostalTradeAddress/ram:LineOne)'));
        self::assertSame('KOM-2026-0815', $xpath->evaluate('string(' . $agreementPath . 'ram:BuyerReference)'));
        self::assertSame('LS-Firma GmbH', $xpath->evaluate('string(' . $buyerPath . 'ram:Name)'));
        self::assertSame('LS-Vorname LS-Nachname', $xpath->evaluate('string(' . $buyerPath . 'ram:DefinedTradeContact/ram:PersonName)'));
        self::assertSame('+49 711 123456', $xpath->evaluate('string(' . $buyerPath . 'ram:DefinedTradeContact/ram:TelephoneUniversalCommunication/ram:CompleteNumber)'));
        self::assertSame('4', $xpath->evaluate('string(' . $buyerPath . 'ram:ID)'));

        try {
            $this->createSemanticInvoiceBuilder()->build(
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

    /**
     * Fall #29: Die Bestellung enthält die Textangaben in der Speicherform von
     * Contao; das XML enthält den eingegebenen Text. Die Lieferadresse ohne
     * eigene Firma ergibt BT-70 aus Vor- und Nachname der Lieferadresse, nicht
     * aus der Firma der Rechnungsadresse (Spec 27, Abschnitte 3.8, 6.7 und
     * 12.951; Impl 0041).
     */
    public function testSpecialCharacterFixtureWritesEnteredTextAndShipToAddressWithoutCompany(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S8-EINV-001');
        $personalData = $orderData['customerData']['personalData'];
        $orderItem = array_values($orderData['items'])[0];

        self::assertSame(
            [
                'Müller &#39;Bad&#39; GmbH &#40;Nord&#41; & Co.',
                'O&#39;Brien',
                '+49 &#40;0&#41; 30 123',
                'O&#39;Neill &#40;Lager&#41;',
                'Lagerweg 1 &#35;3',
                '',
                'Fitting &#60;DN 50> & Dichtung',
            ],
            [
                $personalData['company'],
                $personalData['lastname'],
                $personalData['phone'],
                $personalData['lastname_alternative'],
                $personalData['street_alternative'],
                $personalData['company_alternative'],
                $orderItem['extendedInfo']['_productTitle_customerLanguage'],
            ]
        );

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0801',
            new DateTimeImmutable('2026-12-05'),
            $fieldMapping
        );

        $document = new DOMDocument();
        $document->loadXML((new ZugferdXmlGenerator())->generate($invoice));

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
        $buyerPath = '//ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/';
        $shipToPath = '//ram:ApplicableHeaderTradeDelivery/ram:ShipToTradeParty/';

        self::assertSame("Müller 'Bad' GmbH (Nord) & Co.", $xpath->evaluate('string(' . $buyerPath . 'ram:Name)'));
        self::assertSame("Seán O'Brien", $xpath->evaluate('string(' . $buyerPath . 'ram:DefinedTradeContact/ram:PersonName)'));
        self::assertSame('+49 (0) 30 123', $xpath->evaluate('string(' . $buyerPath . 'ram:DefinedTradeContact/ram:TelephoneUniversalCommunication/ram:CompleteNumber)'));
        self::assertSame('Fitting <DN 50> & Dichtung', $xpath->evaluate('string(//ram:IncludedSupplyChainTradeLineItem/ram:SpecifiedTradeProduct/ram:Name)'));
        self::assertSame('S8-EINV-001-produkt-1', $xpath->evaluate('string(//ram:IncludedSupplyChainTradeLineItem/ram:SpecifiedTradeProduct/ram:SellerAssignedID)'));

        self::assertSame("Liam O'Neill (Lager)", $xpath->evaluate('string(' . $shipToPath . 'ram:Name)'));
        self::assertSame('Lagerweg 1 #3', $xpath->evaluate('string(' . $shipToPath . 'ram:PostalTradeAddress/ram:LineOne)'));
        self::assertSame(0.0, $xpath->evaluate('count(' . $shipToPath . 'ram:PostalTradeAddress/ram:LineTwo)'));
        self::assertSame('Hamburg', $xpath->evaluate('string(' . $shipToPath . 'ram:PostalTradeAddress/ram:CityName)'));
        self::assertSame('20095', $xpath->evaluate('string(' . $shipToPath . 'ram:PostalTradeAddress/ram:PostcodeCode)'));
        self::assertSame('DE', $xpath->evaluate('string(' . $shipToPath . 'ram:PostalTradeAddress/ram:CountryID)'));

        self::assertDoesNotMatchRegularExpression('/&(amp;)?#\d+;/', EInvoicingFixtureLoader::loadReferenceXml('S8-EINV-001'));
    }

    public function testGeneratesShipToAddressForDeviantShippingAddress(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S4-EINV-002');

        $invoice = $this->createSemanticInvoiceBuilder()->build(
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

        $invoice = $this->createSemanticInvoiceBuilder()->build(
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

        $invoice = $this->createSemanticInvoiceBuilder()->build(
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
        $shopSettings[EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] = '[["DE89370400440532013000","COBADEFFXXX","Merconis GmbH"]]';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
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
        self::assertSame(1.0, $xpath->evaluate('count(//ram:SpecifiedTradeSettlementPaymentMeans)'));
        self::assertSame(0.0, $xpath->evaluate('count(//ram:PayeePartyCreditorFinancialAccount)'));
        self::assertSame(0.0, $xpath->evaluate('count(//ram:PayeeSpecifiedCreditorFinancialInstitution)'));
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

    private function toCents(string $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function referenceXpath(string $fixtureId): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadXML(EInvoicingFixtureLoader::loadReferenceXml($fixtureId));

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        return $xpath;
    }

    /**
     * "Bezahlt" nach Ebene 1 und Bestellung (Spec 27, Abschnitt 6.12): Die
     * Bestellung hat in der festgelegten Statusdimension einen der festgelegten
     * Werte.
     *
     * @param array<string, mixed> $orderData
     * @param array<string, mixed> $shopSettings
     */
    private function isPaidFixture(array $orderData, array $shopSettings): bool
    {
        $paidStatusDimension = (string) ($shopSettings[EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD] ?? '');

        if (!in_array($paidStatusDimension, EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSIONS, true)) {
            return false;
        }

        $paidStatusValues = unserialize(
            (string) ($shopSettings[EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD] ?? ''),
            ['allowed_classes' => false]
        );

        return is_array($paidStatusValues)
            && in_array((string) ($orderData['status0' . $paidStatusDimension] ?? ''), $paidStatusValues, true);
    }

    /**
     * Die Referenz-XML stammen unverändert aus dem Quellprojekt
     * (Implementierungsentscheidungen 0031 und 0039) und enthalten keine
     * Auftragsreferenz (BT-14). Der Vergleich lässt BT-14 auf beiden Seiten
     * weg; der Test prüft BT-14 gesondert gegen die Bestellnummer.
     */
    private function canonicalizeXmlWithoutSellerOrderReference(string $xml): string
    {
        $document = new DOMDocument();
        $document->preserveWhiteSpace = false;
        $document->loadXML($xml);

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        foreach (iterator_to_array($xpath->query('//ram:ApplicableHeaderTradeAgreement/ram:SellerOrderReferencedDocument') ?: []) as $sellerOrderReference) {
            $sellerOrderReference->parentNode?->removeChild($sellerOrderReference);
        }

        return (string) $document->C14N();
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: int, 4: list<string>, 5: string, 6: string, 7?: string}>
     */
    public static function fixtureProvider(): iterable
    {
        yield 'fixture-001' => ['S1-EINV-001', 'RE-2026-0001', '11.90', 1, ['19.00'], '58', '2026-12-02'];
        yield 'fixture-002' => ['S1-EINV-002', 'RE-2026-0002', '132.09', 3, ['19.00'], '58', '2026-12-02'];
        yield 'fixture-003' => ['S1-EINV-003', 'RE-2026-0003', '22.60', 2, ['19.00', '7.00'], '58', '2026-12-02'];
        yield 'fixture-004' => ['S2-EINV-006', 'RE-2026-0206', '18.92', 1, ['19.00'], '58', '2026-12-03'];
        yield 'fixture-005' => ['S2-EINV-010', 'RE-2026-0210', '28.91', 2, ['19.00', '7.00'], '58', '2026-12-03'];
        yield 'fixture-006' => ['S3-EINV-001', '2026102677', '11.90', 1, ['19.00'], '59', '2026-12-03'];
        yield 'fixture-007' => ['S3-EINV-002', '2026102678', '11.90', 1, ['19.00'], '68', '2026-12-03'];
        yield 'fixture-008' => ['S4-EINV-001', 'RE-2026-0401', '10.00', 1, ['0.00'], '58', '2026-12-02'];
        yield 'fixture-009' => ['S4-EINV-002', 'RE-2026-0402', '11.90', 1, ['19.00'], '58', '2026-12-02'];
        yield 'fixture-010' => ['S4-EINV-003', 'RE-2026-0403', '10.00', 1, ['0.00'], '58', '2026-12-02'];
        yield 'fixture-011' => ['S4-EINV-004', 'RE-2026-0404', '10.00', 1, ['0.00'], '58', '2026-12-02'];
        yield 'fixture-012' => ['S4-EINV-006', 'RE-2026-0406', '10.00', 1, ['0.00'], '58', '2026-12-02'];
        yield 'fixture-013' => ['S6-EINV-001', 'RE-2026-0601', '45.82', 3, ['19.00', '7.00'], '58', '2026-12-02'];
        yield 'fixture-014' => ['S6-EINV-002', 'RE-2026-0602', '45.83', 3, ['19.00', '7.00'], '58', '2026-12-02'];
        yield 'fixture-015' => ['S6-EINV-003', 'RE-2026-0603', '18.01', 2, ['0.00'], '58', '2026-12-02'];
        yield 'fixture-016' => ['S6-EINV-004', 'RE-2026-0604', '11.90', 1, ['19.00'], '58', '2026-12-02', 'LS-Firma GmbH'];
        yield 'fixture-017' => ['S7-EINV-001', 'RE-2026-0701', '11.90', 1, ['19.00'], '58', '2026-12-03'];
        yield 'fixture-018' => ['S7-EINV-002', 'RE-2026-0702', '45.83', 3, ['19.00', '7.00'], '58', '2026-12-03'];
        yield 'fixture-019' => ['S7-EINV-003', 'RE-2026-0703', '11.90', 1, ['19.00'], '58', '2026-12-03'];
        yield 'fixture-020' => ['S7-EINV-005', 'RE-2026-0705', '11.90', 1, ['19.00'], '58', '2026-12-03'];
        yield 'fixture-021' => ['S8-EINV-001', 'RE-2026-0801', '11.90', 1, ['19.00'], '58', '2026-12-05', "Müller 'Bad' GmbH (Nord) & Co."];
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
