<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';

use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingTaxResolver;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EInvoicingTaxResolverTest extends TestCase
{
    /**
     * @dataProvider taxContextProvider
     */
    public function testResolvesTaxContextAndCategoryFromFixture(
        string $fixtureId,
        string $expectedTaxCountry,
        string $expectedVatExemptionStatus,
        ?string $expectedTaxCategory,
    ): void {
        [$orderData, $shopSettings, , , $taxRates] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);
        $firstItemKey = array_key_first($orderData['items']);
        $firstItem = $orderData['items'][$firstItemKey];
        $taxClassId = (string) $firstItem['taxClass'];
        $configuredCategory = $taxRates[$taxClassId][EInvoicingSnapshotFields::TAX_CONFIGURATION_CATEGORY_FIELD] ?? null;
        $taxRate = is_numeric($firstItem['taxPercentage'] ?? null) ? (float) $firstItem['taxPercentage'] : null;

        $taxContext = EInvoicingTaxResolver::resolveSnapshotTaxContextFromOrder($orderData, $shopSettings);

        self::assertSame($expectedTaxCountry, $taxContext['taxCountry']);
        self::assertSame($expectedVatExemptionStatus, $taxContext['vatExemptionStatus']);
        self::assertSame(
            $expectedTaxCategory,
            EInvoicingTaxResolver::resolveTaxCategory(
                is_scalar($configuredCategory) ? (string) $configuredCategory : null,
                $taxRate,
                $taxContext
            )
        );
    }

    /**
     * @return iterable<string, array{string, string, string, ?string}>
     */
    public static function taxContextProvider(): iterable
    {
        yield 'regel-1-standard-rate' => [
            'S1-EINV-001',
            'DE',
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_NOT_EXEMPT_EU,
            'S',
        ];
        yield 'regel-1-eu-lieferung-ins-inland' => [
            'S4-EINV-002',
            'DE',
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_NOT_EXEMPT_EU,
            'S',
        ];
        yield 'regel-2-k' => [
            'S4-EINV-001',
            'FR',
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_EXEMPT_EU,
            'K',
        ];
        yield 'regel-3-g-mit-befreiung-drittland' => [
            'S4-EINV-006',
            'CH',
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_EXEMPT_NON_EU,
            'G',
        ];
        yield 'regel-4-g-ohne-befreiung-drittland' => [
            'S4-EINV-003',
            'CH',
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_NOT_EXEMPT_NON_EU,
            'G',
        ];
        yield 'regel-5-explizites-z' => [
            'S4-EINV-004',
            'DE',
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_NOT_EXEMPT_EU,
            'Z',
        ];
        yield 'regel-6-fehlerfall' => [
            'S4-EINV-005',
            'DE',
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_NOT_EXEMPT_EU,
            null,
        ];
    }

    /**
     * Regel 5 übernimmt nur Z und AE; ein gespeichertes E gelangt unverändert
     * in den Snapshot; jeder andere Wert führt wie `auto` zu Regel 6
     * (Spec 27, Abschnitt 7.2; Impl 0041).
     */
    #[DataProvider('configuredCategoryAtRuleFiveProvider')]
    public function testRuleFiveTakesOnlyZeroRatedAndReverseChargeAndPassesStoredExemptThrough(
        ?string $configuredCategory,
        ?string $expectedTaxCategory,
    ): void {
        self::assertSame(
            $expectedTaxCategory,
            EInvoicingTaxResolver::resolveTaxCategory($configuredCategory, 0.0, self::domesticTaxContext())
        );
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function configuredCategoryAtRuleFiveProvider(): iterable
    {
        yield 'Z' => ['Z', 'Z'];
        yield 'AE' => ['AE', 'AE'];
        yield 'lowercase ae' => [' ae ', 'AE'];
        yield 'stored E' => ['E', 'E'];
        yield 'auto' => ['auto', null];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
        yield 'stored S' => ['S', null];
        yield 'stored K' => ['K', null];
        yield 'stored G' => ['G', null];
        yield 'outside the code list' => ['XY', null];
        yield 'outside scope O' => ['O', null];
    }

    /**
     * Regeln 1 bis 4 greifen vor der Auswahl an der Steuerklasse.
     *
     * @param array{taxCountry: string, isVatExempt: bool, isEuCountry: bool, vatExemptionStatus: string} $taxContext
     */
    #[DataProvider('rulesOneToFourProvider')]
    public function testRulesOneToFourPrecedeTheConfiguredCategory(
        string $configuredCategory,
        float $taxRate,
        array $taxContext,
        string $expectedTaxCategory,
    ): void {
        self::assertSame(
            $expectedTaxCategory,
            EInvoicingTaxResolver::resolveTaxCategory($configuredCategory, $taxRate, $taxContext)
        );
    }

    /**
     * @return iterable<string, array{string, float, array{taxCountry: string, isVatExempt: bool, isEuCountry: bool, vatExemptionStatus: string}, string}>
     */
    public static function rulesOneToFourProvider(): iterable
    {
        $exemptEu = ['taxCountry' => 'FR', 'isVatExempt' => true, 'isEuCountry' => true, 'vatExemptionStatus' => EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_EXEMPT_EU];
        $exemptNonEu = ['taxCountry' => 'CH', 'isVatExempt' => true, 'isEuCountry' => false, 'vatExemptionStatus' => EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_EXEMPT_NON_EU];
        $notExemptNonEu = ['taxCountry' => 'CH', 'isVatExempt' => false, 'isEuCountry' => false, 'vatExemptionStatus' => EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_NOT_EXEMPT_NON_EU];

        foreach (['auto', 'Z', 'AE', 'E'] as $configuredCategory) {
            yield 'rule 1 with ' . $configuredCategory => [$configuredCategory, 19.0, self::domesticTaxContext(), 'S'];
            yield 'rule 2 with ' . $configuredCategory => [$configuredCategory, 0.0, $exemptEu, 'K'];
            yield 'rule 3 with ' . $configuredCategory => [$configuredCategory, 0.0, $exemptNonEu, 'G'];
            yield 'rule 4 with ' . $configuredCategory => [$configuredCategory, 0.0, $notExemptNonEu, 'G'];
        }
    }

    /**
     * @return array{taxCountry: string, isVatExempt: bool, isEuCountry: bool, vatExemptionStatus: string}
     */
    private static function domesticTaxContext(): array
    {
        return [
            'taxCountry' => 'DE',
            'isVatExempt' => false,
            'isEuCountry' => true,
            'vatExemptionStatus' => EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_NOT_EXEMPT_EU,
        ];
    }

    public function testFallsBackToDefaultEuCountriesWhenConfigurationIsEmpty(): void
    {
        [$orderData, $shopSettings] = EInvoicingFixtureLoader::loadFixtureInput('S4-EINV-001');
        $shopSettings['ls_shop_euCountrycodes'] = '';

        $taxContext = EInvoicingTaxResolver::resolveSnapshotTaxContextFromOrder($orderData, $shopSettings);

        self::assertSame('FR', $taxContext['taxCountry']);
        self::assertTrue($taxContext['isEuCountry']);
        self::assertSame(
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_EXEMPT_EU,
            $taxContext['vatExemptionStatus']
        );
    }

    public function testUsesConfiguredEuCountriesListForTaxClassification(): void
    {
        [$orderData, $shopSettings] = EInvoicingFixtureLoader::loadFixtureInput('S4-EINV-001');
        $shopSettings['ls_shop_euCountrycodes'] = 'de,be';

        $taxContext = EInvoicingTaxResolver::resolveSnapshotTaxContextFromOrder($orderData, $shopSettings);

        self::assertSame('FR', $taxContext['taxCountry']);
        self::assertFalse($taxContext['isEuCountry']);
        self::assertSame(
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_EXEMPT_NON_EU,
            $taxContext['vatExemptionStatus']
        );
    }
}
