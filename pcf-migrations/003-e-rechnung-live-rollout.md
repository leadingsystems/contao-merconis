# Manuelle Migration 003: E-Rechnung Live-Rollout

**Erstellt:** 2026-11-25
**Aktualisiert:** 2026-12-09 (gemeinsamer Rollout mit der zweiten Portierung der
E-Rechnung, Quellstand `04c4527b`)

> **Hinweis zum Vorgehen:** Der Operator prüft entsprechend der bisherigen
> pragmatischen Vorgehensweise, wie die hier beschriebenen Zielzustände im
> Live-System erreicht werden. Das Vorgehen liegt in seinem Ermessen. Diese
> Migration enthält bewusst keine Ausführungsschritte, sondern beschreibt
> ausschließlich Zielzustände, bekannte Risiken und prüfbare Zustände.

## Kontext

Ab dem 01.01.2027 müssen die inländischen B2B-Rechnungen dieses Shops als
E-Rechnung gemäß EN 16931 ausgestellt werden. Dieser Rollout bringt beide
Portierungen der E-Rechnung gemeinsam ins Live-System: die erste Portierung
(Quellstand `31ab8d64`) und die zweite Portierung (Quellstand `04c4527b`). Die
erste Portierung war nicht produktiv; ein Live-Stand nur mit ihr ist nicht
vorgesehen.

Das Verhalten definieren `spec/product/08-e-invoicing.md` (insbesondere die
Abschnitte "Rechnungsnachricht" und "Einführung und Umstellung") und
`spec/product/10-order-messages.md` im Project-Control-Repository,
Spezifikationsstand `2026-12-09.2`. In diesem Shop entsteht die E-Rechnung als
reines CII-XML und geht zusammen mit der umgestellten PDF-Rechnung in derselben
Nachricht hinaus.

Die Einrichtung der Scripts beschreiben die Paketanleitungen
`pcf-migrations/002-deploy-dynamic-attachment-einvoice-script.md` und
`pcf-migrations/003-einvoicing-invoice-messages-and-payment-data.md`. Für das
Live-System haben die Zielzustände dieser Migration Vorrang vor deren Schritten.

Beteiligte Repositories:

- **Projektspezifischer Merconis Core** (dieses Repository, Branch
  `develop-m5sep`): E-Rechnungs-Schicht im Namespace
  `LeadingSystems\MerconisBundle\EInvoicing` auf dem Quellstand `04c4527b`,
  DCA-Erweiterungen, Sprachdateien, Konsolenbefehl `merconis:einvoice:export`,
  Contao-Migrationen der EU-Länderliste und der Spalte `dynamicAttachmentPaths`,
  Versandschleife der Bestellnachrichten mit Rechnungsnachricht und
  Zustellfehlern, Rückmeldung im Backend, Bibliotheksanforderungen in
  `composer.json` (PHP `^8.2`) sowie die kanonische Fassung des
  Dynamic-Attachment-Scripts.
- **SHK-SEP Custom Bundle** (`merconis-custom-shk-sep`, Branch `develop`):
  Ableitung des Mengeneinheitencodes aus den Einheitendaten der
  Lieferanten im `storeCartItemInOrder`-Hook
  (`Order\Storage\Manipulator`).
- **Projektspezifische Dateien** (`app/files`, Branch `master`): unter
  `merconisfiles/dynamicAttachmentFiles/` das E-Rechnungs-Script
  `dynamicAttachment_einvoice_01.php`, die unveränderte bisherige PDF-Rechnung
  `dynamicAttachment_invoice_01.php` und die umgestellte PDF-Rechnung
  `dynamicAttachment_invoice_02.php`; die Mapping-Datei der Käuferdaten unter
  `merconisfiles/theme/dynamicAttachmentFiles/einvoicing-field-mapping.php`.

Bis einschließlich 31.12.2026 erhält der Käufer die bisherige PDF-Rechnung
unverändert; ab dem 01.01.2027 die umgestellte PDF-Rechnung und die E-Rechnung
(`spec/product/08-e-invoicing.md`, Abschnitt "Einführung und Umstellung").

## PRE-DEPLOY

Zielzustände, die erreicht sind, bevor der neue Code-Stand im Live-System
aktiv ist.

- **PRE-1 PHP-Version:** Die PHP-Version ist mindestens 8.2, sowohl auf der
  Kommandozeile als auch im Webserver-PHP.
