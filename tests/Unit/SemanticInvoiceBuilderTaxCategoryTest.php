<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';

use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Prüfung der Steuerkategorie aus dem Snapshot vor der XML-Erzeugung je
 * Position (BT-151) und Zuschlag (BT-102) (Spec 27, Abschnitte 3.3, 7.2 und
 * 13; Impl 0041).
 */
final class SemanticInvoiceBuilderTaxCategoryTest extends TestCase
{
    private const ZERO_RATE_FIXTURE = 'S4-EINV-004';
    private const STANDARD_RATE_FIXTURE = 'S1-EINV-001';
    private const BUYER_VAT_ID = 'ATU12345678';

    /**
     * @param list<array{0: EInvoicingErrorCode, 1: array<string, string>}> $expectedFailureReasons
     */
    #[DataProvider('lineItemCategoryProvider')]
    public function testLineItemCategoryIsCheckedAgainstCodeListSupportAndRate(
        string $fixtureId,
        string $taxCategory,
        array $expectedFailureReasons,
    ): void {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);
        $firstItemKey = array_key_first($fixtureInput[0]['items']);
        $fixtureInput[0]['items'][$firstItemKey]['extendedInfo'][EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE] = $taxCategory;
        $fixtureInput[0]['customerData']['personalData']['VATID'] = self::BUYER_VAT_ID;

