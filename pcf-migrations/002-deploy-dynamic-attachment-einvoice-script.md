# Manuelle Migration 002: Dynamic-Attachment-E-Invoicing-Script bereitstellen

**Erstellt:** 2026-10-15
**Aktualisiert:** 2026-12-02 (Auslieferung über das Composer-Paket)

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

In diesem Projekt liegt die Datei versioniert im Repository `app/files` unter
`merconisfiles/dynamicAttachmentFiles/dynamicAttachment_einvoice_01.php` (im Shop:
`files/merconisfiles/dynamicAttachmentFiles/`) und gelangt mit dem Live-Rollout
(ADR 0013) ins Live-System.

## POST-DEPLOY

Die Schritte folgen auf das Update über den Contao Manager einschließlich
Datenbank-Update.

Quelle des Scripts:

```text
vendor/leadingsystems/contao-merconis/pcf-migrations/002-deploy-dynamic-attachment-einvoice-script/dynamicAttachment_einvoice_01.php
```

Ziel:

```text
files/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_einvoice_01.php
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
   `files/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_einvoice_01.php`.
2. Das Nachrichtenmodell des Nachrichtentyps für Rechnungen verweist in jeder
   Sprache, in der Rechnungen versendet werden, auf genau diese Datei.
3. Für eine Testbestellung den Nachrichtentyp für Rechnungen versenden. Erwartet: Die
   Nachricht enthält den Anhang `invoice-<Rechnungsnummer>-zugferd.pdf`, und an die
   Shop-E-Mail-Adresse geht keine Benachrichtigung über eine gescheiterte E-Rechnung.

## Hinweise

- Kann die E-Rechnung nicht erzeugt werden, wird die Nachricht ohne Rechnungsanhang
  versendet. Merconis benachrichtigt dann die Shop-E-Mail-Adresse mit den
  Fehlergründen und schreibt einen Eintrag in das System-Log.
- Die kopierte Datei gehört dem Shopbetreiber. Liefert eine spätere Merconis-Version
  eine geänderte Fassung aus, wird die Kopie nicht automatisch aktualisiert.
- Weicht das Checkout-Formular vom Standard ab, kann der Shopbetreiber optional eine
  Mapping-Datei für die Käuferdaten anlegen:
  `files/merconisfiles/theme/dynamicAttachmentFiles/einvoicing-field-mapping.php`.
  Aufbau und Regeln: `spec/product/27-e-invoicing.md`, Abschnitt 6.10 (Käuferdaten
  und Feldmapping).