- **PRE-2 PHP-Extensions:** Die Extensions `dom`, `fileinfo`, `json`,
  `libxml`, `simplexml`, `zip`, `gd`, `mbstring`, `zlib` und `iconv` sind in
  beiden PHP-Umgebungen (Kommandozeile und Webserver) verfügbar.
- **PRE-3 Bibliotheken:** `horstoeko/zugferd` (`^1.0`) und `mpdf/mpdf`
  (`^8.0`) sind samt ihren Abhängigkeiten verfügbar und in den
  Composer-Metadaten der Anwendung (`composer.json`, `composer.lock`)
  nachvollziehbar erfasst. Andere Pakete sind dabei nicht ungewollt
  verändert, insbesondere nicht der Merconis-Fork und der Contao-Core.
  In der Entwicklungsumgebung getestet: `horstoeko/zugferd` `v1.0.135`,
  `mpdf/mpdf` `v8.3.1`.
- **PRE-4 Uhr-Bibliotheken:** `psr/clock` (`^1.0`) und `symfony/clock`
  (`^6.4 || ^7.0`) sind samt ihren Abhängigkeiten verfügbar und in den
  Composer-Metadaten der Anwendung (`composer.json`, `composer.lock`)
  nachvollziehbar erfasst. In der Entwicklungsumgebung getestet: `psr/clock`
  `1.0.0`, `symfony/clock` `v7.4.0`. Beide stehen dort nur als indirekte
  Abhängigkeiten in `composer.lock` (`symfony/clock` über
  `terminal42/escargot`), nicht als direkte Anforderungen in `composer.json`
  (siehe R-21).

## POST-DEPLOY

Zielzustände nach Aktivierung des neuen Code-Stands.

- **POST-1 Code-Stand aktiv:** Der Stand beider Portierungen ist im
  Live-System aktiv:
  - Core-Fork mit der zweiten Portierung der E-Rechnung,
  - Custom Bundle mit der Ableitung des Mengeneinheitencodes,
  - `app/files` unter `files/merconisfiles/` mit dem neuen E-Rechnungs-Script
    `dynamicAttachmentFiles/dynamicAttachment_einvoice_01.php`, der
    unveränderten `dynamicAttachmentFiles/dynamicAttachment_invoice_01.php`,
    der neuen `dynamicAttachmentFiles/dynamicAttachment_invoice_02.php` und der
    Mapping-Datei `theme/dynamicAttachmentFiles/einvoicing-field-mapping.php`.
- **POST-2 Nachvollziehbarer Stand:** Der aktive Stand jedes der drei
  Repositories ist als Commit nachvollziehbar und entspricht dem vom
  Operator abgenommenen Stand. Referenz bei der Aktualisierung dieser
  Migration (in Run 012 abgenommen): Core-Fork `develop-m5sep` ab `086e9fb4`
  einschließlich des Commits mit dieser Fassung der Migration (Hotfix aus der
  Abnahme von Run 012); Custom Bundle `develop` `454b1fa`; `app/files`
  `master` `1de1ae9`. Die Stände von Custom Bundle und `app/files` enthalten
  auch Änderungen außerhalb der E-Rechnung.
- **POST-3 Autoloader und Cache:** Autoloader und Cache sind aktuell. Im
  Einzelnen:
  - Der aktive Autoloader-Stand kennt die Klassen der E-Rechnungs-Schicht,
    der beiden Bibliotheken und der neuen Custom-Bundle-Klassen
    `Order\EInvoicingUnitCodeResolver` und `Order\HornArticleUnitDataReader`.
  - Der kompilierte Symfony-Container jeder im Live-System genutzten
    Umgebung entspricht dem aktiven Code-Stand. Insbesondere erzeugt er
    `Order\Storage\Manipulator` des Custom Bundles mit drei
    Konstruktor-Argumenten (`Data`, `EInvoicingUnitCodeResolver`,
    `HornArticleUnitDataReader`).
  - Der Contao-Cache (DCA- und SQL-Definitionen) ist nach Aktivierung des
    neuen Code-Stands und nach Entstehung der E-Rechnungsspalten aufgebaut
    und enthält die Sprachspalten aus POST-4.
  - Abhängigkeit: Dieser Zielzustand setzt PRE-1 voraus (siehe R-2).