        self::assertSame($expectedFailureReasons, $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput)));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: list<array{0: EInvoicingErrorCode, 1: array<string, string>}>}>
     */
    public static function lineItemCategoryProvider(): iterable
    {
        $zeroRateArticle = 'S4-EINV-004-produkt-1';
        $standardRateArticle = 'S1-EINV-001-produkt-1';

        yield 'E is in the code list but not supported' => [self::ZERO_RATE_FIXTURE, 'E', [
            [EInvoicingErrorCode::UNSUPPORTED_BT_151, ['articleNumber' => $zeroRateArticle, 'taxCategory' => 'E']],
        ]];
        yield 'O is in the code list but not supported' => [self::ZERO_RATE_FIXTURE, 'O', [
            [EInvoicingErrorCode::UNSUPPORTED_BT_151, ['articleNumber' => $zeroRateArticle, 'taxCategory' => 'O']],
        ]];
        yield 'E with rate > 0 receives only one code' => [self::STANDARD_RATE_FIXTURE, 'E', [
            [EInvoicingErrorCode::UNSUPPORTED_BT_151, ['articleNumber' => $standardRateArticle, 'taxCategory' => 'E']],
        ]];
        yield 'value outside the code list' => [self::ZERO_RATE_FIXTURE, 'XY', [
            [EInvoicingErrorCode::INVALID_BT_151, ['articleNumber' => $zeroRateArticle, 'taxCategory' => 'XY']],
        ]];
        yield 'B is no longer in the code list' => [self::ZERO_RATE_FIXTURE, 'B', [
            [EInvoicingErrorCode::INVALID_BT_151, ['articleNumber' => $zeroRateArticle, 'taxCategory' => 'B']],
        ]];
        yield 'S with rate 0' => [self::ZERO_RATE_FIXTURE, 'S', [
            [EInvoicingErrorCode::TAX_CATEGORY_RATE_MISMATCH, ['position' => $zeroRateArticle, 'taxCategory' => 'S', 'taxRate' => '0.00']],
        ]];

        foreach (['K', 'G', 'Z', 'AE'] as $zeroRateCategory) {
            yield $zeroRateCategory . ' with rate > 0' => [self::STANDARD_RATE_FIXTURE, $zeroRateCategory, [
                [EInvoicingErrorCode::TAX_CATEGORY_RATE_MISMATCH, ['position' => $standardRateArticle, 'taxCategory' => $zeroRateCategory, 'taxRate' => '19.00']],
            ]];
        }
    }

    /**
     * @param list<array{0: EInvoicingErrorCode, 1: array<string, string>}> $expectedFailureReasons
     */
    #[DataProvider('documentChargeCategoryProvider')]
    public function testDocumentChargeCategoryIsCheckedAgainstCodeListSupportAndRate(
        string $chargePrefix,
        string $chargeReason,
        string $taxCategory,
        string $taxRate,
        array $expectedFailureReasons,
    ): void {
        $fixtureInput = $this->withDocumentCharge(
            EInvoicingFixtureLoader::loadFixtureInput(self::ZERO_RATE_FIXTURE),
            $chargePrefix,
            $taxCategory,
            $taxRate
        );
        $fixtureInput[0]['customerData']['personalData']['VATID'] = self::BUYER_VAT_ID;

        $expectedFailureReasons = array_map(
            static function (array $expectedFailureReason) use ($chargeReason): array {
                $parameters = $expectedFailureReason[1];

                if (array_key_exists('chargeReason', $parameters)) {
                    $parameters['chargeReason'] = $chargeReason;
                }

                if (array_key_exists('position', $parameters)) {
                    $parameters['position'] = $chargeReason;
                }

                return [$expectedFailureReason[0], $parameters];
            },
            $expectedFailureReasons
        );

        self::assertSame($expectedFailureReasons, $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput)));
    }

    /**
     * Platzhalter `chargeReason` und `position` setzt der Test je Zuschlag.
     *
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: string, 4: list<array{0: EInvoicingErrorCode, 1: array<string, string>}>}>
     */
    public static function documentChargeCategoryProvider(): iterable
    {
        $charges = ['shipping' => ['shippingMethod', 'Versandkosten'], 'payment' => ['paymentMethod', 'Zahlungsgebühr']];

        foreach ($charges as $chargeName => [$chargePrefix, $chargeReason]) {
            yield $chargeName . ': E is not supported' => [$chargePrefix, $chargeReason, 'E', '0', [
                [EInvoicingErrorCode::UNSUPPORTED_BT_102, ['chargeReason' => '', 'taxCategory' => 'E']],
            ]];
            yield $chargeName . ': value outside the code list' => [$chargePrefix, $chargeReason, 'XY', '0', [
                [EInvoicingErrorCode::INVALID_BT_102, ['chargeReason' => '', 'taxCategory' => 'XY']],
            ]];
            yield $chargeName . ': S with rate 0' => [$chargePrefix, $chargeReason, 'S', '0', [
                [EInvoicingErrorCode::TAX_CATEGORY_RATE_MISMATCH, ['position' => '', 'taxCategory' => 'S', 'taxRate' => '0.00']],
            ]];
            yield $chargeName . ': Z with rate > 0' => [$chargePrefix, $chargeReason, 'Z', '19', [
                [EInvoicingErrorCode::TAX_CATEGORY_RATE_MISMATCH, ['position' => '', 'taxCategory' => 'Z', 'taxRate' => '19.00']],
            ]];
            yield $chargeName . ': AE with rate > 0' => [$chargePrefix, $chargeReason, 'AE', '7', [
                [EInvoicingErrorCode::TAX_CATEGORY_RATE_MISMATCH, ['position' => '', 'taxCategory' => 'AE', 'taxRate' => '7.00']],
            ]];
        }
    }

    public function testLineItemWithoutArticleNumberIsNamedByItsLineKey(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput(self::ZERO_RATE_FIXTURE);
        $firstItemKey = array_key_first($fixtureInput[0]['items']);
        $fixtureInput[0]['items'][$firstItemKey]['extendedInfo'][EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE] = 'E';
        $fixtureInput[0]['items'][$firstItemKey]['artNr'] = '';

        self::assertSame(
            [[EInvoicingErrorCode::UNSUPPORTED_BT_151, ['articleNumber' => (string) $firstItemKey, 'taxCategory' => 'E']]],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    public function testReverseChargeLineItemWithoutBuyerVatIdIsRejected(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput(self::ZERO_RATE_FIXTURE);
        $firstItemKey = array_key_first($fixtureInput[0]['items']);
        $fixtureInput[0]['items'][$firstItemKey]['extendedInfo'][EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE] = 'AE';
        $fixtureInput[0]['customerData']['personalData']['VATID'] = '';

        self::assertSame(
            [[EInvoicingErrorCode::MISSING_BT_48, []]],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    #[DataProvider('chargePrefixProvider')]
    public function testReverseChargeDocumentChargeWithoutBuyerVatIdIsRejected(string $chargePrefix): void
    {
        $fixtureInput = $this->withDocumentCharge(
            EInvoicingFixtureLoader::loadFixtureInput(self::ZERO_RATE_FIXTURE),
            $chargePrefix,
            'AE',
            '0'
        );
        unset($fixtureInput[0]['customerData']['personalData']['VATID']);

        self::assertSame(
            [[EInvoicingErrorCode::MISSING_BT_48, []]],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    public function testReverseChargeInLineItemAndChargesIsReportedOnce(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput(self::ZERO_RATE_FIXTURE);
        $firstItemKey = array_key_first($fixtureInput[0]['items']);
        $fixtureInput[0]['items'][$firstItemKey]['extendedInfo'][EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE] = 'AE';
        $fixtureInput = $this->withDocumentCharge($fixtureInput, 'shippingMethod', 'AE', '0');
        $fixtureInput = $this->withDocumentCharge($fixtureInput, 'paymentMethod', 'AE', '0');

        self::assertSame(
            [[EInvoicingErrorCode::MISSING_BT_48, []]],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    public function testReverseChargeWithBuyerVatIdIsValidForLineItemAndCharges(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput(self::ZERO_RATE_FIXTURE);
        $firstItemKey = array_key_first($fixtureInput[0]['items']);
        $fixtureInput[0]['items'][$firstItemKey]['extendedInfo'][EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE] = 'AE';
        $fixtureInput[0]['customerData']['personalData']['VATID'] = self::BUYER_VAT_ID;
        $fixtureInput = $this->withDocumentCharge($fixtureInput, 'shippingMethod', 'AE', '0');
        $fixtureInput = $this->withDocumentCharge($fixtureInput, 'paymentMethod', 'AE', '0');

        $invoice = $this->build($fixtureInput);

        self::assertSame(self::BUYER_VAT_ID, $invoice->buyer['vatId']);
        self::assertSame(['AE'], array_values(array_unique(array_column($invoice->lineItems, 'taxCategoryCode'))));
        self::assertSame(['AE', 'AE'], array_column($invoice->documentCharges, 'taxCategoryCode'));
        self::assertSame(['AE'], array_column($invoice->taxSummaries, 'taxCategoryCode'));
    }

    /**
     * Gültige Kombinationen der unterstützten Kategorien mit dem Satz
     * erzeugen keinen Fehlergrund.
     */
    #[DataProvider('validCategoryProvider')]
    public function testSupportedCategoryWithMatchingRateIsValid(string $fixtureId, string $taxCategory): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);
        $firstItemKey = array_key_first($fixtureInput[0]['items']);
        $fixtureInput[0]['items'][$firstItemKey]['extendedInfo'][EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE] = $taxCategory;

        self::assertSame($taxCategory, $this->build($fixtureInput)->lineItems[0]['taxCategoryCode']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validCategoryProvider(): iterable
    {
        yield 'S with rate > 0' => [self::STANDARD_RATE_FIXTURE, 'S'];

        foreach (['K', 'G', 'Z'] as $zeroRateCategory) {
            yield $zeroRateCategory . ' with rate 0' => [self::ZERO_RATE_FIXTURE, $zeroRateCategory];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function chargePrefixProvider(): iterable
    {
        yield 'shipping' => ['shippingMethod'];
        yield 'payment' => ['paymentMethod'];
    }

    /**
     * Zuschlag von 5,00 mit eigener Steuerklasse; der Rechnungsbetrag der
     * Bestellung enthält Zuschlag und Steuer.
     *
     * @param array<int, mixed> $fixtureInput
     *
     * @return array<int, mixed>
     */
    private function withDocumentCharge(array $fixtureInput, string $chargePrefix, string $taxCategory, string $taxRate): array
    {
        $taxClassId = $chargePrefix === 'shippingMethod' ? '91' : '92';
        $taxAmount = round(5 * (float) $taxRate / 100, 2);

        $fixtureInput[0][$chargePrefix . '_amount'] = '5.0000';
        $fixtureInput[0][$chargePrefix . '_amountTaxedWith'] = [
            $taxClassId => ['taxRate' => $taxRate, 'amountTaxedHerewith' => 5],
        ];
        $fixtureInput[0][$chargePrefix . '_einvoicingTaxCategory'] = $taxCategory;
        $fixtureInput[0]['tax'][$taxClassId] = ['taxRate' => $taxRate, 'taxAmount' => $taxAmount];
        $fixtureInput[0]['invoicedAmount'] = number_format((float) $fixtureInput[0]['invoicedAmount'] + 5 + $taxAmount, 4, '.', '');

        return $fixtureInput;
    }

    /**
     * @param array<int, mixed> $fixtureInput
     */
    private function build(array $fixtureInput): SemanticInvoice
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = $fixtureInput;

        return (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-1201',
            new DateTimeImmutable('2026-12-11'),
            $fieldMapping
        );
    }

    /**
     * @param array<int, mixed> $fixtureInput
     *
     * @return list<EInvoicingFailureReason>
     */
    private function buildExpectingFailureReasons(array $fixtureInput): array
    {
        try {
            $this->build($fixtureInput);
        } catch (InvoiceValidationException $validationException) {
            return $validationException->failureReasons;
        }

        self::fail('Expected an InvoiceValidationException.');
    }

    /**
     * @param list<EInvoicingFailureReason> $failureReasons
     *
     * @return list<array{0: EInvoicingErrorCode, 1: array<string, string>}>
     */
    private function describeFailureReasons(array $failureReasons): array
    {
        return array_map(
            static fn (EInvoicingFailureReason $failureReason): array => [$failureReason->code, $failureReason->parameters],
            $failureReasons
        );
    }
}
