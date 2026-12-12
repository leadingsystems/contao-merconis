# Manuelle Migration 004: E-Rechnungs-Snapshot-Nachtrag für Altbestellungen

**Erstellt:** 2026-12-12
**Aktualisiert:** 2026-12-12 (Review Iteration 1: Bestellabschluss, Autoloader,
Rückweg; Review Iteration 2: Sicherung vor V1.1, Rückweg ohne Force-Push,
Testbestellung, Konsolenausgabe aufbewahren)

> **Hinweis zum Vorgehen:** Wie bei Migration 003 beschreibt diese Migration
> Zielzustände, bekannte Risiken und prüfbare Zustände. Wie sie im Live-System
> erreicht werden, liegt im Ermessen des Operators. Die Befehlsaufrufe und
> Abfragen sind Referenzen, keine verbindlichen Ausführungsanweisungen.
>
> **Weg des Rollouts:** Seit der Composer-Bereinigung der Bundles (P2b in
> Debugging 0048) gelangt dieser Stand nicht mehr per FTP, sondern über den
> Kopf der Deployment-Branches (Fork `live-m5sep`, Custom Bundle `master`) und
> ein Composer-Update genau dieser beiden Pakete mit vorherigem Dry-Run und
> `--prefer-dist` ins Live-System. Die einzelnen Schritte begleitet Debugging
> 0048; diese Migration legt sie nicht fest.

## Kontext

Bestellungen aus der Zeit vor dem Rollout der ersten E-Rechnungsversion
(11.12.2026) haben keinen E-Rechnungs-Snapshot; ihre Erzeugung scheitert mit
`SNAPSHOT_MISSING_*`. Dieser Stand (Rollout V1.1, Patch Session 022) bringt den
Konsolenbefehl `merconis:einvoice:backfill-snapshot`, der fehlende
Snapshot-Werte ausgewählter Bestellungen mit derselben Ableitung wie der
Bestellabschluss nachträgt. Vorhandene Werte überschreibt er nie. Jede
geschriebene Bestellung erhält einen Eintrag im Systemprotokoll und die
Kennzeichnung `einvoicingSnapshotBackfilledAt` (Zeitpunkt des Nachtrags).

Beteiligte Repositories:

- **Projektspezifischer Merconis Core** (dieses Repository): Befehl,
  gemeinsame Ableitung `EInvoicing\Snapshot\EInvoicingSnapshotDeriver`
  (auch vom Checkout-Hook genutzt), Merconis-Hook
  `einvoicingBackfillItemUnitCode`, neue Spalte an `tl_ls_shop_orders`,
  Sprachschlüssel `de` und `en`.
- **SHK-SEP Custom Bundle** (`merconis-custom-shk-sep`): Bedienung des Hooks
  durch `Order\EInvoicingSnapshotBackfillUnitCodeProvider` mit demselben
  `Order\EInvoicingUnitCodeResolver` wie beim Bestellabschluss
  (Registrierung in `config.php` und `services.yml`).

Die Zielzustände von Migration 003 gelten unverändert weiter.

## PRE-DEPLOY

- **PRE-1 Rollout V1:** Die Zielzustände von Migration 003 sind erreicht,
  insbesondere hat jede Zahlungsart ihren Payment Means Code (003, POST-6).
  Der Nachtrag liest den Code der Zahlungsart zum Zeitpunkt des Nachtrags.
- **PRE-2 Gemeinsame Aktivierung:** Core-Fork und Custom Bundle werden
  gemeinsam aktiviert. Das Custom Bundle verwendet die Klasse
  `EInvoicing\Snapshot\EInvoicingUnitCodeDerivation` des Core-Forks.
