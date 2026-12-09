# Manuelle Migration 003: Rechnungsnachrichten und Zahlungsdaten der E-Rechnung

**Erstellt:** 2026-12-03
**Aktualisiert:** 2026-12-05 (Käuferanschrift, Textwerte des Rechnungsdatensatzes und
Lieferadresse)

## Kontext

Diese Merconis-Version erweitert die E-Rechnung (Spezifikationsstand `2026-12-05.1`,
`spec/product/27-e-invoicing.md`). Zahlungs- und Kopfangaben werden an einer Stelle
ermittelt und erscheinen gleich in der E-Rechnung, in den Platzhaltern der Nachrichten
und auf der Standard-PDF-Rechnung. Im Einzelnen:

- **Ausgabeform XML:** Die E-Rechnung ist wahlweise eine Hybrid-Datei
  (`invoice-<Rechnungsnummer>-zugferd.pdf`) oder reines CII-XML
  (`invoice-<Rechnungsnummer>.xml`), Abschnitte 2, 3.1 und 3.5.
- **Zahlungskonditionen nur an der Zahlungsmethode:** Zahlungsziel und
  Zahlungsbedingungen stammen ausschließlich aus der Zahlungsoption. Die Felder an der
  Mitgliedergruppe entfallen, ihre Werte werden nicht mehr gelesen (Abschnitt 6.2).
- **Verkäuferkonten:** Statt der Einzelfelder für IBAN und BIC gibt es eine Liste von
  Konten. Welche Konten die E-Rechnung enthält, hängt vom Zahlungsart-Code ab
  (Abschnitte 6.1 und 6.11).
- **Lieferantennummer (BT-29), Verwendungszweck (BT-83) und Festlegung "bezahlt"
  (BT-113, BT-115):** neue, optionale Einstellungen (Abschnitte 6.1, 6.11 und 6.12).
- **Rechnungsnachrichten:** Scripts erklären sich als Rechnungsanhang. Enthält ein
  Nachrichtentyp einen solchen Anhang, gehen alle dynamischen Anhänge seiner Modelle
  gemeinsam hinaus oder keiner. Bei einem Fehler wird die Nachricht zurückgehalten oder,
  bei Bestellbestätigung und Bestellbenachrichtigung, ohne Rechnungsanhänge versendet
  (Abschnitte 3.8 und 3.9).
- **Käuferanschrift und Textwerte:** Die Standard-PDF-Rechnung übernimmt die
  Käuferanschrift aus dem Rechnungsdatensatz, bei einer Mapping-Datei der Käuferdaten
  also dieselben Werte wie die E-Rechnung (Abschnitt 3.4). Die Textwerte des
  Datensatzes, z. B. Käuferdaten, Zahlungsbedingungen und Verkäuferstammdaten, sind
  der eingegebene Text statt der Speicherform von Contao. Gibt ein Script sie als HTML
  aus, muss es sie selbst maskieren (Schritt 4).
- **Lieferadresse:** Bei abweichender Lieferadresse stammen Name, Straße,
  Adresszusatz, PLZ und Ort der Lieferadresse in der E-Rechnung (BG-13) nur aus den
  Feldern der Lieferadresse. Der Name ist deren Firma, sonst deren Vor- und Nachname,
  nie die Firma der Rechnungsadresse. Ein leeres Feld entfällt, ohne auf die
  Rechnungsadresse zurückzufallen; nur der Ländercode folgt weiter der Priorität des
  Steuerlands (Abschnitt 6.7). Shops mit einer Mapping-Datei der Käuferdaten und
  eigenen Feldern der Lieferadresse müssen diese Felder unter den Schlüsseln mit dem
  Suffix `_alternative` eintragen (z. B. `street_alternative`); sonst enthält die
  Lieferadresse der E-Rechnung nur das Land (Abschnitt 6.10).
- **Zustellfehler:** Meldet der Versandaufruf einen Fehler, gilt das Modell nicht als
  versendet (`spec/product/11-messaging-system.md`, Abschnitt 5.3). Wird bei einer
  Rechnungsnachricht kein Modell zugestellt, lautet der Fehlergrund
  `EINVOICING_MESSAGE_DELIVERY_FAILED`; erzeugte Dateien werden gelöscht.
  In diesem Projekt (Contao 4.13 ohne `symfony/messenger`) wird synchron versendet; ein
  Transportfehler wird beim Versandaufruf erkannt.
- **Console-Befehl `merconis:einvoice:export`:** neue Option `--format`; der Befehl
  lehnt Bestellungen ab, zu denen bereits eine E-Rechnung versendet wurde
  (`EINVOICING_ALREADY_ISSUED`, Abschnitt 3.6).
- **Rückmeldung und Benachrichtigung:** Fehler einer Rechnungsnachricht erscheinen im
  Backend. Die Benachrichtigung an die Shop-E-Mail-Adresse nennt den Ausgang, den Weg
  zum Nachholen und am Ende einen Hinweis zum Lieferdatum. Sie wird höchstens einmal
  in 24 Stunden versendet (Abschnitte 3.6 und 3.9).