- **POST-4 Datenbankschema:** Das Datenbankschema ist aktualisiert. Die neuen
  Felder existieren:
  - `tl_ls_shop_orders`: `einvoicingDeliveryDate`, `einvoicingDebtorIban`,
    `einvoicingCreditorId`, `einvoicingMandateReference`,
    `einvoicingTaxCountry`, `einvoicingVatExemptionStatus`,
    `paymentMethod_einvoicingPaymentMeansCode`,
    `paymentMethod_einvoicingTaxCategory`,
    `shippingMethod_einvoicingTaxCategory`;
  - `tl_ls_shop_payment_methods`: `einvoicingPaymentMeansCode`,
    `einvoicingPaymentTermsDays`, `einvoicingPaymentTermsNote`;
  - `tl_member`: `lsShopEinvoicingDebtorIban`,
    `lsShopEinvoicingMandateReference`;
  - `tl_ls_shop_steuersaetze`: `einvoicingTaxCategory` (Vorgabe `auto`);
  - `tl_ls_shop_product`: `einvoicingUnitCode` (Vorgabe `H87`);
  - `tl_ls_shop_messages_sent`: `dynamicAttachmentPaths`.

  `dynamicAttachmentPaths` enthält die Werte der bisherigen Spalte
  `dynamicPdfAttachmentPaths`; die Übernahme leistet die Contao-Migration
  `DynamicAttachmentPathsMigration`. `dynamicPdfAttachmentPaths` existiert erst
  dann nicht mehr, wenn ihre Werte übernommen sind (siehe R-11).

  E-Rechnungsspalten an `tl_member_group` gibt es nicht
  (`lsShopEinvoicingPaymentTermsDays`, `lsShopEinvoicingPaymentTermsNote` und
  ihre Sprachspalten, siehe R-7).

  Zusätzlich existieren je Shop-Sprache die Sprachspalten
  `einvoicingPaymentTermsNote_<sprache>` in `tl_ls_shop_payment_methods`
  (Entwicklungsumgebung: `_de` und `_en`). Sie entstehen nicht durch das
  Contao-Datenbank-Update, sondern durch Merconis beim Laden des DCA,
  sobald die Basisspalte existiert. Gepflegte Inhalte dieser
  Spalten bleiben erhalten (siehe R-7).
- **POST-5 EU-Länderliste:** Die EU-Länderliste in den Shop-Einstellungen
  ist gefüllt. Ist sie beim Datenbank-Update leer, belegt die
  Contao-Migration `InitializeEuCountryCodesMigration` sie mit den
  aktuellen EU-Mitgliedstaaten vor; gepflegte Werte bleiben unverändert.
