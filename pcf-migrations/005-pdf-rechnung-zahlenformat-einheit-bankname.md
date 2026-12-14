# Manuelle Migration 005: PDF-Rechnung und E-Rechnung im Rollout V2

**Erstellt:** 2026-12-14
**Aktualisiert:** 2026-12-14 (Eskalation 1: Kurzformen der Maßeinheiten, Banknamen
bestätigt, Custom Bundle ohne Rollout, Verweise auf Migration 003 eindeutig, R-12
bei V-2); 2026-12-14 (Thema 0002: Bestellnummer als BT-14, Kommission als BT-10
über die Mapping-Datei, Artikelkennung der Positionen über den Hook
`einvoicingItemIdentification`; Custom Bundle wird mit V2 ausgerollt, Contao-Cache,
Abnahme-Testversände, Rückweg)

> **Hinweis zum Vorgehen:** Wie bei den Migrationen 003
> (`003-e-rechnung-live-rollout.md`) und 004 (`004-e-rechnung-snapshot-nachtrag.md`)
> beschreibt diese Migration Zielzustände, bekannte Risiken und prüfbare Zustände.
> "Migration 003" meint in dieser Datei stets `003-e-rechnung-live-rollout.md`,
> nicht `003-einvoicing-invoice-messages-and-payment-data.md`. Wie sie im
> Live-System erreicht werden, liegt im Ermessen des Operators. Befehlsaufrufe und
> Abfragen sind Referenzen, keine verbindlichen Ausführungsanweisungen.
>
> **Weg des Rollouts:** Weg aus P2b (Debugging 0049). Core-Fork und Custom Bundle
> werden gemeinsam ausgerollt (Operator, 2026-12-14; ersetzt für V2 die Festlegung
> "nur gemergt" aus Eskalation 1 zu Thema 1): `live-m5sep` (Core-Fork) und
> `master` (Custom Bundle) per Fast-Forward auf die abgenommenen Commits, danach
> ein gemeinsames
> Composer-Update genau dieser beiden Pakete
> (`leadingsystems/contao-merconis leadingsystems/merconis-custom-shk-sep`) mit
> vorherigem Dry-Run und `--prefer-dist`; `app/files` per FTP. Die einzelnen
> Schritte begleitet Debugging 0049; diese Migration legt sie nicht fest.

## Kontext

Thema 1 der Patch Session 023 (Rollout V2 der E-Rechnung) behebt drei Mängel der
umgestellten PDF-Rechnung `dynamicAttachment_invoice_02.php`:

1. **Zahlenformat:** Preise, Beträge und Mengen erschienen im Nachrichtenversand
   mit Dezimalpunkt und ohne Tausendertrennzeichen (z. B. `157.94 €`). Sie
   verwenden jetzt die an der Bestellung gespeicherten Trennzeichen
   (`decimalsSeparator`, `thousandsSeparator`), wie bisher schon der Steuersatz.
2. **Einheit:** Die Einheit beim Einzelpreis stammt jetzt aus dem
   Einheitencode (BT-130) der Position im Rechnungsdatensatz, mit Klarnamen aus
   den Sprachdateien (z. B. `154,45 €/Stück`, `XPK` als "Packung"). Maßeinheiten
   erscheinen als Kurzform, in `de` und `en` gleich (`MTR` "m", `MTK` "m²",
   `MTQ` "m³", `KGM` "kg"). Ein Code ohne Klarnamen erscheint als Code. Der
   Anzeigetext der Shop-Mengeneinheit wird nicht mehr verwendet; die Mengenspalte
   bleibt ohne Einheit.
3. **Bankname:** Je Verkäuferkonto ist in den Shop-Einstellungen optional ein
   Bankname erfassbar. Er erscheint nur im Kontenblock der umgestellten
   PDF-Rechnung, nicht in der E-Rechnung und nicht auf der Standard-PDF-Rechnung.

Thema 2 derselben Patch Session ergänzt die E-Rechnung (XML) um Angaben, die
bisher nur auf der PDF-Rechnung standen:

