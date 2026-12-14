<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingTestServices.php';

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFieldMappingResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingTestServices;
use PHPUnit\Framework\TestCase;

/**
 * CII-Pfade von BT-10, BT-14, BT-46, BT-51, BG-9 (BT-56, BT-57) und der zweiten
 * Adresszeile der Lieferanschrift (BT-76) nach dem technischen Anhang
 * EN16931 des ZUGFeRD-2.5.2-Pakets. Käuferdaten und Lieferadresse enthalten
 * den eingegebenen Text, nicht die Speicherform von Contao. Eine abweichende
 * Lieferadresse (BG-13) stammt nur aus ihren eigenen Feldern.
 */
final class ZugferdXmlGeneratorBuyerDataTest extends TestCase
{
    use EInvoicingTestServices;

    private const AGREEMENT = '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement';
    private const BUYER = self::AGREEMENT . '/ram:BuyerTradeParty';
    private const SHIP_TO = '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeDelivery/ram:ShipToTradeParty';

    public function testWritesTheNewBuyerElementsAtTheirCiiPaths(): void
    {
        $xpath = $this->generateXpath(
            [
                'company' => 'Muster GmbH',
                'phone' => '0711 123456',
                'kommission' => 'KOM-4711',
                'zusatz' => 'Hinterhaus',
            ],
            '3',
            ['buyerReference' => 'kommission', 'addressLine2' => 'zusatz']
        );

        self::assertSame('KOM-4711', $xpath->evaluate('string(' . self::AGREEMENT . '/ram:BuyerReference)'));
        self::assertSame('3', $xpath->evaluate('string(' . self::BUYER . '/ram:ID)'));
        self::assertSame('Muster GmbH', $xpath->evaluate('string(' . self::BUYER . '/ram:Name)'));
        self::assertSame('LS-Strasse 123', $xpath->evaluate('string(' . self::BUYER . '/ram:PostalTradeAddress/ram:LineOne)'));
        self::assertSame('Hinterhaus', $xpath->evaluate('string(' . self::BUYER . '/ram:PostalTradeAddress/ram:LineTwo)'));
        self::assertSame('LS-Vorname LS-Nachname', $xpath->evaluate('string(' . self::BUYER . '/ram:DefinedTradeContact/ram:PersonName)'));
        self::assertSame(
            '0711 123456',
            $xpath->evaluate('string(' . self::BUYER . '/ram:DefinedTradeContact/ram:TelephoneUniversalCommunication/ram:CompleteNumber)')
        );
        self::assertSame('Hinterhaus', $xpath->evaluate('string(' . self::SHIP_TO . '/ram:PostalTradeAddress/ram:LineTwo)'));
        self::assertSame(
            ['BuyerReference', 'SellerTradeParty', 'BuyerTradeParty', 'SellerOrderReferencedDocument'],
            $this->childElementNames($xpath, self::AGREEMENT)
        );
        self::assertSame(
            ['ID', 'Name', 'DefinedTradeContact', 'PostalTradeAddress', 'URIUniversalCommunication'],
            $this->childElementNames($xpath, self::BUYER)
        );
    }

    public function testContactWithPhoneOnlyWithoutCompany(): void
    {
        $xpath = $this->generateXpath(['phone' => '0711 123456'], '0', null);

        self::assertSame(0.0, $xpath->evaluate('count(' . self::BUYER . '/ram:DefinedTradeContact/ram:PersonName)'));
        self::assertSame(
            '0711 123456',
            $xpath->evaluate('string(' . self::BUYER . '/ram:DefinedTradeContact/ram:TelephoneUniversalCommunication/ram:CompleteNumber)')
        );
    }

