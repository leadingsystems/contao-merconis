# Manuelle Migration 002: Dynamic-Attachment-E-Invoicing-Script bereitstellen

**Erstellt:** 2026-10-15
**Aktualisiert:** 2026-12-04 (Mapping-Datei der Käuferdaten, Script-Markierung)

## Kontext

Merconis kann Rechnungen als E-Rechnung (ZUGFeRD-PDF mit eingebettetem XML) versenden.
Die E-Rechnung entsteht über einen dynamischen Anhang. Merconis liefert dafür das
Script `dynamicAttachment_einvoice_01.php` aus. Erst wenn das Script im
Contao-Dateisystem liegt und dem Nachrichtenmodell des Nachrichtentyps für Rechnungen
zugeordnet ist, enthalten Rechnungen eine E-Rechnung. Ohne Zuordnung werden Rechnungen
wie bisher versendet.

Neuinstallationen erhalten das Script über die Theme-Erweiterung. Diese Migration gilt
für Systeme, die per Update aktualisiert werden: Dort richtet das Update das Script
nicht ein.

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