4. **Bestellnummer:** Die Bestellnummer des Shops steht als Auftragsreferenz
   BT-14 (`ram:SellerOrderReferencedDocument/ram:IssuerAssignedID`) im XML. Die
   Bestellreferenz des Käufers (BT-13) bleibt leer.
5. **Kommission:** Die im Checkout erfasste Kommission (Formularfeld
   `commission`) steht als Käuferreferenz BT-10 (`ram:BuyerReference`) im XML,
   als eingegebener Text. Ohne Kommission entfällt BT-10. Grundlage ist der neue
   Eintrag `'buyerReference' => 'commission'` in der Mapping-Datei
   `files/merconisfiles/theme/dynamicAttachmentFiles/einvoicing-field-mapping.php`.
6. **Artikelkennung der Positionen:** Je Position enthält das XML zur
   Produktidentifikation dasselbe wie die graue Zeile der umgestellten
   PDF-Rechnung: BT-155 (`ram:SellerAssignedID`) ist die Hersteller- bzw.
   Lieferantenartikelnummer aus den gespeicherten Lieferantendaten, ohne solche
   Daten (z. B. Sammelkauf über SHK eG, Horn) entfällt BT-155; der Herstellername
   steht als Merkmal "Hersteller" (`ram:ApplicableProductCharacteristic`, BT-160
   und BT-161). Die Shop-Variantennummer (`artNr`, z. B.
   `sk1796209660#900003_10851044`) erscheint nicht mehr in BT-155. Der Core-Fork
   stellt dafür den Merconis-Hook `einvoicingItemIdentification` bereit; die
   Regel liegt im Custom Bundle und wird von dessen Listener und von der grauen
   Zeile der PDF-Rechnung gemeinsam genutzt. Ohne Listener (etwa bei veraltetem
   Contao-Cache, R-7) bleibt BT-155 die Shop-Variantennummer.

Die Bezeichnungen von Zahlungs- und Versandart werden nicht übertragen.

Beteiligte Repositories und Dateien:

- **Projektspezifischer Merconis Core** (dieses Repository, Patch-Branch
  `patch/develop-m5sep/0005`):
  - `src/EInvoicing/Model/SellerAccount.php` (neue optionale Eigenschaft
    `bankName`),
  - `src/EInvoicing/Contao/EInvoicingDcaHook.php` (vierte Spalte "Bankname"),
  - `src/EInvoicing/Contao/EInvoicingShopSettingsCallbacks.php` (Speichern der
    vierten Spalte),
  - `src/EInvoicing/Service/PaymentAndHeaderDataResolver.php` (Weitergabe in
    den Rechnungsdatensatz),
  - `src/Resources/contao/languages/de/einvoicing.php` und
    `src/Resources/contao/languages/en/einvoicing.php` (Spaltenbeschriftung,
    Erklärung, Meldung, PDF-Beschriftung "Bank", Klarnamen der Einheiten),
  - `src/EInvoicing/Service/SemanticInvoiceBuilder.php` (Hook
    `einvoicingItemIdentification`, Merkmale je Position im Rechnungsdatensatz),
  - `src/EInvoicing/Model/SemanticInvoice.php` (Beschreibung der Merkmale je
    Position),
  - `src/EInvoicing/Service/ZugferdXmlGenerator.php` (BT-14, Merkmale BT-160
    und BT-161),
  - `src/Resources/config/services.yml` (`SemanticInvoiceBuilder` mit
    `contao.framework`),
  - Tests unter `tests/`.
- **Projektspezifische Dateien** (`app/files`, Patch-Branch `patch/master/0004`):
  - `merconisfiles/dynamicAttachmentFiles/dynamicAttachment_invoice_02.php`
    (Thema 1; graue Zeile aus der Regel des Custom Bundles, Thema 2),
  - `merconisfiles/theme/dynamicAttachmentFiles/einvoicing-field-mapping.php`
    (neuer Eintrag `buyerReference`, Thema 2).

  Die bisherige PDF-Rechnung `dynamicAttachment_invoice_01.php` bleibt
  unverändert, ebenso die Fassung im Core-Fork unter `installerResources`.
