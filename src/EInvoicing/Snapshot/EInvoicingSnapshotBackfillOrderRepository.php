<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Snapshot;

use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use UnexpectedValueException;

/**
 * Lesen und Schreiben der Bestellungen für den Snapshot-Nachtrag.
 */
final class EInvoicingSnapshotBackfillOrderRepository
{
    private const SERIALIZED_ORDER_COLUMNS = [
        'totalValueOfGoodsTaxedWith',
        'couponsUsed',
        'paymentMethod_amountTaxedWith',
        'shippingMethod_amountTaxedWith',
        'totalTaxedWith',
        'tax',
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @throws DbalException
     */
    public function findOrderIdByOrderNumber(string $orderNumber): ?int
    {
        $orderId = $this->connection->fetchOne('SELECT id FROM tl_ls_shop_orders WHERE orderNr = ?', [$orderNumber]);

        return $orderId === false ? null : (int) $orderId;
    }

    /**
     * @throws DbalException
     */
    public function findOrderIdById(int $orderId): ?int
    {
        $existingOrderId = $this->connection->fetchOne('SELECT id FROM tl_ls_shop_orders WHERE id = ?', [$orderId]);

        return $existingOrderId === false ? null : (int) $existingOrderId;
    }

    /**
     * Bestellung mit Kundendaten und Positionen in der Form von
     * `ls_shop_generalHelper::getOrder()`; Positionen nach `itemPosition`.
     *
     * @return array<string, mixed>|null `null`, wenn die Bestellung nicht existiert
     *
     * @throws DbalException
     * @throws UnexpectedValueException `extendedInfo` einer Position ist nicht lesbar
     */
    public function loadOrder(int $orderId): ?array
    {
        $order = $this->connection->fetchAssociative('SELECT * FROM tl_ls_shop_orders WHERE id = ?', [$orderId]);

        if ($order === false) {
            return null;
        }

        foreach (self::SERIALIZED_ORDER_COLUMNS as $serializedColumn) {
            if (array_key_exists($serializedColumn, $order)) {
                $order[$serializedColumn] = StringUtil::deserialize($order[$serializedColumn]);
            }
        }

        $order['customerData'] = [];

        foreach ($this->connection->fetchAllAssociative(
            'SELECT dataType, fieldName, fieldValue FROM tl_ls_shop_orders_customer_data WHERE pid = ? ORDER BY id',
            [$orderId]
        ) as $customerDataRow) {
            $order['customerData'][$customerDataRow['dataType']][$customerDataRow['fieldName']] = $customerDataRow['fieldValue'];
        }

        $order['items'] = [];

        foreach ($this->connection->fetchAllAssociative(
            'SELECT * FROM tl_ls_shop_orders_items WHERE pid = ? ORDER BY itemPosition, id',
            [$orderId]
        ) as $item) {
            $item['extendedInfo'] = $this->deserializeExtendedInfo($item);
            $order['items'][(int) $item['itemPosition']] = $item;
        }

        return $order;
    }

    /**
     * Schreibt Bestellkopf, Positionen und Kennzeichnung in einer Transaktion.
     *
     * @param array<string, string>            $orderColumns      Spalte => ergänzter Wert
     * @param array<int, array<string, mixed>> $itemExtendedInfos ID der Position => vollständiges `extendedInfo`
     *
     * @throws \Throwable Schreibfehler; die Transaktion ist dann zurückgerollt
     */
    public function writeBackfill(int $orderId, array $orderColumns, array $itemExtendedInfos, int $backfilledAt): void
    {
        $this->connection->transactional(
            static function (Connection $connection) use ($orderId, $orderColumns, $itemExtendedInfos, $backfilledAt): void {
                $orderColumns[EInvoicingSnapshotFields::ORDER_SNAPSHOT_BACKFILLED_AT_COLUMN] = $backfilledAt;
                $connection->update('tl_ls_shop_orders', $orderColumns, ['id' => $orderId]);

                foreach ($itemExtendedInfos as $itemId => $extendedInfo) {
                    $connection->update(
                        'tl_ls_shop_orders_items',
                        ['extendedInfo' => serialize($extendedInfo)],
                        ['id' => $itemId, 'pid' => $orderId]
                    );
                }
            }
        );
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>
     *
     * @throws UnexpectedValueException
     */
    private function deserializeExtendedInfo(array $item): array
    {
        $storedExtendedInfo = $item['extendedInfo'] ?? null;

        if ($storedExtendedInfo === null || $storedExtendedInfo === '') {
            return [];
        }

        $extendedInfo = StringUtil::deserialize($storedExtendedInfo);

        if (!is_array($extendedInfo)) {
            throw new UnexpectedValueException(sprintf(
                'The stored extendedInfo of item %s (ID %s) is not readable.',
                (string) ($item['itemPosition'] ?? ''),
                (string) ($item['id'] ?? '')
            ));
        }

        return $extendedInfo;
    }
}
