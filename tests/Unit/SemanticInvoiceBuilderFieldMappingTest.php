<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';

use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Model\EInvoicingFieldMapping;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFieldMappingResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Käufer- und Lieferadressdaten über das Feldmapping
 * (`spec/product/27-e-invoicing.md`, Abschnitt 6.10; Impl 0028) auf Basis
 * der Gastbestellung `S1-EINV-001` (`customerNr` = 0).
 */
final class SemanticInvoiceBuilderFieldMappingTest extends TestCase
{
    public function testStandardMappingReadsTheStandardFormFields(): void
    {
        $invoice = $this->build($this->loadOrderData(), null);

        self::assertSame('LS-Vorname LS-Nachname', $invoice->buyer['name']);
        self::assertSame('LS-Strasse 123', $invoice->buyer['street']);
        self::assertSame('12345', $invoice->buyer['postalCode']);
        self::assertSame('LS-Stadt', $invoice->buyer['city']);
        self::assertSame('bitsch@leadingsystems.de', $invoice->buyer['email']);
        self::assertNull($invoice->buyer['addressLine2']);
        self::assertNull($invoice->buyer['identifier']);
        self::assertNull($invoice->buyer['contactName']);
        self::assertNull($invoice->buyer['contactPhone']);
        self::assertNull($invoice->buyerReference);
        self::assertSame('LS-Vorname LS-Nachname', $invoice->shipTo['name']);
        self::assertSame('LS-Strasse 123', $invoice->shipTo['street']);
        self::assertNull($invoice->shipTo['addressLine2']);
    }

    public function testCompositeFieldsAreJoinedInOrderAndEmptyValuesAreSkipped(): void
    {
        $orderData = $this->loadOrderData();
        $orderData['customerData']['personalData']['strasse'] = 'Hauptstraße';
        $orderData['customerData']['personalData']['hausnummer'] = '12a';
        $orderData['customerData']['personalData']['zusatz'] = '  ';

        $invoice = $this->build($orderData, ['street' => ['strasse', 'zusatz', 'nicht-im-formular', 'hausnummer']]);

        self::assertSame('Hauptstraße 12a', $invoice->buyer['street']);
        self::assertSame('Hauptstraße 12a', $invoice->shipTo['street']);
    }

    public function testPartialMappingKeepsTheStandardForUnmappedKeys(): void
    {
        $orderData = $this->loadOrderData();
        $orderData['customerData']['personalData']['ort'] = 'Musterstadt';
        $orderData['customerData']['personalData']['kommission'] = 'KOM-4711';
        $orderData['customerData']['personalData']['zusatz'] = 'Hinterhaus';

        $invoice = $this->build($orderData, [
            'city' => 'ort',
            'buyerReference' => 'kommission',
            'addressLine2' => 'zusatz',
        ]);

        self::assertSame('Musterstadt', $invoice->buyer['city']);
        self::assertSame('LS-Strasse 123', $invoice->buyer['street']);
        self::assertSame('12345', $invoice->buyer['postalCode']);
        self::assertSame('Hinterhaus', $invoice->buyer['addressLine2']);
        self::assertSame('KOM-4711', $invoice->buyerReference);
        self::assertSame('Musterstadt', $invoice->shipTo['city']);
        self::assertSame('Hinterhaus', $invoice->shipTo['addressLine2']);
    }

    public function testNullForAnOptionalKeyOmitsTheField(): void
    {
        $orderData = $this->loadOrderData();
        $orderData['customerData']['personalData']['phone'] = '0711 123456';
        $orderData['customerData']['personalData']['company'] = 'Muster GmbH';
        $orderData['customerNr'] = '3';

        $invoice = $this->build($orderData, ['email' => null, 'phone' => null, 'customerNumber' => null]);

        self::assertNull($invoice->buyer['email']);
        self::assertNull($invoice->buyer['contactPhone']);
        self::assertNull($invoice->buyer['identifier']);
        self::assertSame('LS-Vorname LS-Nachname', $invoice->buyer['contactName']);
    }

