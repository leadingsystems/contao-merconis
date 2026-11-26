# Manuelle Migration 003: E-Rechnung Live-Rollout

**Erstellt:** 2026-11-25

> **Hinweis zum Vorgehen:** Der Operator prüft entsprechend der bisherigen
> pragmatischen Vorgehensweise, wie die hier beschriebenen Zielzustände im
> Live-System erreicht werden. Das Vorgehen liegt in seinem Ermessen. Diese
> Migration enthält bewusst keine Ausführungsschritte, sondern beschreibt
> ausschließlich Zielzustände, bekannte Risiken und prüfbare Zustände.

## Kontext

Ab dem 01.01.2027 müssen die inländischen B2B-Rechnungen dieses Shops als
E-Rechnung gemäß EN 16931 ausgestellt werden. Dieser Rollout macht die
E-Rechnung im Live-System produktiv: Zu einer Bestellung entsteht eine
ZUGFeRD-/Factur-X-Hybriddatei (PDF/A-3 mit eingebettetem `factur-x.xml`).
Das Verhalten definiert `spec/product/08-e-invoicing.md` im
Project-Control-Repository.

Beteiligte Repositories:

- **Projektspezifischer Merconis Core** (dieses Repository, Branch
  `develop-m5sep`): portierte E-Rechnungs-Schicht im Namespace
  `LeadingSystems\MerconisBundle\EInvoicing`, DCA-Erweiterungen,
  Sprachdateien, Konsolenbefehl `merconis:einvoice:export`,
  Contao-Migration der EU-Länderliste, Bibliotheksanforderungen in
  `composer.json` (PHP `^8.2`) sowie die kanonische Fassung des
  Dynamic-Attachment-Scripts.
- **SHK-SEP Custom Bundle** (`merconis-custom-shk-sep`, Branch `develop`):
  Ableitung des Mengeneinheitencodes aus den Einheitendaten der
  Lieferanten im `storeCartItemInOrder`-Hook
  (`Order\Storage\Manipulator`).
- **Projektspezifische Dateien** (`app/files`, Branch `master`):
  im Shop verwendete Kopie des E-Rechnungs-Scripts unter
  `merconisfiles/dynamicAttachmentFiles/dynamicAttachment_einvoice_01.php`.

Die bisherige PDF-Rechnung bleibt unverändert und besteht neben der
E-Rechnung weiter (Übergangsbetrieb).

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

## POST-DEPLOY

Zielzustände nach Aktivierung des neuen Code-Stands.

- **POST-1 Code-Stand aktiv:** Der E-Rechnungs-Stand ist im Live-System
  aktiv:
  - Core-Fork mit der portierten E-Rechnung,
  - Custom Bundle mit der Ableitung des Mengeneinheitencodes,
  - `app/files` mit dem E-Rechnungs-Script unter
    `files/merconisfiles/dynamicAttachmentFiles/`.
- **POST-2 Nachvollziehbarer Stand:** Der aktive Stand jedes der drei
  Repositories ist als Commit nachvollziehbar und entspricht dem vom
  Operator abgenommenen Stand. Referenz bei Erstellung dieser Migration
  (in Run 011 getestet): Core-Fork `develop-m5sep` ab `666524fd`
  zuzüglich dieser Migration, Custom Bundle `develop` `d79bb1b`,
  `app/files` `master` `12ec403`.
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
- **POST-4 Datenbankschema:** Das Datenbankschema ist aktualisiert. Alle
  neuen E-Rechnungsspalten existieren:
  - `tl_ls_shop_orders`: `einvoicingDeliveryDate`, `einvoicingDebtorIban`,
    `einvoicingCreditorId`, `einvoicingMandateReference`,
    `einvoicingTaxCountry`, `einvoicingVatExemptionStatus`,
    `paymentMethod_einvoicingPaymentMeansCode`,
    `paymentMethod_einvoicingTaxCategory`,
    `shippingMethod_einvoicingTaxCategory`;
  - `tl_ls_shop_payment_methods`: `einvoicingPaymentMeansCode`,
    `einvoicingPaymentTermsDays`, `einvoicingPaymentTermsNote`;
  - `tl_member_group`: `lsShopEinvoicingPaymentTermsDays`,
    `lsShopEinvoicingPaymentTermsNote`;
  - `tl_member`: `lsShopEinvoicingDebtorIban`,
    `lsShopEinvoicingMandateReference`;
  - `tl_ls_shop_steuersaetze`: `einvoicingTaxCategory` (Vorgabe `auto`);
  - `tl_ls_shop_product`: `einvoicingUnitCode` (Vorgabe `H87`).

  Zusätzlich existieren je Shop-Sprache die Sprachspalten
  `einvoicingPaymentTermsNote_<sprache>` in `tl_ls_shop_payment_methods`
  und `lsShopEinvoicingPaymentTermsNote_<sprache>` in `tl_member_group`
  (Entwicklungsumgebung: `_de` und `_en`). Sie entstehen nicht durch das
  Contao-Datenbank-Update, sondern durch Merconis beim Laden des DCA,
  sobald die jeweilige Basisspalte existiert. Gepflegte Inhalte dieser
  Spalten bleiben erhalten (siehe R-7).
