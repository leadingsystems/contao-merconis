<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Support;

use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\StringUtil;
use Contao\System;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use LeadingSystems\MerconisBundle\EInvoicing\Snapshot\EInvoicingSnapshotRecordLoader;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Stammdatensätze aus dem Speicher statt aus der Contao-Datenbank.
 */
final class EInvoicingArraySnapshotRecordLoader implements EInvoicingSnapshotRecordLoader
{
    /**
     * @param array<string, array<int, array<string, mixed>>> $records Tabelle => ID => Datensatz
     */
    public function __construct(public array $records = [])
    {
    }

    public function loadRecordById(string $table, int $id): array
    {
        if ($id <= 0) {
            return [];
        }

        return $this->records[$table][$id] ?? [];
    }
}

/**
 * Ersetzt `System::importStatic()` für die Merconis-Hooks des Snapshot-Nachtrags.
 */
final class EInvoicingSnapshotHookObjectRegistry
{
    /**
     * @var array<string, object>
     */
    public static array $hookObjects = [];

    public static function importStatic(string $className): object
    {
        return self::$hookObjects[$className];
    }
}

/**
 * Bestelltabellen in SQLite (im Speicher) mit den Spalten, die
 * Bestellabschluss und Snapshot-Nachtrag lesen und schreiben.
 */
final class EInvoicingSnapshotBackfillTestSupport
{
    public const ORDER_SNAPSHOT_COLUMNS = [
        EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_COLUMN,
        EInvoicingSnapshotFields::ORDER_TAX_COUNTRY_COLUMN,
        EInvoicingSnapshotFields::ORDER_VAT_EXEMPTION_STATUS_COLUMN,
        EInvoicingSnapshotFields::ORDER_SHIPPING_TAX_CATEGORY_COLUMN,
        EInvoicingSnapshotFields::ORDER_PAYMENT_TAX_CATEGORY_COLUMN,
        EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_COLUMN,
        EInvoicingSnapshotFields::ORDER_CREDITOR_ID_COLUMN,
        EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_COLUMN,
    ];

    public const ITEM_SNAPSHOT_KEYS = [
        EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE,
        EInvoicingSnapshotFields::ITEM_TAX_EXEMPTION_REASON,
        EInvoicingSnapshotFields::ITEM_TAX_EXEMPTION_REASON_CODE,
        EInvoicingSnapshotFields::ITEM_UNIT_CODE,
    ];