- **SHK-SEP Custom Bundle** (Patch-Branch `patch/develop/0015`): Tests der
  umgestellten PDF-Rechnung (Thema 1) und Laufzeitcode der Artikelkennung
  (Thema 2):
  - `src/Display/Common/Helper/Helper.php` (Regel
    `getItemIdentificationForOrderItem()`),
  - `src/Order/EInvoicingItemIdentificationProvider.php` (neuer Listener),
  - `src/Resources/config/services.yml` (Service des Listeners),
  - `src/Resources/contao/config/config.php` (Registrierung des Hooks neben
    `einvoicingBackfillItemUnitCode`),
  - Tests unter `tests/`.

  Laut Operator-Entscheidung vom 2026-12-14 wird das Custom Bundle mit V2
  gemeinsam mit dem Core-Fork ausgerollt (ersetzt "nur gemergt" aus
  Eskalation 1 von Thema 1).

Thema 1 ändert das XML der E-Rechnung nicht; Thema 2 ändert es nur in BT-14,
BT-10, BT-155 und den Merkmalen (BT-160, BT-161). Das Datenbankschema bleibt
unverändert: Die Verkäuferkonten stehen als JSON-Liste in `localconfig.php`
(`ls_shop_einvoicingSellerAccounts`); der Bankname ist dort die vierte Zelle
jeder Zeile. Gespeicherte Zeilen mit drei Zellen bleiben gültig und haben keinen
Banknamen. Die Zielzustände der Migrationen 003 (`003-e-rechnung-live-rollout.md`)
und 004 gelten unverändert weiter.

## PRE-DEPLOY

- **PRE-1 Vorheriger Stand:** Die Zielzustände der Migrationen 003
  (`003-e-rechnung-live-rollout.md`) und 004 (Rollout V1.1) sind erreicht.
- **PRE-2 Reihenfolge:** Core-Fork und Custom Bundle sind aktiv (POST-1,
  POST-2), bevor die neue `dynamicAttachment_invoice_02.php` in `app/files`
  aktiv ist. Die neue PDF-Rechnung liest den Banknamen aus dem
  Rechnungsdatensatz, die Klarnamen aus den Sprachdateien des Core-Forks (siehe
  R-1) und die graue Zeile über die neue Methode des Custom Bundles (siehe R-6).
  Die bisherige `dynamicAttachment_invoice_02.php` arbeitet mit beiden neuen
  Bundles unverändert. Die Mapping-Datei ist von der Reihenfolge unabhängig: Den
  Schlüssel `buyerReference` wertet bereits der bisherige Core-Fork aus.
- **PRE-3 Sicherung:** Vor dem Rollout existieren Dateisicherungen der aktiven
  `files/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_invoice_02.php`,
  der aktiven
  `files/merconisfiles/theme/dynamicAttachmentFiles/einvoicing-field-mapping.php`
  und von `system/config/localconfig.php` sowie die Dateisicherung des
  Composer-Stands wie in Migration 004, PRE-3 (`composer.json`, `composer.lock`,
  `vendor/composer/`, Verzeichnisse des Core-Forks und des Custom Bundles). Sie
  sind Grundlage des Rückwegs (R-5).
- **PRE-4 Bestellungen für die Abnahme:** Für V-2, V-7 und V-8 sind Bestellungen
  ausgewählt, die den Test-Nachrichtentyp noch nicht erhalten haben (R-12 in
  Migration 003, `003-e-rechnung-live-rollout.md`), ausdrücklich nicht die
  Bestellungen 421 und 435 (Test-Nachrichtentyp dort bereits verwendet): je eine
  Bestellung eines klassischen Lieferanten, eine Sammelkauf- und eine
  Horn-Bestellung, mindestens eine davon mit Kommission. Eine Bestellung darf
  mehrere Prüfungen abdecken.

## POST-DEPLOY

