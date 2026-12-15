<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Contao;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Database;
use Contao\System;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingCodeLists;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;

/**
 * Pflege des Mengeneinheitencodes über den CSV-Import für die Datensatztypen
 * `product` und `variant` (Spalte `einvoicingUnitCode`;
 * `spec/product/13-import-export.md`, Abschnitte 1.5, 1.6 und 1.8; ADR 0010;
 * Impl 0043).
 *
 * - Dateivalidierung (`import_validateRow`): Ein nicht leerer Code, der nach
 *   der Normalisierung nicht in der Codeliste steht, ergibt die
 *   Meldungsvorlage aus der Sprachdatei; der Importer meldet sie mit den
 *   Zeilennummern und lehnt die Datei ab. Zeilen mit gesetzter Spalte
 *   `delete` werden wie bei den Wertprüfungen des Importers nicht geprüft;
 *   maßgeblich ist nur das eigene Feld der Zeile. Zeilen mit `ignore` werden
 *   wie im Importer geprüft.
 * - Vor dem Schreiben (`import_beforeWritingProductData`,
 *   `import_beforeWritingVariantData`): dieselbe Prüfung mit Exception, als
 *   Absicherung für Core-Stände ohne den Validierungs-Hook.
 * - Nach dem Schreiben (`import_afterInserting...`, `import_afterUpdating...`):
 *   Der normalisierte Code wird per eigenem UPDATE gespeichert, weil die
 *   SQL-Feldlisten des Importers das Feld nicht enthalten (Impl 0004). Eine
 *   leere oder fehlende Spalte ändert den gespeicherten Wert nicht.
 *
 * Die Varianten-Hooks nach dem Schreiben erhalten vom Importer nur die ID der
 * Variante. Der Code der Zeile wird deshalb vor dem Schreiben vorgemerkt und
 * nach dem Schreiben derselben Variante übernommen (Aktualisieren: dieselbe
 * ID; Einfügen: die neue ID). Der Importer verarbeitet die Varianten
 * nacheinander und ruft beide Hooks für dieselbe Zeile direkt hintereinander
 * auf.
 */
final class EInvoicingProductImportHook
{
    private const LANGUAGE_FILE = 'einvoicing';

    private const IMPORT_COLUMN = 'einvoicingUnitCode';

    private const SUPPORTED_ROW_TYPES = ['product', 'variant'];

    private readonly ?ContaoFramework $framework;

    /**
     * Vorgemerkter Code der zuletzt vor dem Schreiben geprüften Variantenzeile:
     * `variantId` ist die ID der bestehenden Variante oder `null` beim Einfügen,
     * `unitCode` der normalisierte Code oder `null` bei leerer oder fehlender
     * Spalte.
     *
     * @var array{variantId: int|null, unitCode: string|null}|null
     */
    private ?array $pendingVariantUnitCode = null;

    /**
     * Ohne Argument (Aufruf über `System::importStatic()`) wird das
     * Contao-Framework erst bei Bedarf aus dem Container geholt.
     */
    public function __construct(?ContaoFramework $framework = null)
    {
        $this->framework = $framework;
    }