Diese Migration gilt für Systeme, die per Update aktualisiert werden. Die Schritte 2
und 4 betreffen auch Neuinstallationen, solange das Theme eine nicht umgestellte Kopie
der Standard-PDF-Rechnung mitbringt. Das E-Rechnungs-Script selbst wird weiterhin
über Migration 002 bereitgestellt.

In diesem Projekt gelten für das Live-System die Zielzustände von
`pcf-migrations/003-e-rechnung-live-rollout.md`; sie haben Vorrang vor den Schritten
dieser Anleitung.

## POST-DEPLOY

Die Schritte folgen auf das Update über den Contao Manager einschließlich
Datenbank-Update.

1. **Cache leeren und Datenbank aktualisieren.**
   - Den Cache leeren: im Contao Manager unter "Systemwartung" oder auf der Shell mit
     `php vendor/bin/contao-console cache:clear`. Ohne diesen Schritt scheitert der
     Service-Container an den geänderten Diensten der E-Rechnung.
   - Die Datenbank aktualisieren: im Contao Manager über das Datenbank-Update oder auf
     der Shell mit `php vendor/bin/contao-console contao:migrate`. Angeboten wird das
     Löschen der Spalten `lsShopEinvoicingPaymentTermsDays` und
     `lsShopEinvoicingPaymentTermsNote` (einschließlich der Sprachspalten, z. B.
     `lsShopEinvoicingPaymentTermsNote_de`) in `tl_member_group`. Vor dem Löschen die
     Werte notieren, wenn gruppenspezifische Zahlungskonditionen weiter gelten sollen
     (siehe "Hinweise"). Das Datenbank-Update übernimmt die Werte der Spalte
     `dynamicPdfAttachmentPaths` in `tl_ls_shop_messages_sent` in die neue Spalte
     `dynamicAttachmentPaths` und bietet danach das Löschen der alten Spalte an.
   - Ist unter "Grundeinstellungen", Bereich "Einstellungen für LSCSS im Backend", das
     Caching nicht deaktiviert, die kompilierte Backend-Datei löschen. LSCSS legt sie
     unter `assets/css/lscss4c_<hash>.css` ab; `<hash>` ist der MD5-Wert des Pfads der
     zu ladenden SCSS-Datei. Ohne eigene SCSS-Datei ist das
     `assets/css/lscss4c_ec3ab9c103f9e140b0407bce5fabed49.css`. Im Backend erneuert
     LSCSS die Datei bei geänderten Quelldateien nicht selbst. Sie wird beim nächsten
     Aufruf des Backends neu erzeugt; sonst fehlt der Fehlerzustand der
     Versand-Schaltflächen in der Bestellübersicht.
2. **Verkäuferkonten neu erfassen.** Unter "Grundeinstellungen", Bereich "E-Rechnung",
   im Feld "Verkäuferkonten" je Zeile ein Konto eintragen: IBAN (Pflicht), BIC und
   Kontoinhaber (optional). Die Reihenfolge gilt für die E-Rechnung und die
   Standard-PDF-Rechnung. IBAN und BIC werden beim Speichern geprüft und ohne
   Leerzeichen in Großbuchstaben gespeichert. Die bisherigen Werte für IBAN und BIC
   werden nicht übernommen. Ohne Konto scheitert die E-Rechnung bei den
   Zahlungsart-Codes 30 und 58 mit `EINVOICING_MISSING_BT_84`. Bei Code 42 erscheinen
   erfasste Konten, ein Konto ist nicht Pflicht. Bei allen übrigen Codes, auch 59 und
   68, enthält die E-Rechnung keine Konten.
3. **E-Rechnungs-Script neu kopieren.** Die Schritte 1 und 2 aus Migration 002
   (`pcf-migrations/002-deploy-dynamic-attachment-einvoice-script.md`) erneut
   ausführen und die vorhandene Kopie überschreiben. Die neue Fassung erklärt sich als
   Rechnungsanhang, ruft den Rechnungsdatensatz ab und wertet die Ausgabeform aus
   (Schritt 5). Eine ältere Kopie erklärt sich nicht. Steht sie neben einer
   umgestellten Standard-PDF-Rechnung im selben Nachrichtentyp, wird die Nachricht mit
   `EINVOICING_ATTACHMENT_RECORD_NOT_USED` zurückgehalten bzw. ohne Rechnungsanhänge
   versendet. In diesem Projekt liegt das E-Rechnungs-Script versioniert in `app/files`
   unter `merconisfiles/dynamicAttachmentFiles/dynamicAttachment_einvoice_01.php`
   (siehe `pcf-migrations/002-deploy-dynamic-attachment-einvoice-script.md`).