- **POST-1 Code-Stand aktiv:** Die Stände von Core-Fork und Custom Bundle sind
  im Live-System aktiv und als Commit nachvollziehbar: `live-m5sep` (Core-Fork)
  und `master` (Custom Bundle) zeigen auf die abgenommenen Commits, und
  `composer.lock` sowie `vendor/composer/installed.json` nennen für
  `leadingsystems/contao-merconis` und `leadingsystems/merconis-custom-shk-sep`
  genau diese Commits (Installationsart `dist`).
  `files/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_invoice_02.php`
  und `files/merconisfiles/theme/dynamicAttachmentFiles/einvoicing-field-mapping.php`
  im Live-System sind inhaltsgleich mit den Dateien im abgenommenen Commit von
  `app/files` (`master`).
- **POST-2 Cache:** Der Contao-Cache entspricht dem aktiven Code-Stand,
  insbesondere die zwischengespeicherten Sprachdateien `einvoicing.php` (`de`
  und `en`) und die zwischengespeicherte `config.php` mit der Registrierung des
  Hooks `einvoicingItemIdentification`. Ist er veraltet, zeigt die PDF-Rechnung
  Einheitencodes statt Klarnamen (R-2), und das XML zeigt ohne Fehler wieder die
  Shop-Variantennummer (R-7). Neu sind die Klasse
  `LeadingSystems\MerconisCustomBundle\Order\EInvoicingItemIdentificationProvider`
  und ihr öffentlicher Service; Autoloader und Container entstehen mit dem
  Composer-Update (`contao-setup`, P2b-7b in Debugging 0048), von Hand mit
  `php web/contao-manager.phar.php composer dump-autoload` und
  `php vendor/bin/contao-console cache:clear --env=prod` (Debugging 0049,
  Betriebsfakten). PHP-FPM verwendet keinen veralteten OPcache-Stand (Störung
  S-1 in Debugging 0048).
- **POST-3 Datenbankschema:** keine Änderung. Schlägt das Contao-Datenbank-Update
  Änderungen vor, stammen sie nicht aus diesem Stand und werden nicht ohne
  gesonderte Prüfung übernommen (Betriebsfakten in Debugging 0048).
- **POST-4 Banknamen gepflegt:** In den Shop-Einstellungen, Bereich
  "E-Rechnung", Feld "Verkäuferkonten", ist die neue Spalte "Bankname"
  gepflegt und gespeichert. Laut Seed "Bankname der Verkäuferkonten auf der
  PDF-Rechnung" und Migration 003 (`003-e-rechnung-live-rollout.md`), POST-6,
  sind das in dieser Reihenfolge:
  - Konto mit BIC `COBADEFFXXX`: "Commerzbank Karlsruhe",
  - Konto mit BIC `DEUTDESM666`: "Deutsche Bank Pforzheim".

  Wortlaut und Zuordnung sind vom Operator am 2026-12-14 bestätigt. IBAN, BIC und
  Kontoinhaber bleiben unverändert. Nach dem Speichern hat jede Zeile vier
  Zellen. Ohne diesen Schritt funktioniert die PDF-Rechnung wie bisher, nur ohne
  Banknamen im Kontenblock.
- **POST-5 Verhältnis zu R-18 (Migration 003, `003-e-rechnung-live-rollout.md`):**
  R-18 gilt weiter. Solange das Hintergrundbild Bankverbindungen zeigt, stehen
  sie doppelt auf der umgestellten PDF-Rechnung, jetzt einschließlich der
  Banknamen. Banknamen, IBAN und BIC im Kontenblock stimmen mit dem
  Hintergrundbild überein (`spec/product/08-e-invoicing.md`, Abschnitt "Umgestellte PDF-Rechnung",
  "Pflicht des Shopbetreibers"). Mit dem Banknamen nennt der Kontenblock alle
  Angaben selbst; ob und wann das Hintergrundbild die Bankverbindungen nicht
  mehr zeigt, entscheidet der Operator.