- **POST-5 EU-Länderliste:** Die EU-Länderliste in den Shop-Einstellungen
  ist gefüllt. Ist sie beim Datenbank-Update leer, belegt die
  Contao-Migration `InitializeEuCountryCodesMigration` sie mit den
  aktuellen EU-Mitgliedstaaten vor; gepflegte Werte bleiben unverändert.
- **POST-6 Backend-Konfiguration:** Die Backend-Konfiguration ist erfolgt:
  - Die Verkäuferdaten in den Shop-Einstellungen sind gepflegt
    (`spec/product/08-e-invoicing.md`, Abschnitt "Konfiguration",
    Unterabschnitt "Shop-Einstellungen"), einschließlich der dort
    genannten bedingten Pflichtangaben für die genutzten Zahlungsarten.
  - Die IBAN des Verkäufers in den Shop-Einstellungen und, bei
    SEPA-Lastschrift (Code 59), die Käufer-IBAN an den Mitgliedern sind in
    elektronischer Form ohne Leerzeichen eingetragen. Das System normalisiert
    die Eingabe nicht und übernimmt sie unverändert in die E-Rechnung (BT-84,
    BT-91).
  - Jede Zahlungsart hat einen Payment Means Code.
  - Die EU-Länderliste ist geprüft.
  - Die Zahlungskonditionen (Zahlungsziel in Tagen, Zahlungsbedingungen)
    sind an den Zahlungsarten und gegebenenfalls an den Mitgliedergruppen
    gepflegt.
  - Die Steuersätze, die die Umkehr der Steuerschuld abbilden, behalten
    die Steuerkategorie `auto`. In der Entwicklungsumgebung sind das ID 4
    (`TaxCode-7`, "Umsatzsteuerfrei - Umkehr der Steuerschuld §13b UStG")
    und ID 5 (`TaxCode-8`, "Umsatzsteuerfrei n.§13b UStG Bauleistungen").
    Im Live-System werden sie über die Bezeichnung identifiziert; die IDs
    können abweichen.
  - Die Rechnungsvorlage (Nachrichtentyp "Rechnung") enthält in jeder im Shop
    genutzten Sprachfassung beide Dynamic Attachments: die bisherige
    PDF-Rechnung und die E-Rechnung
    (`dynamicAttachment_einvoice_01.php`). Die Zuweisung beschreibt
    `pcf-migrations/002-deploy-dynamic-attachment-einvoice-script.md`.
    Das Script selbst gelangt in diesem Projekt über `app/files` ins
    Live-System (POST-1); für das Live-System haben die Zielzustände dieser
    Migration Vorrang vor den Schritten in 002.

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
  Zahlungsarten nur mit Payment Means Code.
- **R-5 Fehlende Backend-Konfiguration:** Ohne Backend-Konfiguration
  (POST-6) scheitert jede E-Rechnung. Bei Verwendung der Rechnungsvorlage
  mit beiden Anhängen geht die Nachricht dann nur mit der PDF-Rechnung
  hinaus; der Shopbetreiber erhält je Nachricht eine Fehler-E-Mail.
- **R-6 Testbestellungen:** Testbestellungen im Live-System verbrauchen
  Nummern des Rechnungszählers und durchlaufen die Verteilung auf die
  lieferantenspezifischen Exporter.
- **R-7 Datenverlust der Sprachspalten:** Die Sprachspalten
  `einvoicingPaymentTermsNote_<sprache>` und
  `lsShopEinvoicingPaymentTermsNote_<sprache>` legt Merconis dynamisch an
  (POST-4); in den DCA- und SQL-Definitionen eines Caches, der vor ihrer
  Entstehung aufgebaut wurde, fehlen sie. Läuft das Contao-Datenbank-Update
  mit einem solchen veralteten Cache, schlägt es das `DROP` dieser Spalten
  vor. Wird der Vorschlag übernommen, gehen die gepflegten
  Zahlungsbedingungen verloren. Daraus folgt: Ein Datenbank-Update, das
  nach Entstehung der Basisspalten wirksam wird, beruht auf einem Cache im
  Zielzustand POST-3.
- **R-8 Veralteter Symfony-Container:** Die Konstruktor-Signatur von
  `Order\Storage\Manipulator` (Custom Bundle) ist von einem auf drei
  Argumente gewachsen. Ist der kompilierte Symfony-Container nicht neu
  aufgebaut, erzeugt er den `Manipulator` mit der alten Signatur, und der
  Bestellabschluss bricht im `storeCartItemInOrder`-Hook mit
  `ArgumentCountError` ab. In der Entwicklungsumgebung war der Container
  sowohl der Umgebung `dev` als auch `prod` betroffen.