4. **Kopien des Standard-Rechnungsscripts umstellen.** Betroffen sind alle Kopien von
   `dynamicAttachment_invoice_01.php` und alle projekteigenen Rechnungsscripts:
   - die Kopie der Installation in `files/` (bei Merconis-Installationen in der Regel
     `files/merconisfiles/dynamicAttachmentFiles/`),
   - die Kopie aus dem Theme `merconis-theme-kopenhagen`
     (`files/merconisfiles/theme/dynamicAttachmentFiles/`),
   - eigene Scripts von Projekten.

   Welche Dateien verwendet werden, zeigt das Feld "Dynamisch erzeugter Anhang" der
   Nachrichtenmodelle unter "Nachrichtenvorlagen".

   **In diesem Projekt:** Die bisherige Projekt-Rechnung
   `dynamicAttachment_invoice_01.php` bleibt unverändert. Die umgestellte Fassung ist
   `dynamicAttachment_invoice_02.php` in `app/files`. Die Mapping-Datei der Käuferdaten
   liegt versioniert in `app/files` unter
   `merconisfiles/theme/dynamicAttachmentFiles/einvoicing-field-mapping.php`.

   Jedes dynamische Script einer Rechnungsnachricht muss sich als Rechnungsanhang
   erklären und den Rechnungsdatensatz abrufen. Sonst wird die Nachricht
   zurückgehalten bzw. bei Bestellbestätigung und Bestellbenachrichtigung ohne
   Rechnungsanhänge versendet (`EINVOICING_ATTACHMENT_RECORD_NOT_USED`). Eine
   Rechnungsnachricht ist jeder Versand eines Nachrichtentyps für eine Bestellung, bei
   dem mindestens ein dynamischer Anhang eines Modells sich erklärt; Nachrichtentypen
   ohne erklärten Anhang verhalten sich wie bisher.

   - **Unveränderte Kopie:** durch die Fassung des Pakets ersetzen (Quelle unten) und
     die Dateiverwaltung synchronisieren
     (`php vendor/bin/contao-console contao:filesync`).
   - **Angepasste Kopie oder eigenes Script:** umstellen wie im Codebeispiel unten.
     Die Klasse implementiert `InvoiceAttachmentInterface`. `parse()` ruft den
     Datensatz über `InvoiceRecordService::getInvoiceRecord()` mit dem Bestell-Array
     und der Rechnungsnummer aus dem Konstruktor ab. Alle Angaben, die auch die
     E-Rechnung enthält, kommen aus diesem Datensatz: Käuferanschrift, Rechnungsnummer,
     Rechnungsdatum, Leistungsdatum, Kundennummer, Lieferantennummer,
     Zahlungsbedingungen, Fälligkeitsdatum, bezahlter Betrag, Zahlbetrag, Konten und
     Verwendungszweck. Die Standard-PDF-Rechnung des Pakets bietet zusätzlich die
     überschreibbare Methode `createPdf()` für eine eigene TCPDF-Instanz.
   - **Käuferanschrift:** Die Standard-PDF-Rechnung druckt Firma (falls vorhanden),
     Vor- und Nachname, Straße, PLZ und Ort aus dem Datensatz (`buyer`), nicht mehr
     aus den Kundendaten der Bestellung. Ist eine Firma erfasst, enthält `name` die
     Firma, sonst Vor- und Nachname. `contactName` enthält Vor- und Nachname nur, wenn
     Firma und Name erfasst sind; sonst ist es `null`, auch bei einer Firma ohne Namen.
     Mit einer Mapping-Datei der Käuferdaten zeigt die PDF
     damit dieselben gemappten Werte wie die E-Rechnung (z. B. Straße und Hausnummer
     aus zwei Feldern). Angepasste Kopien und eigene Scripts übernehmen die
     Käuferanschrift ebenso aus dem Datensatz.
   - **Form der Textwerte:** Die Texte des Datensatzes sind der eingegebene Text, nicht
     die Speicherform von Contao (z. B. `O'Brien` statt `O&#39;Brien`). Ein Script gibt
     sie mit `Cell()` oder `MultiCell()` unverändert aus; für eine HTML-Ausgabe (z. B.
     `writeHTML()`) muss es sie selbst maskieren, etwa mit `htmlspecialchars()`.
     Dekodiert ein angepasstes oder eigenes Script die Werte des Datensatzes noch selbst,
     z. B. mit `html_entity_decode()`, ist diese Dekodierung zu entfernen; sonst
     erscheint ein eingegebener Text mit Entity-Folge wie `R&amp;D Treuhand` auf der PDF
     als `R&D Treuhand` und weicht vom XML ab.

   Quelle der umgestellten Standard-PDF-Rechnung:

```text
vendor/leadingsystems/contao-merconis/src/Resources/contao/installerResources/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_invoice_01.php
```

   Ermittelt ein Script selbst einen Datensatz und erzeugt damit Dateien der
   E-Rechnungs-Schicht, wird die Nachricht mit
   `EINVOICING_ATTACHMENT_RECORD_MISMATCH` zurückgehalten. Liefert ein Script keine
   Datei oder fehlt die Script-Datei, lautet der Fehlergrund
   `EINVOICING_ATTACHMENT_NO_FILE`.

   Die umgestellte Standard-PDF-Rechnung braucht einen gültigen Rechnungsdatensatz.
   Dafür müssen die Stammdaten der E-Rechnung vollständig sein, und die Bestellung
   muss den Checkout-Snapshot der E-Rechnung haben (siehe "Hinweise"). Fehlt das,
   entsteht auch keine klassische PDF-Rechnung, und die Nachricht wird zurückgehalten.

   **Codebeispiel** für ein projekteigenes Rechnungsscript, abgelegt als
   `files/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_projectInvoice_01.php`
   (Dateiname gleich Klassenname):