    public function testMissingRequiredFormFieldIsReportedByTheExistingMandatoryValidation(): void
    {
        $failureReasons = $this->buildExpectingFailureReasons(
            $this->loadOrderData(),
            ['street' => 'strasse', 'postal' => ['plz'], 'city' => 'ort', 'company' => 'firma', 'firstname' => 'vorname', 'lastname' => 'nachname']
        );

        self::assertSame(
            [
                EInvoicingErrorCode::MISSING_BT_44,
                EInvoicingErrorCode::MISSING_BT_50,
                EInvoicingErrorCode::MISSING_BT_53,
                EInvoicingErrorCode::MISSING_BT_52,
            ],
            array_map(static fn (EInvoicingFailureReason $failureReason): EInvoicingErrorCode => $failureReason->code, $failureReasons)
        );
    }

    public function testBuyerIdentifierIsTheOrderCustomerNumberWithoutEntry(): void
    {
        $orderData = $this->loadOrderData();
        $orderData['customerNr'] = '3';
        $orderData['customerData']['personalData']['customerNr'] = '999';

        self::assertSame('3', $this->build($orderData, null)->buyer['identifier']);
    }

    public function testBuyerIdentifierIsEmptyForGuestOrders(): void
    {
        $orderData = $this->loadOrderData();

        self::assertSame('0', $orderData['customerNr']);
        self::assertNull($this->build($orderData, null)->buyer['identifier']);

        unset($orderData['customerNr']);

        self::assertNull($this->build($orderData, null)->buyer['identifier']);
    }

    public function testBuyerIdentifierComesFromTheMappedFormFieldWithEntry(): void
    {
        $orderData = $this->loadOrderData();
        $orderData['customerNr'] = '3';
        $orderData['customerData']['personalData']['kundennummer'] = 'K-1001';

        self::assertSame('K-1001', $this->build($orderData, ['customerNumber' => 'kundennummer'])->buyer['identifier']);

        unset($orderData['customerData']['personalData']['kundennummer']);

        self::assertNull($this->build($orderData, ['customerNumber' => 'kundennummer'])->buyer['identifier']);
    }

    public function testCompanyMakesFirstAndLastNameTheContactPoint(): void
    {
        $orderData = $this->loadOrderData();
        $orderData['customerData']['personalData']['company'] = 'Muster GmbH';
        $orderData['customerData']['personalData']['phone'] = '0711 123456';

        $invoice = $this->build($orderData, null);

        self::assertSame('Muster GmbH', $invoice->buyer['name']);
        self::assertSame('LS-Vorname LS-Nachname', $invoice->buyer['contactName']);
        self::assertSame('0711 123456', $invoice->buyer['contactPhone']);
    }

    public function testWithoutCompanyTheNameIsTheBuyerNameAndPhoneStaysTheContact(): void
    {
        $orderData = $this->loadOrderData();
        $orderData['customerData']['personalData']['phone'] = '0711 123456';

        $invoice = $this->build($orderData, null);

        self::assertSame('LS-Vorname LS-Nachname', $invoice->buyer['name']);
        self::assertNull($invoice->buyer['contactName']);
        self::assertSame('0711 123456', $invoice->buyer['contactPhone']);
    }

    public function testCompanyWithoutNameAndPhoneHasNoContact(): void
    {
        $orderData = $this->loadOrderData();
        $orderData['customerData']['personalData']['company'] = 'Muster GmbH';
        $orderData['customerData']['personalData']['firstname'] = '';
        $orderData['customerData']['personalData']['lastname'] = '';

        $invoice = $this->build($orderData, null);

        self::assertSame('Muster GmbH', $invoice->buyer['name']);
        self::assertNull($invoice->buyer['contactName']);
        self::assertNull($invoice->buyer['contactPhone']);
    }

