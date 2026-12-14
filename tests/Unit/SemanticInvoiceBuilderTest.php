<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingTestServices.php';

use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingShopSettingsCallbacks;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SellerAccount;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFieldMappingResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingTaxResolver;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingTestServices;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SemanticInvoiceBuilderTest extends TestCase
{
    use EInvoicingTestServices;

    /**
     * @dataProvider fixtureProvider
     *
     * @param list<float> $expectedTaxRates
     */
    public function testBuildsSemanticInvoiceFromStageFixture(
        string $fixtureId,
        string $invoiceNumber,
        int $expectedLineItemCount,
        int $expectedTaxSummaryCount,
        float $expectedLineTotalAmount,
        float $expectedTaxTotalAmount,
        float $expectedGrandTotalAmount,
        array $expectedTaxRates,
        string $expectedPaymentMeansCode,
        string $expectedTaxCategoryCode,
        string $expectedBuyerCountry,
        string $expectedShipToCountry,
        string $expectedPaymentTermsDays,
        string $expectedPaymentTermsNote,
    ): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);

        self::assertSame('Merconis GmbH', $shopSettings['ls_shop_einvoicingSellerName'] ?? null);
        self::assertSame($expectedPaymentMeansCode, $paymentMethod[EInvoicingSnapshotFields::PAYMENT_METHOD_MEANS_CODE_FIELD] ?? null);
        self::assertSame($expectedPaymentMeansCode, $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] ?? null);
        self::assertSame($expectedPaymentTermsDays, $paymentMethod['einvoicingPaymentTermsDays'] ?? null);
        self::assertSame($expectedPaymentTermsNote, $paymentMethod['einvoicingPaymentTermsNote'] ?? null);

        foreach ($orderData['items'] as $item) {
            self::assertSame(
                $expectedTaxCategoryCode,
                $item['extendedInfo'][EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE] ?? null
            );
        }

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            $invoiceNumber,
            new DateTimeImmutable('2026-10-08'),
            $fieldMapping
        );

        self::assertSame('urn:cen.eu:en16931:2017', $invoice->guidelineId);
        self::assertSame('380', $invoice->invoiceTypeCode);
        self::assertSame($invoiceNumber, $invoice->invoiceNumber);
        self::assertSame('EUR', $invoice->currencyCode);
        self::assertSame('Merconis GmbH', $invoice->seller['name']);
        self::assertSame('LS-Vorname LS-Nachname', $invoice->buyer['name']);
        self::assertSame($expectedBuyerCountry, $invoice->buyer['countryCode']);
        self::assertSame($expectedShipToCountry, $invoice->shipTo['countryCode']);
        self::assertSame($expectedPaymentMeansCode, $invoice->payment['meansCode']);
        self::assertCount($expectedLineItemCount, $invoice->lineItems);
        self::assertSame('H87', $invoice->lineItems[0]['unitCode']);
        self::assertCount($expectedTaxSummaryCount, $invoice->taxSummaries);
        self::assertSame($expectedLineTotalAmount, $invoice->totals['lineTotalAmount']);
        self::assertSame($expectedTaxTotalAmount, $invoice->totals['taxTotalAmount']);
        self::assertSame($expectedGrandTotalAmount, $invoice->totals['grandTotalAmount']);
        self::assertSame($expectedGrandTotalAmount, $invoice->totals['duePayableAmount']);
        self::assertEqualsCanonicalizing(
            $expectedTaxRates,
            array_map(
                static fn (array $taxSummary): float => (float) $taxSummary['taxRate'],
                $invoice->taxSummaries
            )
        );
    }

    public function testBuildRejectsMissingRequiredSellerField(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        unset($shopSettings['ls_shop_einvoicingSellerName']);

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(
            [[EInvoicingErrorCode::MISSING_BT_27, []]],
            $this->describeFailureReasons($failureReasons)
        );
    }

    /**
     * Speicherform von Contao 5.3 für Textfelder ohne `decodeEntities`
     * (`Input::encodeInput()`, Modus `encodeAll`) und `&amp;` aus Altdaten.
     */
    public function testBuildDecodesStoredEntitiesOfTheSellerMasterData(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = '59';
        $orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = 'MANDATE-2026-0001';
        $orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = 'DE44500105175407324931';
        $shopSettings['ls_shop_einvoicingSellerName'] = 'M&amp;M O&#39;Brien &#40;Handel&#41; GmbH';
        $shopSettings['ls_shop_einvoicingSellerStreet'] = 'O&#39;Connell-Straße 1 &#40;Hof&#41;';
        $shopSettings['ls_shop_einvoicingSellerPostalCode'] = '&#40;80331&#41;';
        $shopSettings['ls_shop_einvoicingSellerCity'] = 'München &amp; Umland';
        $shopSettings['ls_shop_einvoicingSellerTaxNumber'] = '143/123/45678 &#40;FA München&#41;';
        $shopSettings['ls_shop_einvoicingSellerElectronicAddress'] = 'o&#39;brien@example.com';
        $shopSettings[EInvoicingSnapshotFields::SHOP_SETTINGS_CREDITOR_ID_FIELD] = 'DE98ZZZ09999999999 &#40;Test&#41;';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0059',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame("M&M O'Brien (Handel) GmbH", $invoice->seller['name']);
        self::assertSame("O'Connell-Straße 1 (Hof)", $invoice->seller['street']);
        self::assertSame('(80331)', $invoice->seller['postalCode']);
        self::assertSame('München & Umland', $invoice->seller['city']);
        self::assertSame('143/123/45678 (FA München)', $invoice->seller['taxNumber']);
        self::assertSame("o'brien@example.com", $invoice->seller['electronicAddress']);
        self::assertSame('DE98ZZZ09999999999 (Test)', $invoice->payment['creditorId']);
    }

    public function testBuildRejectsSellerNameThatIsEmptyAfterDecoding(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $shopSettings['ls_shop_einvoicingSellerName'] = '&#32;&#9;&#32;';

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(
            [[EInvoicingErrorCode::MISSING_BT_27, []]],
            $this->describeFailureReasons($failureReasons)
        );
    }

    /**
     * Speicherform des Checkout-Formulars (`Input::post()` ohne
     * `decodeEntities`, im Frontend auch `{` und `}`) und `&amp;` aus
     * Altdaten; Käuferreferenz, Adresszusatz und Kundennummer über eine
     * Mapping-Datei.
     */
    public function testBuildDecodesStoredEntitiesOfTheBuyerData(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData['customerData']['personalData'] = [
            ...$orderData['customerData']['personalData'],
            'company' => 'M&amp;M O&#39;Brien &#40;Handel&#41; GmbH',
            'firstname' => 'Se&#39;an',
            'lastname' => 'O&#39;Brien',
            'street' => 'O&#39;Connell-Straße 1 &#40;Hof&#41;',
            'zusatz' => 'Hinterhaus &#123;&#123;link_url::1&#125;&#125;',
            'postal' => '&#40;80331&#41;',
            'city' => 'München &amp; Umland',
            'email' => 'o&#39;brien@example.com',
            'phone' => '+49 &#40;0&#41; 89 123456',
            'kommission' => 'KOM &#40;4711&#41; &amp; O&#39;Brien &#123;&#123;date&#125;&#125;',
            'kundennummer' => 'K&amp;M-&#40;1001&#41;',
        ];

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08'),
            EInvoicingFieldMappingResolver::fromMappingContent([
                'addressLine2' => 'zusatz',
                'buyerReference' => 'kommission',
                'customerNumber' => 'kundennummer',
            ])
        );

        self::assertSame("M&M O'Brien (Handel) GmbH", $invoice->buyer['name']);
        self::assertSame("Se'an O'Brien", $invoice->buyer['contactName']);
        self::assertSame("O'Connell-Straße 1 (Hof)", $invoice->buyer['street']);
        self::assertSame('Hinterhaus {{link_url::1}}', $invoice->buyer['addressLine2']);
        self::assertSame('(80331)', $invoice->buyer['postalCode']);
        self::assertSame('München & Umland', $invoice->buyer['city']);
        self::assertSame("o'brien@example.com", $invoice->buyer['email']);
        self::assertSame('+49 (0) 89 123456', $invoice->buyer['contactPhone']);
        self::assertSame('K&M-(1001)', $invoice->buyer['identifier']);
        self::assertSame("KOM (4711) & O'Brien {{date}}", $invoice->buyerReference);
        self::assertSame("M&M O'Brien (Handel) GmbH", $invoice->shipTo['name']);
        self::assertSame("O'Connell-Straße 1 (Hof)", $invoice->shipTo['street']);
        self::assertSame('Hinterhaus {{link_url::1}}', $invoice->shipTo['addressLine2']);
        self::assertSame('(80331)', $invoice->shipTo['postalCode']);
        self::assertSame('München & Umland', $invoice->shipTo['city']);
    }

    public function testBuildDecodesStoredEntitiesOfTheDeviantShippingAddress(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData['customerData']['personalData_originalOptionValues']['useDeviantShippingAddress'] = '1';
        $orderData['customerData']['personalData_originalOptionValues']['country_alternative'] = 'de';
        $orderData['customerData']['personalData'] = [
            ...$orderData['customerData']['personalData'],
            'useDeviantShippingAddress' => '1',
            'company_alternative' => 'B&amp;B &#40;Lager&#41;',
            'street_alternative' => 'Am O&#39;Hara-Platz 2',
            'postal_alternative' => '&#40;10115&#41;',
            'city_alternative' => 'Berlin &#123;&#123;Mitte&#125;&#125;',
        ];

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame('B&B (Lager)', $invoice->shipTo['name']);
        self::assertSame("Am O'Hara-Platz 2", $invoice->shipTo['street']);
        self::assertSame('(10115)', $invoice->shipTo['postalCode']);
        self::assertSame('Berlin {{Mitte}}', $invoice->shipTo['city']);
        self::assertSame('DE', $invoice->shipTo['countryCode']);
        self::assertSame('LS-Vorname LS-Nachname', $invoice->buyer['name']);
    }

    public function testBuildDecodesTheStoredMandateReference(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = '59';
        $orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = 'MANDAT &#40;2026&#41; O&#39;Brien &amp; Co';
        $orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = 'DE44500105175407324931';
        $shopSettings[EInvoicingSnapshotFields::SHOP_SETTINGS_CREDITOR_ID_FIELD] = 'DE98ZZZ09999999999';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0059',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame("MANDAT (2026) O'Brien & Co", $invoice->payment['mandateReference']);
    }

    /**
     * Verkäufer-E-Mail aus einem Feld ohne `decodeEntities`; Lieferantennummer
     * und Vorlage für den Verwendungszweck aus Feldern mit `decodeEntities`
     * (`<` als `&#60;`) und `&amp;` aus Altdaten; Kundennummer mit `&` aus
     * einer Mapping-Datei.
     */
    public function testBuildDecodesStoredEntitiesOfTheSellerEmailSupplierNumberAndRemittanceTemplate(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData['customerData']['personalData']['kundennummer'] = 'K&amp;M-1001';
        $shopSettings['ls_shop_ownEmailAddress'] = ' o&#39;brien&amp;co&#40;shop&#41;&#60;1@example.com ';
        $shopSettings[EInvoicingShopSettingsCallbacks::SELLER_IDENTIFIER_FIELD] = 'L-8999 &#40;Nord&#41; &#60;B&amp;W>';
        $shopSettings[EInvoicingShopSettingsCallbacks::REMITTANCE_TEMPLATE_FIELD] = 'Rg. {invoiceNumber} &#40;Kd. {customerNumber}&#41; &#60;B&amp;W>';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08'),
            EInvoicingFieldMappingResolver::fromMappingContent(['customerNumber' => 'kundennummer'])
        );

        self::assertSame("o'brien&co(shop)<1@example.com", $invoice->seller['email']);
        self::assertSame('L-8999 (Nord) <B&W>', $invoice->seller['identifier']);
        self::assertSame('K&M-1001', $invoice->buyer['identifier']);
        self::assertSame('Rg. RE-2026-0001 (Kd. K&M-1001) <B&W>', $invoice->payment['remittanceInformation']);
    }

    public function testBuildOmitsTheSupplierNumberThatIsEmptyAfterDecoding(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $shopSettings[EInvoicingShopSettingsCallbacks::SELLER_IDENTIFIER_FIELD] = '&#32;&#9;&#32;';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertNull($invoice->seller['identifier']);
    }

    /**
     * Jede Quelle von BT-153 in der Speicherform von Contao (Produkttitel und
     * Artikelnummer mit `decodeEntities`: `<` als `&#60;`, `&amp;` aus
     * Importen); vorrangige Quellen fehlen.
     *
     * @dataProvider itemNameSourceProvider
     *
     * @param list<string> $removedSources
     */
    #[DataProvider('itemNameSourceProvider')]
    public function testBuildDecodesTheItemNameOfEachSourceAndTheArticleNumber(string $source, array $removedSources): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $itemKey = array_key_first($orderData['items']);
        $orderData['items'][$itemKey] = $this->withItemValues($orderData['items'][$itemKey], [
            ...array_fill_keys($removedSources, null),
            $source => ' Fitting &#60;DN 50> &amp; Dichtung ',
            'artNr' => $source === 'artNr' ? ' Fitting &#60;DN 50> &amp; Dichtung ' : ' FIT&#60;50>&amp;D ',
        ]);

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame('Fitting <DN 50> & Dichtung', $invoice->lineItems[0]['name']);
        self::assertSame(
            $source === 'artNr' ? 'Fitting <DN 50> & Dichtung' : 'FIT<50>&D',
            $invoice->lineItems[0]['sellerAssignedId']
        );
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function itemNameSourceProvider(): iterable
    {
        yield 'product title in the customer language' => ['extendedInfo._productTitle_customerLanguage', []];
        yield 'product title of the extended info' => ['extendedInfo._productTitle', ['extendedInfo._productTitle_customerLanguage']];
        yield 'product title of the item' => ['productTitle', ['extendedInfo._productTitle_customerLanguage', 'extendedInfo._productTitle']];
        yield 'article number' => ['artNr', ['extendedInfo._productTitle_customerLanguage', 'extendedInfo._productTitle', 'productTitle']];
    }

    /**
     * Die Auswahl der Quelle arbeitet auf dem dekodierten Wert: Eine Quelle,
     * die nach dem Dekodieren und Trimmen leer ist, gilt als nicht gesetzt.
     */
    public function testBuildSkipsItemNameSourcesThatAreEmptyAfterDecoding(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $itemKey = array_key_first($orderData['items']);
        $orderData['items'][$itemKey] = $this->withItemValues($orderData['items'][$itemKey], [
            'extendedInfo._productTitle_customerLanguage' => '&#32;',
            'extendedInfo._productTitle' => '&#32;&#9;',
            'productTitle' => '&#32;',
            'artNr' => 'FIT&#60;50>&amp;D',
        ]);

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame('FIT<50>&D', $invoice->lineItems[0]['name']);
        self::assertSame('FIT<50>&D', $invoice->lineItems[0]['sellerAssignedId']);
    }

    public function testBuildRejectsItemNameThatIsEmptyAfterDecoding(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $itemKey = array_key_first($orderData['items']);
        $orderData['items'][$itemKey] = $this->withItemValues($orderData['items'][$itemKey], [
            'extendedInfo._productTitle_customerLanguage' => '&#32;',
            'extendedInfo._productTitle' => '&#32;&#9;',
            'productTitle' => '&#32;',
            'artNr' => '&#32;&#9;&#32;',
        ]);

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(
            [
                [EInvoicingErrorCode::MISSING_BT_153, ['lineId' => (string) $itemKey]],
                [EInvoicingErrorCode::MISSING_BG_25, []],
                [EInvoicingErrorCode::MISSING_BG_23, []],
            ],
            $this->describeFailureReasons($failureReasons)
        );
    }

    public function testBuildRejectsBuyerNameStreetAndMandateReferenceThatAreEmptyAfterDecoding(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData['customerData']['personalData']['company'] = '&#32;';
        $orderData['customerData']['personalData']['firstname'] = '&#32;&#9;';
        $orderData['customerData']['personalData']['lastname'] = '';
        $orderData['customerData']['personalData']['street'] = '&#32;';
        $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = '59';
        $orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = '&#32;&#9;&#32;';
        $orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = 'DE44500105175407324931';
        $shopSettings[EInvoicingSnapshotFields::SHOP_SETTINGS_CREDITOR_ID_FIELD] = 'DE98ZZZ09999999999';

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0059',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(
            [
                [EInvoicingErrorCode::MISSING_BT_44, []],
                [EInvoicingErrorCode::MISSING_BT_50, []],
                [EInvoicingErrorCode::MISSING_BT_89, ['paymentMeansCode' => '59']],
            ],
            $this->describeFailureReasons($failureReasons)
        );
    }

    public function testBuildReportsMultipleMissingSellerFieldsAsIndividualReasons(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        unset($shopSettings['ls_shop_einvoicingSellerStreet']);
        unset($shopSettings['ls_shop_einvoicingSellerCity']);
        $shopSettings['ls_shop_einvoicingSellerElectronicAddressScheme'] = 'XX';

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(
            [
                [EInvoicingErrorCode::INVALID_BT_34_1, ['scheme' => 'XX']],
                [EInvoicingErrorCode::MISSING_BT_35, []],
                [EInvoicingErrorCode::MISSING_BT_37, []],
            ],
            $this->describeFailureReasons($failureReasons)
        );
    }

    public function testBuildReportsMissingElectronicAddressSchemeSeparatelyFromInvalidScheme(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        unset($shopSettings['ls_shop_einvoicingSellerElectronicAddressScheme']);

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(
            [[EInvoicingErrorCode::MISSING_BT_34_1, []]],
            $this->describeFailureReasons($failureReasons)
        );
    }

    public function testBuildReportsMissingVatExemptionStatusOnlyOnce(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        unset($orderData[EInvoicingSnapshotFields::ORDER_VAT_EXEMPTION_STATUS_ORDER_KEY]);

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(
            [[EInvoicingErrorCode::SNAPSHOT_MISSING_VAT_EXEMPTION_STATUS, []]],
            $this->describeFailureReasons($failureReasons)
        );
    }

    public function testBuildReportsInvalidVatExemptionStatus(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData[EInvoicingSnapshotFields::ORDER_VAT_EXEMPTION_STATUS_ORDER_KEY] = 'unknownStatus';

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(
            [[EInvoicingErrorCode::SNAPSHOT_INVALID_VAT_EXEMPTION_STATUS, []]],
            $this->describeFailureReasons($failureReasons)
        );
    }

    public function testBuildReportsLineItemQuantityAsMissingOrInvalidWithLineId(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-002');
        $itemKeys = array_keys($orderData['items']);
        unset($orderData['items'][$itemKeys[0]]['quantity']);
        $orderData['items'][$itemKeys[1]]['quantity'] = 0;

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0002',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(
            [
                [EInvoicingErrorCode::MISSING_BT_129, ['lineId' => (string) $itemKeys[0]]],
                [EInvoicingErrorCode::INVALID_BT_129, ['lineId' => (string) $itemKeys[1]]],
            ],
            $this->describeFailureReasons($failureReasons)
        );
    }

    public function testBuildReportsMissingLineItemTaxRateNameAndPriceWithLineId(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-002');
        $itemKeys = array_keys($orderData['items']);
        unset($orderData['items'][$itemKeys[0]]['taxPercentage']);
        unset(
            $orderData['items'][$itemKeys[1]]['extendedInfo']['_productTitle_customerLanguage'],
            $orderData['items'][$itemKeys[1]]['extendedInfo']['_productTitle'],
            $orderData['items'][$itemKeys[1]]['productTitle'],
            $orderData['items'][$itemKeys[1]]['artNr']
        );
        unset($orderData['items'][$itemKeys[2]]['price']);

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0002',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(
            [
                [EInvoicingErrorCode::MISSING_BT_152, ['lineId' => (string) $itemKeys[0]]],
                [EInvoicingErrorCode::MISSING_BT_153, ['lineId' => (string) $itemKeys[1]]],
                [EInvoicingErrorCode::MISSING_BT_146, ['lineId' => (string) $itemKeys[2]]],
                [EInvoicingErrorCode::MISSING_BG_25, []],
                [EInvoicingErrorCode::MISSING_BG_23, []],
            ],
            $this->describeFailureReasons($failureReasons)
        );
    }

    public function testBuildUsesPaymentMeansCodeFromCheckoutSnapshot(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = '68';
        $paymentMethod[EInvoicingSnapshotFields::PAYMENT_METHOD_MEANS_CODE_FIELD] = '58';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0068',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame('68', $invoice->payment['meansCode']);
    }

    public function testBuildAllowsOnlinePaymentWithoutSellerAccount(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = '68';
        $paymentMethod[EInvoicingSnapshotFields::PAYMENT_METHOD_MEANS_CODE_FIELD] = '68';
        unset($shopSettings[EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD]);

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0069',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame('68', $invoice->payment['meansCode']);
        self::assertSame([], $invoice->payment['sellerAccounts']);
    }

    public function testBuildPassesTheBankNamesOfTheSellerAccountsToTheInvoiceRecord(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = '58';
        $paymentMethod[EInvoicingSnapshotFields::PAYMENT_METHOD_MEANS_CODE_FIELD] = '58';
        $shopSettings[EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] =
            '[["DE48660400180220870000","COBADEFFXXX","SHK eG","Commerzbank Karlsruhe"],["DE71666700060014542500","DEUTDESM666",""]]';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0058',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertEquals(
            [
                new SellerAccount('DE48660400180220870000', 'COBADEFFXXX', 'SHK eG', 'Commerzbank Karlsruhe'),
                new SellerAccount('DE71666700060014542500', 'DEUTDESM666', null, null),
            ],
            $invoice->payment['sellerAccounts']
        );
    }

    public function testBuildValidatesSepaDirectDebitSnapshotFields(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = '59';
        $paymentMethod[EInvoicingSnapshotFields::PAYMENT_METHOD_MEANS_CODE_FIELD] = '59';
        $orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = 'MANDATE-2026-0001';
        $shopSettings[EInvoicingSnapshotFields::SHOP_SETTINGS_CREDITOR_ID_FIELD] = 'DE98ZZZ09999999999';
        $orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = 'DE44500105175407324931';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0059',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame('59', $invoice->payment['meansCode']);
        self::assertSame('MANDATE-2026-0001', $invoice->payment['mandateReference']);
        self::assertSame('DE98ZZZ09999999999', $invoice->payment['creditorId']);
        self::assertSame('DE44500105175407324931', $invoice->payment['debtorIban']);
        self::assertNotEmpty($shopSettings[EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD]);
        self::assertSame([], $invoice->payment['sellerAccounts']);
    }

    public function testBuildDoesNotRequireASellerAccountForSepaDirectDebit(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = '59';
        $orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = 'MANDATE-2026-0001';
        $orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = 'DE44500105175407324931';
        $shopSettings[EInvoicingSnapshotFields::SHOP_SETTINGS_CREDITOR_ID_FIELD] = 'DE98ZZZ09999999999';
        unset($shopSettings[EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD]);

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0059',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame('59', $invoice->payment['meansCode']);
        self::assertSame([], $invoice->payment['sellerAccounts']);
    }

    public function testBuildRejectsSepaDirectDebitWithoutMandatorySnapshotFields(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = '59';
        $paymentMethod[EInvoicingSnapshotFields::PAYMENT_METHOD_MEANS_CODE_FIELD] = '59';
        unset($orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY]);
        unset($shopSettings[EInvoicingSnapshotFields::SHOP_SETTINGS_CREDITOR_ID_FIELD]);
        unset($orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY]);

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0059',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(
            [
                [EInvoicingErrorCode::MISSING_BT_89, ['paymentMeansCode' => '59']],
                [EInvoicingErrorCode::MISSING_BT_90, ['paymentMeansCode' => '59']],
                [EInvoicingErrorCode::MISSING_BT_91, ['paymentMeansCode' => '59']],
            ],
            $this->describeFailureReasons($failureReasons)
        );
    }

    /**
     * @dataProvider unsupportedCardPaymentMeansProvider
     */
    public function testBuildRejectsUnsupportedCardPaymentMeansCodes(string $meansCode): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = $meansCode;
        $paymentMethod[EInvoicingSnapshotFields::PAYMENT_METHOD_MEANS_CODE_FIELD] = $meansCode;

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0048',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(
            [[EInvoicingErrorCode::UNSUPPORTED_BT_81, ['paymentMeansCode' => $meansCode]]],
            $this->describeFailureReasons($failureReasons)
        );
    }

    public function testBuildReportsInvalidPaymentMeansCodeWithTheCodeAsParameter(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = '999';

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(
            [[EInvoicingErrorCode::INVALID_BT_81, ['paymentMeansCode' => '999']]],
            $this->describeFailureReasons($failureReasons)
        );
    }

    public function testBuildTakesPaymentTermsFromThePaymentMethod(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0014',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(14, $invoice->payment['termsDays']);
        self::assertSame('Zahlbar innerhalb von 14 Tagen netto.', $invoice->payment['termsNote']);
        self::assertSame('2026-10-22', $invoice->payment['dueDate']?->format('Y-m-d'));
    }

    public function testBuildUsesTheCustomerLanguageForThePaymentTermsNote(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData['customerLanguage'] = 'en';
        $paymentMethod['einvoicingPaymentTermsNote_de'] = 'Zahlbar in 14 Tagen.';
        $paymentMethod['einvoicingPaymentTermsNote_en'] = 'Payable within 14 days.';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0016',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame('Payable within 14 days.', $invoice->payment['termsNote']);
    }

    public function testBuildTakesPaymentAndHeaderDataFromTheResolver(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData['customerNr'] = '4711';
        $orderData['einvoicingDeliveryDate'] = '2026-10-05';
        $invoiceDate = new DateTimeImmutable('2026-10-08');

        $paymentAndHeaderData = $this->createPaymentAndHeaderDataResolver()->resolveWithRecords(
            $orderData,
            $invoiceDate,
            (string) $orderData['customerLanguage'],
            $paymentMethod,
            $fieldMapping,
            $shopSettings,
            'RE-2026-0017'
        );
        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0017',
            $invoiceDate,
            $fieldMapping
        );

        self::assertSame($paymentAndHeaderData->paymentTerms->termsDays, $invoice->payment['termsDays']);
        self::assertSame($paymentAndHeaderData->paymentTerms->termsNote, $invoice->payment['termsNote']);
        self::assertEquals($paymentAndHeaderData->paymentTerms->dueDate, $invoice->payment['dueDate']);
        self::assertSame('4711', $invoice->buyer['identifier']);
        self::assertSame($paymentAndHeaderData->customerNumber, $invoice->buyer['identifier']);
        self::assertEquals($paymentAndHeaderData->deliveryDate, $invoice->deliveryDate);
        self::assertSame('2026-10-05', $invoice->deliveryDate->format('Y-m-d'));
        self::assertEquals($paymentAndHeaderData->sellerAccounts, $invoice->payment['sellerAccounts']);
        self::assertSame($paymentAndHeaderData->remittanceInformation, $invoice->payment['remittanceInformation']);
        self::assertSame($paymentAndHeaderData->sellerIdentifier, $invoice->seller['identifier']);
        self::assertSame($paymentAndHeaderData->paid, $invoice->payment['paid']);
    }

    public function testBuildUsesInvoiceDateAsDueDateForPaymentTermsDaysZero(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S3-EINV-002');

        self::assertSame('0', $paymentMethod['einvoicingPaymentTermsDays']);

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            '2026102678',
            new DateTimeImmutable('2026-10-26')
        );

        self::assertSame('2026-10-26', $invoice->payment['dueDate']?->format('Y-m-d'));
    }

    public function testBuildOmitsTermsNoteWithoutTextButKeepsDueDate(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S3-EINV-002');
        $paymentMethod['einvoicingPaymentTermsNote'] = '';
        $paymentMethod['einvoicingPaymentTermsNote_de'] = '';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            '2026102678',
            new DateTimeImmutable('2026-10-26')
        );

        self::assertNull($invoice->payment['termsNote']);
        self::assertSame('2026-10-26', $invoice->payment['dueDate']?->format('Y-m-d'));
    }

    public function testBuildUsesInvoiceDateAsDueDateForEmptyPaymentTermsDays(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S3-EINV-002');
        $paymentMethod['einvoicingPaymentTermsDays'] = '';
        $paymentMethod['einvoicingPaymentTermsNote'] = '';
        $paymentMethod['einvoicingPaymentTermsNote_de'] = '';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            '2026102678',
            new DateTimeImmutable('2026-10-26')
        );

        self::assertSame(0, $invoice->payment['termsDays']);
        self::assertNull($invoice->payment['termsNote']);
        self::assertSame('2026-10-26', $invoice->payment['dueDate']?->format('Y-m-d'));
    }

    public function testBuildUsesTaxCategoryFromCheckoutSnapshot(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $firstItemKey = array_key_first($orderData['items']);
        $taxClassId = (string) $orderData['items'][$firstItemKey]['taxClass'];

        $orderData['items'][$firstItemKey]['extendedInfo'][EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE] = 'AE';
        $taxRates[$taxClassId][EInvoicingSnapshotFields::TAX_CONFIGURATION_CATEGORY_FIELD] = 'auto';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0004',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame('AE', $invoice->lineItems[0]['taxCategoryCode']);
        self::assertSame('AE', $invoice->taxSummaries[0]['taxCategoryCode']);
    }

    public function testBuildUsesUnitCodeFromCheckoutSnapshot(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $firstItemKey = array_key_first($orderData['items']);
        $orderData['items'][$firstItemKey]['extendedInfo'][EInvoicingSnapshotFields::ITEM_UNIT_CODE] = 'KGM';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0200',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame('KGM', $invoice->lineItems[0]['unitCode']);
    }

    public function testBuildUsesShipToAddressFromDeviantShippingAddress(): void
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

        self::assertSame('FR', $invoice->buyer['countryCode']);
        self::assertSame('DE', $invoice->shipTo['countryCode']);
    }

    public function testBuildTakesTheShipToNameFromTheShipToPersonInsteadOfTheBillingCompany(): void
    {
        $invoice = $this->buildWithPersonalData('S4-EINV-002', ['company' => 'Müller GmbH']);

        self::assertSame('LS-Vorname-Versand LS-Nachname-Versand', $invoice->shipTo['name']);
        self::assertSame('LS-Strasse 123-Versand', $invoice->shipTo['street']);
        self::assertSame('Müller GmbH', $invoice->buyer['name']);
        self::assertSame('LS-Vorname LS-Nachname', $invoice->buyer['contactName']);
    }

    public function testBuildTakesTheShipToCompanyAsShipToName(): void
    {
        $invoice = $this->buildWithPersonalData('S4-EINV-002', [
            'company' => 'Müller GmbH',
            'company_alternative' => 'Lager GmbH',
        ]);

        self::assertSame('Lager GmbH', $invoice->shipTo['name']);
        self::assertSame('Müller GmbH', $invoice->buyer['name']);
    }

    /**
     * Leere und fehlende Formularfelder der Lieferadresse werden gleich
     * behandelt.
     */
    public function testBuildOmitsEmptyShipToFieldsWithoutFallingBackToTheBillingAddress(): void
    {
        $invoice = $this->buildWithPersonalData('S4-EINV-002', [
            'company' => 'Müller GmbH',
            'company_alternative' => '',
            'firstname_alternative' => '',
            'lastname_alternative' => '  ',
            'street_alternative' => '',
            'postal_alternative' => null,
            'city_alternative' => null,
        ]);

        self::assertNull($invoice->shipTo['name']);
        self::assertNull($invoice->shipTo['street']);
        self::assertNull($invoice->shipTo['addressLine2']);
        self::assertNull($invoice->shipTo['postalCode']);
        self::assertNull($invoice->shipTo['city']);
        self::assertSame('DE', $invoice->shipTo['countryCode']);
        self::assertSame('Müller GmbH', $invoice->buyer['name']);
        self::assertSame('LS-Strasse 123', $invoice->buyer['street']);
        self::assertSame('12345', $invoice->buyer['postalCode']);
        self::assertSame('LS-Stadt', $invoice->buyer['city']);
    }

    /**
     * Bei aktiver abweichender Lieferadresse ohne deren Ländercode fällt nur
     * BT-80 zurück, und zwar nach der Priorität des Steuerlands (Spec 27,
     * Abschnitte 6.7 und 7.1); die übrigen Felder bleiben leer.
     */
    public function testBuildFallsBackOnlyForTheShipToCountryFollowingTheTaxCountryPriority(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S4-EINV-002');
        unset(
            $orderData['customerData']['personalData_originalOptionValues']['country_alternative'],
            $orderData['customerData']['personalData']['country_alternative']
        );

        foreach (['company', 'firstname', 'lastname', 'street', 'postal', 'city'] as $formField) {
            unset($orderData['customerData']['personalData'][$formField . '_alternative']);
        }

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0402',
            new DateTimeImmutable('2026-10-14')
        );

        self::assertSame(
            EInvoicingTaxResolver::resolveSnapshotTaxContextFromOrder($orderData, $shopSettings)['taxCountry'],
            $invoice->shipTo['countryCode']
        );
        self::assertSame('FR', $invoice->shipTo['countryCode']);
        self::assertNull($invoice->shipTo['name']);
        self::assertNull($invoice->shipTo['street']);
        self::assertNull($invoice->shipTo['addressLine2']);
        self::assertNull($invoice->shipTo['postalCode']);
        self::assertNull($invoice->shipTo['city']);
    }

    public function testBuildWithoutDeviantShippingAddressTakesTheShipToAddressFromTheBillingAddress(): void
    {
        $alternativeAddress = [
            'company_alternative' => 'Lager GmbH',
            'firstname_alternative' => 'Liam',
            'lastname_alternative' => 'Lager',
            'street_alternative' => 'Lagerweg 1',
            'postal_alternative' => '10115',
            'city_alternative' => 'Berlin',
        ];

        $invoiceWithCompany = $this->buildWithPersonalData('S1-EINV-001', ['company' => 'Muster GmbH', ...$alternativeAddress]);

        self::assertSame('Muster GmbH', $invoiceWithCompany->shipTo['name']);
        self::assertSame('LS-Strasse 123', $invoiceWithCompany->shipTo['street']);
        self::assertSame('12345', $invoiceWithCompany->shipTo['postalCode']);
        self::assertSame('LS-Stadt', $invoiceWithCompany->shipTo['city']);
        self::assertSame('DE', $invoiceWithCompany->shipTo['countryCode']);

        $invoiceWithoutCompany = $this->buildWithPersonalData('S1-EINV-001', ['company' => '', ...$alternativeAddress]);

        self::assertSame('LS-Vorname LS-Nachname', $invoiceWithoutCompany->shipTo['name']);
        self::assertSame('LS-Strasse 123', $invoiceWithoutCompany->shipTo['street']);
    }

    public function testBuildAddsDeliveryDateAndExemptionReasonForIntraCommunitySupply(): void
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

        self::assertNotNull($invoice->deliveryDate);
        self::assertSame('2026-10-14', $invoice->deliveryDate?->format('Y-m-d'));
        self::assertSame('Intra-community supply', $invoice->taxSummaries[0]['exemptionReason']);
    }

    public function testBuildUsesMerchantDeliveryDateOverrideForBt72(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData['einvoicingDeliveryDate'] = (new DateTimeImmutable('2026-10-09'))->getTimestamp();

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0072',
            new DateTimeImmutable('2026-10-14')
        );

        self::assertSame('2026-10-09', $invoice->deliveryDate?->format('Y-m-d'));
    }

    public function testBuildFallsBackToInvoiceDateWhenMerchantDeliveryDateOverrideIsEmpty(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData['einvoicingDeliveryDate'] = '';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0073',
            new DateTimeImmutable('2026-10-14')
        );

        self::assertSame('2026-10-14', $invoice->deliveryDate?->format('Y-m-d'));
    }

    public function testBuildFallsBackToInvoiceDateWhenMerchantDeliveryDateOverrideIsZeroOrMissing(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData['einvoicingDeliveryDate'] = 0;

        $invoiceWithZeroOverride = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0074',
            new DateTimeImmutable('2026-10-14')
        );

        $orderData['einvoicingDeliveryDate'] = null;

        $invoiceWithMissingOverride = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0075',
            new DateTimeImmutable('2026-10-14')
        );

        self::assertSame('2026-10-14', $invoiceWithZeroOverride->deliveryDate?->format('Y-m-d'));
        self::assertSame('2026-10-14', $invoiceWithMissingOverride->deliveryDate?->format('Y-m-d'));
    }

    public function testBuildUsesDocumentChargeTaxCategoryFromCheckoutSnapshot(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_TAX_CATEGORY_ORDER_KEY] = 'AE';
        $orderData['paymentMethod_amount'] = '5.0000';
        $orderData['paymentMethod_amountTaxedWith'] = [
            '3' => [
                'taxRate' => '19',
                'amountTaxedHerewith' => 5,
            ],
        ];
        $orderData['tax']['3'] = ['taxRate' => '19', 'taxAmount' => 0.95];
        $orderData['invoicedAmount'] = '17.8500';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0403',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertCount(1, $invoice->documentCharges);
        self::assertSame('AE', $invoice->documentCharges[0]['taxCategoryCode']);
    }

    public function testBuildRejectsRuleSixFixture(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S4-EINV-005');
        $firstItemKey = (string) array_key_first($orderData['items']);

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0405',
            new DateTimeImmutable('2026-10-14')
        );

        self::assertSame(
            [[EInvoicingErrorCode::SNAPSHOT_MISSING_BT_151, ['lineId' => $firstItemKey]]],
            $this->describeFailureReasons($failureReasons)
        );
    }

    public function testBuildRejectsMissingCheckoutSnapshotData(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $firstItemKey = array_key_first($orderData['items']);
        unset($orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY]);
        unset($orderData['items'][$firstItemKey]['extendedInfo'][EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE]);

        $failureReasons = $this->buildExpectingFailureReasons(
            [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates],
            'RE-2026-0005',
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame(
            [
                [EInvoicingErrorCode::SNAPSHOT_MISSING_BT_81, []],
                [EInvoicingErrorCode::SNAPSHOT_MISSING_BT_151, ['lineId' => (string) $firstItemKey]],
            ],
            $this->describeFailureReasons($failureReasons)
        );
    }

    /**
     * @dataProvider failureScenarioProvider
     *
     * @param \Closure(array<int, mixed>): array<int, mixed>                      $mutateFixtureInput
     * @param list<array{0: EInvoicingErrorCode, 1: array<string, string>}> $expectedFailureReasons
     */
    #[DataProvider('failureScenarioProvider')]
    public function testBuildReportsFailureScenarioWithCodesAndParameters(
        string $fixtureId,
        string $invoiceNumber,
        \Closure $mutateFixtureInput,
        array $expectedFailureReasons,
    ): void {
        $failureReasons = $this->buildExpectingFailureReasons(
            $mutateFixtureInput(EInvoicingFixtureLoader::loadFixtureInput($fixtureId)),
            $invoiceNumber,
            new DateTimeImmutable('2026-10-08')
        );

        self::assertSame($expectedFailureReasons, $this->describeFailureReasons($failureReasons));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: \Closure, 3: list<array{0: EInvoicingErrorCode, 1: array<string, string>}>}>
     */
    public static function failureScenarioProvider(): iterable
    {
        $unchanged = static fn (array $fixtureInput): array => $fixtureInput;

        yield 'invoice number missing' => ['S1-EINV-001', '  ', $unchanged, [[EInvoicingErrorCode::MISSING_BT_1, []]]];

        yield 'currency code missing' => ['S1-EINV-001', 'RE-1', static function (array $fixtureInput): array {
            unset($fixtureInput[1]['ls_shop_currencyCode']);

            return $fixtureInput;
        }, [[EInvoicingErrorCode::MISSING_BT_5, []]]];

        yield 'seller tax identifiers missing' => ['S1-EINV-001', 'RE-1', static function (array $fixtureInput): array {
            unset($fixtureInput[1]['ls_shop_ownVATID'], $fixtureInput[1]['ls_shop_einvoicingSellerTaxNumber']);

            return $fixtureInput;
        }, [[EInvoicingErrorCode::MISSING_BT_31_OR_BT_32, []]]];

        yield 'seller postal code, country and electronic address missing' => ['S1-EINV-001', 'RE-1', static function (array $fixtureInput): array {
            unset(
                $fixtureInput[1]['ls_shop_einvoicingSellerPostalCode'],
                $fixtureInput[1]['ls_shop_country'],
                $fixtureInput[1]['ls_shop_einvoicingSellerElectronicAddress']
            );

            return $fixtureInput;
        }, [
            [EInvoicingErrorCode::MISSING_BT_38, []],
            [EInvoicingErrorCode::MISSING_BT_40, []],
            [EInvoicingErrorCode::MISSING_BT_34, []],
        ]];

        yield 'buyer name and address missing' => ['S1-EINV-001', 'RE-1', static function (array $fixtureInput): array {
            foreach (['firstname', 'lastname', 'company', 'street', 'postal', 'city'] as $personalDataKey) {
                unset($fixtureInput[0]['customerData']['personalData'][$personalDataKey]);
            }

            return $fixtureInput;
        }, [
            [EInvoicingErrorCode::MISSING_BT_44, []],
            [EInvoicingErrorCode::MISSING_BT_50, []],
            [EInvoicingErrorCode::MISSING_BT_53, []],
            [EInvoicingErrorCode::MISSING_BT_52, []],
        ]];

        yield 'buyer country, tax country and delivery country missing' => ['S1-EINV-001', 'RE-1', static function (array $fixtureInput): array {
            unset(
                $fixtureInput[0]['customerData']['personalData_originalOptionValues']['country'],
                $fixtureInput[0][EInvoicingSnapshotFields::ORDER_TAX_COUNTRY_ORDER_KEY]
            );

            return $fixtureInput;
        }, [
            [EInvoicingErrorCode::MISSING_BT_55, []],
            [EInvoicingErrorCode::SNAPSHOT_MISSING_TAX_COUNTRY, []],
            [EInvoicingErrorCode::MISSING_BT_80, []],
        ]];

        yield 'payment means code missing in snapshot and payment method' => ['S1-EINV-001', 'RE-1', static function (array $fixtureInput): array {
            unset(
                $fixtureInput[0][EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY],
                $fixtureInput[2][EInvoicingSnapshotFields::PAYMENT_METHOD_MEANS_CODE_FIELD]
            );

            return $fixtureInput;
        }, [
            [EInvoicingErrorCode::SNAPSHOT_MISSING_BT_81, []],
            [EInvoicingErrorCode::MISSING_BT_81, []],
        ]];

        yield 'seller account missing for SEPA credit transfer' => ['S1-EINV-001', 'RE-1', static function (array $fixtureInput): array {
            unset($fixtureInput[1][EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD]);

            return $fixtureInput;
        }, [[EInvoicingErrorCode::MISSING_BT_84, ['paymentMeansCode' => '58']]]];

        yield 'seller account missing for credit transfer' => ['S1-EINV-001', 'RE-1', static function (array $fixtureInput): array {
            $fixtureInput[0][EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = '30';
            $fixtureInput[1][EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] = '[]';

            return $fixtureInput;
        }, [[EInvoicingErrorCode::MISSING_BT_84, ['paymentMeansCode' => '30']]]];

        yield 'shipping charge without tax assignment' => ['S2-EINV-010', 'RE-1', static function (array $fixtureInput): array {
            $fixtureInput[0]['shippingMethod_amountTaxedWith'] = [];

            return $fixtureInput;
        }, [[EInvoicingErrorCode::MISSING_BT_103, ['chargeReason' => 'Versandkosten']]]];

        yield 'shipping charge without tax rate' => ['S2-EINV-010', 'RE-1', static function (array $fixtureInput): array {
            $fixtureInput[0]['shippingMethod_amountTaxedWith'] = [3 => ['amountTaxedHerewith' => 5.9]];

            return $fixtureInput;
        }, [[EInvoicingErrorCode::MISSING_BT_103, ['chargeReason' => 'Versandkosten']]]];

        yield 'shipping charge without tax category snapshot' => ['S2-EINV-010', 'RE-1', static function (array $fixtureInput): array {
            unset($fixtureInput[0][EInvoicingSnapshotFields::ORDER_SHIPPING_TAX_CATEGORY_ORDER_KEY]);

            return $fixtureInput;
        }, [[EInvoicingErrorCode::SNAPSHOT_MISSING_BT_102, ['chargeReason' => 'Versandkosten']]]];
    }

    /**
     * @param array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: array<int|string, array<string, mixed>>} $fixtureInput
     *
     * @return list<EInvoicingFailureReason>
     */
    private function buildExpectingFailureReasons(array $fixtureInput, string $invoiceNumber, DateTimeImmutable $invoiceDate): array
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = $fixtureInput;

        try {
            $this->createSemanticInvoiceBuilder()->build(
                $orderData,
                $shopSettings,
                $paymentMethod,
                $shippingMethod,
                $taxRates,
                $invoiceNumber,
                $invoiceDate
            );
        } catch (InvoiceValidationException $invoiceValidationException) {
            return $invoiceValidationException->failureReasons;
        }

        self::fail('Expected an InvoiceValidationException.');
    }

    /**
     * `null` entfernt das Formularfeld aus den Kundendaten.
     *
     * @param array<string, string|null> $personalDataOverrides
     */
    private function buildWithPersonalData(string $fixtureId, array $personalDataOverrides): SemanticInvoice
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);

        foreach ($personalDataOverrides as $formField => $value) {
            if ($value === null) {
                unset($orderData['customerData']['personalData'][$formField]);
                continue;
            }

            $orderData['customerData']['personalData'][$formField] = $value;
        }

        return $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0402',
            new DateTimeImmutable('2026-10-14')
        );
    }

    /**
     * Setzt Werte einer Position; Schlüssel mit Präfix `extendedInfo.` liegen
     * in `extendedInfo`, `null` entfernt den Wert.
     *
     * @param array<string, mixed>  $item
     * @param array<string, ?string> $values
     *
     * @return array<string, mixed>
     */
    private function withItemValues(array $item, array $values): array
    {
        foreach ($values as $key => $value) {
            if (str_starts_with($key, 'extendedInfo.')) {
                $extendedInfoKey = substr($key, strlen('extendedInfo.'));

                if ($value === null) {
                    unset($item['extendedInfo'][$extendedInfoKey]);
                } else {
                    $item['extendedInfo'][$extendedInfoKey] = $value;
                }

                continue;
            }

            if ($value === null) {
                unset($item[$key]);
            } else {
                $item[$key] = $value;
            }
        }

        return $item;
    }

    /**
     * @param list<EInvoicingFailureReason> $failureReasons
     *
     * @return list<array{0: EInvoicingErrorCode, 1: array<string, string>}>
     */
    private function describeFailureReasons(array $failureReasons): array
    {
        return array_map(
            static fn (EInvoicingFailureReason $failureReason): array => [$failureReason->code, $failureReason->parameters],
            $failureReasons
        );
    }

    /**
     * @return iterable<string, array{string, string, int, int, float, float, float, list<float>, string, string, string, string, string, string}>
     */
    public static function fixtureProvider(): iterable
    {
        yield 'fixture-001' => ['S1-EINV-001', 'RE-2026-0001', 1, 1, 10.0, 1.9, 11.9, [19.0], '58', 'S', 'DE', 'DE', '14', 'Zahlbar innerhalb von 14 Tagen netto.'];
        yield 'fixture-002' => ['S1-EINV-002', 'RE-2026-0002', 3, 1, 111.0, 21.09, 132.09, [19.0], '58', 'S', 'DE', 'DE', '14', 'Zahlbar innerhalb von 14 Tagen netto.'];
        yield 'fixture-003' => ['S1-EINV-003', 'RE-2026-0003', 2, 2, 20.0, 2.6, 22.6, [7.0, 19.0], '58', 'S', 'DE', 'DE', '14', 'Zahlbar innerhalb von 14 Tagen netto.'];
        yield 'fixture-004' => ['S2-EINV-010', 'RE-2026-0210', 2, 2, 20.0, 3.01, 28.91, [7.0, 19.0], '58', 'S', 'DE', 'DE', '12', 'Zahlbar in 12 Tagen.'];
        yield 'fixture-005' => ['S3-EINV-001', '2026102677', 1, 1, 10.0, 1.9, 11.9, [19.0], '59', 'S', 'DE', 'DE', '0', 'Zahlbar in 12 Tagen.'];
        yield 'fixture-006' => ['S3-EINV-002', '2026102678', 1, 1, 10.0, 1.9, 11.9, [19.0], '68', 'S', 'DE', 'DE', '0', 'Zahlbar in 12 Tagen.'];
        yield 'fixture-007' => ['S4-EINV-001', 'RE-2026-0401', 1, 1, 10.0, 0.0, 10.0, [0.0], '58', 'K', 'FR', 'FR', '12', 'Zahlbar in 12 Tagen.'];
        yield 'fixture-008' => ['S4-EINV-002', 'RE-2026-0402', 1, 1, 10.0, 1.9, 11.9, [19.0], '58', 'S', 'FR', 'DE', '12', 'Zahlbar in 12 Tagen.'];
        yield 'fixture-009' => ['S4-EINV-003', 'RE-2026-0403', 1, 1, 10.0, 0.0, 10.0, [0.0], '58', 'G', 'CH', 'CH', '12', 'Zahlbar in 12 Tagen.'];
        yield 'fixture-010' => ['S4-EINV-004', 'RE-2026-0404', 1, 1, 10.0, 0.0, 10.0, [0.0], '58', 'Z', 'DE', 'DE', '12', 'Zahlbar in 12 Tagen.'];
        yield 'fixture-011' => ['S4-EINV-006', 'RE-2026-0406', 1, 1, 10.0, 0.0, 10.0, [0.0], '58', 'G', 'FR', 'CH', '12', 'Zahlbar in 12 Tagen.'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsupportedCardPaymentMeansProvider(): iterable
    {
        yield 'bank-card' => ['48'];
        yield 'credit-card' => ['54'];
        yield 'debit-card' => ['55'];
    }
}
