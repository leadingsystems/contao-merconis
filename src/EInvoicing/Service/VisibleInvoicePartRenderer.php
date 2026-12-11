<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use Contao\Config;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Intl\Countries;
use Contao\Date;
use Contao\System;
use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;

/**
 * Erzeugt das HTML des sichtbaren PDF-Teils für mPDF im Layout der
 * Standard-Rechnung (`spec/product/27-e-invoicing.md`, Abschnitt 3.9;
 * ADR 0008; Impl 0039). Darstellungslogik, Reihenfolge und
 * Fallunterscheidungen folgen `dynamicAttachment_invoice_01.php` mit dessen
 * Standardeinstellungen (Steuerspalte an, keine detaillierte Aufschlüsselung).
 *
 * Rechnungsnummer, Rechnungsdatum, Käufer, Verkäufer, Steuerzeilen und
 * Zahlungsbedingung stammen aus dem `SemanticInvoice`, damit sie mit dem XML
 * übereinstimmen (Abschnitt 3.4); Positionen, Zuschläge und Summen stammen
 * aus den Bestelldaten. Das HTML der Kommentar-Datei des Händlers steht ganz
 * am Ende (Impl 0040).
 */
final class VisibleInvoicePartRenderer
{
    public const BACKGROUND_IMAGE_PATH = 'files/merconisfiles/theme/dynamicAttachmentFiles/images/invoice_background_01.gif';