    public function testDeviantShippingAddressUsesTheMappedAlternativeKeys(): void
    {
        $orderData = $this->loadOrderData('S4-EINV-002');
        $orderData['customerData']['personalData']['lieferstrasse'] = 'Lagerweg';
        $orderData['customerData']['personalData']['liefernummer'] = '5';
        $orderData['customerData']['personalData']['lieferzusatz'] = 'Tor 3';
        $orderData['customerData']['personalData']['zusatz'] = 'Rechnungszusatz';

        $invoice = $this->build($orderData, [
            'street_alternative' => ['lieferstrasse', 'liefernummer'],
            'addressLine2_alternative' => 'lieferzusatz',
            'addressLine2' => 'zusatz',
        ]);

        self::assertSame('Lagerweg 5', $invoice->shipTo['street']);
        self::assertSame('Tor 3', $invoice->shipTo['addressLine2']);
        self::assertSame('LS-Vorname-Versand LS-Nachname-Versand', $invoice->shipTo['name']);
        self::assertSame('DE', $invoice->shipTo['countryCode']);
        self::assertSame('Rechnungszusatz', $invoice->buyer['addressLine2']);
    }

    public function testDeviantShippingAddressDoesNotTakeOverTheBillingAddressLine2(): void
    {
        $orderData = $this->loadOrderData('S4-EINV-002');
        $orderData['customerData']['personalData']['zusatz'] = 'Rechnungszusatz';

        $invoice = $this->build($orderData, ['addressLine2' => 'zusatz']);

        self::assertSame('LS-Strasse 123-Versand', $invoice->shipTo['street']);
        self::assertNull($invoice->shipTo['addressLine2']);
        self::assertSame('Rechnungszusatz', $invoice->buyer['addressLine2']);
    }

    public function testDeviantShippingAddressFallsBackToTheMappedBillingValuePerField(): void
    {
        $orderData = $this->loadOrderData('S4-EINV-002');
        $orderData['customerData']['personalData']['street_alternative'] = '';
        $orderData['customerData']['personalData']['strasse'] = 'Rechnungsweg 1';

        $invoice = $this->build($orderData, ['street' => 'strasse']);

        self::assertSame('Rechnungsweg 1', $invoice->shipTo['street']);
    }

    /**
     * Leere Felder der abweichenden Lieferadresse übernehmen einzeln den Wert
     * der Rechnungsadresse; die übrigen Felder bleiben aus der Lieferadresse
     * (Spec 27, Abschnitt 6.7). Der Name (BT-70) bleibt auch bei teilweise
     * gefüllter Lieferadresse als Ganzes aus der Lieferadresse.
     *
     * @return iterable<string, array{0: list<string>, 1: array<string, string>}>
     */
    public static function emptyDeviantShippingFieldProvider(): iterable
    {
        yield 'street (BT-75)' => [['street_alternative'], ['street' => 'LS-Strasse 123']];
        yield 'city (BT-77)' => [['city_alternative'], ['city' => 'LS-Stadt']];
        yield 'postal code (BT-78)' => [['postal_alternative'], ['postalCode' => '12345']];
        yield 'street, city and postal code with only the first name filled' => [
            ['lastname_alternative', 'street_alternative', 'city_alternative', 'postal_alternative'],
            ['name' => 'LS-Vorname-Versand', 'street' => 'LS-Strasse 123', 'city' => 'LS-Stadt', 'postalCode' => '12345'],
        ];
    }