- **POST-6 Mapping-Datei:** Die neue
  `files/merconisfiles/theme/dynamicAttachmentFiles/einvoicing-field-mapping.php`
  ist per FTP hochgeladen und enthält neben `customerNumber` und `email` den
  Eintrag `'buyerReference' => 'commission'`. Ein Contao-Cache-Neuaufbau ist
  dafür nicht nötig; die Erzeugung bindet die Datei jedes Mal neu ein. Nur ein
  veralteter OPcache-Stand (POST-2) könnte noch den bisherigen Inhalt liefern.
  Eine nicht auswertbare Datei verhindert jede E-Rechnung
  (`EINVOICING_FIELD_MAPPING_INVALID`, R-9).

## Verifikation

- **V-1 Erfassung:** Das Feld "Verkäuferkonten" zeigt vier Spalten (IBAN, BIC,
  Kontoinhaber, Bankname). Nach dem Speichern aus POST-4 enthält
  `ls_shop_einvoicingSellerAccounts` in `localconfig.php` je Konto vier Werte,
  der vierte ist der Bankname. Eine Zeile nur mit Bankname, ohne IBAN, wird mit
  der Meldung "Zeile <n>: Bitte tragen Sie eine IBAN ein. BIC, Kontoinhaber und
  Bankname sind nur zusammen mit einer IBAN möglich." abgelehnt (Prüfung ohne
  Speichern abbrechen oder Zeile danach entfernen).
- **V-2 PDF-Rechnung:** Über den Test-Nachrichtentyp (Migration 003,
  `003-e-rechnung-live-rollout.md`, POST-7; Debugging 0049) entsteht für eine
  Bestellung mit Zahlungsart-Code 30, 42 oder 58, möglichst mit einem Betrag über
  1.000 € und Positionen mit unterschiedlichen Einheitencodes, eine umgestellte
  PDF-Rechnung. Wegen R-12 derselben Migration ist der Test-Nachrichtentyp je
  Bestellung nur einmal versendbar; für V-2 also eine Bestellung wählen, die ihn
  noch nicht erhalten hat. Darin:
  - Preise, Beträge und Mengen mit Dezimalkomma und Tausenderpunkt (z. B.
    `1.234,56 €`, Menge `2,00`), auch Gesamtwarenwert, Versand, Steuer,
    Rechnungsbetrag und bei einer bezahlten Rechnung "Bereits bezahlt" und
    "Zahlbetrag";
  - beim Einzelpreis jeder Position eine Einheit als Klarname (z. B.
    `154,45 €/Stück`, bei Maßeinheiten die Kurzform wie `12,90 €/m`), passend
    zum Einheitencode derselben Position im XML derselben Nachricht
    (`ram:BilledQuantity/@unitCode`); die Mengenspalte ohne Einheit;
  - im Kontenblock je Konto zuerst der Bankname, z. B.
    `Bank: Commerzbank Karlsruhe, IBAN: ..., BIC: COBADEFFXXX`.
- **V-3 XML ohne Bankname:** Das XML derselben Nachricht enthält keinen
  Banknamen (Suche nach "Commerzbank" und "Deutsche Bank" ohne Treffer); die
  Konten (IBAN, Kontoinhaber, BIC) stehen darin wie vor dem Rollout. Die
  Änderungen am XML aus Thema 2 prüfen V-6 bis V-8.
- **V-4 Bisherige PDF-Rechnung unverändert:** Die bisherige PDF-Rechnung des
  Nachrichtentyps "Rechnung" (`dynamicAttachment_invoice_01.php`) sieht aus wie
  vor dem Rollout.
- **V-5 Log:** Das Log enthält zum Zeitraum von V-2, V-7 und V-8 keinen neuen
  Fehler und keine Warnung, insbesondere nicht `Undefined property` zu
  `bankName`, nicht `Call to undefined method` zu
  `getItemIdentificationForOrderItem` und nicht
  `Project invoice for order "<Nummer>" not created`.
