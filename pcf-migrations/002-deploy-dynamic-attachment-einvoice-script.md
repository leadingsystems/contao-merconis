# Manuelle Migration 002: Dynamic-Attachment-E-Invoicing-Script bereitstellen

**Erstellt:** 2026-10-15
**Aktualisiert:** 2026-12-11 (Geltungsbereich, Kommentar-Datei, Layout, Steuerkategorie,
Mengeneinheitencode, Bezeichnung der Mengeneinheit, Auswahllisten im Backend,
CSV-Import des Mengeneinheitencodes, USt-IdNr. des Shops)

## Kontext

Merconis kann Rechnungen als E-Rechnung (ZUGFeRD-PDF mit eingebettetem XML) versenden.
Die E-Rechnung entsteht über einen dynamischen Anhang. Merconis liefert dafür das
Script `dynamicAttachment_einvoice_01.php` aus. Erst wenn das Script im
Contao-Dateisystem liegt und dem Nachrichtenmodell des Nachrichtentyps für Rechnungen
zugeordnet ist, enthalten Rechnungen eine E-Rechnung. Ohne Zuordnung werden Rechnungen
wie bisher versendet.

Diese Migration gilt für alle Systeme, auf denen das Script noch nicht eingerichtet
ist: für Systeme, die per Update aktualisiert werden, und für Neuinstallationen, deren
Theme-Erweiterung das Script nicht mitbringt. Das Update richtet das Script nicht ein.
Bringt die Theme-Erweiterung das Script mit, ist diese Migration nicht nötig.

## Voraussetzungen

### USt-IdNr. des Shops

