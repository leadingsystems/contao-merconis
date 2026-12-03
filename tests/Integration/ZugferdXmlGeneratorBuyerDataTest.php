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
 * CII-Pfade von BT-10, BT-46, BT-51, BG-9 (BT-56, BT-57) und der zweiten
 * Adresszeile der Lieferanschrift (BT-76) nach dem technischen Anhang
 * EN16931 des ZUGFeRD-2.5.2-Pakets.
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
            ['BuyerReference', 'SellerTradeParty', 'BuyerTradeParty'],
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
     */
    private function generateXpath(array $personalDataOverrides, string $customerNumber, ?array $mappingFileContent): DOMXPath
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');

        foreach ($personalDataOverrides as $formField => $value) {
            $orderData['customerData']['personalData'][$formField] = $value;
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
