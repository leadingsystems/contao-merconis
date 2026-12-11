<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Support;

use Merconis\Core\ls_shop_productManagementApiHelper;

/**
 * Erzeugt Importdateien im Format des Merconis-CSV-Imports
 * (`spec/product/13-import-export.md`, Abschnitt 1.2): Versionszeile,
 * Kopfzeile mit allen Spalten, die der Importer liest, und Datenzeilen.
 * Nicht angegebene Felder bleiben leer. Die Spalten der flexiblen
 * Produktinformationen kommen aus der Konfiguration des Testsystems.
 */
final class ImportCsvTestSupport
{
    public const IMPORT_FILE_VERSION = '1.4';

    private const BASE_COLUMNS = [
        'type', 'productcode', 'parentProductcode', 'ignore', 'delete', 'language', 'changeStock',
        'name', 'alias', 'sorting', 'keywords', 'shortDescription', 'description', 'pageTitle',
        'metaDescription', 'publish', 'category', 'price', 'oldPrice', 'useOldPrice', 'priceType',
        'oldPriceType', 'useScalePrice', 'scalePriceType', 'scalePriceQuantityDetectionMethod',
        'scalePriceQuantityDetectionAlwaysSeparateConfigurations', 'scalePriceKeyword', 'scalePrice',
        'weight', 'weightType', 'taxclass', 'unit', 'quantityComparisonUnit', 'quantityComparisonDivisor',
        'quantityDecimals', 'image', 'moreImages', 'availableFrom', 'preorderingAllowed',
        'settingsForStockAndDeliveryTime', 'settingsForStockAndDeliveryTimeInPreorderPhase', 'new', 'onSale',
        'recommendedProducts', 'producer', 'configurator', 'template',
        'overrideAvailabilitySettingsOfParentProduct',
    ];

    private const GROUP_PRICE_COLUMNS = [
        'useGroupPrices', 'priceForGroups', 'price', 'oldPrice', 'useOldPrice', 'priceType', 'oldPriceType',
        'useScalePrice', 'scalePriceType', 'scalePriceQuantityDetectionMethod',
        'scalePriceQuantityDetectionAlwaysSeparateConfigurations', 'scalePriceKeyword', 'scalePrice',
    ];

    /**
     * @param list<string> $additionalColumns
     *
     * @return list<string>
     */
    public static function columns(array $additionalColumns = []): array
    {
        $columns = self::BASE_COLUMNS;

        for ($i = 1; $i <= ls_shop_productManagementApiHelper::$int_numImportableGroupPrices; $i++) {
            foreach (self::GROUP_PRICE_COLUMNS as $column) {
                $columns[] = $column . '_' . $i;
            }
        }

        $columns[] = 'property1';
        $columns[] = 'value1';

        foreach (ls_shop_productManagementApiHelper::getImportFlexFieldKeys() as $column) {
            $columns[] = $column;
        }

        foreach (ls_shop_productManagementApiHelper::getImportFlexFieldKeysLanguageIndependent() as $column) {
            $columns[] = $column;
        }

        return array_values(array_unique(array_merge($columns, $additionalColumns)));
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    public static function productRow(string $productCode, array $values = []): array
    {
        return array_merge([
            'type' => 'product',
            'productcode' => $productCode,
            'language' => 'de',
            'name' => 'Importtest ' . $productCode,
            'sorting' => '0',
            'publish' => '',
            'category' => 'kategorie-1-1',
            'price' => '10.00',
            'weight' => '0',
            'taxclass' => 'full',
            'quantityDecimals' => '0',
        ], $values);
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    public static function variantRow(string $variantCode, string $parentProductCode, array $values = []): array
    {
        return array_merge([
            'type' => 'variant',
            'productcode' => $variantCode,
            'parentProductcode' => $parentProductCode,
            'language' => 'de',
            'name' => 'Importtest ' . $variantCode,
            'sorting' => '0',
            'publish' => '',
        ], $values);
    }

    /**
     * Schreibt die Datei; eine leere Liste als Zeile ergibt eine leere Zeile.
     *
     * @param list<string> $columns
     * @param list<array<string, string>> $rows
     */
    public static function writeFile(string $path, array $columns, array $rows): void
    {
        $handle = fopen($path, 'wb');

        if ($handle === false) {
            throw new \RuntimeException('Importdatei konnte nicht angelegt werden: ' . $path);
        }

        try {
            fputcsv($handle, [self::IMPORT_FILE_VERSION, 'äöüßéèê'], ';', '"', '\\');
            fputcsv($handle, $columns, ';', '"', '\\');

            foreach ($rows as $row) {
                $unknownColumns = array_diff(array_keys($row), $columns);

                if ($unknownColumns !== []) {
                    throw new \InvalidArgumentException('Unbekannte Spalten: ' . implode(', ', $unknownColumns));
                }

                $line = [];

                foreach ($columns as $column) {
                    $line[] = $row === [] ? '' : ($row[$column] ?? '');
                }

                fputcsv($handle, $line, ';', '"', '\\');
            }
        } finally {
            fclose($handle);
        }
    }
}