    /**
     * @param list<string>          $emptiedFormFields
     * @param array<string, string> $expectedBillingValues
     */
    #[DataProvider('emptyDeviantShippingFieldProvider')]
    public function testEmptyDeviantShippingFieldTakesTheBillingValueIndividually(
        array $emptiedFormFields,
        array $expectedBillingValues,
    ): void {
        $orderData = $this->loadOrderData('S4-EINV-002');

        foreach ($emptiedFormFields as $emptiedFormField) {
            $orderData['customerData']['personalData'][$emptiedFormField] = '';
        }

        $invoice = $this->build($orderData, null);

        self::assertSame(
            array_replace(
                [
                    'name' => 'LS-Vorname-Versand LS-Nachname-Versand',
                    'street' => 'LS-Strasse 123-Versand',
                    'addressLine2' => null,
                    'postalCode' => '12345-Versand',
                    'city' => 'LS-Stadt-Versand',
                    'countryCode' => 'DE',
                ],
                $expectedBillingValues
            ),
            $invoice->shipTo
        );
    }

    /**
     * Name der Lieferanschrift (BT-70) bei abweichender Lieferadresse
     * (Spec 27, Abschnitt 6.7). Die Rechnungsadresse hat jeweils eine Firma,
     * damit ein Rückgriff auf sie im Ergebnis erkennbar ist.
     *
     * @return iterable<string, array{0: array<string, string>, 1: string}>
     */
    public static function deviantShipToNameProvider(): iterable
    {
        yield 'company, first and last name filled: company wins' => [
            ['company_alternative' => 'Lieferfirma GmbH'],
            'Lieferfirma GmbH',
        ];
        yield 'only company filled' => [
            ['company_alternative' => 'Lieferfirma GmbH', 'firstname_alternative' => '', 'lastname_alternative' => ''],
            'Lieferfirma GmbH',
        ];
        yield 'first and last name filled: billing company is not used' => [
            [],
            'LS-Vorname-Versand LS-Nachname-Versand',
        ];
        yield 'only last name filled: no first name from the billing address' => [
            ['firstname_alternative' => ''],
            'LS-Nachname-Versand',
        ];
        yield 'only first name filled: no last name from the billing address' => [
            ['lastname_alternative' => ''],
            'LS-Vorname-Versand',
        ];
        yield 'all three empty: billing company' => [
            ['firstname_alternative' => '', 'lastname_alternative' => ''],
            'Rechnungsfirma GmbH',
        ];
    }

    /**
     * @param array<string, string> $personalDataOverrides
     */
    #[DataProvider('deviantShipToNameProvider')]
    public function testDeviantShipToNameIsTakenAsAWholeFromTheShippingAddress(
        array $personalDataOverrides,
        string $expectedShipToName,
    ): void {
        $orderData = $this->loadOrderData('S4-EINV-002');
        $orderData['customerData']['personalData']['company'] = 'Rechnungsfirma GmbH';
        $orderData['customerData']['personalData'] = array_replace(
            $orderData['customerData']['personalData'],
            $personalDataOverrides
        );

        $invoice = $this->build($orderData, null);

        self::assertSame($expectedShipToName, $invoice->shipTo['name']);
        self::assertSame('Rechnungsfirma GmbH', $invoice->buyer['name']);
    }

    public function testEmptyDeviantShipToNameWithoutBillingCompanyTakesTheBillingPersonName(): void
    {
        $orderData = $this->loadOrderData('S4-EINV-002');
        $orderData['customerData']['personalData']['firstname_alternative'] = '';
        $orderData['customerData']['personalData']['lastname_alternative'] = '';

        $invoice = $this->build($orderData, null);

        self::assertSame('', $orderData['customerData']['personalData']['company']);
        self::assertSame('LS-Vorname LS-Nachname', $invoice->shipTo['name']);
        self::assertSame('LS-Strasse 123-Versand', $invoice->shipTo['street']);
    }

