<?php

declare(strict_types=1);

/*
 * Überträgt Ebene 1 eines E-Rechnungs-Fixtures (`konfiguration.json`) in die Datenbank und
 * die `localconfig.php` des Testsystems.
 *
 * Aufruf im Bundle-Verzeichnis innerhalb des DDEV-Containers:
 *
 *   php tests/e2e/apply-fixture-config.php <fixtureId> [--dry-run]
 *
 * Voraussetzungen:
 *
 * - `.env.local` im Projektverzeichnis der Host-Anwendung mit `DATABASE_URL`.
 * - `tests/e2e/e2e.local.json` mit `fixturesDir` (Vorlage: `tests/e2e/e2e.dist.json`).
 */

use Contao\ManagerBundle\HttpKernel\ContaoKernel;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 4) . '/autoload.php';

/**
 * Mehrsprachige E-Rechnungs-Felder führt das Feldregister ohne Sprachsuffix;
 * in der Datenbank liegen sie je Sprache (`<feld>_<sprache>`).
 */
const MULTILINGUAL_REGISTER_FIELDS = [
    'tl_ls_shop_payment_methods' => ['einvoicingPaymentTermsNote'],
];

/**
 * Merconis speichert die Steuersätze einer Periode als JSON
 * (`ls_shop_generalHelper` liest sie per `json_decode()`).
 */
const JSON_ENCODED_FIELDS = [
    'tl_ls_shop_steuersaetze' => ['steuerProzentPeriod1', 'steuerProzentPeriod2'],
];

/**
 * Periodengrenzen liegen in der Datenbank als Unix-Timestamp. Ebene 1 führt sie
 * teilweise als lesbares Datum; solche Werte bleiben unangetastet.
 */
const TIMESTAMP_FIELDS = [
    'tl_ls_shop_steuersaetze' => ['startPeriod1', 'stopPeriod1', 'startPeriod2', 'stopPeriod2'],
];

$databaseUrl = requireHostDatabaseUrl(dirname(__DIR__, 5));
putenv('DATABASE_URL=' . $databaseUrl);
$_ENV['DATABASE_URL'] = $databaseUrl;
$_SERVER['DATABASE_URL'] = $databaseUrl;

$fixtureId = $argv[1] ?? '';
$isDryRun = in_array('--dry-run', array_slice($argv, 2), true);

if ($fixtureId === '') {
    fwrite(STDERR, "Missing fixture ID.\n");
    exit(1);
}

$fixturePath = requireFixturesDirectory(__DIR__ . '/e2e.local.json')
    . '/'
    . $fixtureId
    . '/konfiguration.json';

if (!is_file($fixturePath)) {
    fwrite(STDERR, "Fixture configuration not found: {$fixturePath}\n");
    exit(1);
}

$kernel = ContaoKernel::fromInput(dirname(__DIR__, 4), new ArgvInput([]));
$kernel->boot();
$kernel->getContainer()->get('contao.framework')->initialize();

/** @var array<string, mixed> $configuration */
$configuration = json_decode((string) file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);

/** @var Connection $connection */
$connection = $kernel->getContainer()->get('database_connection');

$fallbackLanguage = resolveFallbackLanguage($configuration['tl_page'] ?? []);

applyShopSettings($configuration['tl_lsShopSettings'] ?? [], $isDryRun);
applyTableConfiguration($connection, 'tl_ls_shop_payment_methods', $configuration['tl_ls_shop_payment_methods'] ?? [], $fallbackLanguage, $isDryRun);
applyDynamicTaxRateType($connection, 'tl_ls_shop_payment_methods', $configuration['tl_ls_shop_payment_methods'] ?? [], $isDryRun);
applyTableConfiguration(
    $connection,
    'tl_member_group',
    enrichMemberGroupConfiguration(
        $configuration['tl_member_group'] ?? [],
        $configuration['_frontend'] ?? [],
        $configuration['tl_ls_shop_payment_methods'] ?? [],
        $configuration['tl_ls_shop_shipping_methods'] ?? []
    ),
    $fallbackLanguage,
    $isDryRun
);
applyTableConfiguration($connection, 'tl_ls_shop_shipping_methods', $configuration['tl_ls_shop_shipping_methods'] ?? [], $fallbackLanguage, $isDryRun);
applyDynamicTaxRateType($connection, 'tl_ls_shop_shipping_methods', $configuration['tl_ls_shop_shipping_methods'] ?? [], $isDryRun);
applyTableConfiguration($connection, 'tl_ls_shop_steuersaetze', $configuration['tl_ls_shop_steuersaetze'] ?? [], $fallbackLanguage, $isDryRun);
applyTableConfiguration($connection, 'tl_ls_shop_coupon', $configuration['tl_ls_shop_coupon'] ?? [], $fallbackLanguage, $isDryRun);
applyTableConfiguration($connection, 'tl_form', $configuration['tl_form'] ?? [], $fallbackLanguage, $isDryRun);
applyTableConfiguration($connection, 'tl_form_field', $configuration['tl_form_field'] ?? [], $fallbackLanguage, $isDryRun);

