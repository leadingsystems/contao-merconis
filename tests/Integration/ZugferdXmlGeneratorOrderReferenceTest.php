<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingTestServices.php';

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingTestServices;
use PHPUnit\Framework\TestCase;

/**
 * Die Bestellnummer des Shops ist die Auftragsreferenz BT-14
 * (`SellerOrderReferencedDocument`); die Bestellreferenz des Käufers (BT-13)
 * bleibt leer. Ohne Bestellnummer entfällt BT-14.
 */
final class ZugferdXmlGeneratorOrderReferenceTest extends TestCase
{
    use EInvoicingTestServices;

    private const AGREEMENT = '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement';

    public function testOrderNumberIsWrittenAsSellerOrderReference(): void
    {
        $xpath = $this->generateXpath(['orderNr' => '2026121401']);

        self::assertSame(1.0, $xpath->evaluate('count(' . self::AGREEMENT . '/ram:SellerOrderReferencedDocument)'));
        self::assertSame('2026121401', $xpath->evaluate('string(' . self::AGREEMENT . '/ram:SellerOrderReferencedDocument/ram:IssuerAssignedID)'));
        self::assertSame(['IssuerAssignedID'], $this->childElementNames($xpath, self::AGREEMENT . '/ram:SellerOrderReferencedDocument'));
        self::assertSame(0.0, $xpath->evaluate('count(//ram:BuyerOrderReferencedDocument)'));
    }

    public function testOrderNumberIsTrimmed(): void
    {
        $xpath = $this->generateXpath(['orderNr' => ' 2026121402 ']);

        self::assertSame('2026121402', $xpath->evaluate('string(' . self::AGREEMENT . '/ram:SellerOrderReferencedDocument/ram:IssuerAssignedID)'));
    }

    /**
     * @dataProvider missingOrderNumberProvider
     *
     * @param array<string, mixed> $orderDataOverrides
     */
    public function testWithoutOrderNumberThereIsNoSellerOrderReference(array $orderDataOverrides, bool $removeOrderNumber): void
    {
        $xpath = $this->generateXpath($orderDataOverrides, $removeOrderNumber);

        self::assertSame(0.0, $xpath->evaluate('count(//ram:SellerOrderReferencedDocument)'));
        self::assertSame(0.0, $xpath->evaluate('count(//ram:BuyerOrderReferencedDocument)'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function missingOrderNumberProvider(): iterable
    {
        yield 'empty order number' => [['orderNr' => ''], false];
        yield 'order number with spaces only' => [['orderNr' => '   '], false];
        yield 'no order number' => [[], true];
    }

    /**
     * @param array<string, mixed> $orderDataOverrides
     */
    private function generateXpath(array $orderDataOverrides, bool $removeOrderNumber = false): DOMXPath
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $orderData = array_replace($orderData, $orderDataOverrides);

        if ($removeOrderNumber) {
            unset($orderData['orderNr']);
        }

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-ORDER-REFERENCE',
            new DateTimeImmutable('2026-12-14'),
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