```php
<?php

namespace Merconis\Core;

use Contao\Controller;
use Contao\System;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceAttachmentInterface;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceRecordService;
use TCPDF;

/*
 * Projekteigene Rechnung als dynamischer Anhang. Die Klasse erklärt sich als
 * Rechnungsanhang; der Klassenname entspricht dem Dateinamen ohne Endung.
 */
class dynamicAttachment_projectInvoice_01 extends Controller implements InvoiceAttachmentInterface
{
    private const OUTPUT_DIRECTORY = 'files/merconisfiles/dynamicAttachmentFiles/generatedFiles';

    private const LABEL_PREFIX = 'lsShopEinvoicing.MSC.ls_contao-merconis.einvoicingStandardInvoice.';

    /*
     * Die Konstruktor-Signatur gibt der Merconis-Core vor.
     */
    public function __construct(private $arrOrder = [], private $counterNr = null, private $flex_parameters = [])
    {
        parent::__construct();
    }

    public function parse()
    {
        /*
         * Im Nachrichtenversand liefert der Abruf den Rechnungsdatensatz des
         * Versandvorgangs. Ohne Datensatz entsteht keine Datei.
         */
        try {
            $invoiceRecord = System::getContainer()->get(InvoiceRecordService::class)->getInvoiceRecord(
                $this->arrOrder,
                is_scalar($this->counterNr) ? (string) $this->counterNr : null
            );
        } catch (\Throwable $throwable) {
            System::getContainer()->get('monolog.logger.contao.error')->error(sprintf(
                'Project invoice for order "%s" not created: %s',
                $this->arrOrder['orderNr'] ?? '',
                $throwable->getMessage()
            ));

            return null;
        }

        return $this->createInvoiceFile($invoiceRecord);
    }

    /*
     * Erzeugt die Datei aus einem Rechnungsdatensatz und liefert den Pfad relativ
     * zum Projektverzeichnis. Getrennt von parse(), damit ein Test einen bekannten
     * Datensatz übergeben kann.
     */
    public function createInvoiceFile(SemanticInvoice $invoiceRecord)
    {
        $pdf = $this->createPdf();
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->AddPage();
        $pdf->SetFont('helvetica', '', 10);

        foreach ($this->getInvoiceLines($invoiceRecord) as $line) {
            $pdf->Cell(0, 6, $line, 0, 1);
        }

        $projectDir = System::getContainer()->getParameter('kernel.project_dir');
        $filePath = sprintf(
            '%s/project-invoice_%s_%s.pdf',
            self::OUTPUT_DIRECTORY,
            preg_replace('/[^A-Za-z0-9_-]/', '-', $invoiceRecord->invoiceNumber),
            bin2hex(random_bytes(4))
        );

        if (!is_dir($projectDir . '/' . self::OUTPUT_DIRECTORY)) {
            mkdir($projectDir . '/' . self::OUTPUT_DIRECTORY, 0775, true);
        }

        $pdf->Output($projectDir . '/' . $filePath, 'F');

        return $filePath;
    }

    /*
     * Ein Test kann die TCPDF-Instanz durch eine aufzeichnende ersetzen.
     */
    protected function createPdf()
    {
        return new TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, PDF_PAGE_FORMAT, true);
    }

    /*
     * Angaben, die auch die E-Rechnung enthält, stammen aus dem Datensatz; die
     * Beschriftungen erscheinen in der Kundensprache.
     */
    private function getInvoiceLines(SemanticInvoice $invoiceRecord)
    {
        $payment = $invoiceRecord->payment;
        $dateFormat = $GLOBALS['TL_CONFIG']['dateFormat'];

        $lines = [
            ...$this->getBuyerAddressLines($invoiceRecord->buyer),
            $GLOBALS['TL_LANG']['MSC']['ls_shop']['miscText077'] . ': ' . $invoiceRecord->invoiceNumber,
            $GLOBALS['TL_LANG']['MSC']['ls_shop']['miscText078'] . ': ' . $invoiceRecord->invoiceDate->format($dateFormat),
            $this->label('deliveryDate') . ': ' . $invoiceRecord->deliveryDate->format($dateFormat),
            $GLOBALS['TL_LANG']['MSC']['ls_shop']['miscText079'] . ': ' . ($invoiceRecord->buyer['identifier'] ?? '-'),
        ];

        if ($invoiceRecord->seller['identifier'] !== null) {
            $lines[] = $this->label('sellerIdentifier') . ': ' . $invoiceRecord->seller['identifier'];
        }

        if ($payment['paid']) {
            $lines[] = $this->label('prepaidAmount') . ': ' . ls_shop_generalHelper::outputPrice($invoiceRecord->totals['prepaidAmount']);
            $lines[] = $this->label('duePayableAmount') . ': ' . ls_shop_generalHelper::outputPrice($invoiceRecord->totals['duePayableAmount']);
        }

        if ($payment['termsNote'] !== null) {
            $lines[] = $payment['termsNote'];
        }

        if ($payment['dueDate'] !== null) {
            $lines[] = $this->label('dueDate') . ': ' . $payment['dueDate']->format($dateFormat);
        }

        /*
         * Konten enthält der Datensatz nur bei den Zahlungsart-Codes 30, 42 und 58.
         */
        if ($payment['sellerAccounts'] !== []) {
            $lines[] = $this->label('sellerAccounts');

            foreach ($payment['sellerAccounts'] as $sellerAccount) {
                $lines[] = implode(', ', array_filter([
                    $this->label('iban') . ': ' . $sellerAccount->iban,
                    $sellerAccount->bic !== null ? $this->label('bic') . ': ' . $sellerAccount->bic : null,
                    $sellerAccount->accountName !== null ? $this->label('accountName') . ': ' . $sellerAccount->accountName : null,
                ]));
            }

            $lines[] = $this->label('remittanceInformation') . ': ' . $payment['remittanceInformation'];
        }

        return $lines;
    }

    /*
     * Käuferanschrift wie in der E-Rechnung: Mit Firma ist `name` die Firma, sonst
     * Vor- und Nachname. `contactName` ist nur bei Firma und Name gesetzt.
     */
    private function getBuyerAddressLines(array $buyer)
    {
        $lines = [$buyer['name']];

        if ($buyer['contactName'] !== null) {
            $lines[] = $buyer['contactName'];
        }

        $lines[] = $buyer['street'];
        $lines[] = $buyer['postalCode'] . ' ' . $buyer['city'];

        return $lines;
    }

    private function label($key)
    {
        return System::getContainer()->get('translator')->trans(
            self::LABEL_PREFIX . $key,
            [],
            'contao_einvoicing',
            ($this->arrOrder['customerLanguage'] ?? '') ?: 'en'
        );
    }
}
```

   **Zugesagte Schnittstelle:** Projekt-Scripts dürfen sich auf die folgenden
   Interfaces, Klassen und Methoden verlassen. Sie sind im Code mit `@api` und dem
   Hinweis auf die zugesagte Script-Schnittstelle gekennzeichnet und ändern sich nur
   kompatibel (neue Methoden, zusätzliche Werte). Namespace
   `LeadingSystems\MerconisBundle\EInvoicing`:

   - `Script\InvoiceAttachmentInterface`: Erklärung als Rechnungsanhang (Marker ohne
     Methoden).
   - `Script\InvoiceAttachmentDeclaration::isDeclaredBy()`: prüft die Erklärung einer
     geladenen Klasse, ohne sie zu instanziieren.
   - `Script\InvoiceRecordService::getInvoiceRecord()`: Abruf des
     Rechnungsdatensatzes für Bestellung und Rechnungsnummer.
   - `Script\InvoiceRecordService::generateHybridDocument()`: Hybrid-Datei aus einem
     Datensatz, optional mit eigenem sichtbarem HTML.
   - `Script\InvoiceRecordService::generateXmlDocument()`: reines CII-XML aus einem
     Datensatz.
   - `Model\SemanticInvoice`: Rechnungsdatensatz (Eigenschaften und
     Strukturschlüssel).
   - `Model\GeneratedZugferdDocument`: Hybrid-Datei (Dateiname, XML, PDF).
   - `Model\GeneratedXmlDocument`: reines XML (Dateiname, XML).
   - `Service\PaymentAndHeaderDataResolver::resolve()`: Zahlungs- und Kopfangaben
     außerhalb eines Datensatzes.
   - `Service\PaymentAndHeaderDataResolver::resolvePaymentTerms()`: nur die
     Zahlungskonditionen.
   - `Model\PaymentAndHeaderData`: Zahlungs- und Kopfangaben.
   - `Model\PaymentTerms`: Zahlungskonditionen.
   - `Model\SellerAccount`: Verkäuferkonto (IBAN, BIC, Kontoinhaber).

   Scripts beziehen die Dienste über `System::getContainer()->get(<Klasse>::class)`.
   Bei den Diensten sind nur die aufgeführten Methoden zugesagt, nicht weitere
   öffentliche Methoden wie `resolvePaymentTermsWithPaidStatus()` oder
   `resolveWithRecords()`. Nicht zugesagt sind alle übrigen Klassen, auch die vom
   mitgelieferten E-Rechnungs-Script verwendeten `Service\EInvoicingDocumentWriter`,
   `Service\EInvoicingFailureReporter` und `Support\EInvoicingOutputFormat`, sowie
   die geworfenen Exception-Typen. Scripts fangen Fehler als `\Throwable` ab.
   `EInvoicingDocumentWriter::writeXml()` erwartet jetzt ein `GeneratedXmlDocument`
   statt der Hybrid-Datei; Projekt-Scripts, die die Methode aufrufen, sind anzupassen.
