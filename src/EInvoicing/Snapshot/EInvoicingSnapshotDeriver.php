<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Snapshot;

use Contao\StringUtil;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingCodeLists;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingTaxResolver;

/**
 * Ableitung der E-Rechnungs-Snapshot-Werte (`spec/product/08-e-invoicing.md`,
 * Abschnitt "Datenquellen"). Bestellabschluss und Snapshot-Nachtrag verwenden
 * dieselben Methoden; sie unterscheiden sich nur in den Eingaben.
 */
final class EInvoicingSnapshotDeriver
{
    public const PRODUCT_FIELD_ORIGIN = 'product field (prefill)';

    public const PRODUCT_DEFAULT_ORIGIN = 'default H87 (product field empty or product not found)';

    private readonly EInvoicingSnapshotRecordLoader $recordLoader;

    public function __construct(?EInvoicingSnapshotRecordLoader $recordLoader = null)
    {
        $this->recordLoader = $recordLoader ?? new ContaoDatabaseSnapshotRecordLoader();
    }

    /**
     * @param array<string, mixed> $order        Gespeicherte Bestellung in der Form von `ls_shop_generalHelper::getOrder()`
     * @param array<string, mixed> $shopSettings Shop-Einstellungen (`$GLOBALS['TL_CONFIG']`)
     *
     * @return array{
     *   taxCountry: string,
     *   isVatExempt: bool,
     *   isEuCountry: bool,
     *   vatExemptionStatus: string
     * }
     */
    public function resolveOrderTaxContext(array $order, array $shopSettings): array
    {
        return EInvoicingTaxResolver::resolveSnapshotTaxContextFromOrder(
            $order,
            [
                'ls_shop_country' => $shopSettings['ls_shop_country'] ?? null,
                'ls_shop_ownVATID' => $shopSettings['ls_shop_ownVATID'] ?? null,
                'ls_shop_euCountrycodes' => $shopSettings['ls_shop_euCountrycodes'] ?? null,
            ]
        );
    }

    /**
     * Bestellwerte des Snapshots. Die SEPA-Werte entstehen nur bei Code 59.
     *
     * @param array<string, mixed> $order
     * @param array{
     *   taxCountry: string,
     *   isVatExempt: bool,
     *   isEuCountry: bool,
     *   vatExemptionStatus: string
     * } $taxContext
     * @param array<string, mixed> $shopSettings
     *
     * @return array<string, string|null> Spalte von `tl_ls_shop_orders` => Wert; `null`, wenn nicht bestimmbar
     */
    public function deriveOrderValues(array $order, int $paymentMethodId, int $memberId, array $taxContext, array $shopSettings): array
    {
        $paymentMethod = $this->recordLoader->loadRecordById('tl_ls_shop_payment_methods', $paymentMethodId);
        $meansCode = EInvoicingCodeLists::normalizeCode(
            $paymentMethod[EInvoicingSnapshotFields::PAYMENT_METHOD_MEANS_CODE_FIELD] ?? null
        );
        $memberRecord = $memberId > 0 ? $this->recordLoader->loadRecordById('tl_member', $memberId) : [];

        $orderValues = [
            EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_COLUMN => $meansCode,
            EInvoicingSnapshotFields::ORDER_TAX_COUNTRY_COLUMN => $taxContext['taxCountry'],
            EInvoicingSnapshotFields::ORDER_VAT_EXEMPTION_STATUS_COLUMN => $taxContext['vatExemptionStatus'],
            EInvoicingSnapshotFields::ORDER_SHIPPING_TAX_CATEGORY_COLUMN => $this->resolveChargeTaxCategory(
                $order['shippingMethod_amountTaxedWith'] ?? null,
                $taxContext
            ),
            EInvoicingSnapshotFields::ORDER_PAYMENT_TAX_CATEGORY_COLUMN => $this->resolveChargeTaxCategory(
                $order['paymentMethod_amountTaxedWith'] ?? null,
                $taxContext
            ),
        ];

        if ($meansCode === EInvoicingCodeLists::SEPA_DIRECT_DEBIT_CODE) {
            $orderValues[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_COLUMN] = $this->optionalString(
                $memberRecord[EInvoicingSnapshotFields::MEMBER_MANDATE_REFERENCE_FIELD] ?? null
            );
            $orderValues[EInvoicingSnapshotFields::ORDER_CREDITOR_ID_COLUMN] = $this->optionalString(
                $shopSettings[EInvoicingSnapshotFields::SHOP_SETTINGS_CREDITOR_ID_FIELD] ?? null
            );
            $orderValues[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_COLUMN] = $this->optionalString(
                $memberRecord[EInvoicingSnapshotFields::MEMBER_DEBTOR_IBAN_FIELD] ?? null
            );
        }

        return $orderValues;
    }

