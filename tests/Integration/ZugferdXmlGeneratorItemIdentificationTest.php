<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingTestServices.php';
require_once __DIR__ . '/../Support/EInvoicingSnapshotBackfillTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingSnapshotBackfillTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingSnapshotHookObjectRegistry;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingTestServices;
use PHPUnit\Framework\TestCase;

/**
 * Artikelkennung der Positionen über den Merconis-Hook
 * `einvoicingItemIdentification`: Ohne Callback ist BT-155 die Artikelnummer
 * der Bestellung und es entstehen keine Merkmale. Ein Callback kann BT-155
 * ersetzen oder entfernen und Merkmale (BG-32, BT-160/BT-161) ergänzen.
 */
final class ZugferdXmlGeneratorItemIdentificationTest extends TestCase
{
    use EInvoicingTestServices;

    private const PRODUCT_PATH = '//ram:IncludedSupplyChainTradeLineItem/ram:SpecifiedTradeProduct';

    private const FIRST_HOOK_CLASS = 'Test\ItemIdentificationHook';

    private const SECOND_HOOK_CLASS = 'Test\SecondItemIdentificationHook';

    private bool $hooksExisted = false;

    private mixed $originalHooks = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hooksExisted = array_key_exists('MERCONIS_HOOKS', $GLOBALS);
        $this->originalHooks = $GLOBALS['MERCONIS_HOOKS'] ?? null;
        unset($GLOBALS['MERCONIS_HOOKS']);
        EInvoicingSnapshotHookObjectRegistry::$hookObjects = [];
    }

    protected function tearDown(): void
    {
        if ($this->hooksExisted) {
            $GLOBALS['MERCONIS_HOOKS'] = $this->originalHooks;
        } else {
            unset($GLOBALS['MERCONIS_HOOKS']);
        }

        EInvoicingSnapshotHookObjectRegistry::$hookObjects = [];

        parent::tearDown();
    }

    public function testWithoutListenerTheArticleNumberOfTheOrderRemainsAndNoAttributesArise(): void
    {
        $invoice = $this->buildInvoice('S1-EINV-002');
        $xpath = $this->xpathOf($invoice);

        self::assertSame(
            ['S1-EINV-002-produkt-1', 'S1-EINV-002-produkt-2', 'S1-EINV-002-produkt-3'],
            array_column($invoice->lineItems, 'sellerAssignedId')
        );
        self::assertSame([[], [], []], array_column($invoice->lineItems, 'attributes'));
        self::assertSame(
            ['S1-EINV-002-produkt-1', 'S1-EINV-002-produkt-2', 'S1-EINV-002-produkt-3'],
            $this->xpathStrings($xpath, self::PRODUCT_PATH . '/ram:SellerAssignedID')
        );
        self::assertSame(0.0, $xpath->evaluate('count(//ram:ApplicableProductCharacteristic)'));
    }

    public function testListenerReceivesThePrefillTheOrderItemAndTheOrder(): void
    {
        $receivedArguments = [];
        $this->registerHook(self::FIRST_HOOK_CLASS, static function (array $identification, array $orderItem, array $order) use (&$receivedArguments): array {
            $receivedArguments[] = [$identification, $orderItem['artNr'], $order['orderNr']];

            return $identification;
        });

        $invoice = $this->buildInvoice('S1-EINV-001');

        self::assertSame(
            [[['sellerAssignedId' => 'S1-EINV-001-produkt-1', 'attributes' => []], 'S1-EINV-001-produkt-1', '2026120293']],
            $receivedArguments
        );
        self::assertSame('S1-EINV-001-produkt-1', $invoice->lineItems[0]['sellerAssignedId']);
        self::assertSame([], $invoice->lineItems[0]['attributes']);
    }

    public function testListenerReplacesTheArticleNumberAndAddsTheProducerAttribute(): void
    {
        $this->registerHook(self::FIRST_HOOK_CLASS, static fn (array $identification): array => [
            'sellerAssignedId' => ' 32843000 ',
            'attributes' => [['name' => ' Hersteller ', 'value' => ' Grohe & Söhne ']],
        ]);

        $invoice = $this->buildInvoice('S1-EINV-001');
        $xpath = $this->xpathOf($invoice);

        self::assertSame('32843000', $invoice->lineItems[0]['sellerAssignedId']);
        self::assertSame([['name' => 'Hersteller', 'value' => 'Grohe & Söhne']], $invoice->lineItems[0]['attributes']);
        self::assertSame('32843000', $xpath->evaluate('string(' . self::PRODUCT_PATH . '/ram:SellerAssignedID)'));
        self::assertSame('Hersteller', $xpath->evaluate('string(' . self::PRODUCT_PATH . '/ram:ApplicableProductCharacteristic/ram:Description)'));
        self::assertSame('Grohe & Söhne', $xpath->evaluate('string(' . self::PRODUCT_PATH . '/ram:ApplicableProductCharacteristic/ram:Value)'));
        self::assertSame(
            ['SellerAssignedID', 'Name', 'ApplicableProductCharacteristic'],
            $this->childElementNames($xpath, self::PRODUCT_PATH)
        );
        self::assertSame(
            ['Description', 'Value'],
            $this->childElementNames($xpath, self::PRODUCT_PATH . '/ram:ApplicableProductCharacteristic')
        );
        self::assertSame(0.0, $xpath->evaluate('count(//ram:SellerAssignedID[. = "S1-EINV-001-produkt-1"])'));
    }

    /**
     * @dataProvider emptySellerAssignedIdProvider
     */
    public function testEmptyArticleNumberOfTheListenerOmitsBt155(mixed $sellerAssignedId): void
    {
        $this->registerHook(self::FIRST_HOOK_CLASS, static fn (array $identification): array => [
            'sellerAssignedId' => $sellerAssignedId,
            'attributes' => [['name' => 'Hersteller', 'value' => 'Geberit']],
        ]);

        $invoice = $this->buildInvoice('S1-EINV-001');
        $xpath = $this->xpathOf($invoice);

        self::assertNull($invoice->lineItems[0]['sellerAssignedId']);
        self::assertSame(0.0, $xpath->evaluate('count(' . self::PRODUCT_PATH . '/ram:SellerAssignedID)'));
        self::assertSame('S1-EINV-001: Produkt 1: 19%', $xpath->evaluate('string(' . self::PRODUCT_PATH . '/ram:Name)'));
        self::assertSame('Geberit', $xpath->evaluate('string(' . self::PRODUCT_PATH . '/ram:ApplicableProductCharacteristic/ram:Value)'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function emptySellerAssignedIdProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'spaces only' => ['   '];
        yield 'null' => [null];
    }

    public function testAttributesWithoutNameOrValueAreOmitted(): void
    {
        $this->registerHook(self::FIRST_HOOK_CLASS, static fn (array $identification): array => [
            'sellerAssignedId' => $identification['sellerAssignedId'],
            'attributes' => [
                ['name' => 'Hersteller', 'value' => ''],
                ['name' => '', 'value' => 'Grohe'],
                ['name' => 'Hersteller', 'value' => '   '],
                ['value' => 'Grohe'],
                'Hersteller: Grohe',
                ['name' => 'Farbe', 'value' => 'chrom'],
            ],
        ]);

        $invoice = $this->buildInvoice('S1-EINV-001');
        $xpath = $this->xpathOf($invoice);

        self::assertSame([['name' => 'Farbe', 'value' => 'chrom']], $invoice->lineItems[0]['attributes']);
        self::assertSame(1.0, $xpath->evaluate('count(//ram:ApplicableProductCharacteristic)'));
        self::assertSame('S1-EINV-001-produkt-1', $xpath->evaluate('string(' . self::PRODUCT_PATH . '/ram:SellerAssignedID)'));
    }

    public function testSeveralListenersRunInSequence(): void
    {
        $this->registerHook(self::FIRST_HOOK_CLASS, static fn (array $identification): array => [
            'sellerAssignedId' => 'FIRST-' . $identification['sellerAssignedId'],
            'attributes' => [['name' => 'Hersteller', 'value' => 'Grohe']],
        ]);
        $this->registerHook(self::SECOND_HOOK_CLASS, static function (array $identification): array {
            $identification['sellerAssignedId'] .= '-SECOND';
            $identification['attributes'][] = ['name' => 'Serie', 'value' => 'Eurosmart'];

            return $identification;
        });

        $invoice = $this->buildInvoice('S1-EINV-001');

        self::assertSame('FIRST-S1-EINV-001-produkt-1-SECOND', $invoice->lineItems[0]['sellerAssignedId']);
        self::assertSame(
            [['name' => 'Hersteller', 'value' => 'Grohe'], ['name' => 'Serie', 'value' => 'Eurosmart']],
            $invoice->lineItems[0]['attributes']
        );
        self::assertSame(
            ['Hersteller', 'Serie'],
            $this->xpathStrings($this->xpathOf($invoice), self::PRODUCT_PATH . '/ram:ApplicableProductCharacteristic/ram:Description')
        );
    }

    /**
     * Die Bezeichnung (BT-153) fällt ohne Produkttitel weiterhin auf die
     * Artikelnummer der Bestellung zurück, auch wenn ein Callback BT-155
     * entfernt.
     */
    public function testItemNameStillFallsBackToTheArticleNumberOfTheOrder(): void
    {
        $this->registerHook(self::FIRST_HOOK_CLASS, static fn (array $identification): array => [
            'sellerAssignedId' => '',
            'attributes' => [],
        ]);
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $itemKey = array_key_first($orderData['items']);
        unset(
            $orderData['items'][$itemKey]['extendedInfo']['_productTitle_customerLanguage'],
            $orderData['items'][$itemKey]['extendedInfo']['_productTitle'],
            $orderData['items'][$itemKey]['productTitle']
        );

        $invoice = $this->createBuilderWithHooks()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-ITEM-ID',
            new DateTimeImmutable('2026-12-14'),
            $fieldMapping
        );

        self::assertSame('S1-EINV-001-produkt-1', $invoice->lineItems[0]['name']);
        self::assertNull($invoice->lineItems[0]['sellerAssignedId']);
    }

    public function testListenerWithoutArrayResultFails(): void
    {
        $this->registerHook(self::FIRST_HOOK_CLASS, static fn (array $identification): ?array => null);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The callback Test\ItemIdentificationHook::provideItemIdentification of the Merconis hook "einvoicingItemIdentification" must return an array.');

        $this->buildInvoice('S1-EINV-001');
    }

    private function registerHook(string $hookClass, \Closure $provideItemIdentification): void
    {
        $GLOBALS['MERCONIS_HOOKS'][SemanticInvoiceBuilder::ITEM_IDENTIFICATION_HOOK][] = [$hookClass, 'provideItemIdentification'];
        EInvoicingSnapshotHookObjectRegistry::$hookObjects[$hookClass] = new class($provideItemIdentification) {
            public function __construct(private readonly \Closure $provideItemIdentification)
            {
            }

            /**
             * @param array<string, mixed> $identification
             * @param array<string, mixed> $orderItem
             * @param array<string, mixed> $order
             */
            public function provideItemIdentification(array $identification, array $orderItem, array $order): mixed
            {
                return ($this->provideItemIdentification)($identification, $orderItem, $order);
            }
        };
    }

    private function createBuilderWithHooks(): SemanticInvoiceBuilder
    {
        return new SemanticInvoiceBuilder(
            $this->createPaymentAndHeaderDataResolver(),
            EInvoicingSnapshotBackfillTestSupport::configureFramework($this->createMock(ContaoFramework::class))
        );
    }

    private function buildInvoice(string $fixtureId): SemanticInvoice
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);

        return $this->createBuilderWithHooks()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-ITEM-ID',
            new DateTimeImmutable('2026-12-14'),
            $fieldMapping
        );
    }

    private function xpathOf(SemanticInvoice $invoice): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadXML((new ZugferdXmlGenerator())->generate($invoice));

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        return $xpath;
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
    private function childElementNames(DOMXPath $xpath, string $parentExpression): array
    {
        $names = [];

        foreach ($xpath->query($parentExpression . '/*') ?: [] as $node) {
            $names[] = $node->localName;
        }

        return $names;
    }
}