    private const LANGUAGE_FILES = ['default', 'einvoicing'];
    private const INTRA_COMMUNITY_SUPPLY_TAX_CATEGORY = 'K';
    private const MINIMUM_QUANTITY_DECIMALS = 2;
    private const PERCENTAGE_DECIMALS = 2;

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly Countries $countries,
        private readonly string $projectDir,
        private readonly EInvoicingVisibleCommentResolver $visibleCommentResolver,
    ) {
    }

    /**
     * Lädt die Sprachdateien in der Sprache der Bestellung und stellt danach
     * den vorherigen Zustand von `$GLOBALS['TL_LANG']` vollständig wieder her,
     * damit die global geladene Sprache unverändert bleibt (wie Impl 0019,
     * "Auflösung pro Kanal"). Vor dem Sichern werden die Dateien normal in der
     * aktuellen Sprache geladen, damit der statische Merker von Contao nach dem
     * Wiederherstellen zum Inhalt passt (Impl 0049). Die Funktion der
     * Kommentar-Datei läuft mit den Sprachdateien der Bestellung.
     *
     * @param array<string, mixed> $orderData Bestelldaten nach dem Rückgriff auf die Mandatsdaten
     *
     * @throws EInvoicingGenerationException Wenn die Kommentar-Datei vorhanden, aber nicht auswertbar ist
     */
    public function render(array $orderData, SemanticInvoice $invoice, string $language): string
    {
        $this->framework->initialize();

        $systemAdapter = $this->framework->getAdapter(System::class);

        foreach (self::LANGUAGE_FILES as $languageFile) {
            $systemAdapter->loadLanguageFile($languageFile);
        }

        $languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $previousLanguageStrings = $GLOBALS['TL_LANG'] ?? null;

        try {
            foreach (self::LANGUAGE_FILES as $languageFile) {
                $systemAdapter->loadLanguageFile($languageFile, $language, true);
            }

            $visibleCommentHtml = $this->visibleCommentResolver->resolve($orderData, $language);

            return $this->buildDocument($orderData, $invoice, $language, $visibleCommentHtml);
        } finally {
            if ($languageStringsExisted) {
                $GLOBALS['TL_LANG'] = $previousLanguageStrings;
            } else {
                unset($GLOBALS['TL_LANG']);
            }
        }
    }

    /**
     * @param array<string, mixed> $orderData
     */
    private function buildDocument(array $orderData, SemanticInvoice $invoice, string $language, string $visibleCommentHtml): string
    {
        $backgroundImagePath = $this->resolveBackgroundImagePath();

        return '<!DOCTYPE html>'
            . '<html lang="' . $this->escape($language) . '">'
            . '<head>'
            . '<meta charset="utf-8">'
            . '<title>' . $this->escape($this->shopText('miscText076') . ' ' . $invoice->invoiceNumber) . '</title>'
            . '<style>' . $this->buildStyles($backgroundImagePath) . '</style>'
            . '</head>'
            . '<body>'
            . $this->buildPageHeader($orderData, $invoice, $language, $backgroundImagePath === null)
            . $this->buildItemTable($orderData)
            . $this->buildSummaryTable($orderData, $invoice)
            . $this->buildPaymentTerms($invoice)
            . $this->buildPaymentAdditionalInfo($orderData)
            . $this->buildVisibleComment($visibleCommentHtml)
            . '</body>'
            . '</html>';
    }

    private function resolveBackgroundImagePath(): ?string
    {
        $backgroundImagePath = rtrim($this->projectDir, '/') . '/' . self::BACKGROUND_IMAGE_PATH;

        return is_file($backgroundImagePath) ? $backgroundImagePath : null;
    }

    /**
     * Seitendefinition für mPDF: Ränder und Seitenkopf am A4-Layout der
     * Vorlage orientiert (Käuferblock ab 40 mm, Positionstabelle ab 80 mm,
     * Einrückung links 20 mm, rechter Tabellenrand bei 201 mm).
     */
    private function buildStyles(?string $backgroundImagePath): string
    {
        $pageBackground = $backgroundImagePath === null
            ? ''
            : 'background-image:url("' . $backgroundImagePath . '");background-image-resize:6;';

        return '@page{size:210mm 297mm;margin-top:79mm;margin-bottom:25mm;margin-left:20mm;margin-right:9mm;'
            . 'margin-header:10mm;margin-footer:0mm;header:html_invoiceHeader;' . $pageBackground . '}'
            . 'body{font-family:dejavusans,sans-serif;font-size:8.5pt;color:#000;}'
            . 'table{border-collapse:collapse;}'
            . 'td,th{padding:0.4mm 1mm;vertical-align:top;}'
            . '.header-table{width:181mm;}'
            . '.seller-block{height:26mm;font-size:8pt;}'
            . '.buyer-block{width:141mm;padding-top:4mm;line-height:1.35;}'
            . '.info-block{width:40mm;padding:2mm 0 0 0;}'
            . '.info-table td{padding:0.3mm 0;}'
            . '.info-title{font-size:13pt;font-weight:bold;padding-bottom:1mm;}'
            . '.info-label{width:20mm;}'
            . '.items{width:181mm;}'
            . '.items th{background-color:#282828;color:#fff;font-size:7.5pt;font-weight:bold;text-align:left;'
            . 'border:0.2mm solid #000;}'
            . '.items td.items-spacer{height:8mm;padding:0;border:none;}'
            . '.items td.item-cell{padding:0;border:0.2mm solid #000;}'
            . '.item-table{width:181mm;}'
            . '.item-table td{border:none;}'
            . '.col-title{width:93mm;}'
            . '.col-price{width:25mm;}'
            . '.col-quantity{width:15mm;}'
            . '.col-total{width:28mm;}'
            . '.col-tax{width:20mm;}'
            . '.item-details{color:#969696;}'
            . '.numeric{text-align:right;white-space:nowrap;}'
            . '.summary{width:181mm;margin-top:4mm;page-break-inside:avoid;}'
            . '.summary td{border:0.2mm solid #000;}'
            . '.summary-label{width:133mm;}'
            . '.summary-amount{width:28mm;}'
            . '.summary-tax{width:20mm;}'
            . '.invoice-total td{background-color:#dcdcdc;font-size:11pt;font-weight:bold;}'
            . '.payment-terms{margin-top:4mm;}'
            . '.payment-terms p{margin:0 0 0.5mm 0;}'
            . '.payment-additional-info{margin-top:6mm;}'
            . '.visible-comment{margin-top:6mm;}';
    }

    /**
     * Kopf auf jeder Seite (Seitenkopf von mPDF): Verkäufer-Textblock ohne
     * Hintergrundbild, Käuferblock links, Infoblock rechts mit
     * Rechnungsnummer und "Seite x von y".
     *
     * @param array<string, mixed> $orderData
     */
    private function buildPageHeader(array $orderData, SemanticInvoice $invoice, string $language, bool $showSellerBlock): string
    {
        $customerNumber = (string) ($orderData['customerNr'] ?? '');
        $infoRows = [
            [$this->shopText('miscText077'), $this->escape($invoice->invoiceNumber)],
            [$this->shopText('miscText078'), $this->escape($this->formatDate($invoice->invoiceDate))],
            [$this->shopText('miscText079'), $this->escapeText($customerNumber !== '' && $customerNumber !== '0' ? $customerNumber : '-')],
            [$this->shopText('miscText083'), $this->escapeText((string) ($orderData['orderNr'] ?? ''))],
        ];

        $infoMarkup = '<tr><td colspan="2" class="info-title">' . $this->escape($this->shopText('miscText076')) . '</td></tr>';

        foreach ($infoRows as [$label, $valueMarkup]) {
            $infoMarkup .= '<tr><td class="info-label">' . $this->escape($label) . '</td><td>' . $valueMarkup . '</td></tr>';
        }

        $infoMarkup .= '<tr><td colspan="2">&nbsp;</td></tr>'
            . '<tr><td class="info-label">' . $this->escape($this->shopText('miscText080')) . '</td>'
            . '<td>' . $this->escape(sprintf($this->shopText('miscText081'), '{PAGENO}', '{nbpg}')) . '</td></tr>';

        return '<htmlpageheader name="invoiceHeader">'
            . '<table class="header-table">'
            . '<tr><td colspan="2" class="seller-block">' . ($showSellerBlock ? $this->buildSellerBlock($invoice) : '') . '</td></tr>'
            . '<tr>'
            . '<td class="buyer-block">' . $this->buildBuyerBlock($invoice, $language) . '</td>'
            . '<td class="info-block"><table class="info-table">' . $infoMarkup . '</table></td>'
            . '</tr>'
            . '</table>'
            . '</htmlpageheader>';
    }

    /**
     * Verkäufer-Textblock ohne Hintergrundbild nach Spec 27, Abschnitt 3.9,
     * "Briefkopf": Name, Anschrift und USt-IdNr. des Verkäufers.
     */
    private function buildSellerBlock(SemanticInvoice $invoice): string
    {
        $seller = $invoice->seller;
        $lines = [
            $this->escapeText((string) $seller['name']),
            $this->escapeText((string) $seller['street']),
            $this->escapeText(trim($seller['postalCode'] . ' ' . $seller['city'])),
        ];

        if ($seller['vatId'] !== null) {
            $lines[] = $this->escapeText($this->einvoicingText('sellerVatId', ['vatId' => $seller['vatId']]));
        }

        return implode('<br>', $lines);
    }

    /**
     * Käufer nach Spec 27, Abschnitt 3.9: bei Firmen Firma und
     * Ansprechpartner, sonst Vor- und Nachname; der Ländername folgt nur,
     * wenn BT-55 ohne Beachtung der Groß- und Kleinschreibung vom
     * Betriebsland (BT-40) abweicht. Die Leerzeile vor PLZ und Ort trägt wie
     * in der Vorlage den Adresszusatz.
     */
    private function buildBuyerBlock(SemanticInvoice $invoice, string $language): string
    {
        $buyer = $invoice->buyer;
        $lines = [$this->escapeText((string) $buyer['name'])];

        if ($buyer['contactName'] !== null) {
            $lines[] = $this->escapeText($buyer['contactName']);
        }

        $lines[] = $this->escapeText((string) $buyer['street']);
        $lines[] = $buyer['addressLine2'] !== null ? $this->escapeText($buyer['addressLine2']) : '&nbsp;';
        $lines[] = $this->escapeText(trim($buyer['postalCode'] . ' ' . $buyer['city']));

        $buyerCountryCode = strtoupper((string) $buyer['countryCode']);

        if (strcasecmp($buyerCountryCode, (string) $invoice->seller['countryCode']) !== 0) {
            $countryNames = $this->countries->getCountries($language);
            $lines[] = $this->escapeText($countryNames[$buyerCountryCode] ?? $buyerCountryCode);
        }

        return implode('<br>', $lines);
    }

    /**
     * Positionen wie in der Vorlage: Titel mit Artikelnummer über die volle
     * Breite, darunter Variante bzw. Konfigurator- und Customizer-Referenz,
     * Einzelpreis mit der Mengeneinheit des Snapshots, Menge, Gesamtpreis und
     * Steuersatz. Jede Position steht in einer eigenen inneren Tabelle, damit
     * mPDF sie beim Seitenumbruch nicht trennt; der Tabellenkopf wiederholt
     * sich auf jeder Seite. Eine rahmenlose Abstandszeile im Tabellenkopf
     * hält wie in der Vorlage 8 mm Abstand zur ersten Position.
     *
     * @param array<string, mixed> $orderData
     */
    private function buildItemTable(array $orderData): string
    {
        $itemRowsMarkup = '';
        $items = is_array($orderData['items'] ?? null) ? $orderData['items'] : [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $itemRowsMarkup .= '<tr><td colspan="5" class="item-cell">'
                . '<table class="item-table">'
                . '<tr><td colspan="5">' . $this->escapeText($this->buildItemTitle($item)) . '</td></tr>'
                . '<tr>'
                . '<td class="col-title item-details">' . $this->escapeText($this->buildItemDetails($item)) . '</td>'
                . '<td class="col-price numeric">' . $this->escapeText($this->buildItemUnitPrice($orderData, $item)) . '</td>'
                . '<td class="col-quantity numeric">' . $this->escape($this->formatQuantity($orderData, $item)) . '</td>'
                . '<td class="col-total numeric">' . $this->escape($this->formatPrice($orderData, (float) ($item['priceCumulative'] ?? 0))) . '</td>'
                . '<td class="col-tax numeric">' . $this->escape($this->formatPercentage($orderData, (float) ($item['taxPercentage'] ?? 0))) . '</td>'
                . '</tr>'
                . '</table>'
                . '</td></tr>';
        }

        return '<table class="items">'
            . '<thead><tr>'
            . '<th class="col-title">' . $this->escape($this->shopText('miscText013')) . '</th>'
            . '<th class="col-price">' . $this->escape($this->shopText('miscText014')) . '</th>'
            . '<th class="col-quantity">' . $this->escape($this->shopText('miscText016')) . '</th>'
            . '<th class="col-total">' . $this->escape($this->shopText('miscText018')) . '</th>'
            . '<th class="col-tax">' . $this->escape($this->shopText('miscText026')) . '</th>'
            . '</tr>'
            . '<tr><td colspan="5" class="items-spacer"></td></tr>'
            . '</thead>'
            . '<tbody>' . $itemRowsMarkup . '</tbody>'
            . '</table>';
    }

    /**
     * @param array<string, mixed> $item
     */
    private function buildItemTitle(array $item): string
    {
        $extendedInfo = is_array($item['extendedInfo'] ?? null) ? $item['extendedInfo'] : [];
        $title = (string) ($extendedInfo['_productTitle_customerLanguage'] ?? '');

        if (!empty($extendedInfo['_hasCode'])) {
            $title .= ' (' . $extendedInfo['_code'] . ')';
        }

        return $title;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function buildItemDetails(array $item): string
    {
        $extendedInfo = is_array($item['extendedInfo'] ?? null) ? $item['extendedInfo'] : [];
        $details = !empty($item['isVariant']) ? (string) ($extendedInfo['_title_customerLanguage'] ?? '') : '';

        if (!empty($item['configurator_hasValue'])) {
            $details .= ' ' . $this->shopText('miscText082') . ' ' . $item['configurator_referenceNumber'];
        }

        if (!empty($item['customizer_referenceNumber'])) {
            $details .= ' ' . $this->shopText('miscText082') . ' ' . $item['customizer_referenceNumber'];
        }

        return trim($details);
    }

    /**
     * Einzelpreis mit der im Snapshot gespeicherten Mengeneinheit in der
     * Sprache der Bestellung (Spec 27, Abschnitt 3.9). Maßgeblich ist allein
     * dieser Wert, nicht `_hasQuantityUnit`: Das Merkmal wird in der
     * Shop-Sprache ermittelt und fehlt, wenn ein Freitext nur in der Sprache
     * der Bestellung gepflegt ist (Spec 03, Abschnitt 1.8.1). Ohne
     * Mengeneinheit erscheint keine.
     *
     * @param array<string, mixed> $orderData
     * @param array<string, mixed> $item
     */
    private function buildItemUnitPrice(array $orderData, array $item): string
    {
        $extendedInfo = is_array($item['extendedInfo'] ?? null) ? $item['extendedInfo'] : [];
        $unitPrice = $this->formatPrice($orderData, (float) ($item['price'] ?? 0));
        $quantityUnit = trim((string) ($extendedInfo['_quantityUnit_customerLanguage'] ?? ''));

        if ($quantityUnit !== '') {
            $unitPrice .= '/' . $quantityUnit;
        }

        return $unitPrice;
    }

    /**
     * Menge mit den Mengennachkommastellen des Produkts aus dem Snapshot,
     * mindestens zwei; ohne gespeicherten Wert mit zwei (Spec 27,
     * Abschnitt 3.9; Impl 0043, "Menge im sichtbaren Teil").
     *
     * @param array<string, mixed> $orderData
     * @param array<string, mixed> $item
     */
    private function formatQuantity(array $orderData, array $item): string
    {
        $extendedInfo = is_array($item['extendedInfo'] ?? null) ? $item['extendedInfo'] : [];
        $quantityDecimals = max(
            self::MINIMUM_QUANTITY_DECIMALS,
            (int) ($extendedInfo['_quantityDecimals'] ?? self::MINIMUM_QUANTITY_DECIMALS)
        );

        return $this->formatNumber($orderData, (float) ($item['quantity'] ?? 0), $quantityDecimals);
    }

    /**
     * Summenblock wie in der Vorlage. Bei Bruttoausgabe (`taxInclusive`)
     * folgt die enthaltene Umsatzsteuer dem hervorgehobenen
     * Rechnungsbetrag; bei Nettoausgabe steht die zuzüglich ausgewiesene
     * Umsatzsteuer zwischen Gesamtbetrag und Rechnungsbetrag. Die
     * Steuerzeilen stammen aus den Steueraufschlüsselungen der E-Rechnung
     * (BG-23) und entfallen bei USt-IdNr.-Befreiung. Der Rechnungsbetrag ist
     * in beiden Fällen `invoicedAmount` (BT-115). Die letzte Zeile ist bei
     * Nettoausgabe der Rechnungsbetrag, bei Bruttoausgabe die letzte Zeile
     * der enthaltenen Umsatzsteuer bzw. der Befreiungstext; darauf baut die
     * Position der Zahlungsbedingung auf.
     *
     * @param array<string, mixed> $orderData
     */
    private function buildSummaryTable(array $orderData, SemanticInvoice $invoice): string
    {
        $isTaxInclusive = !empty($orderData['taxInclusive']);
        $isVatExemptBecauseOfEnteredIds = !empty($orderData['noVATBecauseOfEnteredIDs']);

        $rowsMarkup = $this->buildSummaryRow(
            $this->shopText('miscText020'),
            $this->formatPrice($orderData, (float) ($orderData['totalValueOfGoods'] ?? 0)),
            ''
        );
        $rowsMarkup .= $this->buildSummaryRow(
            $this->buildChargeLabel($orderData, 'miscText021', 'paymentMethod'),
            $this->formatPrice($orderData, (float) ($orderData['paymentMethod_amount'] ?? 0)),
            $this->buildChargeTaxRate($orderData, 'paymentMethod_amountTaxedWith')
        );
        $rowsMarkup .= $this->buildSummaryRow(
            $this->buildChargeLabel($orderData, 'miscText022', 'shippingMethod'),
            $this->formatPrice($orderData, (float) ($orderData['shippingMethod_amount'] ?? 0)),
            $this->buildChargeTaxRate($orderData, 'shippingMethod_amountTaxedWith')
        );

        $invoiceTotalRowMarkup = $this->buildSummaryRow(
            $this->shopText('miscText023'),
            $this->formatPrice($orderData, (float) ($orderData['invoicedAmount'] ?? 0)),
            '',
            'invoice-total'
        );

        if ($isTaxInclusive) {
            $rowsMarkup .= $invoiceTotalRowMarkup;
        } else {
            $rowsMarkup .= $this->buildSummaryRow(
                $this->shopText('miscText051'),
                $this->formatPrice($orderData, (float) ($orderData['total'] ?? 0)),
                ''
            );
        }

        if (!$isVatExemptBecauseOfEnteredIds) {
            foreach ($invoice->taxSummaries as $taxSummary) {
                $rowsMarkup .= $this->buildSummaryRow(
                    $this->shopText($isTaxInclusive ? 'miscText052' : 'miscText053')
                    . ' (' . $this->formatPercentage($orderData, (float) $taxSummary['taxRate']) . ')',
                    $this->formatPrice($orderData, (float) $taxSummary['taxAmount']),
                    ''
                );
            }
        }

        if ($this->hasIntraCommunitySupplyLineItem($invoice)) {
            $rowsMarkup .= '<tr><td colspan="3">' . $this->escapeText(sprintf(
                $this->shopText('misc', 'noVAT2'),
                (string) $invoice->seller['vatId'],
                (string) $invoice->buyer['vatId']
            )) . '</td></tr>';
        }

        if (!$isTaxInclusive) {
            $rowsMarkup .= $invoiceTotalRowMarkup;
        }

        return '<table class="summary">' . $rowsMarkup . '</table>';
    }

    private function buildSummaryRow(string $label, string $amount, string $taxRate, string $rowClass = ''): string
    {
        return '<tr' . ($rowClass !== '' ? ' class="' . $rowClass . '"' : '') . '>'
            . '<td class="summary-label">' . $this->escapeText($label) . '</td>'
            . '<td class="summary-amount numeric">' . $this->escape($amount) . '</td>'
            . '<td class="summary-tax numeric">' . $this->escape($taxRate) . '</td>'
            . '</tr>';
    }

    /**
     * @param array<string, mixed> $orderData
     */
    private function buildChargeLabel(array $orderData, string $labelKey, string $methodPrefix): string
    {
        $label = $this->shopText($labelKey) . ' ' . ($orderData[$methodPrefix . '_title_customerLanguage'] ?? '');
        $feeInfo = (string) ($orderData[$methodPrefix . '_feeInfo_customerLanguage'] ?? '');

        if ($feeInfo !== '') {
            $label .= ' ' . $feeInfo;
        }

        return $label;
    }

    /**
     * @param array<string, mixed> $orderData
     */
    private function buildChargeTaxRate(array $orderData, string $taxedWithKey): string
    {
        $taxedWith = $orderData[$taxedWithKey] ?? null;

        if (!is_array($taxedWith) || $taxedWith === []) {
            return '';
        }

        $firstTaxedAmount = $taxedWith[array_key_first($taxedWith)];

        if (!is_array($firstTaxedAmount) || !isset($firstTaxedAmount['taxRate'])) {
            return '';
        }

        return $this->formatPercentage($orderData, (float) $firstTaxedAmount['taxRate']);
    }

    /**
     * Befreiungstext der Vorlage nur bei Steuerkategorie K der Positionen
     * (Spec 27, Abschnitt 3.9), nicht allein wegen
     * `noVATBecauseOfEnteredIDs`.
     */
    private function hasIntraCommunitySupplyLineItem(SemanticInvoice $invoice): bool
    {
        foreach ($invoice->lineItems as $lineItem) {
            if ($lineItem['taxCategoryCode'] === self::INTRA_COMMUNITY_SUPPLY_TAX_CATEGORY) {
                return true;
            }
        }

        return false;
    }

    /**
     * Zahlungsbedingung (BT-20) und Fälligkeitsdatum (BT-9) direkt unter dem
     * Summenblock (Spec 27, Abschnitt 3.9, "Zahlung"): bei Nettoausgabe
     * direkt unter dem Rechnungsbetrag, bei Bruttoausgabe nach den Zeilen der
     * enthaltenen Umsatzsteuer und einem Befreiungstext. Ohne
     * Zahlungsbedingung an der Zahlungsart erscheint keine der beiden Angaben.
     */
    private function buildPaymentTerms(SemanticInvoice $invoice): string
    {
        $termsNote = $invoice->payment['termsNote'];

        if ($termsNote === null) {
            return '';
        }

        $markup = '<p>' . $this->escapeText($this->einvoicingText('paymentTermsNote', ['termsNote' => $termsNote])) . '</p>';
        $dueDate = $invoice->payment['dueDate'];

        if ($dueDate !== null) {
            $markup .= '<p>' . $this->escapeText($this->einvoicingText('paymentDueDate', ['dueDate' => $this->formatDate($dueDate)])) . '</p>';
        }

        return '<div class="payment-terms">' . $markup . '</div>';
    }

    /**
     * Die Zusatzinfo der Zahlungsart ist HTML und erscheint wie in der
     * Vorlage formatiert, nicht maskiert.
     *
     * @param array<string, mixed> $orderData
     */
    private function buildPaymentAdditionalInfo(array $orderData): string
    {
        $additionalInfo = (string) ($orderData['paymentMethod_additionalInfo_customerLanguage'] ?? '');

        if ($additionalInfo === '') {
            return '';
        }

        return '<div class="payment-additional-info">'
            . html_entity_decode($additionalInfo, ENT_COMPAT, 'UTF-8')
            . '</div>';
    }

    /**
     * Kommentar des Händlers über die volle Breite ohne eigene Überschrift;
     * mPDF setzt ihn bei Platzmangel auf einer Folgeseite fort. Der Händler
     * verantwortet das HTML, es erscheint unverändert.
     */
    private function buildVisibleComment(string $visibleCommentHtml): string
    {
        if ($visibleCommentHtml === '') {
            return '';
        }

        return '<div class="visible-comment">' . $visibleCommentHtml . '</div>';
    }

    /**
     * @param array<string, mixed> $orderData
     */
    private function formatPrice(array $orderData, float $amount): string
    {
        return $this->formatNumber($orderData, $amount, (int) ($orderData['numDecimalsPrice'] ?? 0))
            . ' ' . ($orderData['currency'] ?? '');
    }

    /**
     * @param array<string, mixed> $orderData
     */
    private function formatPercentage(array $orderData, float $percentage): string
    {
        return $this->formatNumber($orderData, $percentage, self::PERCENTAGE_DECIMALS) . ' %';
    }

    /**
     * Zahlenformat der Bestellung; nicht über `ls_shop_generalHelper`, weil
     * dessen Trennzeichen aus `$GLOBALS['merconis_globals']` stammen, die im
     * Console-Befehl nicht gesetzt sind (Impl 0039, "Zahlenformat").
     *
     * @param array<string, mixed> $orderData
     */
    private function formatNumber(array $orderData, float $number, int $decimals): string
    {
        return number_format(
            $number,
            $decimals,
            (string) ($orderData['decimalsSeparator'] ?? ''),
            (string) ($orderData['thousandsSeparator'] ?? '')
        );
    }

    private function formatDate(DateTimeImmutable $date): string
    {
        $dateFormat = (string) $this->framework->getAdapter(Config::class)->get('dateFormat');

        return (string) $this->framework->getAdapter(Date::class)->parse($dateFormat, $date->getTimestamp());
    }

    private function shopText(string ...$keyPath): string
    {
        $text = $GLOBALS['TL_LANG']['MSC']['ls_shop'];

        foreach ($keyPath as $key) {
            $text = $text[$key];
        }

        return (string) $text;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function einvoicingText(string $key, array $parameters): string
    {
        $placeholderReplacements = [];

        foreach ($parameters as $parameterName => $parameterValue) {
            $placeholderReplacements['{' . $parameterName . '}'] = $parameterValue;
        }

        return strtr(
            $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['ls_contao-merconis']['einvoicingVisiblePart'][$key],
            $placeholderReplacements
        );
    }

    /**
     * Werte aus Bestell- und Käuferdaten erscheinen als Text. Wie die Vorlage
     * werden gespeicherte HTML-Entities zuerst aufgelöst, damit sie nicht
     * doppelt maskiert erscheinen.
     */
    private function escapeText(string $value): string
    {
        return $this->escape(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