- **POST-6 Backend-Konfiguration:** Die Backend-Konfiguration ist erfolgt
  (`spec/product/08-e-invoicing.md`, Abschnitt "Konfiguration"):
  - Shop-Einstellungen, Bereich "E-Rechnung": Die Verkäuferdaten sind
    vollständig. Die Verkäuferkonten sind Commerzbank Karlsruhe, dann Deutsche
    Bank Pforzheim, mit denselben IBAN und BIC wie im Hintergrundbild der
    PDF-Rechnung. Die Lieferantennummer ist `8999`. Die Vorlage für den
    Verwendungszweck ist `{customerNumber} {invoiceNumber}`. Die Festlegung
    "bezahlt" ist nicht gesetzt. Die EU-Länderliste ist geprüft.
  - Bei SEPA-Lastschrift (Code 59) ist die Käufer-IBAN an den Mitgliedern in
    elektronischer Form ohne Leerzeichen eingetragen. Das System normalisiert
    diese Eingabe nicht und übernimmt sie unverändert in die E-Rechnung
    (BT-91).
  - Zahlungsarten: Jede Zahlungsart hat einen Payment Means Code. "auf
    Rechnung" hat das Zahlungsziel 14 Tage und Zahlungsbedingungen mit Hinweis
    auf die Zentralregulierung. Vorkasse hat das Zahlungsziel 0 Tage und
    Zahlungsbedingungen mit Vorbehalt (sinngemäß "Bereits geleistete Zahlungen
    werden angerechnet."). Die Werte hat der Operator bei der Abnahme von
    Run 012 festgelegt (Entwicklungsumgebung: Vorkasse "Zahlbar sofort ohne
    Abzug. Bereits geleistete Zahlungen werden angerechnet."; "auf Rechnung"
    der Text der bisherigen Zusatzinformation zu Zentralregulierung und Frist,
    ohne Bankverbindung). Die Texte übernehmen die bisherige Zusatzinformation
    der Zahlungsarten.
  - Die Steuersätze, die die Umkehr der Steuerschuld abbilden, behalten
    die Steuerkategorie `auto`. In der Entwicklungsumgebung sind das ID 4
    (`TaxCode-7`, "Umsatzsteuerfrei - Umkehr der Steuerschuld §13b UStG")
    und ID 5 (`TaxCode-8`, "Umsatzsteuerfrei n.§13b UStG Bauleistungen").
    Im Live-System werden sie über die Bezeichnung identifiziert; die IDs
    können abweichen.
- **POST-7 Nachrichtentypen bis einschließlich 31.12.2026:**
  - "Rechnung" (Entwicklungsumgebung: ID 4): Die Nachrichtenmodelle enthalten
    als Dynamic Attachment nur `dynamicAttachment_invoice_01.php`, kein
    E-Rechnungs-Script. Empfänger und Zähler sind unverändert
    (Entwicklungsumgebung: Zählerformat `{{date:Ymd}}{{counter}}`, Neustart
    täglich).
  - Ein Test-Nachrichtentyp mit Auslöser "manuell" existiert. Seine
    Nachrichtenmodelle enthalten `dynamicAttachment_invoice_02.php` und
    `dynamicAttachment_einvoice_01.php` und als flexiblen Inhalt
    `einvoicingOutputFormat` = `xml`. Empfänger ist nur eine interne Adresse,
    keine Kunden- und keine Mitgliedsadresse. Sein Zähler hat ein
    unterscheidbares Format (z. B. `TEST-{{date:Ymd}}{{counter}}`).
  - Ein offizieller E-Rechnungs-Nachrichtentyp ist vor dem 01.01.2027 nicht
    versendbar (kein veröffentlichtes Nachrichtenmodell) und für keine
    Bestellung versendet.
  - Bis einschließlich 31.12.2026 enthält die Zusatzinformation der
    Zahlungsarten weiterhin Frist, Hinweis auf die Zentralregulierung,
    Verwendungszweck und Bankverbindungen, weil die bisherige PDF-Rechnung über
    "Rechnung" die offizielle Rechnung ist und diese Angaben nur aus der
    Zusatzinformation bezieht. Auf der umgestellten PDF-Rechnung des
    Test-Nachrichtentyps erscheinen sie dadurch doppelt.
- **POST-8 Zielzustand ab 01.01.2027 (Umstellung):**
  - Der offizielle E-Rechnungs-Nachrichtentyp mit Auslöser "manuell" hat
    veröffentlichte Nachrichtenmodelle mit `dynamicAttachment_invoice_02.php`
    und `dynamicAttachment_einvoice_01.php` und `einvoicingOutputFormat` =
    `xml`. Er hat dieselben Empfänger wie "Rechnung" (`email` und
    `shk_invoice_email` der Kundendaten und die feste Adresse des Modells von
    "Rechnung"; Entwicklungsumgebung und Live-Stand vom 2026-04-22:
    `zr-pdf@shknet.de`) und dasselbe Zählerformat mit demselben
    Neustart-Zyklus wie "Rechnung". Ab dem Umstellungstag vergibt nur er
    Nummern in diesem Format.
  - "Rechnung" und der Test-Nachrichtentyp haben kein veröffentlichtes
    Nachrichtenmodell.
  - Ab der Umstellung enthält die Zusatzinformation der Zahlungsarten keine
    Angaben zu Zahlungsziel, Fälligkeit, Bankverbindung und Verwendungszweck
    (`spec/product/08-e-invoicing.md`, Abschnitt "Umgestellte PDF-Rechnung",
    Pflicht des Shopbetreibers).

## Bekannte Risiken

- **R-1 Gesperrter Fork-Stand:** `app/composer.lock` sperrt den Fork auf
  den veralteten Stand `live-m5sep` (Commit `a9bffa7`, Version
  `dev-live-m5sep`); tatsächlich im Einsatz ist `develop-m5sep`. Jede
  Composer- oder Contao-Manager-Aktion, die den Fork neu auflöst, kann ihn
  auf den veralteten Stand ohne E-Rechnung zurücksetzen.
- **R-2 Plattformprüfung des Autoloaders:**
  `vendor/composer/platform_check.php` der Entwicklungsumgebung verlangt
  PHP 8.2 (`PHP_VERSION_ID >= 80200`). Wird dieser Autoloader-Stand bei
  niedrigerer PHP-Version aktiv, fällt der gesamte Shop aus (HTTP 500 und
  Abbruch auf der Kommandozeile). Daraus folgt: Der PHP-Zielzustand PRE-1
  ist erreicht, bevor der Autoloader-Zielzustand POST-3 erreicht ist.
- **R-3 Direkte Bibliotheksanforderungen:** `horstoeko/zugferd` und
  `mpdf/mpdf` stehen in der Entwicklungsumgebung als direkte Anforderungen
  in `app/composer.json`, weil der gesperrte Fork-Stand (R-1) sie nicht
  verlangt.
- **R-4 Pflichtfelder nach dem Rollout:** Nach dem Rollout lassen sich die
  Shop-Einstellungen nur mit vollständigen Verkäuferdaten speichern und
  Zahlungsarten nur mit Payment Means Code und mit Zahlungsziel (das
  Zahlungsziel ist seit der zweiten Portierung ein Pflichtfeld, Vorgabe 0).
- **R-5 Fehlende Backend-Konfiguration:** Ohne Backend-Konfiguration
  (POST-6) scheitert jede E-Rechnung. Nachrichten des Test- bzw. des
  offiziellen E-Rechnungs-Nachrichtentyps werden dann zurückgehalten, und der
  Shopbetreiber erhält Benachrichtigungen (höchstens eine je Bestellung,
  Nachrichtentyp und Fehlercodes in 24 Stunden). "Rechnung" ist nicht
  betroffen.
- **R-6 Testbestellungen:** Testbestellungen im Live-System verbrauchen
  Nummern des Rechnungszählers und durchlaufen die Verteilung auf die
  lieferantenspezifischen Exporter.
- **R-7 Datenverlust der Sprachspalten:** Das Löschen der E-Rechnungsspalten
  an `tl_member_group` einschließlich ihrer Sprachspalten (POST-4) ist
  beabsichtigt. Für die Sprachspalten `einvoicingPaymentTermsNote_<sprache>`
  an den Zahlungsarten gilt das Risiko unverändert: Merconis legt sie
  dynamisch an (POST-4); in den DCA- und SQL-Definitionen eines Caches, der
  vor ihrer Entstehung aufgebaut wurde, fehlen sie. Läuft das
  Contao-Datenbank-Update mit einem solchen veralteten Cache, schlägt es das
  `DROP` dieser Spalten vor. Wird der Vorschlag übernommen, gehen die
  gepflegten Zahlungsbedingungen verloren. Daraus folgt: Ein
  Datenbank-Update, das nach Entstehung der Basisspalten wirksam wird, beruht
  auf einem Cache im Zielzustand POST-3.
- **R-8 Veralteter Symfony-Container:** Die Konstruktor-Signatur von
  `Order\Storage\Manipulator` (Custom Bundle) ist von einem auf drei
  Argumente gewachsen. Ist der kompilierte Symfony-Container nicht neu
  aufgebaut, erzeugt er den `Manipulator` mit der alten Signatur, und der
  Bestellabschluss bricht im `storeCartItemInOrder`-Hook mit
  `ArgumentCountError` ab. In der Entwicklungsumgebung war der Container
  sowohl der Umgebung `dev` als auch `prod` betroffen.
- **R-9 Geänderte Gebühren vor dem Rechnungsversand:** Entfällt. Zuschläge
  kommen aus den Beträgen der Bestellung (`spec/product/08-e-invoicing.md`,
  Abschnitt "Positionen und Beträge").
- **R-10 Umkehr der Steuerschuld:** Für Bestellungen mit den Steuersätzen der
  Umkehr der Steuerschuld (POST-6, Kategorie `auto`) entsteht
  bestimmungsgemäß keine E-Rechnung; die E-Rechnungs-Nachricht wird
  zurückgehalten, und die Rechnung entsteht außerhalb des Systems. Die
  Benachrichtigungen nennen einen fehlenden Checkout-Snapshot der
  Steuerkategorie (`EINVOICING_SNAPSHOT_MISSING_BT_151`, bei Versandkosten
  `EINVOICING_SNAPSHOT_MISSING_BT_102`). Ihr Hinweis zum erneuten Auslösen
  gilt für diese Bestellungen nicht; ein erneutes Auslösen scheitert erneut.
  Daraus folgt: Die Steuersätze der Umkehr der Steuerschuld behalten auch
  nach solchen Benachrichtigungen die Kategorie `auto`; insbesondere erhalten
  sie nicht die Kategorie `AE`.
- **R-11 Vorzeitig gelöschte Spalte:** Wird `dynamicPdfAttachmentPaths`
  gelöscht, bevor ihre Werte in `dynamicAttachmentPaths` übernommen sind,
  verlieren die gesendeten Nachrichten ihre Verweise auf Dynamic Attachments.
- **R-12 Einmaliger Versand je Nachrichtentyp:** Merconis versendet jeden
  Nachrichtentyp pro Bestellung nur einmal, und die Konsole lehnt
  Bestellungen mit versendeter E-Rechnungsdatei ab
  (`EINVOICING_ALREADY_ISSUED`), auch wenn die Datei gelöscht ist. Ein
  Testversand sperrt deshalb den Test-Nachrichtentyp und die Konsole für
  diese Bestellung, nicht aber den offiziellen E-Rechnungs-Nachrichtentyp.
- **R-13 Gleiches Zählerformat:** Gleiches Zählerformat in zwei
  Nachrichtentypen ergibt am selben Tag dieselben Rechnungsnummern.
- **R-14 Zwei Rechnungen über denselben Umsatz:** Gehen für dieselbe
  Bestellung "Rechnung" und der offizielle E-Rechnungs-Nachrichtentyp an den
  Kunden, entstehen zwei Rechnungen über denselben Umsatz (§ 14c UStG). Das
  System verhindert das nicht.
- **R-15 Bestellungen ohne Snapshot nach dem 31.12.2026:** Bestellungen ohne
  Snapshot, die erst nach dem 31.12.2026 abgerechnet werden, können über das
  System keine Rechnung erhalten.
- **R-16 Gelöschte Testdateien:** Gelöschte Testdateien hinterlassen im
  Versandarchiv Einträge mit nicht mehr vorhandenen Anhängen.
- **R-17 Bisherige PDF-Rechnung neben einem Rechnungsanhang:** Stehen
  `dynamicAttachment_invoice_01.php` und ein erklärter Rechnungsanhang im
  selben Nachrichtentyp, wird die Nachricht zurückgehalten
  (`EINVOICING_ATTACHMENT_RECORD_NOT_USED`).
- **R-18 Konten auf der umgestellten PDF-Rechnung:** Die Konten stehen bis zu
  einer Änderung des Hintergrundbilds doppelt auf der umgestellten
  PDF-Rechnung; weichen sie ab, widersprechen sich die Angaben.
- **R-19 Empfänger der Benachrichtigungen:** Benachrichtigungen über
  gescheiterte E-Rechnungen gehen an die Shop-E-Mail-Adresse der
  Shop-Einstellungen (`ls_shop_ownEmailAddress`). In der Entwicklungsumgebung
  ist das `noreply@shk-einkauf.de`. Ist die Adresse kein gelesenes Postfach,
  erreicht keine Benachrichtigung einen Menschen; zurückgehaltene Rechnungen
  fallen dann nur im Systemprotokoll oder über die Rückmeldung im Backend auf.
- **R-20 Eingang der festen Adresse:** Über die feste Adresse (POST-8)
  erhält nach der Umstellung deren Eingang (vermutlich die Zentralregulierung
  der SHK; nicht belegt) die umgestellte PDF-Rechnung und zusätzlich das XML.
  Ob dieser Eingang beide Anhänge verarbeitet, ist vor der Umstellung mit SHK
  zu klären; entfällt die Adresse im offiziellen Typ, erhält dieser Eingang
  keine Rechnungen mehr.
- **R-21 Indirekte Uhr-Bibliotheken:** `psr/clock` und `symfony/clock` stehen
  nur als indirekte Abhängigkeiten in `app/composer.lock` (`symfony/clock`
  über `terminal42/escargot`), weil der gesperrte Fork-Stand (R-1) sie nicht
  verlangt. Entfällt die indirekte Abhängigkeit bei einer Composer-Aktion,
  fehlen die Pakete, und die E-Rechnung fällt aus. Das Risiko entfällt mit
  der Bereinigung von R-1 (wie R-3).

## Verifikation

- **V-1 Testversand:** Eine Testbestellung erhält über den
  Test-Nachrichtentyp eine Nachricht nur an die interne Adresse mit
  `invoice_<Nummer>.pdf` und `invoice-<Nummer>.xml` mit derselben
  Testnummer. Das XML wird von einem externen Validator gegen EN 16931 als
  gültig bestätigt. Rechnungsnummer, Rechnungsdatum, Leistungsdatum,
  Rechnungsbetrag, Steuer, Zahlungsangaben, Konten, Käuferanschrift,
  Kundennummer, Lieferantennummer und Verwendungszweck widersprechen sich
  zwischen PDF und XML nicht. BT-46 ist die SHK-Mitgliedsnummer, BT-29
  `8999`, BT-83 folgt der Vorlage, BT-49 ist `shk_invoice_email`, sofern
  gefüllt.
- **V-2 Snapshot:** Bei dieser Bestellung sind die Snapshot-Felder der
  Bestellung (POST-4, `tl_ls_shop_orders`) und die E-Rechnungsschlüssel in
  den Positionen befüllt (`einvoicingTaxCategory`, `einvoicingUnitCode` in
  `extendedInfo`), einschließlich des aus den Lieferanten-Einheitendaten
  abgeleiteten Mengeneinheitencodes.
- **V-3 Altbestellung:** Eine Altbestellung ohne Snapshot erhält über
  "Rechnung" die bisherige PDF-Rechnung unverändert. Über den
  Test-Nachrichtentyp wird ihre Nachricht zurückgehalten; die Schaltfläche in
  der Bestellübersicht zeigt den Fehlerzustand, es gibt einen
  `tl_log`-Eintrag und eine Benachrichtigung des Shopbetreibers.
- **V-4 Backend:** Das Backend zeigt den Bereich "E-Rechnung" in
  Shop-Einstellungen, Mitgliedern, Bestellungen, Zahlungsarten und
  Steuersätzen sowie den Mengeneinheitencode hinter der Mengeneinheit im
  Produkt. An Mitgliedergruppen gibt es keinen Bereich "E-Rechnung".
- **V-5 Konsolenbefehl:** Der Konsolenbefehl `merconis:einvoice:export` ist
  im Live-System verfügbar. Mit `--format=xml` erzeugt er für eine Bestellung
  ohne versendete E-Rechnungsdatei nur das XML; die Bestellung aus V-1 lehnt
  er mit `EINVOICING_ALREADY_ISSUED` ab.
- **V-6 Unveränderter Betrieb:** Shop und Backend funktionieren nach dem
  Rollout unverändert.
- **V-7 Fork-Version:** Die Version des Forks im Live-System entspricht dem
  erwarteten Stand (POST-2) und nicht dem gesperrten Stand `a9bffa7`.
  Solange `app/composer.lock` den Fork auf `a9bffa7` sperrt (R-1), belegt
  eine Versionsangabe aus den Composer-Metadaten allein den aktiven Stand
  nicht.
- **V-8 Sprachspalten erhalten:** Die Sprachspalten
  `einvoicingPaymentTermsNote_<sprache>` (`tl_ls_shop_payment_methods`)
  existieren für jede Shop-Sprache, und gepflegte Zahlungsbedingungen sind
  in ihnen erhalten. Die vom Contao-Datenbank-Update vorgeschlagenen
  Änderungen enthalten kein `DROP` dieser Spalten (R-7).
- **V-9 Bestellabschluss ohne Konstruktorfehler:** Der Bestellabschluss der
  Testbestellung ist ohne `ArgumentCountError` abgeschlossen; das
  Fehlerprotokoll der Anwendung enthält keinen `ArgumentCountError` zu
  `Order\Storage\Manipulator::__construct()`. Der kompilierte Container
  erzeugt den `Manipulator` mit drei Argumenten (R-8).
- **V-10 Bisherige PDF-Rechnung für neue Bestellungen:** Eine neue Bestellung
  erhält über "Rechnung" die bisherige PDF-Rechnung wie vor dem Rollout.
- **V-11 Gesendete Nachrichten vor dem Rollout:** Im Backend zeigen gesendete
  Nachrichten aus der Zeit vor dem Rollout ihre dynamischen Anhänge.
- **V-12 Zählerformat des offiziellen Typs:** Vor der Umstellung stimmen
  Zählerformat und Neustart-Zyklus des offiziellen
  E-Rechnungs-Nachrichtentyps mit "Rechnung" überein.
