<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/StandardInvoiceScriptTestSupport.php';

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use horstoeko\zugferd\ZugferdDocumentPdfReader;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingShopSettingsCallbacks;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\PdfTextRecorder;
use LeadingSystems\MerconisBundle\Tests\Support\StandardInvoiceScriptTestEnvironment;
use Merconis\Core\ls_shop_generalHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Konsistenz der mitgelieferten Standard-PDF-Rechnung mit der E-Rechnung
 * derselben Bestellung und desselben Rechnungsdatensatzes
 * (`spec/product/11-messaging-system.md`, Abschnitt 6.5, "Übereinstimmung
 * mit der E-Rechnung"; `spec/product/27-e-invoicing.md`, Abschnitt 3.4).
 *
 * Das Script läuft unverändert mit einer TCPDF-Instanz, die jeden
 * ausgegebenen Text aufzeichnet. Die E-Rechnung entsteht über die
 * Script-Schnittstelle aus genau dem Datensatz, den das Script abgerufen
 * hat; verglichen werden die gedruckten Texte mit den Werten des
 * eingebetteten CII-XML.
 */
final class StandardInvoiceScriptConsistencyTest extends TestCase
{
    use StandardInvoiceScriptTestEnvironment;

    private const INVOICE_NUMBER = 'RE-2026-0901';

    private const INFO_BLOCK_VALUE_X = 181.0;

    private const TOTALS_VALUE_X = 153.0;

    private const DELIVERY_DATE_OVERRIDE = '2026-11-20';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStandardInvoiceScriptEnvironment();
    }

    protected function tearDown(): void
    {
        $this->tearDownStandardInvoiceScriptEnvironment();

        parent::tearDown();
    }

    /**
     * Nettomodus: S7-EINV-005 (Kundennummer, Lieferantennummer, Vorlage
     * für den Verwendungszweck). Bruttomodus: S7-EINV-002 (BT-114 ungleich
     * 0). Der Status "bezahlt" wird über die Statusdimension 2 der
     * Bestellung gesteuert.
     *
     * @return iterable<string, array{string, bool, bool, bool}>
     */
    public static function variantProvider(): iterable
    {
        foreach (['net' => 'S7-EINV-005', 'gross' => 'S7-EINV-002'] as $mode => $fixtureId) {
            foreach ([false, true] as $paid) {
                foreach ([false, true] as $deliveryDateOverride) {
                    yield sprintf(
                        '%s, %s, %s',
                        $mode,
                        $paid ? 'paid' : 'open',
                        $deliveryDateOverride ? 'with delivery date override' : 'without delivery date override'
                    ) => [$fixtureId, $mode === 'gross', $paid, $deliveryDateOverride];
                }
            }
        }
    }

    /**
     * @dataProvider variantProvider
     */
    #[DataProvider('variantProvider')]
    public function testStandardInvoiceMatchesTheEInvoiceOfTheSameInvoiceRecord(
        string $fixtureId,
        bool $grossMode,
        bool $paid,
        bool $deliveryDateOverride,
    ): void {
        $this->loadFixture($fixtureId);
        $this->setPaidStatus($paid);

        if ($deliveryDateOverride) {
            $this->orderData['einvoicingDeliveryDate'] = (string) (new DateTimeImmutable(self::DELIVERY_DATE_OVERRIDE))->getTimestamp();
        }

        $this->bootScriptContainer();

        $script = $this->runStandardInvoiceScript(self::INVOICE_NUMBER);
        $invoiceRecord = $script->usedInvoiceRecord();
        self::assertNotNull($invoiceRecord);
        $pdf = $script->pdfTexts;
        self::assertInstanceOf(PdfTextRecorder::class, $pdf);

        $eInvoice = $this->invoiceRecordService->generateHybridDocument($invoiceRecord);
        $xmlContent = (string) ZugferdDocumentPdfReader::getXmlFromContent($eInvoice->pdfContent);
        self::assertSame(trim($eInvoice->xmlContent), trim($xmlContent));
        $xpath = $this->createXPath($xmlContent);

        self::assertSame($grossMode, (bool) $this->orderData['taxInclusive']);

        // Rechnungsnummer, Rechnungsdatum, Leistungsdatum
        self::assertSame($this->xmlValue($xpath, '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:ID'), $this->infoBlockValue($pdf, 'miscText077'));
        self::assertSame(self::INVOICE_NUMBER, $this->infoBlockValue($pdf, 'miscText077'));
        self::assertSame(
            $this->formatXmlDate($this->xmlValue($xpath, '//rsm:ExchangedDocument/ram:IssueDateTime/udt:DateTimeString')),
            $this->infoBlockValue($pdf, 'miscText078')
        );
        self::assertSame('03.12.2026', $this->infoBlockValue($pdf, 'miscText078'));
        self::assertSame(
            $this->formatXmlDate($this->xmlValue($xpath, '//ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime/udt:DateTimeString')),
            $pdf->valueInRowOf('Leistungsdatum', self::INFO_BLOCK_VALUE_X)
        );
        self::assertSame($deliveryDateOverride ? '20.11.2026' : '03.12.2026', $pdf->valueInRowOf('Leistungsdatum', self::INFO_BLOCK_VALUE_X));

        // Kundennummer (BT-46) und Lieferantennummer (BT-29)
        self::assertSame(
            $this->optionalXmlValue($xpath, '//ram:BuyerTradeParty/ram:ID') ?? '-',
            $this->infoBlockValue($pdf, 'miscText079')
        );
        self::assertSame(
            $this->optionalXmlValue($xpath, '//ram:SellerTradeParty/ram:ID'),
            $pdf->valueInRowOf('Lieferanten-Nr.', self::INFO_BLOCK_VALUE_X)
        );

        // Rechnungsbetrag (BT-112 + BT-114), im Nettomodus BT-109
        $grandTotalAmount = (float) $this->xmlValue($xpath, '//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:GrandTotalAmount');
        $roundingAmount = (float) ($this->optionalXmlValue($xpath, '//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:RoundingAmount') ?? '0');
        self::assertSame(
            ls_shop_generalHelper::outputPrice(round($grandTotalAmount + $roundingAmount, 2)),
            $this->totalsValue($pdf, 'miscText023')
        );

        if (!$grossMode) {
            self::assertSame(
                ls_shop_generalHelper::outputPrice((float) $this->xmlValue($xpath, '//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:TaxBasisTotalAmount')),
                $this->totalsValue($pdf, 'miscText051')
            );
        }

        // Steuer je Satz (BT-117)
        $taxRowLabelPrefix = html_entity_decode($GLOBALS['TL_LANG']['MSC']['ls_shop'][$grossMode ? 'miscText052' : 'miscText053'], ENT_COMPAT, 'UTF-8');
        $taxRows = 0;

        foreach ($xpath->query('//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax') as $tradeTax) {
            $taxRate = (float) $xpath->evaluate('string(ram:RateApplicablePercent)', $tradeTax);
            $taxLabel = $taxRowLabelPrefix . ' (' . ls_shop_generalHelper::outputNumber($taxRate, 2, ',', '.') . ' %)';

            self::assertSame(
                ls_shop_generalHelper::outputPrice((float) $xpath->evaluate('string(ram:CalculatedAmount)', $tradeTax)),
                $pdf->valueInRowOf($taxLabel, self::TOTALS_VALUE_X),
                $taxLabel
            );
            ++$taxRows;
        }

        self::assertGreaterThan(0, $taxRows);

        // Zahlungsangaben: Text, Fälligkeitsdatum, bezahlter Betrag, Zahlbetrag
        self::assertContains($this->xmlValue($xpath, '//ram:SpecifiedTradePaymentTerms/ram:Description'), $pdf->texts());
        $dueDate = $this->optionalXmlValue($xpath, '//ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime/udt:DateTimeString');
        $dueDateTexts = array_values(array_filter($pdf->texts(), static fn (string $text): bool => str_starts_with($text, 'Fällig am')));
        $prepaidAmount = $this->optionalXmlValue($xpath, '//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:TotalPrepaidAmount');

        if ($paid) {
            self::assertNull($dueDate);
            self::assertSame([], $dueDateTexts);
            self::assertSame('Der Rechnungsbetrag ist bereits beglichen.', $this->xmlValue($xpath, '//ram:SpecifiedTradePaymentTerms/ram:Description'));
            self::assertNotNull($prepaidAmount);
            self::assertSame(ls_shop_generalHelper::outputPrice((float) $prepaidAmount), $pdf->valueInRowOf('Bereits bezahlt', self::TOTALS_VALUE_X));
            self::assertSame(
                ls_shop_generalHelper::outputPrice((float) $this->xmlValue($xpath, '//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:DuePayableAmount')),
                $pdf->valueInRowOf('Zahlbetrag', self::TOTALS_VALUE_X)
            );
            self::assertSame('0,00 €', $pdf->valueInRowOf('Zahlbetrag', self::TOTALS_VALUE_X));
        } else {
            self::assertNotNull($dueDate);
            self::assertSame(['Fällig am: ' . $this->formatXmlDate($dueDate)], $dueDateTexts);
            self::assertSame(['Fällig am: 17.12.2026'], $dueDateTexts);
            self::assertNull($prepaidAmount);
            self::assertNull($pdf->valueInRowOf('Bereits bezahlt', self::TOTALS_VALUE_X));
            self::assertNull($pdf->valueInRowOf('Zahlbetrag', self::TOTALS_VALUE_X));
        }

        // Konten und Verwendungszweck (BT-83)
        $expectedAccountLines = [];

        foreach ($xpath->query('//ram:SpecifiedTradeSettlementPaymentMeans[ram:PayeePartyCreditorFinancialAccount]') as $paymentMeans) {
            $accountDetails = ['IBAN: ' . $xpath->evaluate('string(ram:PayeePartyCreditorFinancialAccount/ram:IBANID)', $paymentMeans)];
            $bic = $xpath->evaluate('string(ram:PayeeSpecifiedCreditorFinancialInstitution/ram:BICID)', $paymentMeans);
            $accountName = $xpath->evaluate('string(ram:PayeePartyCreditorFinancialAccount/ram:AccountName)', $paymentMeans);

            if ($bic !== '') {
                $accountDetails[] = 'BIC: ' . $bic;
            }

            if ($accountName !== '') {
                $accountDetails[] = 'Kontoinhaber: ' . $accountName;
            }

            $expectedAccountLines[] = implode(', ', $accountDetails);
        }

        self::assertNotSame([], $expectedAccountLines);
        self::assertSame(
            $expectedAccountLines,
            array_values(array_filter($pdf->texts(), static fn (string $text): bool => str_starts_with($text, 'IBAN: ')))
        );
        self::assertSame(
            ['Verwendungszweck: ' . $this->xmlValue($xpath, '//ram:ApplicableHeaderTradeSettlement/ram:PaymentReference')],
            array_values(array_filter($pdf->texts(), static fn (string $text): bool => str_starts_with($text, 'Verwendungszweck: ')))
        );
    }

    /**
     * Produkttitel und Artikelnummer in der Speicherform von Contao (Felder
     * mit `decodeEntities`: `<` als `&#60;`, `&amp;` aus Importen). Die
     * Standard-PDF liest die Positionsdaten aus der Bestellung und dekodiert
     * sie selbst; Positionsname und Artikelnummer stimmen mit BT-153 und
     * BT-155 der E-Rechnung überein.
     */
    public function testItemNameAndArticleNumberOfTheStandardInvoiceMatchTheEInvoiceForStoredEntities(): void
    {
        $this->loadFixture('S7-EINV-005');
        $itemKey = array_key_first($this->orderData['items']);
        $storedTitle = 'Fitting &#60;DN 50> &amp; Dichtung';
        $storedArticleNumber = 'FIT&#60;50>&amp;D';
        $this->orderData['items'][$itemKey]['productTitle'] = $storedTitle;
        $this->orderData['items'][$itemKey]['artNr'] = $storedArticleNumber;
        $this->orderData['items'][$itemKey]['extendedInfo']['_productTitle'] = $storedTitle;
        $this->orderData['items'][$itemKey]['extendedInfo']['_productTitle_customerLanguage'] = $storedTitle;
        $this->orderData['items'][$itemKey]['extendedInfo']['_code'] = $storedArticleNumber;
        $this->orderData['items'][$itemKey]['extendedInfo']['_hasCode'] = true;

        $this->bootScriptContainer();

        $script = $this->runStandardInvoiceScript(self::INVOICE_NUMBER);
        $invoiceRecord = $script->usedInvoiceRecord();
        self::assertNotNull($invoiceRecord);
        $pdf = $script->pdfTexts;
        self::assertInstanceOf(PdfTextRecorder::class, $pdf);

        $xpath = $this->createXPath($this->invoiceRecordService->generateXmlDocument($invoiceRecord)->xmlContent);
        $productPath = '//ram:IncludedSupplyChainTradeLineItem[1]/ram:SpecifiedTradeProduct';
        $itemName = $this->xmlValue($xpath, $productPath . '/ram:Name');
        $articleNumber = $this->xmlValue($xpath, $productPath . '/ram:SellerAssignedID');

        self::assertSame('Fitting <DN 50> & Dichtung', $itemName);
        self::assertSame('FIT<50>&D', $articleNumber);
        self::assertSame($itemName, $invoiceRecord->lineItems[0]['name']);
        self::assertSame($articleNumber, $invoiceRecord->lineItems[0]['sellerAssignedId']);
        self::assertContains($itemName . ' (' . $articleNumber . ')', $pdf->texts());
    }

    /**
     * Festlegung "bezahlt" über Statusdimension 2 mit dem Wert `payed`;
     * offen heißt: Die Bestellung hat diesen Wert nicht.
     */
    private function setPaidStatus(bool $paid): void
    {
        EInvoicingConfigStub::$values[EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD] = '2';
        EInvoicingConfigStub::$values[EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD] = serialize(['payed']);
        $this->orderData['status02'] = $paid ? 'payed' : 'notPayed';
    }

    private function infoBlockValue(PdfTextRecorder $pdf, string $coreLabelKey): ?string
    {
        return $pdf->valueInRowOf(
            html_entity_decode($GLOBALS['TL_LANG']['MSC']['ls_shop'][$coreLabelKey], ENT_COMPAT, 'UTF-8'),
            self::INFO_BLOCK_VALUE_X
        );
    }

    private function totalsValue(PdfTextRecorder $pdf, string $coreLabelKey): ?string
    {
        return $pdf->valueInRowOf(
            html_entity_decode($GLOBALS['TL_LANG']['MSC']['ls_shop'][$coreLabelKey], ENT_COMPAT, 'UTF-8'),
            self::TOTALS_VALUE_X
        );
    }

    private function createXPath(string $xmlContent): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadXML($xmlContent);

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
        $xpath->registerNamespace('udt', 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100');

        return $xpath;
    }

    private function xmlValue(DOMXPath $xpath, string $expression): string
    {
        $value = $this->optionalXmlValue($xpath, $expression);
        self::assertNotNull($value, $expression);

        return $value;
    }

    private function optionalXmlValue(DOMXPath $xpath, string $expression): ?string
    {
        $nodes = $xpath->query($expression);

        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        return trim((string) $nodes->item(0)?->textContent);
    }

    private function formatXmlDate(string $xmlDate): string
    {
        $date = DateTimeImmutable::createFromFormat('!Ymd', $xmlDate);
        self::assertInstanceOf(DateTimeImmutable::class, $date, $xmlDate);

        return $date->format('d.m.Y');
    }
}