    /**
     * Speicherform des Checkout-Formulars (`Input::post()` ohne
     * `decodeEntities`, im Frontend auch `{` und `}`) und `&amp;` aus
     * Altdaten.
     */
    public function testWritesStoredEntitiesOfTheBuyerDataDecoded(): void
    {
        $xpath = $this->generateXpath(
            [
                'company' => 'M&amp;M O&#39;Brien &#40;Handel&#41; GmbH',
                'firstname' => 'Se&#39;an',
                'lastname' => 'O&#39;Brien',
                'street' => 'O&#39;Connell-Straße 1 &#40;Hof&#41;',
                'phone' => '+49 &#40;0&#41; 89 123456',
                'kommission' => 'KOM &#40;4711&#41; &amp; O&#39;Brien &#123;&#123;date&#125;&#125;',
                'kundennummer' => 'K&amp;M-&#40;1001&#41;',
            ],
            '0',
            ['buyerReference' => 'kommission', 'customerNumber' => 'kundennummer']
        );

        self::assertSame("KOM (4711) & O'Brien {{date}}", $xpath->evaluate('string(' . self::AGREEMENT . '/ram:BuyerReference)'));
        self::assertSame('K&M-(1001)', $xpath->evaluate('string(' . self::BUYER . '/ram:ID)'));
        self::assertSame("M&M O'Brien (Handel) GmbH", $xpath->evaluate('string(' . self::BUYER . '/ram:Name)'));
        self::assertSame("O'Connell-Straße 1 (Hof)", $xpath->evaluate('string(' . self::BUYER . '/ram:PostalTradeAddress/ram:LineOne)'));
        self::assertSame("Se'an O'Brien", $xpath->evaluate('string(' . self::BUYER . '/ram:DefinedTradeContact/ram:PersonName)'));
        self::assertSame(
            '+49 (0) 89 123456',
            $xpath->evaluate('string(' . self::BUYER . '/ram:DefinedTradeContact/ram:TelephoneUniversalCommunication/ram:CompleteNumber)')
        );
        self::assertSame("M&M O'Brien (Handel) GmbH", $xpath->evaluate('string(' . self::SHIP_TO . '/ram:Name)'));
        self::assertSame("O'Connell-Straße 1 (Hof)", $xpath->evaluate('string(' . self::SHIP_TO . '/ram:PostalTradeAddress/ram:LineOne)'));
    }

    public function testWritesStoredEntitiesOfTheDeviantShippingAddressDecoded(): void
    {
        $xpath = $this->generateXpath(
            [
                'company_alternative' => 'B&amp;B &#40;Lager&#41;',
                'street_alternative' => 'Am O&#39;Hara-Platz 2',
                'postal_alternative' => '10115',
                'city_alternative' => 'Berlin &#123;&#123;Mitte&#125;&#125;',
            ],
            '0',
            null,
            ['useDeviantShippingAddress' => '1', 'country_alternative' => 'de']
        );

        self::assertSame('B&B (Lager)', $xpath->evaluate('string(' . self::SHIP_TO . '/ram:Name)'));
        self::assertSame("Am O'Hara-Platz 2", $xpath->evaluate('string(' . self::SHIP_TO . '/ram:PostalTradeAddress/ram:LineOne)'));
        self::assertSame('10115', $xpath->evaluate('string(' . self::SHIP_TO . '/ram:PostalTradeAddress/ram:PostcodeCode)'));
        self::assertSame('Berlin {{Mitte}}', $xpath->evaluate('string(' . self::SHIP_TO . '/ram:PostalTradeAddress/ram:CityName)'));
    }

    public function testWritesTheNameOfTheDeviantShippingAddressInsteadOfTheBillingCompany(): void
    {
        $xpath = $this->generateXpath(
            [
                'company' => 'Müller GmbH',
                'firstname_alternative' => 'Liam',
                'lastname_alternative' => 'O&#39;Neill &#40;Lager&#41;',
                'company_alternative' => '',
                'street_alternative' => 'Lagerweg 1 &#35;3',
                'postal_alternative' => '10115',
                'city_alternative' => 'Berlin',
            ],
            '0',
            null,
            ['useDeviantShippingAddress' => '1', 'country_alternative' => 'de']
        );

        self::assertSame('Müller GmbH', $xpath->evaluate('string(' . self::BUYER . '/ram:Name)'));
        self::assertSame("Liam O'Neill (Lager)", $xpath->evaluate('string(' . self::SHIP_TO . '/ram:Name)'));
        self::assertSame('Lagerweg 1 #3', $xpath->evaluate('string(' . self::SHIP_TO . '/ram:PostalTradeAddress/ram:LineOne)'));
        self::assertSame('DE', $xpath->evaluate('string(' . self::SHIP_TO . '/ram:PostalTradeAddress/ram:CountryID)'));
    }