- **PRE-3 Sicherung vor V1.1:** Vor dem Composer-Update existiert eine
  Dateisicherung von `composer.json`, `composer.lock`, `vendor/composer/` und
  beiden Bundle-Verzeichnissen (wie `p2b-vorher.tgz` in P2b-7a, Debugging
  0048). Vor dem Datenbank-Update (POST-3) existieren Tabellenkopien von
  `tl_ls_shop_orders` und `tl_ls_shop_orders_items` (Benennung wie die
  bisherigen Kopien, Betriebsfakten in Debugging 0048, Abschnitt "Stand und
  Fortsetzung"); Zeilenzahl Original = Kopie. Beides ist Grundlage des
  Rückwegs in R-4.

## POST-DEPLOY

- **POST-1 Code-Stand aktiv:** Der Stand beider Repositories ist im
  Live-System aktiv und als Commit nachvollziehbar: Die Deployment-Branches
  zeigen auf die abgenommenen Commits, und `composer.lock` sowie
  `vendor/composer/installed.json` nennen für beide Pakete genau diese
  Commits (Installationsart `dist`).
- **POST-2 Autoloader und Cache:** Autoloader und Cache entsprechen dem
  aktiven Code-Stand. Im Einzelnen:
  - Der aktive Autoloader-Stand kennt die neuen Klassen, insbesondere
    `EInvoicing\Snapshot\EInvoicingSnapshotDeriver`, den der Checkout-Hook bei
    jeder Bestellung verwendet, die übrigen Klassen unter
    `EInvoicing\Snapshot\`, `Command\EInvoiceSnapshotBackfillCommand` und im
    Custom Bundle `Order\EInvoicingSnapshotBackfillUnitCodeProvider`.
  - Der kompilierte Symfony-Container jeder genutzten Umgebung entspricht dem
    aktiven Code-Stand.
  - Der Contao-Cache enthält die zusammengeführten `config.php` der Bundles;
    ist er veraltet, fehlt die Registrierung des Hooks
    `einvoicingBackfillItemUnitCode`. Der Befehl warnt dann deutlich (siehe
    V-2 und R-1), leitet den Einheitencode aber nur aus dem Produktfeld ab.
  - PHP-FPM verwendet keinen veralteten OPcache-Stand mehr (Störung S-1 in
    Debugging 0048): Die ersten Aufrufe nach dem Neuaufbau sind abgewartet
    und ohne Fehler im Log.
  - Hinweis zum Weg: Das Composer-Update erzeugt den Autoloader und baut über
    `contao-setup` die Caches neu auf (so in P2b, Debugging 0048). Fehlt einer
    dieser Schritte in der Ausgabe, gelten die Befehle der Betriebsfakten in
    Debugging 0048 (Abschnitt "Stand und Fortsetzung").
  - Bis dieser Zielzustand erreicht ist, kann ein Bestellabschluss scheitern
    (R-4); V-6 prüft ihn mit einer Testbestellung unmittelbar danach.
- **POST-3 Datenbankschema:** In `tl_ls_shop_orders` existiert die Spalte
  `einvoicingSnapshotBackfilledAt`. Vom Contao-Datenbank-Update vorgeschlagene
  Anweisung (Entwicklungsumgebung):

```sql
ALTER TABLE tl_ls_shop_orders ADD einvoicingSnapshotBackfilledAt INT UNSIGNED DEFAULT NULL
```

  Nur diese Anweisung übernehmen, nicht alle Vorschläge des Install-Tools
  (Betriebsfakten in Debugging 0048). Weitere Schemaänderungen bringt dieser
  Stand nicht.
- **POST-4 Sicherung vor dem Schreiben:** Vor dem ersten Lauf mit `--execute`
  existieren Tabellenkopien von `tl_ls_shop_orders` und
  `tl_ls_shop_orders_items`, z. B. die aus PRE-3. Sie sind der Rückweg für
  nachgetragene Werte.
- **POST-5 Trockenlauf geprüft:** Für die zehn offenen Altbestellungen
  (IDs 421, 424 bis 430, 433 und 434; Debugging 0048, Abschnitt "Übergabe an
  P3") liegt die Ausgabe eines Trockenlaufs vor und ist bewertet:
  - Die Ausgabe enthält keine Warnung `WARNING: No listener is registered for
    the Merconis hook "einvoicingBackfillItemUnitCode".` Sonst ist POST-2
    nicht erreicht.
  - Keine Steuerkategorie ist "not determinable". Sonst bleibt die Erzeugung
    für diese Bestellung gescheitert; die Ursache ist zu klären (z. B. Umkehr
    der Steuerschuld, Debugging 0047).
  - Der Payment Means Code ist abgeleitet (erwartet `58`).
  - Einheitencodes: Horn-Positionen sind mit
    `[CURRENT DATA, NOT ORDER TIME]` gekennzeichnet und plausibel. Rückfälle
    `(unit not mapped, fallback H87)` und Positionen mit
    `origin: product field (prefill)` oder `origin: default H87` sind bewertet
    (Grundlage für die Übergangskontrolle P7a). Fehlen einer Position die
    Lieferantendaten, nennt `source unit: none (...)` den Grund, z. B.
    `Horn article "<AID>" not in the active import generation`,
    `no stored vendor offer in vendorOriginalData ...` oder
    `item without selected variant`. Eine Position mit
    `origin: product field (prefill)` oder `origin: default H87` ohne diese
    Angabe gibt es nur ohne registrierten Hook (POST-2).

  Referenzaufruf (ohne `--execute` ein Trockenlauf, der nichts schreibt):

```text
php vendor/bin/contao-console merconis:einvoice:backfill-snapshot --env=prod \
  --order-id=421 --order-id=424 --order-id=425 --order-id=426 --order-id=427 \
  --order-id=428 --order-id=429 --order-id=430 --order-id=433 --order-id=434
```

  Optionen: `--order-id` (Datenbank-ID) und `--order-number` (im Backend
  sichtbare Bestellnummer), beide wiederholbar und kombinierbar; ohne
  Auswahl verarbeitet der Befehl nichts. `--execute` schreibt.
- **POST-6 Nachtrag ausgeführt:** Der Lauf mit `--execute` für dieselben
  Bestellungen endet mit Exit-Code 0.
  - Er läuft in derselben Umgebung wie der Trockenlauf aus POST-5
    (`--env=prod`, Referenzaufruf dort plus `--execute`). Nur dann gilt ein
    warnungsfreier Trockenlauf auch für die Ausführung.
  - Bei einem Exit-Code ungleich 0 nennt die Konsole die gescheiterten
    Bestellungen; für sie ist nichts geschrieben (eine Transaktion je
    Bestellung), die übrigen sind geschrieben.
  - Die Konsolenausgabe des Laufs ist vollständig aufbewahrt, z. B. im
    Laufprotokoll von Debugging 0048, auch wenn kein Fehler gemeldet ist:
    Contao verwirft Fehler beim Schreiben in `tl_log` ohne Meldung, sodass
    ein fehlender Eintrag im Systemprotokoll auf der Konsole nicht immer
    erscheint. Die eigentliche Prüfung bleibt V-3. Fehlt dort der Eintrag
    einer geschriebenen Bestellung, gemeldet oder nicht, ersetzt die
    aufbewahrte Ausgabe ihn für diese Bestellung.

## Verifikation

- **V-1 Befehl verfügbar:** `php vendor/bin/contao-console list merconis`
  zeigt `merconis:einvoice:backfill-snapshot`.
- **V-2 Hook aktiv:** Ein Trockenlauf für eine Bestellung ab ID 435 (mit
  Snapshot vom Bestellabschluss) zeigt keine Warnung zum fehlenden Listener,
  bei allen Werten "present, unchanged" und für Lieferanten-Positionen die
  Herkunft `vendor offer ...` bzw. `Horn active import generation`. Bei
  klassischen Lieferanten ist der abgeleitete Einheitencode gleich dem
  vorhandenen. Bei Horn-Positionen gilt das nur, solange seit der Bestellung
  keine andere Importgeneration aktiv geworden ist; nach einem
  Generationswechsel ist eine Abweichung dort kein Zeichen für einen
  veralteten Cache, weil der Nachtrag die heutige Generation liest. Zeigen
  Lieferanten-Positionen nur `product field (prefill)` ohne
  `source unit: none (...)` oder erscheint die Warnung, ist POST-2 nicht
  erreicht.
- **V-3 Systemprotokoll:** Je geschriebener Bestellung ein Eintrag
  `MERCONIS E-INVOICING: The e-invoicing snapshot of order "<Nummer>" (ID <ID>)
  was backfilled by the console command.` mit ergänzten und nicht bestimmbaren
  Werten.
- **V-4 Kennzeichnung:** In der Bestellansicht des Backends ist im Bereich der
  Zahlungsinformationen "E-Rechnungs-Snapshot nachgetragen am" mit dem
  Zeitpunkt des Nachtrags gefüllt und schreibgeschützt.
- **V-5 Erzeugung:** Die Erzeugung über den Test-Nachrichtentyp (Debugging
  0048, P4), z. B. für Bestellung 421, scheitert nicht mehr mit
  `SNAPSHOT_MISSING_*`. Die übrigen Prüfungen der Erzeugung gelten
  unverändert.
- **V-6 Bestellabschluss unverändert:** Regelfall ist eine Testbestellung
  unmittelbar nach dem Rollout, sobald POST-2 erreicht ist, damit eine
  Regression nicht zuerst einen Kunden trifft. Vorgehen nach Erkenntnis
  2026-12-11-A und den Betriebsfakten in Debugging 0048 (Testmitglied
  `ls-stu`, Horn-Artikel, Bestellbenachrichtigungen vorher umleiten). Die
  erste Kundenbestellung nach V1.1 wird zusätzlich ebenso geprüft. Für jede
  dieser Bestellungen gilt:
  - Sie ist ohne Fehler abgeschlossen; das Log enthält zu ihrem Zeitraum
    keinen neuen Fehler
    (Log-Kontrolle wie Runbook R7.5 in Debugging 0048), insbesondere keinen
    `Error`, `ArgumentCountError` oder "Class ... not found" zu
    `EInvoicingCheckoutSnapshotHook` oder `EInvoicingSnapshotDeriver`.
  - Ihr Snapshot ist vollständig: Bestellwerte (Payment Means Code,
    Steuerland, Steuerkategorien berechneter Zuschläge), Steuerkategorie und
    Einheitencode je Position in `extendedInfo`, der Einheitencode der
    Lieferanten-Positionen mit Einheitendaten aus Lieferanten- bzw.
    Horn-Daten. Ein Trockenlauf für diese Bestellung zeigt das wie V-2.
  - `einvoicingSnapshotBackfilledAt` ist leer (`NULL`).

  Referenzabfrage analog Runbook R7.4 in Debugging 0048 (`<letzte ID vor V1.1>`
  ersetzen):

```sql
SELECT id, orderNr, FROM_UNIXTIME(orderDateUnixTimestamp) AS bestellt,
       paymentMethod_einvoicingPaymentMeansCode, einvoicingTaxCountry,
       einvoicingSnapshotBackfilledAt
FROM tl_ls_shop_orders
WHERE id > <letzte ID vor V1.1>
ORDER BY id;
```

  Erwartet: Payment Means Code und Steuerland gefüllt,
  `einvoicingSnapshotBackfilledAt` `NULL`. In den ersten Betriebstagen nach
  V1.1 wiederholen.

## Risiken

- **R-1 Veralteter Cache:** Ohne neu aufgebauten Contao-Cache greift der Hook
  des Custom Bundles nicht; Einheitencodes kommen dann nur aus dem
  Produktfeld. Der Befehl warnt in diesem Fall in Trockenlauf und Ausführung
  und schreibt bei `--execute` einen Hinweis ins Systemprotokoll, schreibt
  aber trotzdem, weil ein Shop ohne Custom Bundle legitim ist. Weil vorhandene
  Werte nie überschrieben werden, korrigiert ein späterer Lauf einen so
  geschriebenen Code nicht (Rückweg nur über POST-4). V-2 vor dem Lauf mit
  `--execute` prüfen.
- **R-2 Heutiger Stand der Stammdaten:** Payment Means Code der Zahlungsart,
  Steuerkategorie am Steuersatz, Produktfeld des Einheitencodes,
  Mandatsdaten des Mitglieds und Gläubiger-ID werden zum Zeitpunkt des
  Nachtrags gelesen, Horn-Einheiten aus der aktiven Importgeneration.
  Änderungen seit dem Bestellzeitpunkt fließen ein. Klassische Lieferanten
  verwenden das gespeicherte `vendorOriginalData` (Stand Bestellzeitpunkt).
- **R-3 Wiederholter Lauf:** Ein weiterer Lauf ergänzt nur noch fehlende
  Werte. Schreibt er etwas, setzt er die Kennzeichnung auf den Zeitpunkt
  dieses Laufs; frühere Läufe stehen im Systemprotokoll.
- **R-4 Regression Bestellabschluss:** Dieser Stand ändert den Checkout-Hook
  `EInvoicingCheckoutSnapshotHook` (neue Klassenabhängigkeit
  `EInvoicingSnapshotDeriver`, neue optionale Konstruktorparameter) und den
  Pfad jeder Kundenbestellung, nicht nur den Nachtrag. Ein veralteter
  Autoloader-, Container- oder OPcache-Stand (POST-2, Störung S-1 in
  Debugging 0048) träfe den Bestellabschluss. V-6 mit der Testbestellung
  unmittelbar nach dem Rollout prüfen.

  **Rückweg:** vorheriger Stand beider Pakete, also der Inhalt der
  Deployment-Commits vor V1.1 (nach P2b: Fork `0da5c672`, Custom Bundle
  `a8dca99`, sofern seitdem kein weiterer Rollout erfolgt ist). Zwei Wege,
  beide begleitet in Debugging 0048:
  - Auf dem Weg von P2b, ohne Force-Push: auf dem Entwicklungsbranch
    (`develop-m5sep` bzw. `develop`) Revert-Commit(s), nach denen der Baum
    wieder dem Deployment-Commit vor V1.1 entspricht; den Deployment-Branch
    (`live-m5sep` bzw. `master`) per Fast-Forward darauf nachziehen; danach
    das Composer-Update genau der beiden Pakete wie in P2b (Dry-Run,
    `--prefer-dist`; Betriebsfakten). Ein Zurücksetzen der Deployment-Branches
    auf die alten Commits ginge nur per Force-Push, den P2b bewusst vermeidet
    (Erkenntnis 2026-12-12-A).
  - Schneller aus der Dateisicherung aus PRE-3; danach Autoloader und Cache
    wie POST-2 (Betriebsfakten). Deployment-Branches und `composer.lock`
    beschreiben danach verschiedene Stände; vor dem nächsten Rollout der
    Bundles werden sie über den ersten Weg wieder angeglichen.

  Beide Pakete gehen nur gemeinsam zurück (PRE-2). Nachgetragene Werte und
  die Spalte `einvoicingSnapshotBackfilledAt` können bleiben: Der vorherige
  Stand liest die Snapshot-Werte unverändert und die Spalte nicht. Schlägt
  ein Datenbank-Update auf dem vorherigen Stand das Löschen der Spalte vor,
  wird es nicht übernommen.