5. **Optional: Ausgabeform wählen.** Im Nachrichtenmodell des Rechnungs-Nachrichtentyps
   im Feld "Flexible Inhalte" das Schlüsselwort `einvoicingOutputFormat` mit dem Wert
   `hybrid` (Hybrid-Datei, wie ohne Eintrag) oder `xml` (reines CII-XML) eintragen.
   Die Werte gelten genau in dieser Schreibweise. Jeder andere Wert, auch `XML`, ein
   leerer Wert oder ein doppelt eingetragenes Schlüsselwort, ergibt keine E-Rechnung
   (`EINVOICING_INVALID_OUTPUT_FORMAT`); die Nachricht wird zurückgehalten bzw. ohne
   Rechnungsanhänge versendet. Ein falsch geschriebenes Schlüsselwort ist nicht
   erkennbar und führt zur Hybrid-Datei. Da Nachrichtenmodelle je Mitgliedergruppe
   gewählt werden, ist die Ausgabeform je Mitgliedergruppe einstellbar. Das reine XML
   wird zusammen mit der klassischen PDF-Rechnung im selben Modell versendet.
6. **Optional: weitere Angaben pflegen.** Unter "Grundeinstellungen", Bereich
   "E-Rechnung":
   - "Lieferantennummer": Kennung des Shops, unter der alle Käufer ihn führen (BT-29), ein
     Wert für alle Rechnungen. Leer: keine Lieferantennummer.
   - "Vorlage für den Verwendungszweck" (BT-83): Platzhalter `{invoiceNumber}` und
     `{customerNumber}`, Vorgabe `{invoiceNumber}`. Andere Platzhalter werden beim
     Speichern abgelehnt.
   - Statusdimension "bezahlt" und Statuswerte "bezahlt": zuerst die Dimension wählen,
     dann aus deren Werten einen oder mehrere auswählen. Hat eine Bestellung
     bei der Erzeugung einen dieser Werte, weist die Rechnung den bezahlten Betrag und
     einen Zahlbetrag von 0,00 aus, ohne Fälligkeitsdatum und mit dem festen Text "Der
     Rechnungsbetrag ist bereits beglichen.". Ohne Festlegung gilt jede Rechnung als
     offen.

   Die Werte gelten nur für Rechnungen, die danach erzeugt werden.