    public function testWithoutDeviantShippingAddressTheShipToNameIsTheBillingName(): void
    {
        $orderData = $this->loadOrderData('S4-EINV-002');
        $orderData['customerData']['personalData_originalOptionValues']['useDeviantShippingAddress'] = '';
        $orderData['customerData']['personalData']['useDeviantShippingAddress'] = '';
        $orderData['customerData']['personalData']['company_alternative'] = 'Lieferfirma GmbH';

        self::assertSame('LS-Vorname LS-Nachname', $this->build($orderData, null)->shipTo['name']);

        $orderData['customerData']['personalData']['company'] = 'Rechnungsfirma GmbH';

        self::assertSame('Rechnungsfirma GmbH', $this->build($orderData, null)->shipTo['name']);
    }

    public function testMappedAlternativeNameKeysDetermineTheDeviantShipToName(): void
    {
        $orderData = $this->loadOrderData('S4-EINV-002');
        $orderData['customerData']['personalData']['liefername'] = 'Lager-Nachname';

        $invoice = $this->build($orderData, [
            'firstname_alternative' => 'liefervorname',
            'lastname_alternative' => 'liefername',
        ]);

        self::assertSame('Lager-Nachname', $invoice->shipTo['name']);

        $orderData['customerData']['personalData']['lieferfirma'] = 'Lieferfirma GmbH';

        self::assertSame(
            'Lieferfirma GmbH',
            $this->build($orderData, ['company_alternative' => 'lieferfirma'])->shipTo['name']
        );
    }

    public function testMappedAlternativeNameKeysWithoutValuesTakeTheBillingName(): void
    {
        $orderData = $this->loadOrderData('S4-EINV-002');

        $invoice = $this->build($orderData, [
            'firstname_alternative' => 'liefervorname',
            'lastname_alternative' => 'liefername',
        ]);

        self::assertSame('LS-Vorname-Versand', $orderData['customerData']['personalData']['firstname_alternative']);
        self::assertSame('LS-Vorname LS-Nachname', $invoice->shipTo['name']);
    }

    public function testEmptyDeviantAddressLine2IsOmittedEvenIfTheBillingAddressLine2IsFilled(): void
    {
        $orderData = $this->loadOrderData('S4-EINV-002');
        $orderData['customerData']['personalData']['zusatz'] = 'Rechnungszusatz';
        $orderData['customerData']['personalData']['lieferzusatz'] = '';

        $invoice = $this->build($orderData, ['addressLine2' => 'zusatz', 'addressLine2_alternative' => 'lieferzusatz']);

        self::assertNull($invoice->shipTo['addressLine2']);
        self::assertSame('Rechnungszusatz', $invoice->buyer['addressLine2']);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadOrderData(string $fixtureId = 'S1-EINV-001'): array
    {
        $orderData = EInvoicingFixtureLoader::loadFixtureInput($fixtureId)[0];
        $orderData['_fixtureId'] = $fixtureId;

        return $orderData;
    }

    /**
     * @param array<string, mixed>      $orderData
     * @param array<string, mixed>|null $mappingFileContent
     */
    private function build(array $orderData, ?array $mappingFileContent): SemanticInvoice
    {
        [, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput(
            (string) $orderData['_fixtureId']
        );

        return (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-MAPPING',
            new DateTimeImmutable('2026-12-02'),
            $this->createFieldMapping($mappingFileContent)
        );
    }

    /**
     * @param array<string, mixed>      $orderData
     * @param array<string, mixed>|null $mappingFileContent
     *
     * @return list<EInvoicingFailureReason>
     */
    private function buildExpectingFailureReasons(array $orderData, ?array $mappingFileContent): array
    {
        try {
            $this->build($orderData, $mappingFileContent);
        } catch (InvoiceValidationException $invoiceValidationException) {
            return $invoiceValidationException->failureReasons;
        }

        self::fail('Expected an InvoiceValidationException.');
    }

    /**
     * @param array<string, mixed>|null $mappingFileContent
     */
    private function createFieldMapping(?array $mappingFileContent): EInvoicingFieldMapping
    {
        return $mappingFileContent === null
            ? EInvoicingFieldMapping::standard()
            : EInvoicingFieldMappingResolver::fromMappingContent($mappingFileContent);
    }
}
