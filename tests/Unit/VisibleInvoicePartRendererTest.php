<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';
require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingMultiPageOrderBuilder.php';
require_once __DIR__ . '/../Support/EInvoicingVisiblePartTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingVisibleCommentResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;
use LeadingSystems\MerconisBundle\EInvoicing\Service\VisibleInvoicePartRenderer;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdHybridPdfGenerator;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingCountriesStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFailureTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingMultiPageOrderBuilder;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingVisiblePartTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sichtbarer Teil der E-Rechnung im Layout der Standard-Rechnung
 * (`spec/product/27-e-invoicing.md`, Abschnitte 3.4 und 3.9; Impl 0039,
 * Entscheidung "Tests"). Die Rechnungsmodelle entstehen mit dem
 * `SemanticInvoiceBuilder` aus den Fixture-Bestellungen.
 */
final class VisibleInvoicePartRendererTest extends TestCase
{
    private const INVOICE_DATE = '2026-12-03';
    private const MULTI_PAGE_ITEM_COUNT = 26;

    private string $projectDir;

    private bool $languageStringsExisted = false;

    private mixed $originalLanguageStrings = null;

    private mixed $originalLanguage = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = sys_get_temp_dir() . '/merconis-visible-part-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);
        $this->languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $this->originalLanguageStrings = $GLOBALS['TL_LANG'] ?? null;
        $this->originalLanguage = $GLOBALS['TL_LANGUAGE'] ?? null;
        $GLOBALS['TL_LANGUAGE'] = 'en';
        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingConfigStub::$values = ['dateFormat' => 'd.m.Y'];
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);

        if ($this->languageStringsExisted) {
            $GLOBALS['TL_LANG'] = $this->originalLanguageStrings;
        } else {
            unset($GLOBALS['TL_LANG']);
        }

        if ($this->originalLanguage === null) {
            unset($GLOBALS['TL_LANGUAGE']);
        } else {
            $GLOBALS['TL_LANGUAGE'] = $this->originalLanguage;
        }

        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingConfigStub::$values = [];

        parent::tearDown();
    }

    public function testNetOutputShowsAdditionalTaxBetweenTotalAndInvoiceAmount(): void
    {
        $text = $this->renderFixtureText('S1-EINV-001');

        $this->assertTextOrder([
            'Artikelbezeichnung Einzelpreis Menge Preis Steuersatz',
            'S1-EINV-001: Produkt 1: 19% (S1-EINV-001-produkt-1) 10,00 EUR/Stück 1,00 10,00 EUR 19,00 %',
            'Gesamtwarenwert 10,00 EUR',
            'Zahlung per Vorauskasse: keine Dynamik 0,00 EUR 19,00 %',
            'Versand per Selbstabholung: Keine Dynamik 0,00 EUR 19,00 %',
            'Gesamtbetrag 10,00 EUR',
            'zzgl. MwSt. (19,00 %) 1,90 EUR',
            'Rechnungsbetrag 11,90 EUR',
        ], $text);
        self::assertStringNotContainsString('enth. MwSt.', $text);
    }

    public function testGrossOutputShowsIncludedTaxAfterInvoiceAmount(): void
    {
        $text = $this->renderFixtureText('S6-EINV-002');

        $this->assertTextOrder([
            '9,99 EUR/Stück 3,00 29,97 EUR 19,00 %',
            '4,99 EUR/Stück 1,00 4,99 EUR 7,00 %',
            'Gesamtwarenwert 39,95 EUR',
            'Versand per Standardversand: niedrigster Satz 5,90 EUR 7,00 %',
            'Rechnungsbetrag 45,85 EUR',
            'enth. MwSt. (19,00 %) 5,58 EUR',
            'enth. MwSt. (7,00 %) 0,71 EUR',
        ], $text);
        self::assertStringNotContainsString('Gesamtbetrag', $text);
        self::assertStringNotContainsString('zzgl. MwSt.', $text);
    }

    public function testIntraCommunitySupplyShowsExemptionTextWithBothVatIdsInsteadOfTaxLines(): void
    {
        $text = $this->renderFixtureText('S4-EINV-001');

        $this->assertTextOrder([
            'Gesamtbetrag 10,00 EUR',
            'Steuerfrei nach § 4 Nr. 1b UstG, USt-IdNr. des Verkäufers: DE123456789, USt-IdNr. des Käufers: FR82542065479',
            'Rechnungsbetrag 10,00 EUR',
        ], $text);
        self::assertStringNotContainsString('MwSt.', $text);
    }

    public function testExportWithVatIdExemptionShowsNeitherExemptionTextNorTaxLines(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S4-EINV-006');
        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        self::assertSame(['G'], array_values(array_unique(array_column($invoice->lineItems, 'taxCategoryCode'))));
        self::assertStringNotContainsString('Steuerfrei', $text);
        self::assertStringNotContainsString('MwSt.', $text);
        $this->assertTextOrder(['Gesamtbetrag 10,00 EUR', 'Rechnungsbetrag 10,00 EUR'], $text);
    }

    public function testExportWithoutVatIdShowsZeroTaxLineButNoExemptionText(): void
    {
        $text = $this->renderFixtureText('S4-EINV-003');

        $this->assertTextOrder(['Gesamtbetrag 10,00 EUR', 'zzgl. MwSt. (0,00 %) 0,00 EUR', 'Rechnungsbetrag 10,00 EUR'], $text);
        self::assertStringNotContainsString('Steuerfrei', $text);
    }

    public function testZeroRateTaxLineAppearsWithZeroAmount(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S4-EINV-004');
        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        self::assertSame([['Z', 0.0]], array_map(
            static fn (array $taxSummary): array => [$taxSummary['taxCategoryCode'], $taxSummary['taxAmount']],
            $invoice->taxSummaries
        ));
        $this->assertTextOrder(['Gesamtbetrag 10,00 EUR', 'zzgl. MwSt. (0,00 %) 0,00 EUR', 'Rechnungsbetrag 10,00 EUR'], $text);
    }

    /**
     * Fall #24 (Spec 27, Abschnitte 3.9 und 12.75): Bei Reverse Charge (AE)
     * erscheint die Steuerzeile mit 0,00, aber weder der Befreiungstext der
     * Standard-Rechnung noch der Befreiungsgrund (BT-120) des XML.
     */
    public function testReverseChargeShowsZeroTaxLineButNoExemptionText(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S4-EINV-007');
        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        self::assertSame([['AE', 0.0]], array_map(
            static fn (array $taxSummary): array => [$taxSummary['taxCategoryCode'], $taxSummary['taxAmount']],
            $invoice->taxSummaries
        ));
        self::assertNotSame('', trim((string) $invoice->taxSummaries[0]['exemptionReason']));
        $this->assertTextOrder(['LS-Firma GmbH', 'LS-Vorname LS-Nachname', 'Gesamtbetrag 10,00 EUR', 'zzgl. MwSt. (0,00 %) 0,00 EUR', 'Rechnungsbetrag 10,00 EUR'], $text);
        self::assertStringNotContainsString('Steuerfrei', $text);
        self::assertStringNotContainsString((string) $invoice->taxSummaries[0]['exemptionReason'], $text);
    }

    public function testTaxLinesAppearPerCategoryAndRate(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-003');
        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        self::assertCount(2, $invoice->taxSummaries);
        $this->assertTextOrder([
            'Gesamtbetrag 20,00 EUR',
            'zzgl. MwSt. (19,00 %) 1,90 EUR',
            'zzgl. MwSt. (7,00 %) 0,70 EUR',
            'Rechnungsbetrag 22,60 EUR',
        ], $text);
    }

    public function testPaymentTermsAndDueDateFollowTheInvoiceAmountBeforeTheAdditionalInfo(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        self::assertSame('Zahlbar innerhalb von 14 Tagen netto.', $invoice->payment['termsNote']);
        $this->assertTextOrder([
            'Rechnungsbetrag 11,90 EUR',
            'Zahlungsbedingung: Zahlbar innerhalb von 14 Tagen netto.',
            'Fällig am: 17.12.2026',
            'Vorauskasse: keine Dynamik: Zusaetzliche Information (z. B. Zahlungsbedingung)',
        ], $text);
    }

    public function testWithoutPaymentTermsNeitherTermsNorDueDateAppear(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001', paymentMethodOverrides: ['einvoicingPaymentTermsNote' => '']);
        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        self::assertNull($invoice->payment['termsNote']);
        self::assertNotNull($invoice->payment['dueDate']);
        self::assertStringNotContainsString('Zahlungsbedingung:', $text);
        self::assertStringNotContainsString('Fällig am', $text);
        $this->assertTextOrder(['Rechnungsbetrag 11,90 EUR', 'Vorauskasse: keine Dynamik: Zusaetzliche Information'], $text);
    }

    /**
     * Spec 27, Abschnitt 3.9, "Zahlung": Bei Nettoausgabe stehen
     * Zahlungsbedingung und Fälligkeitsdatum unverändert direkt unter dem
     * Rechnungsbetrag, auch nach einem Befreiungstext; darunter folgt die
     * Zusatzinfo der Zahlungsart.
     */
    public function testNetOutputShowsPaymentTermsDirectlyBelowTheInvoiceAmount(): void
    {
        $taxedText = $this->renderFixtureText('S1-EINV-001');
        $exemptText = $this->renderFixtureText('S4-EINV-001');

        self::assertStringContainsString(
            'zzgl. MwSt. (19,00 %) 1,90 EUR Rechnungsbetrag 11,90 EUR Zahlungsbedingung: Zahlbar innerhalb von 14 Tagen netto.'
            . ' Fällig am: 17.12.2026 Vorauskasse: keine Dynamik: Zusaetzliche Information',
            $taxedText
        );
        self::assertStringContainsString(
            'USt-IdNr. des Käufers: FR82542065479 Rechnungsbetrag 10,00 EUR Zahlungsbedingung: Zahlbar innerhalb von 14 Tagen netto.'
            . ' Fällig am: 17.12.2026',
            $exemptText
        );
    }

    /**
     * Spec 27, Abschnitt 3.9, "Zahlung": Bei Bruttoausgabe folgen
     * Zahlungsbedingung und Fälligkeitsdatum den Zeilen der enthaltenen
     * Umsatzsteuer, damit die Steuerangaben beim Rechnungsbetrag bleiben.
     */
    public function testGrossOutputShowsPaymentTermsAfterTheIncludedTaxLines(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S6-EINV-002');
        $html = $this->createRenderer()->render($orderData, $invoice, 'de');

        self::assertStringContainsString(
            'Rechnungsbetrag 45,85 EUR enth. MwSt. (19,00 %) 5,58 EUR enth. MwSt. (7,00 %) 0,71 EUR'
            . ' Zahlungsbedingung: Zahlbar innerhalb von 14 Tagen netto. Fällig am: 17.12.2026'
            . ' Vorauskasse: keine Dynamik: Zusaetzliche Information',
            $this->visibleText($html)
        );
        self::assertStringContainsString('</table><div class="payment-terms">', $html);
    }

    /**
     * Konstruierter Fall (Bruttoausgabe mit einer Position der
     * Steuerkategorie K): Der Befreiungstext steht nach den Steuerzeilen,
     * die Zahlungsbedingung nach dem Befreiungstext.
     */
    public function testGrossOutputShowsPaymentTermsAfterTheIncludedTaxLinesAndTheExemptionText(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S6-EINV-002');
        $invoice = $this->withFirstLineItemTaxCategory($this->withParties($invoice, [], ['vatId' => 'FR82542065479']), 'K');

        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        self::assertStringContainsString(
            'Rechnungsbetrag 45,85 EUR enth. MwSt. (19,00 %) 5,58 EUR enth. MwSt. (7,00 %) 0,71 EUR'
            . ' Steuerfrei nach § 4 Nr. 1b UstG, USt-IdNr. des Verkäufers: DE123456789, USt-IdNr. des Käufers: FR82542065479'
            . ' Zahlungsbedingung: Zahlbar innerhalb von 14 Tagen netto. Fällig am: 17.12.2026',
            $text
        );
    }

    public function testGrossOutputWithoutPaymentTermsShowsNeitherTermsNorDueDate(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S6-EINV-002', paymentMethodOverrides: ['einvoicingPaymentTermsNote' => '']);
        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        self::assertNull($invoice->payment['termsNote']);
        self::assertStringNotContainsString('Zahlungsbedingung:', $text);
        self::assertStringNotContainsString('Fällig am', $text);
        self::assertStringContainsString('enth. MwSt. (7,00 %) 0,71 EUR Vorauskasse: keine Dynamik: Zusaetzliche Information', $text);
    }

    public function testBuyerCountryNameAppearsOnlyWhenItDiffersFromTheShopCountry(): void
    {
        $domesticText = $this->renderFixtureText('S1-EINV-001');
        $foreignText = $this->renderFixtureText('S4-EINV-001');

        self::assertStringNotContainsString('Deutschland', $domesticText);
        $this->assertTextOrder(['LS-Vorname LS-Nachname', 'LS-Strasse 123', '12345 LS-Stadt', 'Frankreich', 'RECHNUNG'], $foreignText);
    }

    public function testBuyerCountryComparisonIgnoresLetterCase(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $renderer = $this->createRenderer();

        $sameCountryText = $this->visibleText($renderer->render(
            $orderData,
            $this->withParties($invoice, ['countryCode' => 'de'], ['countryCode' => 'DE']),
            'de'
        ));
        $differentCountryText = $this->visibleText($renderer->render(
            $orderData,
            $this->withParties($invoice, ['countryCode' => 'de'], ['countryCode' => 'fr']),
            'de'
        ));

        self::assertStringNotContainsString('Deutschland', $sameCountryText);
        $this->assertTextOrder(['12345 LS-Stadt', 'Frankreich', 'RECHNUNG'], $differentCountryText);
    }

    public function testBuyerAddressLine2FillsTheLineBeforePostalCodeAndUnknownCountryShowsItsCode(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $text = $this->visibleText($this->createRenderer()->render(
            $orderData,
            $this->withParties($invoice, [], ['addressLine2' => 'Hinterhaus', 'countryCode' => 'IT']),
            'de'
        ));

        $this->assertTextOrder(['LS-Vorname LS-Nachname', 'LS-Strasse 123', 'Hinterhaus', '12345 LS-Stadt', 'IT', 'RECHNUNG'], $text);
    }

    public function testCompanyBuyerShowsCompanyAndContactPersonWithMappedStreet(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S6-EINV-004');
        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        self::assertSame('LS-Strasse 123', $invoice->buyer['street']);
        self::assertSame('LS-Adresszusatz', $invoice->buyer['addressLine2']);
        $this->assertTextOrder(['LS-Firma GmbH', 'LS-Vorname LS-Nachname', 'LS-Strasse 123', 'LS-Adresszusatz', '12345 LS-Stadt', 'RECHNUNG'], $text);
        self::assertStringNotContainsString('LS-Lagerstrasse 7', $text);
        self::assertStringNotContainsString('LS-Adresszusatz-Versand', $text);
        $this->assertTextOrder(['Kunden-Nr. 4', 'Best-Nr. ' . $orderData['orderNr']], $text);
    }

    public function testGuestOrderShowsDashAsCustomerNumber(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        $this->assertTextOrder([
            'RECHNUNG',
            'Nummer RE-VISIBLE-PART',
            'Datum 03.12.2026',
            'Kunden-Nr. -',
            'Best-Nr. ' . $orderData['orderNr'],
            'Seite {PAGENO} von {nbpg}',
        ], $text);
    }

    public function testSellerBlockAppearsWithoutBackgroundImage(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $html = $this->createRenderer()->render($orderData, $invoice, 'de');

        $this->assertTextOrder(['Merconis GmbH', 'USt-IdNr.: DE123456789', 'LS-Vorname LS-Nachname'], $this->visibleText($html));
        self::assertStringNotContainsString('background-image', $html);
    }

    #[DataProvider('sellerBlockLanguageProvider')]
    public function testSellerBlockShowsNameAddressAndVatIdWithoutTaxNumber(string $language, string $expectedVatIdLine, string $taxNumberLabel): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $html = $this->createRenderer()->render($orderData, $invoice, $language);

        self::assertMatchesRegularExpression('/<td colspan="2" class="seller-block">(.*?)<\/td>/s', $html);
        preg_match('/<td colspan="2" class="seller-block">(.*?)<\/td>/s', $html, $sellerBlockMatch);
        self::assertSame(
            ['Merconis GmbH', 'Shopstraße 1', '12345 Berlin', $expectedVatIdLine],
            array_map(
                static fn (string $line): string => html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                explode('<br>', $sellerBlockMatch[1])
            )
        );
        self::assertStringNotContainsString($taxNumberLabel, $this->visibleText($html));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function sellerBlockLanguageProvider(): iterable
    {
        yield 'de' => ['de', 'USt-IdNr.: DE123456789', 'Steuernummer'];
        yield 'en' => ['en', 'VAT ID: DE123456789', 'Tax number'];
    }

    public function testBackgroundImageReplacesTheSellerBlockOnEveryPage(): void
    {
        $backgroundImagePath = $this->projectDir . '/' . VisibleInvoicePartRenderer::BACKGROUND_IMAGE_PATH;
        mkdir(dirname($backgroundImagePath), 0775, true);
        file_put_contents($backgroundImagePath, 'GIF89a');

        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $html = $this->createRenderer()->render($orderData, $invoice, 'de');

        self::assertStringContainsString('background-image:url("' . $backgroundImagePath . '")', $html);
        self::assertMatchesRegularExpression('/@page\{[^}]*background-image:url/', $html);
        self::assertStringNotContainsString('Merconis GmbH', $this->visibleText($html));
        self::assertStringNotContainsString('USt-IdNr.:', $html);
    }

    public function testAmountsUseTheNumberFormatOfTheOrder(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-003');
        $orderData['numDecimalsPrice'] = 3;
        $orderData['decimalsSeparator'] = '.';
        $orderData['thousandsSeparator'] = "'";
        $orderData['currency'] = 'CHF';
        $orderData['totalValueOfGoods'] = '1234.5000';

        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        $this->assertTextOrder([
            "Gesamtwarenwert 1'234.500 CHF",
            'zzgl. MwSt. (19.00 %) 1.900 CHF',
            'zzgl. MwSt. (7.00 %) 0.700 CHF',
            'Rechnungsbetrag 22.600 CHF',
        ], $text);
    }

    public function testEnglishOrderLanguageUsesEnglishTextsAndCountryNames(): void
    {
        $countries = new EInvoicingCountriesStub();
        [$orderData, $invoice] = $this->buildFixtureInvoice('S4-EINV-001');
        $text = $this->visibleText($this->createRenderer($countries)->render($orderData, $invoice, 'en'));

        $this->assertTextOrder([
            'France',
            'INVOICE',
            'Number RE-VISIBLE-PART',
            'Customer no. -',
            'Order no. ' . $orderData['orderNr'],
            'Page {PAGENO} of {nbpg}',
            'Item name Unit price Quantity Price Tax rate',
            'Total invoiced value of goods 10,00 EUR',
            'Payment per Vorauskasse: keine Dynamik',
            'Total amount 10,00 EUR',
            'Tax-free according to § 4 No. 1b Value Added Tax Act, VAT ident no. of vendor: DE123456789, VAT ident no. of customer: FR82542065479',
            'Invoice amount 10,00 EUR',
            'Payment terms: Zahlbar innerhalb von 14 Tagen netto.',
            'Due date: 17.12.2026',
        ], $text);
        self::assertSame(['en'], $countries->requestedLanguages);
        self::assertSame(
            [['default', null, false], ['einvoicing', null, false], ['default', 'en', true], ['einvoicing', 'en', true]],
            EInvoicingLanguageFileLoaderStub::$calls
        );
    }

    public function testSpecialCharactersInBuyerNameAreEscaped(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001', personalDataOverrides: [
            'firstname' => '<b>Max',
            'lastname' => '& "Moritz"</b>',
        ]);
        $html = $this->createRenderer()->render($orderData, $invoice, 'de');

        self::assertStringContainsString('&lt;b&gt;Max &amp; &quot;Moritz&quot;&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>Max', $html);
    }

    public function testPaymentAdditionalInfoIsOutputAsFormattedHtml(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $orderData['paymentMethod_additionalInfo_customerLanguage'] = '<p>Bitte <strong>sofort</strong> überweisen.</p>';

        $html = $this->createRenderer()->render($orderData, $invoice, 'de');

        self::assertStringContainsString('<div class="payment-additional-info"><p>Bitte <strong>sofort</strong> überweisen.</p></div>', $html);
        self::assertStringNotContainsString('&lt;strong&gt;', $html);
    }

    public function testItemShowsVariantConfiguratorAndCustomizerReferenceAndQuantityUnit(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $itemKey = array_key_first($orderData['items']);
        $orderData['items'][$itemKey]['isVariant'] = '1';
        $orderData['items'][$itemKey]['extendedInfo']['_title_customerLanguage'] = 'Farbe: Rot';
        $orderData['items'][$itemKey]['configurator_hasValue'] = '1';
        $orderData['items'][$itemKey]['configurator_referenceNumber'] = 'CFG-1';
        $orderData['items'][$itemKey]['customizer_referenceNumber'] = 'CUS-2';
        $orderData['items'][$itemKey]['extendedInfo']['_hasQuantityUnit'] = true;
        $orderData['items'][$itemKey]['extendedInfo']['_quantityUnit_customerLanguage'] = 'Stück';

        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        self::assertStringContainsString(
            'S1-EINV-001: Produkt 1: 19% (S1-EINV-001-produkt-1) Farbe: Rot Konfigurator Ref.: CFG-1 Konfigurator Ref.: CUS-2 10,00 EUR/Stück 1,00 10,00 EUR 19,00 %',
            $text
        );
    }

    public function testItemWithoutArticleNumberShowsTheTitleOnly(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $itemKey = array_key_first($orderData['items']);
        $orderData['items'][$itemKey]['extendedInfo']['_hasCode'] = false;

        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        self::assertStringContainsString('Steuersatz S1-EINV-001: Produkt 1: 19% 10,00 EUR/Stück 1,00', $text);
        self::assertStringNotContainsString('S1-EINV-001-produkt-1', $text);
    }

    /**
     * @return iterable<string, array{0: string, 1: int|string|null, 2: string}>
     */
    public static function quantityDecimalsProvider(): iterable
    {
        yield '0 Stellen ergibt zwei' => ['5.0000', 0, '5,00'];
        yield '1 Stelle ergibt zwei' => ['2.5000', 1, '2,50'];
        yield '2 Stellen' => ['2.5000', 2, '2,50'];
        yield '3 Stellen' => ['1.1250', 3, '1,125'];
        yield '3 Stellen als Text gespeichert' => ['1.1250', '3', '1,125'];
        yield '4 Stellen' => ['1.1250', 4, '1,1250'];
        yield 'Wert fehlt ergibt zwei' => ['1.5000', null, '1,50'];
        yield 'Tausendertrennzeichen der Bestellung' => ['1234.5000', 0, '1.234,50'];
    }

    /**
     * Spec 27, Abschnitt 3.9; Impl 0043, "Menge im sichtbaren Teil": so viele
     * Nachkommastellen, wie das Produkt erlaubt, mindestens zwei, im
     * Zahlenformat der Bestellung.
     */
    #[DataProvider('quantityDecimalsProvider')]
    public function testQuantityShowsTheQuantityDecimalsOfTheProductWithAtLeastTwo(string $quantity, int|string|null $quantityDecimals, string $expectedQuantity): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $itemKey = array_key_first($orderData['items']);
        $orderData['items'][$itemKey]['quantity'] = $quantity;

        if ($quantityDecimals === null) {
            unset($orderData['items'][$itemKey]['extendedInfo']['_quantityDecimals']);
        } else {
            $orderData['items'][$itemKey]['extendedInfo']['_quantityDecimals'] = $quantityDecimals;
        }

        $html = $this->createRenderer()->render($orderData, $invoice, 'de');

        self::assertStringContainsString('<td class="col-quantity numeric">' . $expectedQuantity . '</td>', $html);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function quantityUnitProvider(): iterable
    {
        yield 'mit Einheit' => [
            ['_hasQuantityUnit' => true, '_quantityUnit' => 'Stück', '_quantityUnit_customerLanguage' => 'Stück'],
            'de',
            '10,00 EUR/Stück',
        ];
        yield 'Sprache en: Einheit in der Sprache der Bestellung' => [
            ['_hasQuantityUnit' => true, '_quantityUnit' => 'Stück', '_quantityUnit_customerLanguage' => 'piece'],
            'en',
            '10,00 EUR/piece',
        ];
        yield 'ohne Einheit' => [
            ['_hasQuantityUnit' => false, '_quantityUnit' => '', '_quantityUnit_customerLanguage' => ''],
            'de',
            '10,00 EUR',
        ];
        yield 'Freitext nur in der Sprache der Bestellung' => [
            ['_hasQuantityUnit' => false, '_quantityUnit' => '', '_quantityUnit_customerLanguage' => 'roll'],
            'en',
            '10,00 EUR/roll',
        ];
        yield 'Merkmal gesetzt, aber keine Einheit in der Sprache der Bestellung' => [
            ['_hasQuantityUnit' => true, '_quantityUnit' => 'Stück', '_quantityUnit_customerLanguage' => ''],
            'en',
            '10,00 EUR',
        ];
        yield 'Schlüssel fehlt' => [
            ['_hasQuantityUnit' => true, '_quantityUnit' => 'Stück', '_quantityUnit_customerLanguage' => null],
            'de',
            '10,00 EUR',
        ];
    }

    /**
     * Spec 27, Abschnitt 3.9: Mengeneinheit je Position aus dem
     * Bestell-Snapshot in der Sprache der Bestellung am Einzelpreis; ohne
     * Mengeneinheit erscheint keine. `null` entfernt den Schlüssel.
     *
     * @param array<string, mixed> $extendedInfoOverrides
     */
    #[DataProvider('quantityUnitProvider')]
    public function testQuantityUnitOfTheSnapshotInTheOrderLanguageFollowsTheUnitPrice(array $extendedInfoOverrides, string $language, string $expectedUnitPrice): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $itemKey = array_key_first($orderData['items']);

        foreach ($extendedInfoOverrides as $extendedInfoKey => $extendedInfoValue) {
            if ($extendedInfoValue === null) {
                unset($orderData['items'][$itemKey]['extendedInfo'][$extendedInfoKey]);
                continue;
            }

            $orderData['items'][$itemKey]['extendedInfo'][$extendedInfoKey] = $extendedInfoValue;
        }

        $html = $this->createRenderer()->render($orderData, $invoice, $language);

        self::assertStringContainsString('<td class="col-price numeric">' . $expectedUnitPrice . '</td>', $html);

        if ($language === 'en') {
            self::assertStringNotContainsString('Stück', $html);
        }
    }

    public function testChargeWithoutTaxedAmountShowsNoTaxRate(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $orderData['paymentMethod_amountTaxedWith'] = [];

        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        self::assertStringContainsString('Zahlung per Vorauskasse: keine Dynamik 0,00 EUR Versand per', $text);
    }

    public function testWithoutPaymentAdditionalInfoTheBlockIsOmitted(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $orderData['paymentMethod_additionalInfo_customerLanguage'] = '';

        $html = $this->createRenderer()->render($orderData, $invoice, 'de');

        self::assertStringNotContainsString('payment-additional-info"', $html);
        self::assertStringEndsWith('Fällig am: 17.12.2026', $this->visibleText($html));
    }

    /**
     * Spec 27, Abschnitt 3.9: Der Kommentar steht ganz am Ende, nach der
     * Zusatzinfo der Zahlungsart, ohne eigene Überschrift und unverändert.
     */
    public function testCommentOfTheCommentFileFollowsThePaymentAdditionalInfoAtTheEnd(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $orderData['paymentMethod_additionalInfo_customerLanguage'] = '<p>Bitte <strong>sofort</strong> überweisen.</p>';
        $this->writeCommentFile("<?php\n\nreturn static fn (array \$orderData, string \$language): string => '<p>Lieferung <b>frei Haus</b> für ' . \$orderData['orderNr'] . '</p>';\n");

        $html = $this->createRenderer()->render($orderData, $invoice, 'de');
        $commentHtml = '<p>Lieferung <b>frei Haus</b> für ' . $orderData['orderNr'] . '</p>';

        self::assertStringContainsString('<div class="visible-comment">' . $commentHtml . '</div></body>', $html);
        self::assertGreaterThan(strpos($html, 'class="payment-additional-info"'), strpos($html, 'class="visible-comment"'));
        $this->assertTextOrder(['Fällig am: 17.12.2026', 'Bitte sofort überweisen.'], $this->visibleText($html));
        self::assertStringEndsWith('Bitte sofort überweisen. Lieferung frei Haus für ' . $orderData['orderNr'], $this->visibleText($html));
    }

    public function testWithoutCommentFileOrWithEmptyCommentTheBlockIsOmitted(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $orderData['paymentMethod_additionalInfo_customerLanguage'] = '';

        $htmlWithoutFile = $this->createRenderer()->render($orderData, $invoice, 'de');
        $this->writeCommentFile("<?php\n\nreturn static fn (array \$orderData, string \$language): string => '';\n");
        $htmlWithEmptyComment = $this->createRenderer()->render($orderData, $invoice, 'de');

        foreach ([$htmlWithoutFile, $htmlWithEmptyComment] as $html) {
            self::assertStringNotContainsString('class="visible-comment"', $html);
            self::assertStringEndsWith('Fällig am: 17.12.2026', $this->visibleText($html));
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function whitespaceCommentProvider(): iterable
    {
        yield 'Leerzeichen' => ['   '];
        yield 'Zeilenumbrüche' => ["\n\r\n\n"];
        yield 'Leerzeichen, Tabulatoren und Zeilenumbrüche' => [" \n\t \r\n "];
    }

    /**
     * Spec 27, Abschnitt 3.9: Ein Text nur aus Leerraum wirkt wie ein leerer
     * Text; der Block entfällt ohne Fehlergrund.
     */
    #[DataProvider('whitespaceCommentProvider')]
    public function testCommentOfOnlyWhitespaceOmitsTheBlockWithoutFailureReason(string $whitespaceComment): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $orderData['paymentMethod_additionalInfo_customerLanguage'] = '';
        $this->writeCommentFile("<?php\n\nreturn static fn (array \$orderData, string \$language): string => " . var_export($whitespaceComment, true) . ";\n");

        $html = $this->createRenderer()->render($orderData, $invoice, 'de');

        self::assertStringNotContainsString('class="visible-comment"', $html);
        self::assertStringEndsWith('</div></body></html>', $html);
        self::assertStringEndsWith('Fällig am: 17.12.2026', $this->visibleText($html));
    }

    /**
     * Die Funktion läuft mit den Sprachdateien in der Sprache der Bestellung
     * und erhält dieselben Bestelldaten wie der Renderer.
     */
    public function testCommentFunctionReceivesTheRenderedOrderDataAndLanguage(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $this->writeCommentFile(
            "<?php\n\nreturn static fn (array \$orderData, string \$language): string => '<p>'"
            . " . \$orderData['orderNr'] . '|' . \$language . '|' . \$GLOBALS['TL_LANG']['MSC']['textDirection'] . '</p>';\n"
        );

        $html = $this->createRenderer()->render($orderData, $invoice, 'en');

        self::assertStringContainsString('<p>' . $orderData['orderNr'] . '|en|loaded-by-stub-en</p>', $html);
    }

    public function testInvalidCommentFilePreventsTheVisiblePartAndRestoresTheLanguageStrings(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $this->writeCommentFile("<?php\n\nreturn static fn (array \$orderData, string \$language): int => 7;\n");
        $languageStringsBeforeRendering = $this->loadLanguageFilesInTheCurrentLanguage();

        try {
            $this->createRenderer()->render($orderData, $invoice, 'de');
            self::fail('Expected an EInvoicingGenerationException.');
        } catch (EInvoicingGenerationException $generationException) {
            self::assertCount(1, $generationException->failureReasons);
            self::assertSame(EInvoicingErrorCode::VISIBLE_COMMENT_INVALID, $generationException->failureReasons[0]->code);
            self::assertSame(
                ['file' => EInvoicingVisibleCommentResolver::COMMENT_FILE_PATH, 'failureType' => EInvoicingVisibleCommentResolver::FAILURE_TYPE_RESULT_NOT_STRING],
                $generationException->failureReasons[0]->parameters
            );
        }

        self::assertSame($languageStringsBeforeRendering, $GLOBALS['TL_LANG']);
    }

    public function testFeeInfoFollowsTheMethodTitle(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $orderData['paymentMethod_feeInfo_customerLanguage'] = '(2 % Gebühr)';

        $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));

        self::assertStringContainsString('Zahlung per Vorauskasse: keine Dynamik (2 % Gebühr) 0,00 EUR 19,00 %', $text);
    }

    /**
     * Spec 27, Abschnitt 3.4: BT-1, BT-2, Käufer, Steuer je Satz,
     * Rechnungsbetrag sowie BT-20 und BT-9 stimmen mit dem Rechnungsmodell
     * überein, aus dem das XML entsteht.
     */
    public function testVisiblePartMatchesTheSemanticInvoice(): void
    {
        foreach (['S1-EINV-003', 'S6-EINV-002', 'S6-EINV-004', 'S4-EINV-002'] as $fixtureId) {
            [$orderData, $invoice] = $this->buildFixtureInvoice($fixtureId);
            $text = $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));
            $formatAmount = static fn (float $amount): string => number_format($amount, 2, ',', '.') . ' EUR';

            $buyerLines = array_values(array_filter([
                $invoice->buyer['name'],
                $invoice->buyer['contactName'],
                $invoice->buyer['street'],
                $invoice->buyer['addressLine2'],
                $invoice->buyer['postalCode'] . ' ' . $invoice->buyer['city'],
            ]));

            $this->assertTextOrder([...$buyerLines, 'Nummer ' . $invoice->invoiceNumber, 'Datum ' . $invoice->invoiceDate->format('d.m.Y')], $text);
            self::assertStringContainsString('Rechnungsbetrag ' . $formatAmount($invoice->totals['duePayableAmount']), $text, $fixtureId);

            foreach ($invoice->taxSummaries as $taxSummary) {
                self::assertMatchesRegularExpression(
                    '/MwSt\. \(' . preg_quote(number_format($taxSummary['taxRate'], 2, ',', '.'), '/') . ' %\) '
                    . preg_quote($formatAmount($taxSummary['taxAmount']), '/') . '/',
                    $text,
                    $fixtureId
                );
            }

            $this->assertTextOrder([
                'Zahlungsbedingung: ' . $invoice->payment['termsNote'],
                'Fällig am: ' . $invoice->payment['dueDate']?->format('d.m.Y'),
            ], $text);
        }
    }

    /**
     * Mehrseitige Rechnung aus konstruierten Bestelldaten (26 Positionen auf
     * Basis von S1-EINV-002); mPDF bricht um, Kopf mit Rechnungsnummer und
     * Seitenzahl erscheint über den Seitenkopf auf jeder Seite.
     */
    public function testMultiPageInvoiceRepeatsHeaderOnEveryPage(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-002');
        $orderData = EInvoicingMultiPageOrderBuilder::build($orderData, self::MULTI_PAGE_ITEM_COUNT);
        $invoice = (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-MEHRSEITIG',
            new DateTimeImmutable(self::INVOICE_DATE),
            $fieldMapping
        );

        $html = $this->createRenderer()->render($orderData, $invoice, 'de');
        $pdfContent = (new ZugferdHybridPdfGenerator($this->projectDir . '/var/cache'))->generate($invoice, $html, '<xml/>');

        self::assertCount(self::MULTI_PAGE_ITEM_COUNT, $invoice->lineItems);
        self::assertSame(1, substr_count($html, '<htmlpageheader name="invoiceHeader">'));
        self::assertMatchesRegularExpression('/<htmlpageheader name="invoiceHeader">.*RE-MEHRSEITIG.*\{PAGENO\} von \{nbpg\}.*<\/htmlpageheader>/s', $html);
        self::assertStringContainsString('header:html_invoiceHeader', $html);
        self::assertSame(1, substr_count($html, '<thead>'));
        self::assertSame(self::MULTI_PAGE_ITEM_COUNT, substr_count($html, 'class="item-table"'));
        self::assertGreaterThanOrEqual(2, preg_match_all('/\/Type\s*\/Page\b(?!s)/', $pdfContent));
        $this->assertTextOrder(['Mehrseitig: Testartikel 01', 'Mehrseitig: Testartikel 26', 'Rechnungsbetrag 1.702,65 EUR'], $this->visibleText($html));
    }

    public function testRestoresThePreviouslyLoadedLanguageStrings(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        $languageStringsBeforeRendering = $this->loadLanguageFilesInTheCurrentLanguage();

        $this->createRenderer()->render($orderData, $invoice, 'de');

        self::assertSame($languageStringsBeforeRendering, $GLOBALS['TL_LANG']);
        self::assertSame(
            [['default', null, false], ['einvoicing', null, false], ['default', 'de', true], ['einvoicing', 'de', true]],
            EInvoicingLanguageFileLoaderStub::$calls
        );
    }

    /**
     * Impl 0049: Sind die Dateien im Request noch nicht geladen, enthält
     * `$GLOBALS['TL_LANG']` danach die Texte der aktuellen Sprache, nicht die
     * der Bestellung.
     */
    public function testLeavesTheTextsOfTheCurrentLanguageWhenNoneWereLoadedBefore(): void
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice('S1-EINV-001');
        unset($GLOBALS['TL_LANG']);

        $this->createRenderer()->render($orderData, $invoice, 'de');

        self::assertSame('loaded-by-stub-en', $GLOBALS['TL_LANG']['MSC']['textDirection']);
        self::assertSame('piece', $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['einvoicingUnitName']['H87']);
    }

    /**
     * Stand vor dem Rendern: weitere Texte und beide Dateien in der aktuellen
     * Sprache geladen; das Protokoll des Stubs beginnt danach leer.
     *
     * @return array<string, mixed>
     */
    private function loadLanguageFilesInTheCurrentLanguage(): array
    {
        $GLOBALS['TL_LANG'] = ['MSC' => ['marker' => 'loaded-before-rendering']];
        EInvoicingLanguageFileLoaderStub::loadLanguageFile('default');
        EInvoicingLanguageFileLoaderStub::loadLanguageFile('einvoicing');
        EInvoicingLanguageFileLoaderStub::$calls = [];

        return $GLOBALS['TL_LANG'];
    }

    private function renderFixtureText(string $fixtureId): string
    {
        [$orderData, $invoice] = $this->buildFixtureInvoice($fixtureId);

        return $this->visibleText($this->createRenderer()->render($orderData, $invoice, 'de'));
    }

    /**
     * @param array<string, mixed> $paymentMethodOverrides
     * @param array<string, mixed> $personalDataOverrides
     *
     * @return array{0: array<string, mixed>, 1: SemanticInvoice}
     */
    private function buildFixtureInvoice(string $fixtureId, array $paymentMethodOverrides = [], array $personalDataOverrides = []): array
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);
        $orderData['customerData']['personalData'] = array_replace($orderData['customerData']['personalData'], $personalDataOverrides);

        $invoice = (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            array_replace($paymentMethod, $paymentMethodOverrides),
            $shippingMethod,
            $taxRates,
            'RE-VISIBLE-PART',
            new DateTimeImmutable(self::INVOICE_DATE),
            $fieldMapping
        );

        return [$orderData, $invoice];
    }

    /**
     * @param array<string, mixed> $sellerOverrides
     * @param array<string, mixed> $buyerOverrides
     */
    private function withParties(SemanticInvoice $invoice, array $sellerOverrides, array $buyerOverrides): SemanticInvoice
    {
        return new SemanticInvoice(
            $invoice->guidelineId,
            $invoice->invoiceTypeCode,
            $invoice->invoiceNumber,
            $invoice->orderNumber,
            $invoice->invoiceDate,
            $invoice->deliveryDate,
            $invoice->currencyCode,
            array_replace($invoice->seller, $sellerOverrides),
            array_replace($invoice->buyer, $buyerOverrides),
            $invoice->shipTo,
            $invoice->payment,
            $invoice->lineItems,
            $invoice->documentCharges,
            $invoice->taxSummaries,
            $invoice->totals,
            $invoice->notes,
            $invoice->buyerReference
        );
    }

    private function withFirstLineItemTaxCategory(SemanticInvoice $invoice, string $taxCategoryCode): SemanticInvoice
    {
        $lineItems = $invoice->lineItems;
        $lineItems[array_key_first($lineItems)]['taxCategoryCode'] = $taxCategoryCode;

        return new SemanticInvoice(
            $invoice->guidelineId,
            $invoice->invoiceTypeCode,
            $invoice->invoiceNumber,
            $invoice->orderNumber,
            $invoice->invoiceDate,
            $invoice->deliveryDate,
            $invoice->currencyCode,
            $invoice->seller,
            $invoice->buyer,
            $invoice->shipTo,
            $invoice->payment,
            $lineItems,
            $invoice->documentCharges,
            $invoice->taxSummaries,
            $invoice->totals,
            $invoice->notes,
            $invoice->buyerReference
        );
    }

    private function writeCommentFile(string $content): void
    {
        $commentFilePath = $this->projectDir . '/' . EInvoicingVisibleCommentResolver::COMMENT_FILE_PATH;

        if (!is_dir(dirname($commentFilePath))) {
            mkdir(dirname($commentFilePath), 0775, true);
        }

        file_put_contents($commentFilePath, $content);
    }

    private function createRenderer(?EInvoicingCountriesStub $countries = null): VisibleInvoicePartRenderer
    {
        $framework = EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class));

        return EInvoicingVisiblePartTestSupport::createRenderer($framework, $this->projectDir, $countries);
    }

    /**
     * Sichtbarer Text des HTML ohne Kopfbereich des Dokuments, Zellen und
     * Zeilen durch Leerzeichen getrennt.
     */
    private function visibleText(string $html): string
    {
        $bodyHtml = (string) preg_replace('/<head>.*<\/head>/s', '', $html);
        $bodyHtml = (string) preg_replace('/<(br|\/td|\/th|\/p|\/tr|\/div)\b[^>]*>/', ' ', $bodyHtml);
        $text = html_entity_decode(strip_tags($bodyHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * @param list<string> $fragments
     */
    private function assertTextOrder(array $fragments, string $text): void
    {
        $offset = 0;

        foreach ($fragments as $fragment) {
            $position = mb_strpos($text, $fragment, $offset);

            self::assertNotFalse($position, sprintf('"%s" fehlt nach Position %d in: %s', $fragment, $offset, $text));
            $offset = $position + mb_strlen($fragment);
        }
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
                continue;
            }

            unlink($item->getPathname());
        }

        rmdir($path);
    }
}