## Verifikation

Voraussetzungen für eine aussagekräftige Prüfung:

- Die Schritte 1 bis 4 sind ausgeführt. Das Nachrichtenmodell des Rechnungs-
  Nachrichtentyps (im Standard "Rechnung") enthält die umgestellte
  Standard-PDF-Rechnung und das E-Rechnungs-Script.
- Eine Testbestellung wurde nach dem Update aufgegeben, mit einer Zahlungsoption mit
  Zahlungsart-Code 30 oder 58, und für sie wurde noch keine Rechnung versendet.

Prüfschritte:

1. **Testversand einer Rechnungsnachricht:** In der Bestellübersicht für die
   Testbestellung die Schaltfläche des Rechnungs-Nachrichtentyps anklicken. Erwartet:
   Die Schaltfläche zeigt keinen Fehlerzustand. Die Nachricht enthält
   `invoice_<Rechnungsnummer>.pdf` (Standard-PDF-Rechnung) und
   `invoice-<Rechnungsnummer>-zugferd.pdf`, mit `einvoicingOutputFormat` = `xml`
   stattdessen `invoice-<Rechnungsnummer>.xml`. Käuferanschrift, Rechnungsnummer,
   Rechnungsdatum, Fälligkeitsdatum, Konten und Verwendungszweck stimmen in beiden
   Anhängen überein.
   An die Shop-E-Mail-Adresse geht keine Benachrichtigung. Optional das XML mit einem
   Validator für EN 16931 (z. B. dem KoSIT-Validator) prüfen.
2. **Console mit `--format=xml`:** Für eine zweite Testbestellung, zu der noch keine
   Rechnung versendet wurde:
   `php vendor/bin/contao-console merconis:einvoice:export <Bestellnummer> --format=xml`.
   Erwartet: Exit-Code 0; im Ausgabeverzeichnis `files/einvoice-export/` entsteht nur
   `invoice-<Bestellnummer>.xml`. Ohne `--invoice-number` dient die Bestellnummer als
   Rechnungsnummer; diese Datei ist nur ein Prüfergebnis und keine Rechnung. Sie kann
   danach gelöscht werden.
3. **Ablehnung nach dem Versand:** Denselben Befehl für die Bestellung aus Prüfschritt 1
   ausführen. Erwartet: Exit-Code ungleich 0, der Fehlergrund
   `[EINVOICING_ALREADY_ISSUED]` nennt die versendete E-Rechnungs-Datei unter
   `files/merconisfiles/dynamicAttachmentFiles/generatedFiles/`, und es entsteht keine
   neue Datei.

## Hinweise

### Pflichten des Händlers