- **R-9 Geänderte Gebühren vor dem Rechnungsversand:** Die E-Rechnung
  übernimmt Betrag und Steuer einer Zahlungsgebühr und der Versandkosten aus
  der Bestellung, berücksichtigt einen Zuschlag aber nur, wenn die Zahlungs-
  bzw. Versandart bei der Erzeugung noch eine Gebührenart ungleich
  "keine Gebühr" hat. Wird die Gebührenart zwischen Bestellabschluss und
  Rechnungsnachricht auf "keine Gebühr" geändert, fehlt der Zuschlag in der
  E-Rechnung, und die Differenz erscheint als Rundungsbetrag. Diese E-Rechnung
  ist gegen EN 16931 ungültig (`BR-CO-15`, `BR-CO-16`) und wird ohne
  Fehler-E-Mail versendet. Daraus folgt: Die Gebührenart einer Zahlungs-
  oder Versandart bleibt unverändert, solange Bestellungen mit dieser Gebühr
  ohne versendete Rechnungsnachricht bestehen.
- **R-10 Fehler-E-Mails bei Umkehr der Steuerschuld:** Für Bestellungen mit
  den Steuersätzen der Umkehr der Steuerschuld (POST-6, Kategorie `auto`)
  scheitert die E-Rechnung bestimmungsgemäß; die zugehörigen Fehler-E-Mails
  sind erwartet. Ihre Fehlergründe nennen einen fehlenden Checkout-Snapshot
  der Steuerkategorie (`EINVOICING_SNAPSHOT_MISSING_BT_151`, bei Versandkosten
  `EINVOICING_SNAPSHOT_MISSING_BT_102`) und fordern zur Korrektur und
  Nacherzeugung auf. Für diese Bestellungen ist beides nicht vorgesehen: Eine
  Nacherzeugung scheitert erneut, und die Rechnung entsteht außerhalb des
  Systems. Daraus folgt: Die Steuersätze der Umkehr der Steuerschuld behalten
  auch nach solchen Fehler-E-Mails die Kategorie `auto`; insbesondere erhalten
  sie nicht die Kategorie `AE`.

## Verifikation

- **V-1 Rechnungsnachricht:** Eine Testbestellung erhält eine
  Rechnungsnachricht mit beiden Anhängen, `invoice_<Nummer>.pdf` und
  `invoice-<Nummer>-zugferd.pdf`, mit derselben Rechnungsnummer. Die
  E-Rechnung ist ein PDF/A-3 mit eingebettetem `factur-x.xml` und wird von
  einem externen Validator gegen EN 16931 als gültig bestätigt. Beträge und
  Steueraufschlüsselung beider Dokumente stimmen überein.
- **V-2 Snapshot:** Bei dieser Bestellung sind die Snapshot-Felder der
  Bestellung (POST-4, `tl_ls_shop_orders`) und die E-Rechnungsschlüssel in
  den Positionen befüllt (`einvoicingTaxCategory`, `einvoicingUnitCode` in
  `extendedInfo`), einschließlich des aus den Lieferanten-Einheitendaten
  abgeleiteten Mengeneinheitencodes.
- **V-3 Altbestellung:** Eine Rechnungsnachricht für eine Altbestellung
  (ohne Snapshot) enthält nur die bisherige PDF-Rechnung. Zu ihr gibt es
  einen `tl_log`-Eintrag mit Fehlercode und eine Fehler-E-Mail an den
  Shopbetreiber.
- **V-4 Backend:** Das Backend zeigt den Bereich "E-Rechnung" in
  Shop-Einstellungen, Mitgliedern, Mitgliedergruppen, Bestellungen,
  Zahlungsarten und Steuersätzen sowie den Mengeneinheitencode hinter der
  Mengeneinheit im Produkt.
- **V-5 Konsolenbefehl:** Der Konsolenbefehl `merconis:einvoice:export` ist
  im Live-System verfügbar und erzeugt für die Testbestellung das XML und
  die Hybriddatei.
- **V-6 Unveränderter Betrieb:** Shop und Backend funktionieren nach dem
  Rollout unverändert.
- **V-7 Fork-Version:** Die Version des Forks im Live-System entspricht dem
  erwarteten Stand (POST-2) und nicht dem gesperrten Stand `a9bffa7`.
  Solange `app/composer.lock` den Fork auf `a9bffa7` sperrt (R-1), belegt
  eine Versionsangabe aus den Composer-Metadaten allein den aktiven Stand
  nicht.
- **V-8 Sprachspalten erhalten:** Die Sprachspalten
  `einvoicingPaymentTermsNote_<sprache>` (`tl_ls_shop_payment_methods`) und
  `lsShopEinvoicingPaymentTermsNote_<sprache>` (`tl_member_group`)
  existieren für jede Shop-Sprache, und gepflegte Zahlungsbedingungen sind
  in ihnen erhalten. Die vom Contao-Datenbank-Update vorgeschlagenen
  Änderungen enthalten kein `DROP` dieser Spalten (R-7).
- **V-9 Bestellabschluss ohne Konstruktorfehler:** Der Bestellabschluss der
  Testbestellung ist ohne `ArgumentCountError` abgeschlossen; das
  Fehlerprotokoll der Anwendung enthält keinen `ArgumentCountError` zu
  `Order\Storage\Manipulator::__construct()`. Der kompilierte Container
  erzeugt den `Manipulator` mit drei Argumenten (R-8).