- **V-6 Bestellnummer (BT-14):** Im XML jeder Testnachricht aus PRE-4 steht
  `ram:SellerOrderReferencedDocument/ram:IssuerAssignedID` (unter
  `ram:ApplicableHeaderTradeAgreement`) genau einmal mit der Bestellnummer, die
  die PDF-Rechnung derselben Nachricht
  als "Best-Nr." zeigt. `ram:BuyerOrderReferencedDocument` (BT-13) fehlt.
- **V-7 Kommission (BT-10):** Im XML der Testnachricht zu einer Bestellung mit
  Kommission steht `ram:BuyerReference` mit der Kommission, wie sie die
  PDF-Rechnung zeigt (eingegebener Text, z. B. `R&D` statt `R&amp;D`). Der
  Mustang-Hinweis `BR-DE-15` (XRechnung-Regeln) entfällt für diese Nachricht.
  Eine Bestellung ohne Kommission hat kein `ram:BuyerReference`. Wegen R-12 eine
  Bestellung mit Kommission wählen, die den Test-Nachrichtentyp noch nicht
  erhalten hat.
- **V-8 Artikelkennung:** Testversand über den Test-Nachrichtentyp je einer
  Bestellung eines klassischen Lieferanten, einer Sammelkauf- und einer
  Horn-Bestellung (PRE-4; nicht 421 und 435). Je Position stimmt das XML mit der
  grauen Zeile der PDF-Rechnung derselben Nachricht überein:
  - `ram:SpecifiedTradeProduct/ram:SellerAssignedID` ist die Nummer der grauen
    Zeile; zeigt die graue Zeile keine Nummer (typisch bei Sammelkauf über SHK
    eG und bei Horn), fehlt `ram:SellerAssignedID`;
  - `ram:ApplicableProductCharacteristic` mit `ram:Description` "Hersteller"
    und `ram:Value` gleich dem Herstellernamen der grauen Zeile;
  - keine Shop-Variantennummer in `ram:SellerAssignedID` (kein `sk...#...`,
    kein Präfix aus Lieferantennummer und Unterstrich wie `2_...` oder
    `4_...`).

  Die KoSIT-Prüfung der drei XML ergibt "gültig". Diese Prüfung an einer
  echten XML nach dem Rollout ist zugleich die Kontrolle auf R-7: Sie deckt die
  stille Folge eines veralteten Contao-Caches für das XML auf.

## Risiken

- **R-1 Falsche Reihenfolge:** Ist die neue `dynamicAttachment_invoice_02.php`
  vor dem Core-Fork aktiv, fehlen die Klarnamen (die PDF zeigt z. B. `€/H87`),
  und das Lesen von `bankName` erzeugt eine Warnung. Abhilfe: Core-Fork
  nachziehen (POST-1, POST-2) oder die gesicherte Datei aus PRE-3 zurückspielen.
- **R-2 Veralteter Sprachcache:** Enthält der Contao-Cache noch die bisherige
  Sprachdatei `einvoicing.php`, erscheinen Einheitencodes statt Klarnamen und
  die Beschriftung "Bank" fehlt. Abhilfe: Cache neu aufbauen (POST-2).
- **R-3 Einheitencode ohne Klarnamen:** Klarnamen gibt es für alle Codes, die
  die Ableitung beim Bestellabschluss erzeugen kann
  (`spec/product/08-e-invoicing.md`, Abschnitt "Mengeneinheitencode"), und für
  `C62`. Ein anderer Code, etwa aus dem Produktfeld "Mengeneinheitencode",
  erscheint als Code (z. B. `€/KMT`). Das ist gewollt und kein Fehler.
- **R-4 Bestellposition ohne Position im Rechnungsdatensatz:** Nicht erwartet,
  weil Datensatz und PDF dieselbe Bestellung lesen. Tritt es auf, entsteht
  keine PDF-Rechnung; das Fehlerprotokoll nennt Bestellnummer und Position,
  und die Nachricht folgt dem Fehlerverhalten der Rechnungsnachricht
  (`EINVOICING_ATTACHMENT_NO_FILE`).