- Die "Zusätzliche Information" der Zahlungsoption erscheint weiter auf der
  Standard-PDF-Rechnung. Sie enthält keine Angaben zu Zahlungsziel, Fälligkeit und
  Bankverbindung; diese kommen aus den E-Rechnungsfeldern der Zahlungsoption und den
  Verkäuferkonten. Andere Hinweise bleiben dort erlaubt.
- Wird die Rechnung nicht im Kalendermonat der Leistung ausgestellt, vor der Erzeugung
  das Lieferdatum an der Bestellung eintragen (Feld "Lieferdatum (BT-72)"). Ohne
  Eintrag gilt das Rechnungsdatum als Lieferdatum.
- Einen der Statuswerte "bezahlt" erst nach geprüftem Zahlungseingang setzen. Das
  System prüft den Zahlungseingang nicht.
- Die "Zahlungsbedingungen" jeder Zahlungsoption immer pflegen.

### Vorbehalt bei vorab bezahlten Zahlungsarten

Für Zahlungsarten, die vor der Rechnungsstellung bezahlt werden (z. B. PayPal,
Vorkasse), an der Zahlungsoption einstellen:

- Zahlungsart-Code 68 (Online-Zahlungsdienst) bzw. den passenden Code.
- Zahlungsbedingungen mit Vorbehalt, z. B. "Der Rechnungsbetrag wird über PayPal
  beglichen. Ist die Zahlung abgeschlossen, ist keine weitere Zahlung erforderlich.";
  bei Vorkasse sinngemäß "Bereits geleistete Zahlungen werden angerechnet.".
- Zahlungsziel 0 Tage.

Zwei Fälle:

- **Ohne Festlegung "bezahlt":** Fälligkeitsdatum ist das Rechnungsdatum, der Text mit
  Vorbehalt steht in der Rechnung. Es bleibt ein Restrisiko, dass eine automatisierte
  Verarbeitung beim Käufer die Rechnung trotzdem zahlt.
- **Mit Festlegung "bezahlt"** (Statuswert gesetzt): Zahlbetrag 0,00, kein
  Fälligkeitsdatum, fester Text "Der Rechnungsbetrag ist bereits beglichen.".

### Zahlungskonditionen je Kundengruppe

Gruppenspezifische Zahlungskonditionen entfallen. Wer unterschiedliche Konditionen je
Kundengruppe braucht, legt je Kondition eine eigene Zahlungsoption an und steuert ihre
Verfügbarkeit über "Auszuschließende Gruppen".

### Versand der Rechnung

- Wo E-Rechnungspflicht besteht, die Rechnung nicht an die Bestellbestätigung hängen,
  sondern über einen eigenen Nachrichtentyp versenden (manuell oder bei
  Statusänderung). Bei der Bestellbestätigung wird die Nachricht im Fehlerfall ohne
  Rechnungsanhänge versendet; ein Nachrichtentyp mit eigenem Auslöser wird
  zurückgehalten und kann nach der Korrektur erneut ausgelöst werden.
- Klassische PDF-Rechnung und E-Rechnung gehören in dasselbe Nachrichtenmodell bzw.
  denselben Nachrichtentyp. Verteilt auf verschiedene Nachrichtentypen kann das System
  nicht sicherstellen, dass beide oder keine hinausgehen.
- **Nachholen:** Eine zurückgehaltene Nachricht nach der Korrektur erneut auslösen
  (Schaltfläche in der Bestellübersicht, erneutes Speichern der Bestellung oder nächster
  Lauf der Scheduled Task). Wurde eine Bestellbestätigung ohne Rechnungsanhänge
  versendet, die E-Rechnung mit der vergebenen Nummer erzeugen und selbst zustellen:

```bash
php vendor/bin/contao-console merconis:einvoice:export <Bestellnummer> --invoice-number=<Rechnungsnummer>
```

  Die Nummer steht in der Benachrichtigung an die Shop-E-Mail-Adresse und in der
  gesendeten Nachricht.
- Die Benachrichtigung an die Shop-E-Mail-Adresse hat den Betreff "Fehler im
  Nachrichtenversand der E-Rechnung zu Bestellung <Bestellnummer>". Bestehende
  Mailfilter ggf. anpassen. Dieselbe Benachrichtigung (gleiche Bestellung, gleicher
  Nachrichtentyp, gleiche Fehlercodes) geht höchstens einmal in 24 Stunden hinaus; das
  System-Log erhält jeden Versuch. `cache:clear` setzt diese Drosselung zurück.
- **Grenze:** Zustellfehler werden nur erkannt, wenn der Versandaufruf sie meldet. Bei
  asynchroner Zustellung über den Contao-Messenger meldet der Aufruf Erfolg, sobald die
  E-Mail eingestellt ist; ein späterer Fehler wird nicht erkannt. In diesem Projekt
  (Contao 4.13 ohne `symfony/messenger`) wird synchron versendet; ein Transportfehler
  wird beim Versandaufruf erkannt.

### Bestellungen ohne Checkout-Snapshot der E-Rechnung