    /**
     * Löschzeilen liefern keine Meldung, weil der Importer dort nichts
     * schreibt. Die Bedingung entspricht der Wertprüfung des Importers
     * (Truthiness von `delete`); eine fehlende Spalte, `''` und `'0'` gelten
     * als nicht gesetzt.
     *
     * @param array<string, mixed> $row Datenzeile mit den Spaltennamen der Kopfzeile als Schlüssel
     *
     * @return list<string> Meldungsvorlagen mit genau einem `%s` für die Zeilennummern
     */
    public function validateRow(array $row, int $rowNumber): array
    {
        if (!in_array($row['type'] ?? null, self::SUPPORTED_ROW_TYPES, true)) {
            return [];
        }

        if (!empty($row['delete'])) {
            return [];
        }

        if (!$this->isInvalidUnitCode($row)) {
            return [];
        }

        return [$this->invalidUnitCodeMessageTemplate()];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function beforeWritingProductData(array $row, mixed $existingProductId = false): array
    {
        $this->assertValidUnitCode($row);

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function afterInsertingProductData(int $productId, array $row = []): void
    {
        $this->persistProductUnitCode($productId, $row);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function afterUpdatingProductData(int $productId, array $row = []): void
    {
        $this->persistProductUnitCode($productId, $row);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function beforeWritingVariantData(array $row, mixed $existingVariantId = false, mixed $parentProductId = false): array
    {
        $this->assertValidUnitCode($row);

        $this->pendingVariantUnitCode = [
            'variantId' => $existingVariantId ? (int) $existingVariantId : null,
            'unitCode' => $this->rowUnitCode($row),
        ];

        return $row;
    }

    public function afterInsertingVariantData(int $variantId): void
    {
        $this->persistPendingVariantUnitCode($variantId, null);
    }

    public function afterUpdatingVariantData(int $variantId): void
    {
        $this->persistPendingVariantUnitCode($variantId, $variantId);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isInvalidUnitCode(array $row): bool
    {
        $unitCode = $this->rowUnitCode($row);

        return $unitCode !== null && !EInvoicingCodeLists::hasUnitCode($unitCode);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertValidUnitCode(array $row): void
    {
        if (!$this->isInvalidUnitCode($row)) {
            return;
        }

        throw new \RuntimeException(sprintf(
            'Invalid EN 16931 unit code "%s" for item no. "%s": the code is not in the UN/ECE Rec. 20/21 code list. Nothing has been written for this record.',
            (string) $row[self::IMPORT_COLUMN],
            (string) ($row['productcode'] ?? '')
        ));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowUnitCode(array $row): ?string
    {
        if (!array_key_exists(self::IMPORT_COLUMN, $row)) {
            return null;
        }

        return EInvoicingCodeLists::normalizeCode($row[self::IMPORT_COLUMN]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function persistProductUnitCode(int $productId, array $row): void
    {
        $unitCode = $this->rowUnitCode($row);

        if ($productId <= 0 || $unitCode === null) {
            return;
        }

        $this->writeUnitCode('tl_ls_shop_product', EInvoicingSnapshotFields::PRODUCT_UNIT_CODE_FIELD, $unitCode, $productId);
    }

    private function persistPendingVariantUnitCode(int $variantId, ?int $expectedPendingVariantId): void
    {
        $pendingVariantUnitCode = $this->pendingVariantUnitCode;
        $this->pendingVariantUnitCode = null;

        if (
            $pendingVariantUnitCode === null
            || $pendingVariantUnitCode['variantId'] !== $expectedPendingVariantId
            || $pendingVariantUnitCode['unitCode'] === null
            || $variantId <= 0
        ) {
            return;
        }

        $this->writeUnitCode('tl_ls_shop_variant', EInvoicingSnapshotFields::VARIANT_UNIT_CODE_FIELD, $pendingVariantUnitCode['unitCode'], $variantId);
    }

    private function writeUnitCode(string $table, string $field, string $unitCode, int $recordId): void
    {
        $this->contaoFramework()->getAdapter(Database::class)->getInstance()
            ->prepare('UPDATE `' . $table . '` SET `' . $field . '` = ? WHERE `id` = ?')
            ->execute($unitCode, $recordId);
    }

    /**
     * Die Vorlage wird nur über den Contao-Sprachdatei-Lader in der aktuellen
     * Sprache des Imports geladen; die Schicht weist `lsShopEinvoicing` nicht
     * selbst zu (Impl 0048, Impl 0049).
     */
    private function invalidUnitCodeMessageTemplate(): string
    {
        $framework = $this->contaoFramework();
        $framework->initialize();
        $framework->getAdapter(System::class)->loadLanguageFile(self::LANGUAGE_FILE);

        return $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['ls_contao-merconis']['einvoicingImport']['invalidUnitCode'];
    }

    private function contaoFramework(): ContaoFramework
    {
        return $this->framework ?? System::getContainer()->get('contao.framework');
    }
}
