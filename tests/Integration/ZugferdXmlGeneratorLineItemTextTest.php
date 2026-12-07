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
 * CII-Ausgabe von Positionsname (BT-153) und Artikelnummer (BT-155) als
 * eingegebener Text (`spec/product/27-e-invoicing.md`, Abschnitt 3.8, "Form
 * der Textangaben"). Produkttitel und Artikelnummer speichert Contao mit
 * `decodeEntities` (`<` als `&#60;`); `&amp;` kann aus Importen stammen.
 */
final class ZugferdXmlGeneratorLineItemTextTest extends TestCase
{
    use EInvoicingTestServices;

    private const PRODUCT_PATH = '//ram:IncludedSupplyChainTradeLineItem/ram:SpecifiedTradeProduct';

    public function testWritesStoredEntitiesOfItemNameAndArticleNumberDecoded(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $itemKey = array_key_first($orderData['items']);
        $orderData['items'][$itemKey]['extendedInfo']['_productTitle_customerLanguage'] = 'Fitting &#60;DN 50> &amp; Dichtung';
        $orderData['items'][$itemKey]['artNr'] = 'FIT&#60;50>&amp;D';

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0001',
            new DateTimeImmutable('2026-10-08'),
            $fieldMapping
        );
        $xmlContent = (new ZugferdXmlGenerator())->generate($invoice);

        $document = new DOMDocument();
        $document->loadXML($xmlContent);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        self::assertSame('Fitting <DN 50> & Dichtung', $xpath->evaluate('string(' . self::PRODUCT_PATH . '/ram:Name)'));
        self::assertSame('FIT<50>&D', $xpath->evaluate('string(' . self::PRODUCT_PATH . '/ram:SellerAssignedID)'));
        self::assertStringContainsString('Fitting &lt;DN 50&gt; &amp; Dichtung', $xmlContent);
        self::assertStringNotContainsString('&amp;#60;', $xmlContent);
        self::assertStringNotContainsString('&amp;amp;', $xmlContent);
    }
}
