<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Contao;

use Closure;
use Contao\Database;
use LeadingSystems\MerconisBundle\EInvoicing\Snapshot\EInvoicingSnapshotDeriver;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingTaxResolver;
use Merconis\Core\ls_shop_generalHelper;

final class EInvoicingCheckoutSnapshotHook
{
    private readonly EInvoicingSnapshotDeriver $snapshotDeriver;

    private readonly Closure $checkoutTaxContextResolver;

    /**
     * Merconis instanziiert den Hook ohne Argumente; die Parameter dienen den Tests.
     *
     * @param Closure|null $checkoutTaxContextResolver Liefert den Steuerkontext der Checkout-Sitzung
     */
    public function __construct(?EInvoicingSnapshotDeriver $snapshotDeriver = null, ?Closure $checkoutTaxContextResolver = null)
    {
        $this->snapshotDeriver = $snapshotDeriver ?? new EInvoicingSnapshotDeriver();
        $this->checkoutTaxContextResolver = $checkoutTaxContextResolver
            ?? EInvoicingTaxResolver::resolveSnapshotTaxContextFromCheckout(...);
    }

    /**
     * Persistiert den Payment Means Code im Bestell-Snapshot,
     * nachdem der Bestelldatensatz angelegt wurde.
     *
     * @param array<string, mixed> $order
     */
    public function afterCheckout(int $orderIdInDb, array $order): void
    {
        if ($orderIdInDb <= 0) {
            return;
        }

        $persistedOrder = ls_shop_generalHelper::getOrder($orderIdInDb, 'id', true);
        $snapshotOrder = $order;

        if (is_array($persistedOrder) && $persistedOrder !== []) {
            $snapshotOrder = $persistedOrder;
        }

        $updateColumns = $this->buildOrderSnapshotColumns($order, $snapshotOrder);
        $setFragments = [];
        $params = [];

        foreach ($updateColumns as $column => $value) {
            $setFragments[] = sprintf('`%s` = ?', $column);
            $params[] = $value;
        }

        $params[] = $orderIdInDb;

        Database::getInstance()
            ->prepare(
                'UPDATE `tl_ls_shop_orders`'
                . ' SET ' . implode(', ', $setFragments)
                . ' WHERE `id` = ?'
            )
            ->execute(...$params);

        $this->clearCachedOrder($orderIdInDb, $snapshotOrder['orderIdentificationHash'] ?? $order['orderIdentificationHash'] ?? null);
    }

    /**
     * Bestellwerte des Snapshots, wie `afterCheckout()` sie schreibt; nicht
     * bestimmbare Werte als leere Zeichenkette.
     *
     * @param array<string, mixed> $order         Bestelldaten des Checkouts
     * @param array<string, mixed> $snapshotOrder Gespeicherte Bestellung, ersatzweise die Bestelldaten des Checkouts
     *
     * @return array<string, string>
     */
    public function buildOrderSnapshotColumns(array $order, array $snapshotOrder): array
    {
        $shopSettings = is_array($GLOBALS['TL_CONFIG'] ?? null) ? $GLOBALS['TL_CONFIG'] : [];
        $taxContext = $this->snapshotDeriver->resolveOrderTaxContext($snapshotOrder, $shopSettings);
        $paymentMethodId = (int) ($order['paymentMethod']['id'] ?? $snapshotOrder['paymentMethod_id'] ?? 0);
        $memberId = (int) ($snapshotOrder['customerNr'] ?? $order['customerNr'] ?? 0);

        return array_map(
            static fn (?string $value): string => $value ?? '',
            $this->snapshotDeriver->deriveOrderValues($snapshotOrder, $paymentMethodId, $memberId, $taxContext, $shopSettings)
        );
    }

    /**
     * Ergänzt den Positions-Snapshot im `extendedInfo` um E-Invoicing-Daten.
     *
     * @param array<string, mixed> $cartItem
     * @param object               $product
     *
     * @return array<string, mixed>
     */
    public function storeCartItemInOrder(array $cartItem, object $product): array
    {
        $taxContext = ($this->checkoutTaxContextResolver)();
        $extendedInfo = is_array($cartItem['extendedInfo'] ?? null) ? $cartItem['extendedInfo'] : [];
        $itemTaxValues = $this->snapshotDeriver->deriveItemTaxValues(
            (int) ($cartItem['taxClass'] ?? 0),
            $cartItem['taxPercentage'] ?? null,
            $taxContext
        );

        foreach ($itemTaxValues as $extendedInfoKey => $value) {
            if ($value !== null) {
                $extendedInfo[$extendedInfoKey] = $value;
            } else {
                unset($extendedInfo[$extendedInfoKey]);
            }
        }

        $extendedInfo[EInvoicingSnapshotFields::ITEM_UNIT_CODE] = $this->snapshotDeriver
            ->deriveProductUnitCode($this->resolveProductId($product))
            ->unitCode;
        $cartItem['extendedInfo'] = $extendedInfo;

        return $cartItem;
    }

    private function clearCachedOrder(int $orderId, mixed $orderIdentificationHash): void
    {
        unset($GLOBALS['merconis_globals']['order'][$orderId]);

        if (is_scalar($orderIdentificationHash) && $orderIdentificationHash !== '') {
            unset($GLOBALS['merconis_globals']['order'][(string) $orderIdentificationHash]);
        }
    }

    private function resolveProductId(object $product): int
    {
        if (property_exists($product, 'ls_ID') && is_numeric($product->ls_ID)) {
            return (int) $product->ls_ID;
        }

        if (isset($product->_id) && is_numeric($product->_id)) {
            return (int) $product->_id;
        }

        return 0;
    }
}
