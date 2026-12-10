# Manuelle Migration 002: Kopenhagen-Mappe auf neue MPM-Version bringen

**Erstellt:** 2026-11-30
**Adressat:** Pfleger der Theme-Erweiterung Kopenhagen
(`merconis-theme-kopenhagen`)

## Kontext

Der MPM unterstützt ab dieser Version die LGN- und
GARAN-Felder (`lgnMode`, `enableGaran`, `garanMode`,
`guaranteeDurationMonths`, `guaranteeBrand`,
`guaranteeModelIdentifier`). Die Theme-Erweiterung
liefert derzeit `MPM_164_Kopenhagen.xlsm` aus, die
diese Spalten nicht enthält. Die Mappe muss auf die
neue MPM-Version `1.67` gebracht und um die neuen
Spalten ergänzt werden.

## POST-DEPLOY

1. Die neue Mappe aus `mpm/dist/MPM.xlsm` (Stand des
   Release-Tags, `epmVersion` `1.67`) an einen
   beliebigen Arbeitsort kopieren und dort öffnen.
   Nicht direkt mit der Datei in `mpm/dist/` arbeiten.
2. Per Import-Update (`spec/product/
   26-merconis-product-manager.md`, Abschnitt 8)
   den bisherigen Kopenhagen-Datenbestand
   übernehmen (Quelldatei: die aktuelle
   Kopenhagen-Mappe
   `MPM_164_Kopenhagen.xlsm`). Das Import-Update
   meldet die fehlenden neuen Spalten; die
   Produktdaten werden übernommen.
3. Nach dem Import-Update das Zellenformat der
   Spalte "Garantiedauer (Monate)" korrigieren.
   Das Import-Update überträgt beim Kopieren der
   Zeilenstruktur die Zellformatierung der
   Quelldatei; da die Spalte in der alten Mappe
   nicht existierte, kann an dieser Position ein
   Datumsformat liegen, das Zahleneingaben in
   Datumsangaben umwandelt.
   - Die Datenzellen der Spalte "Garantiedauer
     (Monate)" markieren.
   - Rechte Maustaste > "Zellen formatieren".
   - Kategorie "Zahl" wählen, Dezimalstellen
     auf 0 setzen.
4. Die neuen Spalten mit Werten ergänzen, die zur
   Grundeinrichtung von Kopenhagen passen,
   beziehungsweise die Grundeinrichtung mit dem
   MPM abgleichen. Dabei insbesondere
   `lgnMode`, `enableGaran`,
   `guaranteeDurationMonths`, `guaranteeBrand`
   und `guaranteeModelIdentifier` für
   Produktzeilen sowie `garanMode`,
   `guaranteeDurationMonths`, `guaranteeBrand`
   und `guaranteeModelIdentifier` für
   Variantenzeilen prüfen und passend befüllen.
4. Als `MPM_167_Kopenhagen.xlsm` in der
   Theme-Erweiterung ablegen
   (`src/Resources/theme/usercontent/MPM/`) und
   die alte Datei entfernen.

## Verifikation

Beispieldaten aus der fertigen Mappe exportieren
(CSV-Export) und in eine Grundeinrichtung von
Kopenhagen fehlerfrei importieren. Der Import darf
keine Validierungsfehler melden.