    public function testOmitsEmptyFieldsOfTheDeviantShippingAddressButKeepsTheCountry(): void
    {
        $xpath = $this->generateXpath(
            [
                'company' => 'Müller GmbH',
                'firstname_alternative' => '',
                'lastname_alternative' => '',
                'company_alternative' => '',
                'street_alternative' => '',
                'postal_alternative' => '',
                'city_alternative' => '',
            ],
            '0',
            null,
            ['useDeviantShippingAddress' => '1', 'country_alternative' => 'de']
        );

        self::assertSame(1.0, $xpath->evaluate('count(' . self::SHIP_TO . ')'));
        self::assertSame(0.0, $xpath->evaluate('count(' . self::SHIP_TO . '/ram:Name)'));
        self::assertSame(['PostalTradeAddress'], $this->childElementNames($xpath, self::SHIP_TO));
        self::assertSame(['CountryID'], $this->childElementNames($xpath, self::SHIP_TO . '/ram:PostalTradeAddress'));
        self::assertSame('DE', $xpath->evaluate('string(' . self::SHIP_TO . '/ram:PostalTradeAddress/ram:CountryID)'));
        self::assertSame('Müller GmbH', $xpath->evaluate('string(' . self::BUYER . '/ram:Name)'));
        self::assertSame('LS-Strasse 123', $xpath->evaluate('string(' . self::BUYER . '/ram:PostalTradeAddress/ram:LineOne)'));
    }

    public function testOmitsTheNewElementsWithoutValues(): void
    {
        $xpath = $this->generateXpath([], '0', null);

        self::assertSame(0.0, $xpath->evaluate('count(' . self::AGREEMENT . '/ram:BuyerReference)'));
        self::assertSame(0.0, $xpath->evaluate('count(' . self::BUYER . '/ram:ID)'));
        self::assertSame(0.0, $xpath->evaluate('count(' . self::BUYER . '/ram:DefinedTradeContact)'));
        self::assertSame(0.0, $xpath->evaluate('count(' . self::BUYER . '/ram:PostalTradeAddress/ram:LineTwo)'));
        self::assertSame(0.0, $xpath->evaluate('count(' . self::SHIP_TO . '/ram:PostalTradeAddress/ram:LineTwo)'));
    }

    /**
     * @param array<string, string>     $personalDataOverrides
     * @param array<string, mixed>|null $mappingFileContent
     * @param array<string, string>     $originalOptionValueOverrides
     */
    private function generateXpath(
        array $personalDataOverrides,
        string $customerNumber,
        ?array $mappingFileContent,
        array $originalOptionValueOverrides = [],
    ): DOMXPath {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');

        foreach ($personalDataOverrides as $formField => $value) {
            $orderData['customerData']['personalData'][$formField] = $value;
        }

        foreach ($originalOptionValueOverrides as $formField => $value) {
            $orderData['customerData']['personalData_originalOptionValues'][$formField] = $value;
        }

        $orderData['customerNr'] = $customerNumber;

        if ($mappingFileContent !== null) {
            $fieldMapping = EInvoicingFieldMappingResolver::fromMappingContent($mappingFileContent);
        }

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-MAPPING',
            new DateTimeImmutable('2026-12-02'),
            $fieldMapping
        );

        $document = new DOMDocument();
        $document->loadXML((new ZugferdXmlGenerator())->generate($invoice));

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        return $xpath;
    }

    /**
     * @return list<string>
     */
    private function childElementNames(DOMXPath $xpath, string $parentExpression): array
    {
        $names = [];

        foreach ($xpath->query($parentExpression . '/*') ?: [] as $node) {
            $names[] = $node->localName;
        }

        return $names;
    }
}