echo ($isDryRun ? 'Dry run, nothing written' : 'Applied fixture configuration') . ": {$fixtureId}\n";

/**
 * Der Kernel dieses Scripts bootet mit `vendor/` als Projektverzeichnis und lädt die
 * `.env.local` der Host-Anwendung nicht; die Datenbank-URL wird daher direkt daraus gelesen.
 * Ohne Datei oder Wert bricht das Script ab; es gibt keinen Rückfall auf feste Werte.
 */
function requireHostDatabaseUrl(string $hostProjectDir): string
{
    $environmentFilePath = $hostProjectDir . '/.env.local';

    if (!is_file($environmentFilePath)) {
        abortWithError("Missing file {$environmentFilePath} (source of DATABASE_URL).");
    }

    $environmentValues = (new Dotenv())->parse((string) file_get_contents($environmentFilePath), $environmentFilePath);
    $databaseUrl = trim((string) ($environmentValues['DATABASE_URL'] ?? ''));

    if ($databaseUrl === '') {
        abortWithError("Missing key DATABASE_URL in {$environmentFilePath}.");
    }

    return $databaseUrl;
}

/**
 * `fixturesDir` ist relativ zu `tests/e2e/` angegeben, damit derselbe Wert auf dem Host
 * (`run-fixtures.mjs`) und im DDEV-Container (dieses Script) gilt.
 */
function requireFixturesDirectory(string $localConfigurationPath): string
{
    if (!is_file($localConfigurationPath)) {
        abortWithError("Missing file {$localConfigurationPath}. Copy e2e.dist.json to e2e.local.json and adjust the values.");
    }

    $localConfiguration = json_decode((string) file_get_contents($localConfigurationPath), true, 512, JSON_THROW_ON_ERROR);
    $fixturesDirectory = is_array($localConfiguration) ? ($localConfiguration['fixturesDir'] ?? null) : null;

    if (!is_string($fixturesDirectory) || trim($fixturesDirectory) === '') {
        abortWithError("Missing key fixturesDir in {$localConfigurationPath}.");
    }

    $fixturesDirectory = trim($fixturesDirectory);

    return str_starts_with($fixturesDirectory, '/')
        ? $fixturesDirectory
        : dirname($localConfigurationPath) . '/' . $fixturesDirectory;
}

