<?php

declare(strict_types=1);

use Contao\Config;
use Contao\ManagerBundle\HttpKernel\ContaoKernel;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Input\ArgvInput;

require dirname(__DIR__, 4) . '/autoload.php';

$databaseUrl = 'mysql://db:db@db:3306/db?serverVersion=mariadb-11.8.0';
putenv('DATABASE_URL=' . $databaseUrl);
$_ENV['DATABASE_URL'] = $databaseUrl;
$_SERVER['DATABASE_URL'] = $databaseUrl;

$fixtureId = $argv[1] ?? '';

if ($fixtureId === '') {
    fwrite(STDERR, "Missing fixture ID.\n");
    exit(1);
}

$fixturePath = '/var/www/project-control-contao-merconis/meta/reference/e-rechnung/fixtures/'
    . $fixtureId
    . '/konfiguration.json';

if (!is_file($fixturePath)) {
    fwrite(STDERR, "Fixture configuration not found: {$fixturePath}\n");
    exit(1);
}

// Projektverzeichnis der Contao-Installation; `Config` schreibt dort `system/config/localconfig.php`.
$kernel = ContaoKernel::fromInput(dirname(__DIR__, 5), new ArgvInput([]));
$kernel->boot();
$kernel->getContainer()->get('contao.framework')->initialize();

/** @var array<string, mixed> $configuration */
$configuration = json_decode((string) file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);

/** @var Connection $connection */
$connection = $kernel->getContainer()->get('database_connection');

applyTableConfiguration($connection, 'tl_ls_shop_payment_methods', $configuration['tl_ls_shop_payment_methods'] ?? []);
applyDynamicTaxRateType($connection, 'tl_ls_shop_payment_methods', $configuration['tl_ls_shop_payment_methods'] ?? []);
applyTableConfiguration(
    $connection,
    'tl_member_group',
    enrichMemberGroupConfiguration(
        $configuration['tl_member_group'] ?? [],
        $configuration['_frontend'] ?? [],
        $configuration['tl_ls_shop_payment_methods'] ?? [],
        $configuration['tl_ls_shop_shipping_methods'] ?? []
    )
);
applyTableConfiguration($connection, 'tl_ls_shop_shipping_methods', $configuration['tl_ls_shop_shipping_methods'] ?? []);
applyDynamicTaxRateType($connection, 'tl_ls_shop_shipping_methods', $configuration['tl_ls_shop_shipping_methods'] ?? []);
applyTableConfiguration($connection, 'tl_ls_shop_steuersaetze', $configuration['tl_ls_shop_steuersaetze'] ?? []);
applyShopSettings($configuration['tl_lsShopSettings'] ?? []);

echo "Applied fixture configuration: {$fixtureId}\n";

/**
 * Schreibt die Grundeinstellungen (`DC_File`) in `localconfig.php`, in der
 * Form, in der das Backend sie speichert. Optionale E-Rechnungs-Einstellungen,
 * die die Fixture nicht führt, gelten als nicht gesetzt und werden entfernt,
 * damit keine Werte einer vorher angewendeten Fixture stehen bleiben.
 */
function applyShopSettings(mixed $shopSettings): void
{
    if (!is_array($shopSettings) || $shopSettings === []) {
        return;
    }

    foreach ($shopSettings as $settingName => $value) {
        if (!is_string($settingName) || !str_starts_with($settingName, 'ls_shop_')) {
            continue;
        }

        Config::persist($settingName, normalizeShopSettingValue($settingName, $value));
    }

    $optionalEInvoicingSettings = [
        'ls_shop_einvoicingSellerIdentifier',
        'ls_shop_einvoicingRemittanceTemplate',
        'ls_shop_einvoicingPaidStatusDimension',
        'ls_shop_einvoicingPaidStatusValues',
    ];

    foreach ($optionalEInvoicingSettings as $settingName) {
        if (!array_key_exists($settingName, $shopSettings)) {
            Config::remove($settingName);
        }
    }

    Config::getInstance()->save();
}

function normalizeShopSettingValue(string $settingName, mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }

    // Mehrfachauswahl in `DC_File` speichert Contao serialisiert.
    if ($settingName === 'ls_shop_einvoicingPaidStatusValues') {
        return serialize($value);
    }

    // Die Kontenliste speichert der `save_callback` als JSON, eine leere Liste als leeren Text.
    if ($value === []) {
        return '';
    }

    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * @param array<string, mixed> $records
 */
function applyTableConfiguration(Connection $connection, string $tableName, mixed $records): void
{
    if (!is_array($records) || $records === []) {
        return;
    }

    $schemaManager = $connection->createSchemaManager();
    // `listTableColumns()` liefert die Spaltennamen in DBAL 3 kleingeschrieben als Schlüssel.
    $tableColumns = [];

    foreach ($schemaManager->listTableColumns($tableName) as $column) {
        $tableColumns[$column->getName()] = $column;
    }

    foreach ($records as $id => $record) {
        if (!is_array($record)) {
            continue;
        }

        $data = [];

        foreach ($record as $columnName => $value) {
            if (!is_string($columnName) || !isset($tableColumns[$columnName])) {
                continue;
            }

            $normalizedValue = normalizeDatabaseValue($value);

            if ($normalizedValue === '' && isNumericColumn($tableColumns[$columnName])) {
                continue;
            }

            $data[$columnName] = $normalizedValue;
        }

        if ($data === []) {
            continue;
        }

        $connection->update($tableName, $data, ['id' => (int) $id]);
    }
}

function normalizeDatabaseValue(mixed $value): mixed
{
    // Merconis speichert Listenfelder wie `steuerProzentPeriod1` als JSON.
    if (is_array($value)) {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
 * Das generische Tabellen-Apply greift bei `dynamicSteuersatzType`
 * unter E2E-Bedingungen nicht zuverlässig. Dieses Feld steuert den
 * fachlich relevanten Pfad für Versand- und Zahlungsgebühren und
 * wird daher explizit nachgezogen.
 *
 * @param array<string, mixed> $records
 */
function applyDynamicTaxRateType(Connection $connection, string $tableName, mixed $records): void
{
    if (!in_array($tableName, ['tl_ls_shop_payment_methods', 'tl_ls_shop_shipping_methods'], true)) {
        return;
    }

    if (!is_array($records) || $records === []) {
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
