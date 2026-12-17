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
 * Steuerkennung des Verkäufers im XML (Spec 27, Abschnitte 3.3 und 6.1;
 * Impl 0041): genau die USt-IdNr. (BT-31) mit `schemeID="VA"`, keine
 * Steuernummer (BT-32).
 */
final class ZugferdXmlGeneratorSellerTaxRegistrationTest extends TestCase
{
    private const SELLER_TAX_REGISTRATION_ID = '//ram:SellerTradeParty/ram:SpecifiedTaxRegistration/ram:ID';

    /**
     * @dataProvider fixtureProvider
     */
    public function testSellerHasOnlyTheVatIdentifierAsTaxRegistration(string $fixtureId): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);

        $invoice = (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            (string) $orderData['orderNr'],
            new DateTimeImmutable('2026-12-11'),
            $fieldMapping
        );

        $document = new DOMDocument();
        $document->loadXML((new ZugferdXmlGenerator())->generate($invoice));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        $registrations = [];

        foreach ($xpath->query(self::SELLER_TAX_REGISTRATION_ID) ?: [] as $node) {
            $registrations[] = [$node->getAttribute('schemeID'), trim($node->textContent)];
        }

        self::assertSame([['VA', (string) $shopSettings['ls_shop_ownVATID']]], $registrations);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fixtureProvider(): iterable
    {
        foreach ([
            'S1-EINV-001', 'S1-EINV-002', 'S1-EINV-003', 'S2-EINV-006', 'S2-EINV-010',
            'S3-EINV-001', 'S3-EINV-002', 'S4-EINV-001', 'S4-EINV-002', 'S4-EINV-003',
            'S4-EINV-004', 'S4-EINV-006', 'S6-EINV-001', 'S6-EINV-002', 'S6-EINV-003',
            'S6-EINV-004', 'S3-EINV-003', 'S3-EINV-004', 'S3-EINV-005', 'S4-EINV-007',
        ] as $fixtureId) {
            yield $fixtureId => [$fixtureId];
        }
    }
}