Bestellungen, die vor dem Einsatz der E-Rechnung aufgegeben wurden, haben keinen
Checkout-Snapshot der E-Rechnung. Für sie entsteht kein Rechnungsdatensatz
(z. B. `EINVOICING_SNAPSHOT_MISSING_TAX_COUNTRY`) und damit auch keine umgestellte
Standard-PDF-Rechnung. Offene Rechnungen für solche Bestellungen vor dem Umstellen der
Kopien versenden.

### Projekt-Scripts testen

Ein Projekt-Script mit Abruf und Ausgabe in getrennten Methoden (wie im Codebeispiel
`parse()` und `createInvoiceFile()`) lässt sich mit einem bekannten Rechnungsdatensatz
testen:

- Den Datensatz für eine bekannte Testbestellung außerhalb des Nachrichtenversands
  abrufen:

```php
$invoiceRecord = System::getContainer()
    ->get(InvoiceRecordService::class)
    ->getInvoiceRecord(['id' => $testOrderId], 'TEST-0001');
```

  Ohne Versandvorgang ermittelt der Dienst einen eigenen Datensatz; das Rechnungsdatum
  ist der Zeitpunkt des Abrufs.
- Den Datensatz an die Ausgabemethode übergeben und die gedruckten Werte mit dem
  Datensatz vergleichen, z. B. mit einer TCPDF-Unterklasse, die `createPdf()` liefert
  und jeden Text aufzeichnet. Die Werte des Datensatzes entsprechen denen der
  E-Rechnung derselben Nachricht (das XML ist führend).
- Ob ein Script die Werte richtig druckt, prüft das System nicht.

### Entwickler und Erweiterungen

- Die Erklärung als Rechnungsanhang wird an den Nachrichtenmodellen vor dem Hook
  `beforeSendingOrderMessage` erkannt. Fügt ein Projekt-Hook einem Nachrichtentyp ohne
  erklärten Anhang ein erklärtes Script hinzu, läuft es ohne Versandvorgang und ohne
  die Prüfungen der Rechnungsnachricht.
- Zwei Script-Dateien mit demselben Klassennamen (z. B. Installations- und
  Theme-Kopie von `dynamicAttachment_invoice_01.php`) können nicht im selben Aufruf
  geladen werden; ein Nachrichtenmodell verwendet nur eine davon.
- Konstruktoren mit zusätzlichen Parametern (Autowiring; relevant nur für Projekte,
  die diese Klassen selbst instanziieren): `Script\InvoiceRecordService`,
  `Service\EInvoicingFailureReporter`, `Contao\EInvoicingOrderMessageHook`,
  `Dispatch\InvoiceMessageDispatcher` und
  `LeadingSystems\MerconisBundle\Command\EInvoiceExportCommand`.
- Nicht mehr gelesen werden die Einträge `ls_shop_einvoicingSellerIban`,
  `ls_shop_einvoicingSellerBic`, `ls_shop_einvoicingPaymentTermsDays` und
  `ls_shop_einvoicingPaymentTermsNote` in `system/config/localconfig.php`. Sie können
  nach Schritt 2 entfernt werden.

### Berührte Dateien des Merconis-Core

Für die spätere Auslagerung der E-Rechnung in eine eigene Erweiterung sind neben den
Dateien der Versandschleife und der Rückmeldung im Backend
(`ls_shop_orderMessages.php`, `ls_shop_ajaxController.php`,
`ls_shop_generalHelper.php`, `template_beMessageTypeButton_default.html5`,
`tl_ls_shop_orders.php`) und der Standard-PDF-Rechnung folgende Dateien geändert:

- `src/Resources/config/services.yml`: Dienste der E-Rechnung im Block
  `[E-Invoicing]` (`PaymentAndHeaderDataResolver`, `InvoiceRecordService`,
  `InvoiceMessageDispatchContext`, `InvoiceMessageDispatcher`,
  `EInvoicingMerchantNotificationThrottle` mit `cache.app`,
  `EInvoicingBackendFeedback`, `IssuedEInvoiceFinder`).
- `src/Migration/DynamicAttachmentPathsMigration.php`: Contao-Migration, die die Spalte
  `dynamicAttachmentPaths` in `tl_ls_shop_messages_sent` anlegt und die Werte von
  `dynamicPdfAttachmentPaths` übernimmt.
- `src/Resources/contao/dca/tl_ls_shop_messages_sent.php`: Feld `dynamicAttachmentPaths`
  statt `dynamicPdfAttachmentPaths`.
- `src/Resources/public/lscss/_miscBeStyles.scss`: Stile für den Fehlerzustand der
  Versand-Schaltfläche.

Die Versandschleife (`ls_shop_orderMessages.php`) und `tl_ls_shop_orders.php`
verwenden neben dem Dienst `InvoiceMessageDispatcher` die Werttypen
`Dispatch\MessageDispatchResult` und `Dispatch\MessageDispatchOutcome` der
E-Rechnungs-Schicht, auch für Nachrichten ohne Rechnungsanhang.