    /**
     * Steuerwerte einer Position aus Steuerklasse und Steuersatz.
     *
     * @param array{
     *   taxCountry: string,
     *   isVatExempt: bool,
     *   isEuCountry: bool,
     *   vatExemptionStatus: string
     * } $taxContext
     *
     * @return array<string, string|null> Schlüssel in `extendedInfo` => Wert; `null`, wenn nicht bestimmbar
     */
    public function deriveItemTaxValues(int $taxClassId, mixed $taxPercentage, array $taxContext): array
    {
        $taxConfiguration = $this->recordLoader->loadRecordById('tl_ls_shop_steuersaetze', $taxClassId);

        return [
            EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE => $this->resolveTaxCategoryCode(
                $taxConfiguration,
                $this->floatValue($taxPercentage),
                $taxContext
            ),
            EInvoicingSnapshotFields::ITEM_TAX_EXEMPTION_REASON => $this->optionalString(
                $taxConfiguration[EInvoicingSnapshotFields::ITEM_TAX_EXEMPTION_REASON] ?? null
            ),
            EInvoicingSnapshotFields::ITEM_TAX_EXEMPTION_REASON_CODE => $this->optionalString(
                $taxConfiguration[EInvoicingSnapshotFields::ITEM_TAX_EXEMPTION_REASON_CODE] ?? null
            ),
        ];
    }

    /**
     * Vorbelegung des Mengeneinheitencodes mit dem Produktfeld
     * (`spec/product/08-e-invoicing.md`, Abschnitt "Mengeneinheitencode", Schritt 1).
     */
    public function deriveProductUnitCode(int $productId): EInvoicingUnitCodeDerivation
    {
        $productRecord = $this->recordLoader->loadRecordById('tl_ls_shop_product', $productId);
        $productUnitCode = EInvoicingCodeLists::normalizeCode(
            $productRecord[EInvoicingSnapshotFields::PRODUCT_UNIT_CODE_FIELD] ?? null
        );

        if ($productUnitCode === null) {
            return new EInvoicingUnitCodeDerivation(EInvoicingCodeLists::DEFAULT_UNIT_CODE, self::PRODUCT_DEFAULT_ORIGIN);
        }

        return new EInvoicingUnitCodeDerivation($productUnitCode, self::PRODUCT_FIELD_ORIGIN);
    }

    /**
     * @param array<string, mixed> $taxConfiguration
     * @param array{
     *   taxCountry: string,
     *   isVatExempt: bool,
     *   isEuCountry: bool,
     *   vatExemptionStatus: string
     * } $taxContext
     */
    private function resolveTaxCategoryCode(array $taxConfiguration, ?float $taxRate, array $taxContext): ?string
    {
        return EInvoicingTaxResolver::resolveTaxCategory(
            $this->optionalString($taxConfiguration[EInvoicingSnapshotFields::TAX_CONFIGURATION_CATEGORY_FIELD] ?? null),
            $taxRate,
            $taxContext
        );
    }

    private function optionalString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $normalizedValue = trim((string) $value);

        return $normalizedValue === '' ? null : $normalizedValue;
    }

    private function floatValue(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (!is_string($value)) {
            return null;
        }

        $normalizedValue = trim(str_replace(',', '.', $value));

        return is_numeric($normalizedValue) ? (float) $normalizedValue : null;
    }

    /**
     * @param array<int|string, mixed>|mixed $taxedWithValue
     * @param array{
     *   taxCountry: string,
     *   isVatExempt: bool,
     *   isEuCountry: bool,
     *   vatExemptionStatus: string
     * } $taxContext
     */
    private function resolveChargeTaxCategory(mixed $taxedWithValue, array $taxContext): ?string
    {
        $taxedWith = $this->deserializeTaxedWith($taxedWithValue);
        $taxEntry = $this->firstTaxedAmountEntry($taxedWith);

        if ($taxEntry === null) {
            return null;
        }

        $taxRate = $this->floatValue($taxEntry['taxRate'] ?? null);
        $taxClassId = (int) ($taxEntry['_taxClassId'] ?? 0);
        $taxConfiguration = $this->recordLoader->loadRecordById('tl_ls_shop_steuersaetze', $taxClassId);

        return $this->resolveTaxCategoryCode($taxConfiguration, $taxRate, $taxContext);
    }

    /**
     * @param array<int|string, mixed> $taxedWith
     *
     * @return array<string, mixed>|null
     */
    private function firstTaxedAmountEntry(array $taxedWith): ?array
    {
        foreach ($taxedWith as $taxClassId => $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $entry['_taxClassId'] = (string) $taxClassId;

            return $entry;
        }

        return null;
    }

    /**
     * Der `afterCheckout`-Hook liefert die Steueraufschlüsselung noch
     * als serialisierten DB-Wert. Für echte Checkout-Läufe wird sie
     * hier auf dieselbe Array-Form normalisiert wie in den Fixtures.
     *
     * @return array<int|string, mixed>
     */
    private function deserializeTaxedWith(mixed $taxedWithValue): array
    {
        if (is_array($taxedWithValue)) {
            return $taxedWithValue;
        }

        if (!is_string($taxedWithValue) || trim($taxedWithValue) === '') {
            return [];
        }

        $deserializedValue = StringUtil::deserialize($taxedWithValue);

        return is_array($deserializedValue) ? $deserializedValue : [];
    }
}