- Die USt-IdNr. in den Grundeinstellungen (Bereich "Einstellungen bzgl. der Europäischen
  Union", Feld "Eigene USt-IdNr.") ist Voraussetzung der E-Rechnung. Fehlt sie, wird
  keine E-Rechnung erzeugt; der Fehlergrund lautet `EINVOICING_MISSING_BT_31`.
- Die Angabe wird bei jeder Erzeugung aus den Grundeinstellungen gelesen. Nach dem
  Nachtragen lässt sich die E-Rechnung daher auch für bereits erfasste Bestellungen
  erzeugen.
- Eine Steuernummer wird nicht übertragen, weder im XML noch im sichtbaren Teil; ein
  Feld dafür gibt es nicht. Wurde in einer früheren Fassung im Bereich "E-Rechnung" eine
  Steuernummer eingetragen, bleibt der Wert wirkungslos.

### Mengeneinheitencode an Produkten und Varianten

- Jedes Produkt braucht einen Mengeneinheitencode (im Backend am Produkt im Bereich
  "Einheiten (sprachabhängig)", Feld "Mengeneinheitencode (EN 16931)"). Hat eine
  Variante eine andere Einheit als ihr Produkt, erhält die Variante einen eigenen
  Code; sonst bleibt das Feld an der Variante auf "Erben vom Hauptprodukt".
- Einige Codes tragen in der Auswahl dieselbe Bezeichnung, z. B. "EA - Stück",
  "H87 - Stück" und "XPP - Stück". Sie bedeuten in der Praxis dasselbe und unterscheiden
  sich nur in der Codeliste. Für Stückware den Code `H87` verwenden.
- Enthält eine Bestellung eine Position, deren Variante und Produkt keinen Code haben,
  wird für diese Bestellung keine E-Rechnung erzeugt, auch nicht nachträglich: Die
  Bestellung behält den Stand beim Bestellabschluss, ein später gepflegter Code gilt
  nur für neue Bestellungen. Für solche Bestellungen ist die Rechnung außerhalb der
  E-Rechnung zu erstellen.
- Massenpflege: in der Produkt- bzw. Variantenliste des Backends über "Mehrere
  bearbeiten" (Feld "Mengeneinheitencode (EN 16931)" auswählen) oder über den
  CSV-Import (Spalte `einvoicingUnitCode`).
- CSV-Import im Einzelnen:
  - Die Spalte `einvoicingUnitCode` gilt für Zeilen der Typen `product` und
    `variant`; in Sprachzeilen (`productLanguage`, `variantLanguage`) wird sie nicht
    ausgewertet.
  - Groß- und Kleinschreibung sowie Leerzeichen am Rand spielen keine Rolle
    (` h87 ` wird als `H87` gespeichert).
  - Eine leere Zelle oder eine fehlende Spalte ändert den gespeicherten Code nicht.
    Über den Import lässt sich ein Code daher nicht entfernen und eine Variante nicht
    auf "Erben vom Hauptprodukt" zurücksetzen; das geht nur im Backend.
  - Steht in der Spalte ein Code, der nicht in der Codeliste steht, lehnt die Prüfung
    der Importdatei die ganze Datei ab; es wird nichts importiert. Der Import-Dialog
    zeigt dann den Status "Datei fehlerhaft"; die Meldung mit den betroffenen
    Zeilennummern steht im System-Log (Kategorie "MERCONIS IMPORTER"). Zeilen mit
    gesetzter Spalte `delete` werden dabei nicht geprüft, weil der Code dort nicht
    gespeichert wird.
- Empfehlung: das Freitextfeld "Mengeneinheit" an Produkt und Variante leer lassen und
  die Einheit allein über den Code pflegen.
- Installationen, in denen das Feld schon mit dem früheren Vorgabewert `H87` (Stück)
  angelegt wurde: Dort tragen alle bis dahin angelegten Produkte `H87`. Die Codes je
  Produkt prüfen und abweichende Einheiten korrigieren.

## POST-DEPLOY

Die Schritte folgen auf das Update über den Contao Manager einschließlich
Datenbank-Update.

Quelle des Scripts:

```text
vendor/leadingsystems/contao-merconis/pcf-migrations/002-deploy-dynamic-attachment-einvoice-script/dynamicAttachment_einvoice_01.php
```

Ziel:

```text
files/merconisfiles/theme/dynamicAttachmentFiles/dynamicAttachment_einvoice_01.php
```

1. Das Script von der Quelle zum Ziel kopieren, zum Beispiel per SFTP oder auf der
   Shell. Fehlt der Zielordner, ihn anlegen. Der Upload in der Dateiverwaltung des
   Backends nimmt PHP-Dateien in der Regel nicht an.
2. Die Dateiverwaltung synchronisieren: im Backend unter "Dateiverwaltung" mit
   "Synchronisieren" oder auf der Shell mit
   `php vendor/bin/contao-console contao:filesync`.
3. Im Nachrichtenmodell des Nachrichtentyps für Rechnungen (im Standard "Rechnung")
   die kopierte Datei unter "Dynamisch erzeugter Anhang" auswählen, und zwar für jede
   Sprache, in der Rechnungen versendet werden. Ist dort bereits eine andere Datei
   ausgewählt, diese vorher notieren.
4. Ist die Datei bei der Auswahl nicht sichtbar, den Cache leeren: im Contao Manager
   unter "Systemwartung" oder auf der Shell mit
   `php vendor/bin/contao-console cache:clear`.

## Verifikation

Voraussetzung für eine aussagekräftige Prüfung: Die Bestellung wurde nach dem Update
aufgegeben.

Prüfschritte:

1. Die Datei liegt unter
   `files/merconisfiles/theme/dynamicAttachmentFiles/dynamicAttachment_einvoice_01.php`.
2. Das Nachrichtenmodell des Nachrichtentyps für Rechnungen verweist in jeder
   Sprache, in der Rechnungen versendet werden, auf genau diese Datei.
3. Für eine Testbestellung den Nachrichtentyp für Rechnungen versenden. Erwartet: Die
   Nachricht enthält den Anhang `invoice-<Rechnungsnummer>-zugferd.pdf`, und an die
   Shop-E-Mail-Adresse geht keine Benachrichtigung über eine gescheiterte E-Rechnung.

## Mapping-Datei der Käuferdaten (optional)

Die E-Rechnung übernimmt Käuferdaten und Lieferadresse aus den Kundendaten der
Bestellung, also aus dem Checkout-Formular. Ohne weitere Einstellung erwartet sie die
Feldnamen des Merconis-Standardformulars. Weicht das eigene Checkout-Formular davon ab
(z. B. getrennte Felder für Straße und Hausnummer oder ein zusätzliches Feld für die
Kommission, die als Käuferreferenz übertragen werden soll), ordnet eine Mapping-Datei
den Feldern der E-Rechnung die eigenen Formularfelder zu. Mit dem Standardformular ist
keine Mapping-Datei nötig. Weitere Formularfelder, die die E-Rechnung nicht verwendet
(z. B. eine Nachricht des Käufers an den Shop), brauchen keinen Eintrag und verhindern
die E-Rechnung nicht; die E-Rechnung liest nur die Felder ihrer Schlüssel.

Ziel der Mapping-Datei:

```text
files/merconisfiles/theme/dynamicAttachmentFiles/einvoicing-field-mapping.php
```

Merconis liefert eine kommentierte Beispieldatei mit:

```text
vendor/leadingsystems/contao-merconis/pcf-migrations/002-deploy-dynamic-attachment-einvoice-script/einvoicing-field-mapping.example.php
```

Anlegen:

1. Die Beispieldatei an einen Arbeitsort kopieren und an die Feldnamen des eigenen
   Checkout-Formulars anpassen. Die Beispieldatei selbst wirkt nicht; sie gilt erst
   unter dem Zielpfad.
2. Die angepasste Datei per SFTP oder auf der Shell unter dem Zielpfad ablegen. Die
   Datei gehört dem Shopbetreiber; Merconis legt sie nicht an und ändert sie nicht.

Regeln:

- Die Schlüssel, ihre Bedeutung in der E-Rechnung und die Standardfeldnamen stehen im
  Kommentar der Beispieldatei.
- Ein Eintrag ordnet einem Schlüssel den Namen eines Formularfelds oder eine Liste von
  Formularfeldern zu. Die Werte einer Liste werden in der angegebenen Reihenfolge mit
  Leerzeichen verbunden, leere Werte übersprungen.
- Schlüssel ohne Eintrag behalten den Standardfeldnamen.
- `null` ist nur bei den optionalen Schlüsseln erlaubt (`addressLine2`, `email`,
  `phone`, `buyerReference`, `customerNumber`, `addressLine2_alternative`). Das Feld
  wird dann nicht übertragen.
- Für die Lieferadresse gelten dieselben Schlüssel mit dem Suffix `_alternative`.
- Land, USt-IdNr. und die Auswahl der abweichenden Lieferadresse lassen sich nicht
  über das Mapping ändern. Merconis verwendet diese Felder für die Steuerermittlung.

Fehlerverhalten: Ist die Datei vorhanden, aber fehlerhaft (z. B. unbekannter
Schlüssel, ungültiger Wert, `null` bei einem Pflichtfeld, kein Array), wird keine
E-Rechnung erzeugt. Die Benachrichtigung an die Shop-E-Mail-Adresse nennt den
Fehlercode `EINVOICING_FIELD_MAPPING_INVALID` und, sofern bestimmbar, den betroffenen
Schlüssel. Es gibt keinen Rückfall auf das Standardmapping.

Risiken ohne Mapping-Datei bei abweichendem Formular:

- Fehlt ein Pflichtfeld unter dem Standardnamen (z. B. `street`), wird keine
  E-Rechnung erzeugt; die Benachrichtigung nennt das fehlende Feld.
- Fehlt ein optionales Feld unter dem Standardnamen, wird es ohne Hinweis weggelassen.
- Hat ein Formularfeld den Standardnamen, aber eine andere Bedeutung, überträgt die
  E-Rechnung falsche Daten, ohne dass ein Fehler gemeldet wird.

OPcache: Merconis lädt die Mapping-Datei per `include`. Ist auf dem Server
`opcache.validate_timestamps=0` gesetzt, wirken Änderungen an der Datei erst nach
einem OPcache-Reset (z. B. Neustart von PHP-FPM).

Prüfweg: Eine Testbestellung mit dem eigenen Checkout-Formular aufgeben und für sie
die E-Rechnung im Einrichtungsmodus erzeugen:

```text
php vendor/bin/contao-console merconis:einvoice:export <Bestellnummer> --evaluation
```

Im Einrichtungsmodus verwendet der Befehl die Bestellnummer als Rechnungsnummer; sie
ist keine gültige Rechnungsnummer. Der Befehl vergibt keine Rechnungsnummer und
versendet keine Nachricht. Die erzeugten Dateien liegen unter `files/einvoice-export/`.
In der erzeugten XML-Datei (`invoice-<Bestellnummer>-zugferd.xml`) die Käuferdaten
(Name, Anschrift, Käuferreferenz, Ansprechpartner, Telefon) und gegebenenfalls die
Lieferadresse mit den Angaben der Bestellung vergleichen. Der sichtbare Teil der
PDF-Datei zeigt nicht alle diese Angaben. Bei einer fehlerhaften Mapping-Datei nennt
die Ausgabe des Befehls `EINVOICING_FIELD_MAPPING_INVALID`.

## Kommentar-Datei (optional)

Der sichtbare Teil der E-Rechnung (die PDF-Seiten) enthält nicht alle Angaben, die ein
Shop auf seinen Rechnungen zeigen möchte, z. B. Lieferanschrift, Lieferdatum,
Bankverbindung, Käuferreferenz oder Telefon des Käufers. Solche Angaben ergänzt eine
Kommentar-Datei am Ende der Rechnung. Ohne Kommentar-Datei entsteht die E-Rechnung ohne
diesen Block.

Ziel der Kommentar-Datei:

```text
files/merconisfiles/theme/dynamicAttachmentFiles/einvoicing-visible-comment.php
```

Merconis liefert eine kommentierte Beispieldatei aus, die einen festen Text je Sprache
zurückgibt:

```text
vendor/leadingsystems/contao-merconis/pcf-migrations/002-deploy-dynamic-attachment-einvoice-script/einvoicing-visible-comment.example.php
```

Anlegen:

1. Die Beispieldatei an einen Arbeitsort kopieren und die Texte anpassen. Die
   Beispieldatei selbst wirkt nicht; sie gilt erst unter dem Zielpfad.
2. Die angepasste Datei per SFTP oder auf der Shell unter dem Zielpfad ablegen. Die
   Datei gehört dem Shopbetreiber; Merconis legt sie nicht an und ändert sie nicht.

Schnittstelle:

- Die Datei gibt eine Funktion zurück. Die Funktion erhält die Bestelldaten (dieselben
  Daten, die das bisherige Rechnungsscript `dynamicAttachment_invoice_01.php` erhält)
  und die Sprache der Bestellung (z. B. `de` oder `en`) und gibt HTML als Text zurück.
- Ein leerer Text oder ein Text nur aus Leerraum (Leerzeichen, Zeilenumbrüche) bedeutet:
  kein Kommentarblock.
- Das HTML erscheint unverändert. Werte aus den Bestelldaten vor der Ausgabe selbst
  maskieren.
- Die Datei wird bei jeder Erzeugung einer E-Rechnung neu eingebunden; sie darf daher
  keine benannten Funktionen oder Klassen deklarieren.
- Bilder nur als lokale Dateien mit absolutem Dateipfad auf dem Server einbinden, keine
  Bilder von anderen Servern.
- Der Kommentar gehört nur zum sichtbaren Teil und wird nicht in die strukturierten
  Rechnungsdaten (XML) übernommen. Für den Inhalt ist der Shopbetreiber verantwortlich;
  er darf den übrigen Angaben der Rechnung nicht widersprechen, weil bei Abweichungen
  das XML maßgeblich ist.

Position: Der Kommentar erscheint ganz am Ende der Rechnung, nach der Zusatzinfo der
Zahlungsart, über die volle Breite und ohne eigene Überschrift. Reicht der Platz nicht,
läuft er auf eine Folgeseite.

Fehlerverhalten: Ist die Datei vorhanden, aber nicht auswertbar (Syntaxfehler oder
Fehler beim Einbinden, keine Funktion als Rückgabe, Ausnahme oder Fehler in der
Funktion, Rückgabe kein Text), wird keine E-Rechnung erzeugt. Die Benachrichtigung an
die Shop-E-Mail-Adresse nennt den Fehlercode `EINVOICING_VISIBLE_COMMENT_INVALID`, den
Pfad der Datei und die Fehlerart. Es gibt keinen Rückfall auf eine E-Rechnung ohne
Kommentar.

OPcache: Merconis lädt die Kommentar-Datei per `include`. Ist auf dem Server
`opcache.validate_timestamps=0` gesetzt, wirken Änderungen an der Datei erst nach
einem OPcache-Reset (z. B. Neustart von PHP-FPM).

Prüfweg: Für eine Testbestellung die E-Rechnung im Einrichtungsmodus erzeugen:

```text
php vendor/bin/contao-console merconis:einvoice:export <Bestellnummer> --evaluation
```

Die erzeugten Dateien liegen unter `files/einvoice-export/`. In der PDF-Datei
(`invoice-<Bestellnummer>-zugferd.pdf`) prüfen, dass der Kommentar am Ende der Rechnung
wie gewünscht erscheint. Bei einer fehlerhaften Kommentar-Datei nennt die Ausgabe des
Befehls `EINVOICING_VISIBLE_COMMENT_INVALID`.

## Bezeichnung der Mengeneinheit (optional anpassen)

Ist an Produkt und Variante kein Freitext "Mengeneinheit" gepflegt, erscheint überall,
wo der Shop die Mengeneinheit ausgibt (Produktseite, Warenkorb, Bestellung,
Nachrichten, Rechnungen), die ausgeschriebene Bezeichnung des Mengeneinheitencodes in
der Sprache der Ausgabe, z. B. "Stück" oder "Kilogramm" (englisch "piece" oder
"kilogram"). Merconis liefert die Bezeichnungen in Deutsch und Englisch; jede andere
Sprache erhält die englische Bezeichnung. Kurzformen und Symbole (z. B. "Stk." oder
"kg") liefert Merconis nicht.

Kurzformen oder eigene Bezeichnungen stellt der Shopbetreiber je Code und Sprache in
der Sprachdatei seiner Theme-Erweiterung ein, z. B. für Deutsch in
`contao/languages/de/einvoicing.php` der Theme-Erweiterung:

```php
$GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['einvoicingUnitName']['H87'] = 'Stk.';
```

- Je Code eine Zeile; nicht aufgeführte Codes behalten die mitgelieferte Bezeichnung.
- Für eine weitere Sprache die Datei im Ordner dieser Sprache anlegen (z. B.
  `contao/languages/fr/einvoicing.php`).
- Dieser Eintrag betrifft nur die Ausgabe im Shop. Die Auswahl im Backend hat eigene
  Einträge (siehe "Texte der Auswahllisten im Backend"); der Code in der E-Rechnung
  bleibt unverändert.
- Bereits erfasste Bestellungen behalten die beim Bestellabschluss gespeicherte
  Mengeneinheit.
- Nach einer Änderung an der Sprachdatei den Cache leeren: im Contao Manager unter
  "Systemwartung" oder auf der Shell mit `php vendor/bin/contao-console cache:clear`.

### Texte der Auswahllisten im Backend

Die Auswahl des Mengeneinheitencodes an Produkt und Variante und die Auswahl des
Zahlungsart-Codes an der Zahlungsart zeigen je Code den Code mit seiner Bezeichnung
(z. B. "H87 - Stück") in der Sprache des angemeldeten Backend-Benutzers. Diese Texte
lassen sich je Code und Sprache in derselben Sprachdatei der Theme-Erweiterung
überschreiben, getrennt von der Bezeichnung für die Ausgabe:

```php
// Auswahl des Mengeneinheitencodes an Produkt und Variante
$GLOBALS['TL_LANG']['lsShopEinvoicing']['tl_ls_shop_product']['einvoicingUnitCodeRef']['H87'] = 'H87 - Stk.';

// Auswahl des Zahlungsart-Codes an der Zahlungsart
$GLOBALS['TL_LANG']['lsShopEinvoicing']['tl_ls_shop_payment_methods']['einvoicingPaymentMeansCodeRef']['58'] = '58 - SEPA-Überweisung';
```

- Die Einträge stehen unter `lsShopEinvoicing`. Einträge in den Sprachdateien der
  Tabellen (z. B. `tl_ls_shop_product.php` der Theme-Erweiterung) wirken für diese
  Auswahllisten nicht; die Texte aus `lsShopEinvoicing` ersetzen sie.
- Für eine Backend-Sprache ohne mitgelieferte Texte (z. B. Französisch) erscheinen die
  englischen Texte, sofern die Theme-Erweiterung für diese Sprache keine eigenen
  Einträge hat.
- Nach einer Änderung den Cache leeren (wie oben).

### Ablageorte und Wirkung

- Sprachdatei der Theme-Erweiterung `contao/languages/<Sprache>/einvoicing.php`:
  wirkt im Backend (Auswahllisten) und in der Ausgabe im Shop.
- `files/merconisfiles/theme/languages/<Sprache>/einvoicing.php`: wirkt nur in der
  Ausgabe im Frontend (z. B. Produktseite, Warenkorb), nicht in den Auswahllisten im
  Backend.
- An beiden Ablageorten gehören die Einträge in eine eigene Datei `einvoicing.php`. In
  `default.php` oder einer anderen Sprachdatei werden sie von den mitgelieferten Texten
  überschrieben und wirken nicht.

### Hinweise für Theme-Entwickler

- Im Produkt- und Variantenobjekt (Getter `_quantityUnit`, Datenarrays `mainData` und
  `currentLanguageData`) steht die eingesetzte Bezeichnung des Codes wie ein Freitext.
  Wo sie eingesetzt wurde, enthält das Datenarray derselben Sprache zusätzlich den
  Schlüssel `einvoicingUnitNameApplied` mit dem Code als Wert (z. B. `'H87'`); bei
  einem gepflegten Freitext fehlt der Schlüssel. Eigene Templates und Erweiterungen am
  Hook `manipulateProductOrVariantData`, die einen gepflegten Freitext von der
  Bezeichnung des Codes unterscheiden müssen, prüfen diesen Schlüssel. Er wird nicht
  gespeichert.
- Eigene Export-Templates, die die Mengeneinheit über das Produkt- oder
  Variantenobjekt ausgeben, erhalten ohne Freitext die Bezeichnung des Codes. Wird
  eine solche Exportdatei wieder importiert, wird die Bezeichnung als Freitext
  gespeichert. Solche Templates lesen deshalb die gespeicherten Rohdaten oder lassen
  die Mengeneinheit weg, wenn `einvoicingUnitNameApplied` gesetzt ist. Die
  mitgelieferten Export-Templates geben keine Mengeneinheit aus.

## Hinweise

- Kann die E-Rechnung nicht erzeugt werden, wird die Nachricht ohne Rechnungsanhang
  versendet. Merconis benachrichtigt dann die Shop-E-Mail-Adresse mit den
  Fehlergründen und schreibt einen Eintrag in das System-Log.
- Die kopierte Datei gehört dem Shopbetreiber. Liefert eine spätere Merconis-Version
  eine geänderte Fassung aus, wird die Kopie nicht automatisch aktualisiert.
- Beim Anpassen der Kopie des Scripts die Konstante `MERCONIS_EINVOICING_SCRIPT` nicht
  entfernen. Ohne sie erkennt die manuelle Erzeugung
  (`merconis:einvoice:export`) den Nachrichtentyp für Rechnungen nicht und kann die
  vergebene Rechnungsnummer nicht ermitteln.
- Der sichtbare Teil der E-Rechnung folgt dem Layout der Standard-Rechnung von
  Merconis. Anpassungen am bisherigen Rechnungsscript `dynamicAttachment_invoice_01.php`
  werden nicht übernommen. Eigene Angaben lassen sich über die Kommentar-Datei ergänzen.
- Das Hintergrundbild mit dem Briefkopf wird von
  `files/merconisfiles/theme/dynamicAttachmentFiles/images/invoice_background_01.gif`
  gelesen, wie bei der Standard-Rechnung. Ein eigenes Bild ist unter diesem Pfad
  abzulegen. Fehlt das Bild, erscheint oben auf der Rechnung ein Textblock mit Name,
  Anschrift und USt-IdNr. des Shops.
- Verkauft der Shop an Geschäfts- und Privatkunden, wird empfohlen, Geschäftskunden nur
  über eine Registrierung in einer Mitgliedergruppe mit Nettoausgabe zu bedienen.
  Merconis unterscheidet Geschäfts- und Privatkunden bei der E-Rechnung nicht
  automatisch; Preise und Steuer erscheinen im sichtbaren Teil so, wie die Bestellung
  sie ausgibt (brutto oder netto).
- Die Steuerkategorie an den Steuerklassen (im Backend unter "Steuersätze", Bereich
  "E-Rechnung") bleibt auf "auto". Z (Nullsatz) oder AE (Reverse Charge) nur bei
  Steuerklassen mit 0 % wählen, für die der Nullsatz bzw. Reverse Charge gilt. AE setzt
  die USt-IdNr. des Käufers voraus; fehlt sie in der Bestellung, wird keine E-Rechnung
  erzeugt. Die Auswahl gilt für Bestellungen, die danach aufgegeben werden.
