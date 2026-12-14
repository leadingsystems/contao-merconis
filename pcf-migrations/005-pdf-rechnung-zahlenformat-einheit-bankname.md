# Manuelle Migration 005: PDF-Rechnung - Zahlenformat, Einheit und Bankname

**Erstellt:** 2026-12-14
**Aktualisiert:** 2026-12-14 (Eskalation 1: Kurzformen der Maßeinheiten, Banknamen
bestätigt, Custom Bundle ohne Rollout, Verweise auf Migration 003 eindeutig, R-12
bei V-2)

> **Hinweis zum Vorgehen:** Wie bei den Migrationen 003
> (`003-e-rechnung-live-rollout.md`) und 004 (`004-e-rechnung-snapshot-nachtrag.md`)
> beschreibt diese Migration Zielzustände, bekannte Risiken und prüfbare Zustände.
> "Migration 003" meint in dieser Datei stets `003-e-rechnung-live-rollout.md`,
> nicht `003-einvoicing-invoice-messages-and-payment-data.md`. Wie sie im
> Live-System erreicht werden, liegt im Ermessen des Operators. Befehlsaufrufe und
> Abfragen sind Referenzen, keine verbindlichen Ausführungsanweisungen.
>
> **Weg des Rollouts:** wie bei V1.1. Der Core-Fork gelangt über den Kopf von
> `live-m5sep` (Fast-Forward) und ein Composer-Update genau dieses Pakets mit
> vorherigem Dry-Run und `--prefer-dist` ins Live-System, `app/files` per FTP. Die
> einzelnen Schritte begleitet Debugging 0049; diese Migration legt sie nicht fest.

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
  - Tests unter `tests/`.
- **Projektspezifische Dateien** (`app/files`, Patch-Branch `patch/master/0004`):
  nur `merconisfiles/dynamicAttachmentFiles/dynamicAttachment_invoice_02.php`.
  Die bisherige PDF-Rechnung `dynamicAttachment_invoice_01.php` bleibt
  unverändert, ebenso die Fassung im Core-Fork unter `installerResources`.
- **SHK-SEP Custom Bundle** (Patch-Branch `patch/develop/0015`): nur Tests der
  umgestellten PDF-Rechnung (`tests/Unit/Order/Invoice/ProjectInvoiceScriptTest.php`,
  `tests/Support/ProjectInvoiceScriptTestSupport.php`). Zur Laufzeit ändert sich
  nichts. Laut Operator-Entscheidung vom 2026-12-14 wird es nur gemergt und nicht
  mit V2 ausgerollt; das Live-System behält seinen Stand des Custom Bundles.

Das XML der E-Rechnung bleibt unverändert. Das Datenbankschema bleibt
unverändert: Die Verkäuferkonten stehen als JSON-Liste in `localconfig.php`
(`ls_shop_einvoicingSellerAccounts`); der Bankname ist dort die vierte Zelle
jeder Zeile. Gespeicherte Zeilen mit drei Zellen bleiben gültig und haben keinen
Banknamen. Die Zielzustände der Migrationen 003 (`003-e-rechnung-live-rollout.md`)
und 004 gelten unverändert weiter.

## PRE-DEPLOY

- **PRE-1 Vorheriger Stand:** Die Zielzustände der Migrationen 003
  (`003-e-rechnung-live-rollout.md`) und 004 (Rollout V1.1) sind erreicht.
- **PRE-2 Reihenfolge:** Der Core-Fork ist aktiv (POST-1, POST-2), bevor die
  neue `dynamicAttachment_invoice_02.php` in `app/files` aktiv ist. Die neue
  PDF-Rechnung liest den Banknamen aus dem Rechnungsdatensatz und die Klarnamen
  aus den Sprachdateien des Core-Forks (siehe R-1). Die bisherige
  `dynamicAttachment_invoice_02.php` arbeitet mit dem neuen Core-Fork
  unverändert.
- **PRE-3 Sicherung:** Vor dem Rollout existieren Dateisicherungen der aktiven
  `files/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_invoice_02.php`
  und von `system/config/localconfig.php` sowie die Dateisicherung des
  Composer-Stands wie in Migration 004, PRE-3 (`composer.json`, `composer.lock`,
  `vendor/composer/`, Verzeichnis des Core-Forks). Sie sind Grundlage des
  Rückwegs (R-5).

## POST-DEPLOY

- **POST-1 Code-Stand aktiv:** Der Stand des Core-Forks ist im Live-System
  aktiv und als Commit nachvollziehbar: `live-m5sep` zeigt auf den abgenommenen
  Commit, und `composer.lock` sowie `vendor/composer/installed.json` nennen für
  `leadingsystems/contao-merconis` genau diesen Commit (Installationsart
  `dist`). `files/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_invoice_02.php`
  im Live-System ist inhaltsgleich mit der Datei im abgenommenen Commit von
  `app/files` (`master`).
- **POST-2 Cache:** Der Contao-Cache entspricht dem aktiven Code-Stand,
  insbesondere die zwischengespeicherten Sprachdateien `einvoicing.php` (`de`
  und `en`). Ist er veraltet, zeigt die PDF-Rechnung Einheitencodes statt
  Klarnamen (R-2). PHP-FPM verwendet keinen veralteten OPcache-Stand (Störung
  S-1 in Debugging 0048). Neue Klassen und neue Services bringt dieser Stand
  nicht.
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
  Konten (IBAN, Kontoinhaber, BIC) stehen darin wie vor dem Rollout. Dieses
  Thema ändert das XML nicht; Änderungen am XML aus anderen Themen desselben
  Rollouts (z. B. BT-10, BT-13) prüft deren Migration.
- **V-4 Bisherige PDF-Rechnung unverändert:** Die bisherige PDF-Rechnung des
  Nachrichtentyps "Rechnung" (`dynamicAttachment_invoice_01.php`) sieht aus wie
  vor dem Rollout.
- **V-5 Log:** Das Log enthält zum Zeitraum von V-2 keinen neuen Fehler und
  keine Warnung, insbesondere nicht `Undefined property` zu `bankName` und
  nicht `Project invoice for order "<Nummer>" not created`.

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
    FTP zurückspielen.
  - Core-Fork: wie in Migration 004, R-4, ohne Force-Push über Revert-Commit(s)
    auf `develop-m5sep`, Fast-Forward von `live-m5sep` und Composer-Update
    genau dieses Pakets, oder schneller aus der Dateisicherung aus PRE-3.
  - Gespeicherte Banknamen können bleiben: Der vorherige Stand liest nur die
    ersten drei Zellen jeder Zeile und verwirft die vierte beim nächsten
    Speichern der Shop-Einstellungen. Alternativ `localconfig.php` aus PRE-3
    zurückspielen.
