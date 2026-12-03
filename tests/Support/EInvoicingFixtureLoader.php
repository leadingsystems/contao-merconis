<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Support;

use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingShopSettingsCallbacks;
use LeadingSystems\MerconisBundle\EInvoicing\Model\EInvoicingFieldMapping;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFieldMappingResolver;

final class EInvoicingFixtureLoader
{
    private const DDEV_PCF_REPOSITORY_PATH = '/var/www/project-control-contao-merconis';
    private const FIXTURE_DIRECTORY = 'meta/reference/e-rechnung/fixtures';
    private const FIELD_MAPPING_CONFIGURATION_KEY = 'einvoicingFieldMapping';

    /**
     * Element 0 ist der Order-Snapshot unverändert, wie ihn der Checkout
     * geschrieben hat; die Snapshot-Felder werden nicht neu abgeleitet.
     * Element 5 ist das wirksame Feldmapping aus `einvoicingFieldMapping` der
     * `konfiguration.json`; ohne Eintrag das Standardmapping. Einträge unter
     * `tl_member_group` werden nicht gelesen, weil die Erzeugung die
     * Mitgliedergruppe nicht verwendet.
     *
     * @return array{
     *   0: array<string, mixed>,
     *   1: array<string, mixed>,
     *   2: array<string, mixed>,
     *   3: array<string, mixed>,
     *   4: array<int|string, array<string, mixed>>,
     *   5: EInvoicingFieldMapping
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

        $shopSettings = self::withStoredListValues(
            is_array($configuration['tl_lsShopSettings'] ?? null) ? $configuration['tl_lsShopSettings'] : []
        );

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

        $fieldMapping = array_key_exists(self::FIELD_MAPPING_CONFIGURATION_KEY, $configuration)
            ? EInvoicingFieldMappingResolver::fromMappingContent($configuration[self::FIELD_MAPPING_CONFIGURATION_KEY])
            : EInvoicingFieldMapping::standard();

        return [$orderSnapshot, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping];
    }

    public static function loadReferenceXml(string $fixtureId): string
    {
        $fixtureBasePath = self::fixtureBasePath($fixtureId);

        return (string) file_get_contents($fixtureBasePath . '/reference-cii.xml');
    }

    private static function fixtureBasePath(string $fixtureId): string
    {
        return self::pcfRepositoryPath() . '/' . self::FIXTURE_DIRECTORY . '/' . $fixtureId;
    }

    private static function pcfRepositoryPath(): string
    {
        $configuredPath = getenv('EINVOICING_PCF_REPOSITORY_PATH');

        if (is_string($configuredPath) && $configuredPath !== '' && is_dir($configuredPath)) {
            return rtrim($configuredPath, '/');
        }

        if (is_dir(self::DDEV_PCF_REPOSITORY_PATH)) {
            return self::DDEV_PCF_REPOSITORY_PATH;
        }

        $localRepositoryPath = dirname(__DIR__, 6) . '/project-control-contao-merconis';

        if (is_dir($localRepositoryPath)) {
            return $localRepositoryPath;
        }

        throw new \RuntimeException('PCF-Repository mit Fixtures konnte nicht aufgelöst werden.');
    }

    /**
     * `konfiguration.json` führt die Kontenliste und die Statuswerte "bezahlt"
     * als JSON-Listen. Die Erzeugung erhält sie in der Form, in der Contao sie
     * in `localconfig.php` speichert: die Kontenliste als JSON-Text (leere
     * Liste als leerer Text, wie der `save_callback` sie speichert), die
     * Statuswerte serialisiert wie jede Mehrfachauswahl in `DC_File`.
     *
     * @param array<string, mixed> $shopSettings
     *
     * @return array<string, mixed>
     */
    private static function withStoredListValues(array $shopSettings): array
    {
        $sellerAccounts = $shopSettings[EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] ?? null;

        if (is_array($sellerAccounts)) {
            $shopSettings[EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] = $sellerAccounts === []
                ? ''
                : json_encode($sellerAccounts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        $paidStatusValues = $shopSettings[EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD] ?? null;

        if (is_array($paidStatusValues)) {
            $shopSettings[EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD] = serialize($paidStatusValues);
        }

        return $shopSettings;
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
}