    public static function createConnection(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $snapshotColumns = implode('', array_map(
            static fn (string $column): string => sprintf(', %s TEXT NOT NULL DEFAULT \'\'', $column),
            self::ORDER_SNAPSHOT_COLUMNS
        ));

        $connection->executeStatement(
            'CREATE TABLE tl_ls_shop_orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                orderNr TEXT NOT NULL DEFAULT \'\',
                orderIdentificationHash TEXT NOT NULL DEFAULT \'\',
                customerNr INTEGER NOT NULL DEFAULT 0,
                paymentMethod_id INTEGER NOT NULL DEFAULT 0,
                paymentMethod_amount TEXT NOT NULL DEFAULT \'0\',
                paymentMethod_amountTaxedWith TEXT NULL,
                shippingMethod_amount TEXT NOT NULL DEFAULT \'0\',
                shippingMethod_amountTaxedWith TEXT NULL,
                totalValueOfGoodsTaxedWith TEXT NULL,
                couponsUsed TEXT NULL,
                totalTaxedWith TEXT NULL,
                tax TEXT NULL'
                . $snapshotColumns . ',
                ' . EInvoicingSnapshotFields::ORDER_SNAPSHOT_BACKFILLED_AT_COLUMN . ' INTEGER NULL
            )'
        );
        $connection->executeStatement(
            'CREATE TABLE tl_ls_shop_orders_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                pid INTEGER NOT NULL DEFAULT 0,
                itemPosition INTEGER NOT NULL DEFAULT 0,
                productVariantID TEXT NOT NULL DEFAULT \'\',
                artNr TEXT NOT NULL DEFAULT \'\',
                isVariant TEXT NOT NULL DEFAULT \'\',
                taxClass INTEGER NOT NULL DEFAULT 0,
                taxPercentage TEXT NOT NULL DEFAULT \'\',
                extendedInfo TEXT NULL
            )'
        );
        $connection->executeStatement(
            'CREATE TABLE tl_ls_shop_orders_customer_data (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                pid INTEGER NOT NULL DEFAULT 0,
                dataType TEXT NOT NULL DEFAULT \'\',
                fieldName TEXT NOT NULL DEFAULT \'\',
                fieldValue TEXT NULL
            )'
        );

        return $connection;
    }

    /**
     * @param array<string, mixed>                $orderRow
     * @param array<string, array<string, mixed>> $customerData Datentyp => Feld => Wert
     * @param list<array<string, mixed>>          $items        Positionen; `extendedInfo` als Array
     */
    public static function insertOrder(Connection $connection, array $orderRow, array $customerData, array $items): int
    {
        $connection->insert('tl_ls_shop_orders', $orderRow);
        $orderId = (int) $connection->lastInsertId();

        foreach ($customerData as $dataType => $fields) {
            foreach ($fields as $fieldName => $fieldValue) {
                $connection->insert('tl_ls_shop_orders_customer_data', [
                    'pid' => $orderId,
                    'dataType' => $dataType,
                    'fieldName' => $fieldName,
                    'fieldValue' => $fieldValue,
                ]);
            }
        }

        foreach (array_values($items) as $itemIndex => $item) {
            $item['pid'] = $orderId;
            $item['itemPosition'] ??= $itemIndex + 1;
            $item['extendedInfo'] = serialize($item['extendedInfo'] ?? []);
            $connection->insert('tl_ls_shop_orders_items', $item);
        }

        return $orderId;
    }

    /**
     * Snapshot-Werte der Bestellung und je Position (nach `itemPosition`).
     *
     * @return array{order: array<string, string>, items: array<int, array<string, mixed>>}
     */
    public static function readSnapshot(Connection $connection, int $orderId): array
    {
        $orderRow = $connection->fetchAssociative('SELECT * FROM tl_ls_shop_orders WHERE id = ?', [$orderId]);
        $orderSnapshot = [];

        foreach (self::ORDER_SNAPSHOT_COLUMNS as $column) {
            $orderSnapshot[$column] = (string) $orderRow[$column];
        }

        $itemSnapshots = [];

        foreach (self::readExtendedInfos($connection, $orderId) as $itemPosition => $extendedInfo) {
            $itemSnapshots[$itemPosition] = array_intersect_key($extendedInfo, array_flip(self::ITEM_SNAPSHOT_KEYS));
        }

        return ['order' => $orderSnapshot, 'items' => $itemSnapshots];
    }

    /**
     * @return array<int, array<string, mixed>> Position => deserialisiertes `extendedInfo`
     */
    public static function readExtendedInfos(Connection $connection, int $orderId): array
    {
        $extendedInfos = [];

        foreach ($connection->fetchAllAssociative(
            'SELECT itemPosition, extendedInfo FROM tl_ls_shop_orders_items WHERE pid = ? ORDER BY itemPosition',
            [$orderId]
        ) as $itemRow) {
            $extendedInfos[(int) $itemRow['itemPosition']] = StringUtil::deserialize($itemRow['extendedInfo'], true);
        }

        return $extendedInfos;
    }

    /**
     * Leert alle Snapshot-Werte der Bestellung, wie sie Bestellungen aus der
     * Zeit vor dem Rollout haben; übrige Angaben bleiben erhalten.
     */
    public static function clearSnapshot(Connection $connection, int $orderId): void
    {
        $connection->update('tl_ls_shop_orders', array_fill_keys(self::ORDER_SNAPSHOT_COLUMNS, ''), ['id' => $orderId]);

        foreach ($connection->fetchAllAssociative('SELECT id, extendedInfo FROM tl_ls_shop_orders_items WHERE pid = ?', [$orderId]) as $itemRow) {
            $extendedInfo = array_diff_key(
                StringUtil::deserialize($itemRow['extendedInfo'], true),
                array_flip(self::ITEM_SNAPSHOT_KEYS)
            );
            $connection->update('tl_ls_shop_orders_items', ['extendedInfo' => serialize($extendedInfo)], ['id' => $itemRow['id']]);
        }
    }

    /**
     * @return array<string, list<array<string, mixed>>> Tabelle => alle Zeilen
     */
    public static function dumpTables(Connection $connection): array
    {
        $tables = [];

        foreach (['tl_ls_shop_orders', 'tl_ls_shop_orders_items', 'tl_ls_shop_orders_customer_data'] as $table) {
            $tables[$table] = $connection->fetchAllAssociative(sprintf('SELECT * FROM %s ORDER BY id', $table));
        }

        return $tables;
    }

    /**
     * `System::importStatic()` liefert die in `EInvoicingSnapshotHookObjectRegistry` hinterlegten Objekte.
     */
    public static function configureFramework(MockObject&ContaoFramework $framework): ContaoFramework
    {
        $framework
            ->method('getAdapter')
            ->willReturnCallback(static fn (string $class): Adapter => match ($class) {
                System::class => new Adapter(EInvoicingSnapshotHookObjectRegistry::class),
            });

        return $framework;
    }
}