function abortWithError(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/**
 * Shop-Einstellungen liegen in der `localconfig.php` des Host-Projekts
 * (`DC_File`). Der Kernel dieses Scripts bootet mit `vendor/` als
 * Projektverzeichnis und sieht diese Datei nicht; sie wird daher direkt
 * gelesen und nur bei abweichenden Werten zeilenweise ersetzt.
 *
 * @param array<string, mixed> $shopSettings
 */
function applyShopSettings(mixed $shopSettings, bool $isDryRun): void
{
    if (!is_array($shopSettings) || $shopSettings === []) {
        return;
    }

    $localConfigPath = dirname(__DIR__, 5) . '/system/config/localconfig.php';
    $localConfig = readLocalConfig($localConfigPath);
    $localConfigSource = (string) file_get_contents($localConfigPath);

    foreach ($shopSettings as $key => $value) {
        if (!is_string($key) || is_array($value)) {
            continue;
        }

        $currentValue = $localConfig[$key] ?? null;

        if ((string) $currentValue === (string) $value) {
            continue;
        }

        echo sprintf("tl_lsShopSettings.%s: %s -> %s\n", $key, var_export($currentValue, true), var_export($value, true));

        $assignment = sprintf("\$GLOBALS['TL_CONFIG']['%s'] = %s;", $key, var_export($value, true));
        $pattern = '/^\$GLOBALS\[\'TL_CONFIG\'\]\[\'' . preg_quote($key, '/') . '\'\] = .*;$/m';

        if (preg_match($pattern, $localConfigSource) === 1) {
            $localConfigSource = (string) preg_replace_callback($pattern, static fn (): string => $assignment, $localConfigSource, 1);
        } else {
            $localConfigSource = str_replace('### INSTALL SCRIPT STOP ###', $assignment . "\n### INSTALL SCRIPT STOP ###", $localConfigSource);
        }
    }

    if (!$isDryRun) {
        file_put_contents($localConfigPath, $localConfigSource);
    }
}

/**
 * @return array<string, mixed>
 */
function readLocalConfig(string $localConfigPath): array
{
    $runtimeConfig = $GLOBALS['TL_CONFIG'] ?? [];
    $GLOBALS['TL_CONFIG'] = [];
    include $localConfigPath;
    $localConfig = $GLOBALS['TL_CONFIG'];
    $GLOBALS['TL_CONFIG'] = $runtimeConfig;

    return $localConfig;
}

/**
 * @param array<string, mixed> $records
 */
function applyTableConfiguration(
    Connection $connection,
    string $tableName,
    mixed $records,
    string $fallbackLanguage,
    bool $isDryRun
): void {
    if (!is_array($records) || $records === []) {
        return;
    }

    $schemaManager = $connection->createSchemaManager();
    $tableColumns = $schemaManager->listTableColumns($tableName);

    // DBAL liefert die Spaltenschlüssel kleingeschrieben.
    $columnNamesByLowercaseName = [];

    foreach ($tableColumns as $lowercaseName => $column) {
        $columnNamesByLowercaseName[strtolower((string) $lowercaseName)] = $column->getName();
    }

    foreach ($records as $id => $record) {
        if (!is_array($record)) {
            continue;
        }

        $data = [];

        foreach ($record as $configurationKey => $value) {
            if (!is_string($configurationKey)) {
                continue;
            }

            foreach (resolveColumnNames($tableName, $configurationKey, $columnNamesByLowercaseName, $fallbackLanguage) as $columnName) {
                if (
                    in_array($columnName, TIMESTAMP_FIELDS[$tableName] ?? [], true)
                    && !(is_int($value) || (is_string($value) && ctype_digit($value)))
                ) {
                    continue;
                }

                $normalizedValue = in_array($columnName, JSON_ENCODED_FIELDS[$tableName] ?? [], true) && is_array($value)
                    ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
                    : normalizeDatabaseValue($value);

                if ($normalizedValue === '' && isNumericColumn($tableColumns[strtolower($columnName)])) {
                    continue;
                }

                $data[$columnName] = $normalizedValue;
            }
        }

        if ($data === []) {
            continue;
        }

        $currentRecord = $connection->fetchAssociative(
            sprintf('SELECT * FROM %s WHERE id = ?', $tableName),
            [(int) $id]
        ) ?: [];

        foreach ($data as $columnName => $normalizedValue) {
            $currentValue = $currentRecord[$columnName] ?? null;

            if ((string) $currentValue !== (string) $normalizedValue) {
                echo sprintf(
                    "%s.%s[%s]: %s -> %s\n",
                    $tableName,
                    $columnName,
                    (string) $id,
                    var_export($currentValue, true),
                    var_export($normalizedValue, true)
                );
            }
        }

        if (!$isDryRun) {
            $connection->update($tableName, $data, ['id' => (int) $id]);
        }
    }
}

/**
 * Mehrsprachige Registerfelder werden zusätzlich in die Spalte der
 * Fallback-Sprache geschrieben, weil die Erzeugung den Sprachwert vor dem
 * unsuffigierten Wert liest.
 *
 * @param array<string, string> $columnNamesByLowercaseName
 *
 * @return list<string>
 */
function resolveColumnNames(
    string $tableName,
    string $configurationKey,
    array $columnNamesByLowercaseName,
    string $fallbackLanguage
): array {
    $columnNames = [];
    $columnName = $columnNamesByLowercaseName[strtolower($configurationKey)] ?? null;

    if ($columnName !== null) {
        $columnNames[] = $columnName;
    }

    if (in_array($configurationKey, MULTILINGUAL_REGISTER_FIELDS[$tableName] ?? [], true)) {
        $localizedColumnName = $columnNamesByLowercaseName[strtolower($configurationKey . '_' . $fallbackLanguage)] ?? null;

        if ($localizedColumnName !== null) {
            $columnNames[] = $localizedColumnName;
        }
    }

    return $columnNames;
}

function resolveFallbackLanguage(mixed $pageConfiguration): string
{
    $language = is_array($pageConfiguration) && is_array($pageConfiguration['_root'] ?? null)
        ? ($pageConfiguration['_root']['language'] ?? null)
        : null;

    return is_string($language) && $language !== '' ? strtolower($language) : 'de';
}

function normalizeDatabaseValue(mixed $value): mixed
{
    if (is_array($value)) {
        return serialize($value);
    }

    if (is_bool($value)) {
        return $value ? '1' : '';
    }

    return $value;
}

/**
 * @param array<string, mixed> $memberGroups
 * @param array<string, mixed> $frontendConfiguration
 * @param array<string, mixed> $paymentMethods
 * @param array<string, mixed> $shippingMethods
 *
 * @return array<string, mixed>
 */
function enrichMemberGroupConfiguration(
    mixed $memberGroups,
    mixed $frontendConfiguration,
    mixed $paymentMethods,
    mixed $shippingMethods
): array {
    if (!is_array($memberGroups) || $memberGroups === []) {
        return [];
    }

    if (!is_array($frontendConfiguration)) {
        return $memberGroups;
    }

    $paymentMethodId = resolveRecordIdByAlias($paymentMethods, $frontendConfiguration['paymentMethod'] ?? null);
    $shippingMethodId = resolveRecordIdByAlias($shippingMethods, $frontendConfiguration['shippingMethod'] ?? null);

    foreach ($memberGroups as $memberGroupId => $memberGroupRecord) {
        if (!is_array($memberGroupRecord)) {
            continue;
        }

        if ($paymentMethodId !== null) {
            $memberGroupRecord['lsShopStandardPaymentMethod'] = $paymentMethodId;
        }

        if ($shippingMethodId !== null) {
            $memberGroupRecord['lsShopStandardShippingMethod'] = $shippingMethodId;
        }

        $memberGroups[$memberGroupId] = $memberGroupRecord;
    }

    return $memberGroups;
}

function resolveRecordIdByAlias(mixed $records, mixed $expectedAlias): ?int
{
    if (!is_array($records) || !is_scalar($expectedAlias)) {
        return null;
    }

    $expectedAlias = trim((string) $expectedAlias);

    if ($expectedAlias === '') {
        return null;
    }

    foreach ($records as $recordId => $record) {
        if (!is_array($record)) {
            continue;
        }

        if (($record['alias'] ?? null) === $expectedAlias) {
            return (int) $recordId;
        }
    }

    return null;
}

/**
 * Das generische Tabellen-Apply griff bei `dynamicSteuersatzType`
 * früher nicht (kleingeschriebene Spaltenschlüssel). Dieses Feld steuert
 * den fachlich relevanten Pfad für Versand- und Zahlungsgebühren und
 * wird daher weiterhin explizit nachgezogen.
 *
 * @param array<string, mixed> $records
 */
function applyDynamicTaxRateType(Connection $connection, string $tableName, mixed $records, bool $isDryRun): void
{
    if (!in_array($tableName, ['tl_ls_shop_payment_methods', 'tl_ls_shop_shipping_methods'], true)) {
        return;
    }

    if (!is_array($records) || $records === [] || $isDryRun) {
        return;
    }

    foreach ($records as $id => $record) {
        if (!is_array($record) || !array_key_exists('dynamicSteuersatzType', $record)) {
            continue;
        }

        $dynamicTaxRateType = trim((string) $record['dynamicSteuersatzType']);

        if ($dynamicTaxRateType === '') {
            $dynamicTaxRateType = 'none';
        }

        $connection->update(
            $tableName,
            ['dynamicSteuersatzType' => $dynamicTaxRateType],
            ['id' => (int) $id]
        );
    }
}

function isNumericColumn(\Doctrine\DBAL\Schema\Column $column): bool
{
    return in_array($column->getType()->getName(), ['bigint', 'decimal', 'float', 'integer', 'smallint'], true);
}