- **R-5 Rückweg:** in umgekehrter Reihenfolge von PRE-2.
  - `app/files`: die gesicherte `dynamicAttachment_invoice_02.php` aus PRE-3 per
    FTP zurückspielen, vor einem Rückweg des Custom Bundles (R-6). Für BT-10
    allein genügt die vorherige Mapping-Datei aus PRE-3 (ohne
    `buyerReference`); sie ist von den übrigen Schritten unabhängig.
  - Core-Fork: wie in Migration 004, R-4, ohne Force-Push über Revert-Commit(s)
    auf `develop-m5sep`, Fast-Forward von `live-m5sep` und Composer-Update
    genau dieses Pakets, oder schneller aus der Dateisicherung aus PRE-3.
  - Custom Bundle: ebenso über Revert-Commit(s) auf `develop`, Fast-Forward von
    `master` und Composer-Update, oder aus der Dateisicherung aus PRE-3; danach
    Contao-Cache neu aufbauen (POST-2). Ein Rückweg nur des Core-Forks bei
    neuem Custom Bundle ist unschädlich: Der Listener bleibt registriert, wird
    aber nicht aufgerufen, und BT-155 ist wieder die Shop-Variantennummer.
  - Gespeicherte Banknamen können bleiben: Der vorherige Stand liest nur die
    ersten drei Zellen jeder Zeile und verwirft die vierte beim nächsten
    Speichern der Shop-Einstellungen. Alternativ `localconfig.php` aus PRE-3
    zurückspielen.
- **R-6 Neue PDF-Rechnung vor dem Custom Bundle:** Ist die neue
  `dynamicAttachment_invoice_02.php` aktiv, das Custom Bundle aber noch auf dem
  bisherigen Stand, fehlt die Methode `getItemIdentificationForOrderItem()`;
  die umgestellte PDF-Rechnung entsteht dann wegen eines PHP-Fehlers nicht.
  Abhilfe: Custom Bundle nachziehen (POST-1, POST-2) oder die gesicherte Datei
  aus PRE-3 zurückspielen.
- **R-7 Veralteter Contao-Cache, Listener fehlt:** Enthält der Contao-Cache noch
  die bisherige `config.php` des Custom Bundles, ist der Hook
  `einvoicingItemIdentification` nicht registriert. Das XML zeigt dann ohne
  Fehler und ohne Protokolleintrag wieder die Shop-Variantennummer in BT-155
  und kein Merkmal "Hersteller"; die graue Zeile der PDF-Rechnung bleibt
  richtig, PDF und XML weichen also voneinander ab. In der lokalen Probe zu
  Thema 2 trat genau das auf, solange der Cache der Umgebung `prod` nicht neu
  aufgebaut war. Erkennung: V-8 an einer echten XML nach dem Rollout. Abhilfe:
  Cache neu aufbauen (POST-2); bereits versendete E-Rechnungen bleiben, wie
  sie sind.
- **R-8 Positionen ohne BT-155:** Hat eine Position keine gespeicherten
  Lieferantendaten mit Hersteller- oder Lieferantenartikelnummer (Sammelkauf
  über SHK eG, Horn), enthält das XML kein BT-155, wie die PDF-Rechnung keine
  Nummer zeigt. Das ist gewollt; BT-155 ist in der EN 16931 optional.
  Sammelkauf-Positionen anderer Lieferanten mit gespeicherten Lieferantendaten
  (Variantencode z. B. `sk...#2_...`) erhalten dagegen eine Nummer, ebenfalls
  wie auf der PDF-Rechnung.
- **R-9 Nicht auswertbare Mapping-Datei:** Enthält die hochgeladene
  Mapping-Datei einen Fehler (Syntax, unbekannter Schlüssel), entsteht keine
  E-Rechnung (`EINVOICING_FIELD_MAPPING_INVALID`), nie stillschweigend das
  Standardmapping. Abhilfe: Datei aus dem abgenommenen Commit erneut hochladen
  oder die vorherige Datei aus PRE-3 zurückspielen.
