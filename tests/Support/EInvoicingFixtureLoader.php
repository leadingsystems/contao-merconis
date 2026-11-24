<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Support;

use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingTaxResolver;
use PHPUnit\Framework\TestCase;

final class EInvoicingFixtureLoader
{
    private const PCF_REPOSITORY_PATH_VARIABLE = 'EINVOICING_PCF_REPOSITORY_PATH';
    private const FIXTURE_DIRECTORY = 'meta/reference/e-rechnung/fixtures';

    /**
     * @return array{
     *   0: array<string, mixed>,
     *   1: array<string, mixed>,
     *   2: array<string, mixed>,
     *   3: array<string, mixed>,
     *   4: array<int|string, array<string, mixed>>,
     *   5: array<string, mixed>
     * }
     */
    public static function loadFixtureInput(string $fixtureId): array
    {
        $fixtureBasePath = self::fixtureBasePath($fixtureId);

        /** @var array<string, mixed> $configuration */
        $configuration = json_decode(
            (string) file_get_contents($fixtureBasePath . '/konfiguration.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        /** @var array<string, mixed> $orderSnapshot */
        $orderSnapshot = json_decode(
            (string) file_get_contents($fixtureBasePath . '/order-snapshot.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $shopSettings = is_array($configuration['tl_lsShopSettings'] ?? null)
            ? $configuration['tl_lsShopSettings']
            : [];

        $paymentMethods = is_array($configuration['tl_ls_shop_payment_methods'] ?? null)
            ? $configuration['tl_ls_shop_payment_methods']
            : [];
        $paymentMethod = self::firstRecord($paymentMethods);

        $shippingMethods = is_array($configuration['tl_ls_shop_shipping_methods'] ?? null)
            ? $configuration['tl_ls_shop_shipping_methods']
            : [];
        $shippingMethod = self::firstRecord($shippingMethods);

        $taxRates = is_array($configuration['tl_ls_shop_steuersaetze'] ?? null)
            ? $configuration['tl_ls_shop_steuersaetze']
            : [];

        $memberGroups = is_array($configuration['tl_member_group'] ?? null)
            ? $configuration['tl_member_group']
            : [];
        $memberGroup = self::firstRecord($memberGroups);
        $orderSnapshot = self::enrichOrderSnapshot(
            $orderSnapshot,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates
        );

        return [$orderSnapshot, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $memberGroup];
    }

    public static function loadReferenceXml(string $fixtureId): string
    {
        $fixtureBasePath = self::fixtureBasePath($fixtureId);

        return (string) file_get_contents($fixtureBasePath . '/reference-cii.xml');
    }

    private static function fixtureBasePath(string $fixtureId): string
    {
        return self::fixtureDirectoryPath() . '/' . $fixtureId;
    }

    /**
     * Überspringt den aufrufenden Test, wenn die Fixtures nicht erreichbar sind.
     */
    private static function fixtureDirectoryPath(): string
    {
        $configuredPath = getenv(self::PCF_REPOSITORY_PATH_VARIABLE);

        if (!is_string($configuredPath) || trim($configuredPath) === '') {
            TestCase::markTestSkipped(sprintf(
                'E-invoicing fixtures unavailable: environment variable %s is not set (expected fixture directory: $%s/%s).',
                self::PCF_REPOSITORY_PATH_VARIABLE,
                self::PCF_REPOSITORY_PATH_VARIABLE,
                self::FIXTURE_DIRECTORY
            ));
        }

        $fixtureDirectoryPath = rtrim($configuredPath, '/') . '/' . self::FIXTURE_DIRECTORY;

        if (!is_dir($fixtureDirectoryPath) || !is_readable($fixtureDirectoryPath)) {
            TestCase::markTestSkipped(sprintf(
                'E-invoicing fixtures unavailable: fixture directory %s (from environment variable %s) is not readable.',
                $fixtureDirectoryPath,
                self::PCF_REPOSITORY_PATH_VARIABLE
            ));
        }

        return $fixtureDirectoryPath;
    }

    /**
     * @param array<int|string, mixed> $records
     *
     * @return array<string, mixed>
     */
    private static function firstRecord(array $records): array
    {
        $firstRecord = reset($records);

        return is_array($firstRecord) ? $firstRecord : [];
    }

    /**
     * @param array<string, mixed> $orderSnapshot
     * @param array<string, mixed> $shopSettings
     * @param array<string, mixed> $paymentMethod
     * @param array<string, mixed> $shippingMethod
     * @param array<int|string, array<string, mixed>> $taxRates
     *
     * @return array<string, mixed>
     */
    private static function enrichOrderSnapshot(
        array $orderSnapshot,
        array $shopSettings,
        array $paymentMethod,
        array $shippingMethod,
        array $taxRates,
    ): array {
        $taxContext = EInvoicingTaxResolver::resolveSnapshotTaxContextFromOrder($orderSnapshot, $shopSettings);
        $orderSnapshot[EInvoicingSnapshotFields::ORDER_TAX_COUNTRY_ORDER_KEY] = $taxContext['taxCountry'];
        $orderSnapshot[EInvoicingSnapshotFields::ORDER_VAT_EXEMPTION_STATUS_ORDER_KEY] = $taxContext['vatExemptionStatus'];

        if (!is_array($orderSnapshot['items'] ?? null)) {
            return $orderSnapshot;
        }

        foreach ($orderSnapshot['items'] as $itemKey => $item) {
            if (!is_array($item)) {
                continue;
            }

            $taxClassId = (string) ($item['taxClass'] ?? '');
            $taxConfiguration = isset($taxRates[$taxClassId]) && is_array($taxRates[$taxClassId])
                ? $taxRates[$taxClassId]
                : [];
            $taxCategory = EInvoicingTaxResolver::resolveTaxCategory(
                is_scalar($taxConfiguration[EInvoicingSnapshotFields::TAX_CONFIGURATION_CATEGORY_FIELD] ?? null)
                    ? (string) $taxConfiguration[EInvoicingSnapshotFields::TAX_CONFIGURATION_CATEGORY_FIELD]
                    : null,
                is_numeric($item['taxPercentage'] ?? null) ? (float) $item['taxPercentage'] : null,
                $taxContext
            );

            if (!is_array($item['extendedInfo'] ?? null)) {
                $item['extendedInfo'] = [];
            }

            if ($taxCategory !== null) {
                $item['extendedInfo'][EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE] = $taxCategory;
            }

            $orderSnapshot['items'][$itemKey] = $item;
        }

        return $orderSnapshot;
    }

}
