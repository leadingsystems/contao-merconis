<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingTestServices.php';

use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingShopSettingsCallbacks;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingTaxResolver;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingTestServices;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Modus, Beträge, Steuer und Summen aus der Bestellung sowie der Abgleich
 * mit der Bestellung (Spec 27, Abschnitte 3.7 und 9; Impl 0027, Impl 0031).
 */
final class SemanticInvoiceBuilderOrderAmountsTest extends TestCase
{
    use EInvoicingTestServices;

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: bool}>
     */
    public static function modeProvider(): iterable
    {
        yield 'output net, not exempt' => ['net', 'net', EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_NOT_EXEMPT_EU, false];
        yield 'output net, exempt' => ['net', 'net', EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_EXEMPT_EU, false];
        yield 'output gross, not exempt (EU)' => ['gross', 'gross', EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_NOT_EXEMPT_EU, true];
        yield 'output gross, not exempt (non-EU)' => ['gross', 'gross', EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_NOT_EXEMPT_NON_EU, true];
        yield 'output gross, exempt (EU)' => ['gross', 'gross', EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_EXEMPT_EU, false];
        yield 'output gross, exempt (non-EU)' => ['gross', 'gross', EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_EXEMPT_NON_EU, false];
        yield 'input gross, output net (case #19)' => ['gross', 'net', EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_NOT_EXEMPT_EU, false];
    }

    /**
     * @dataProvider modeProvider
     */
    #[DataProvider('modeProvider')]
    public function testModeDependsOnlyOnOutputPriceTypeAndExemptionStatusOfTheOrder(
        string $inputPriceType,
        string $userOutputPriceType,
        string $vatExemptionStatus,
        bool $expectedGrossMode,
    ): void {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $fixtureInput[0]['inputPriceType'] = $inputPriceType;
        $fixtureInput[0]['userOutputPriceType'] = $userOutputPriceType;
        $fixtureInput[0][EInvoicingSnapshotFields::ORDER_VAT_EXEMPTION_STATUS_ORDER_KEY] = $vatExemptionStatus;
        $fixtureInput[0]['invoicedAmount'] = $expectedGrossMode ? '10.0000' : '11.9000';
        $fixtureInput[0]['tax'] = ['2' => ['taxRate' => '19', 'taxAmount' => $expectedGrossMode ? 1.6 : 1.9]];
        $fixtureInput[1]['ls_shop_priceType'] = 'brutto';

        $invoice = $this->build($fixtureInput);

        self::assertSame($expectedGrossMode ? 8.4034 : 10.0, $invoice->lineItems[0]['unitNetAmount']);
        self::assertSame($expectedGrossMode ? 8.4 : 10.0, $invoice->lineItems[0]['lineNetAmount']);
    }

    public function testGrossModeDerivesNetAmountsFromTheGrossAmountsOfTheOrder(): void
    {
        $invoice = $this->build($this->grossOrderInput());

        self::assertSame(8.395, $invoice->lineItems[0]['unitNetAmount']);
        self::assertSame(25.18, $invoice->lineItems[0]['lineNetAmount']);
        self::assertSame(25.185, round($invoice->lineItems[0]['unitNetAmount'] * $invoice->lineItems[0]['quantity'], 4));
        self::assertSame(4.6636, $invoice->lineItems[1]['unitNetAmount']);
        self::assertSame(4.66, $invoice->lineItems[1]['lineNetAmount']);
        self::assertCount(1, $invoice->documentCharges);
        self::assertSame(5.51, $invoice->documentCharges[0]['amount']);
        self::assertArrayNotHasKey('unitGrossAmount', $invoice->lineItems[0]);
    }

    public function testGrossModeTakesTaxAndPayableAmountFromTheOrderAndShowsRoundingOnlyInThePayableAmount(): void
    {
        $invoice = $this->build($this->grossOrderInput());

        self::assertSame(
            ['S|19.0000' => [25.18, 4.79], 'S|7.0000' => [10.17, 0.71]],
            $this->describeTaxSummaries($invoice)
        );
        self::assertSame(
            [
                'lineTotalAmount' => 29.84,
                'chargeTotalAmount' => 5.51,
                'allowanceTotalAmount' => 0.0,
                'taxBasisTotalAmount' => 35.35,
                'taxTotalAmount' => 5.5,
                'grandTotalAmount' => 40.85,
                'invoicedAmount' => 40.86,
                'prepaidAmount' => null,
                'duePayableAmount' => 40.86,
                'roundingAmount' => 0.01,
            ],
            $invoice->totals
        );
    }

    /**
     * BR-CO-10, BR-CO-13 bis BR-CO-16 exakt; BR-CO-17 innerhalb der
     * Rundungstoleranz der CEN-Regeln.
     */
    public function testGrossModeFulfilsTheTotalsBusinessRules(): void
    {
        $invoice = $this->build($this->grossOrderInput());
        $totals = $invoice->totals;

        $sumOfLineNetAmounts = $this->sumInCents(array_column($invoice->lineItems, 'lineNetAmount'));
        $sumOfCharges = $this->sumInCents(array_column($invoice->documentCharges, 'amount'));
        $sumOfTaxAmounts = $this->sumInCents(array_column($invoice->taxSummaries, 'taxAmount'));

        self::assertSame($this->cents($totals['lineTotalAmount']), $sumOfLineNetAmounts);
        self::assertSame($this->cents($totals['taxBasisTotalAmount']), $sumOfLineNetAmounts + $sumOfCharges);
        self::assertSame($this->cents($totals['taxTotalAmount']), $sumOfTaxAmounts);
        self::assertSame($this->cents($totals['grandTotalAmount']), $this->cents($totals['taxBasisTotalAmount']) + $sumOfTaxAmounts);
        self::assertSame(
            $this->cents($totals['duePayableAmount']),
            $this->cents($totals['grandTotalAmount']) + $this->cents($totals['roundingAmount'])
        );

        foreach ($invoice->taxSummaries as $taxSummary) {
            $calculatedTaxAmountCents = $this->cents(round($taxSummary['taxableAmount'] * $taxSummary['taxRate'] / 100, 2));

            self::assertLessThanOrEqual(100, abs($calculatedTaxAmountCents - $this->cents($taxSummary['taxAmount'])));
        }
    }

    public function testNetModeTakesPricesAndChargesFromTheOrderWithoutConversion(): void
    {
        $invoice = $this->build(EInvoicingFixtureLoader::loadFixtureInput('S2-EINV-010'));

        self::assertSame(10.0, $invoice->lineItems[0]['unitNetAmount']);
        self::assertSame(10.0, $invoice->lineItems[0]['lineNetAmount']);
        self::assertSame(5.9, $invoice->documentCharges[0]['amount']);
        self::assertSame(0.0, $invoice->totals['roundingAmount']);
        self::assertSame(28.91, $invoice->totals['duePayableAmount']);
    }

    public function testChargeIsTakenFromTheOrderAmountIndependentOfTheMethodFee(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S2-EINV-010');
        $fixtureInput[3]['feeType'] = 'none';
        $fixtureInput[3]['feeValue'] = '0';

        $invoice = $this->build($fixtureInput);

        self::assertCount(1, $invoice->documentCharges);
        self::assertSame(5.9, $invoice->documentCharges[0]['amount']);
    }

    public function testTaxOfAGroupIsTheSumOverAllTaxClassesOfTheGroup(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-003');
        $secondItemKey = array_keys($fixtureInput[0]['items'])[1];
        $fixtureInput[0]['items'][$secondItemKey]['taxClass'] = 5;
        $fixtureInput[0]['items'][$secondItemKey]['taxPercentage'] = '19.0000';
        $fixtureInput[0]['tax'] = [
            '2' => ['taxRate' => '19', 'taxAmount' => 1.9],
            '5' => ['taxRate' => '19', 'taxAmount' => 1.91],
        ];
        $fixtureInput[0]['invoicedAmount'] = '23.8100';

        $invoice = $this->build($fixtureInput);

        self::assertSame(['S|19.0000' => [20.0, 3.81]], $this->describeTaxSummaries($invoice));
    }

    public function testChargeWithItsOwnTaxClassContributesItsOrderTaxToTheGroup(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S2-EINV-010');
        $fixtureInput[0]['shippingMethod_amountTaxedWith'] = ['4' => ['taxRate' => '7', 'amountTaxedHerewith' => 5.9]];
        $fixtureInput[0]['tax'] = [
            '2' => ['taxRate' => '19', 'taxAmount' => 1.9],
            '3' => ['taxRate' => '7', 'taxAmount' => 0.7],
            '4' => ['taxRate' => '7', 'taxAmount' => 0.41],
        ];

        $invoice = $this->build($fixtureInput);

        self::assertSame(['S|19.0000' => [10.0, 1.9], 'S|7.0000' => [15.9, 1.11]], $this->describeTaxSummaries($invoice));
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function missingOrderTaxProvider(): iterable
    {
        yield 'no tax entries' => [[]];
        yield 'entry without tax amount' => [['2' => ['taxRate' => '19']]];
        yield 'tax not deserialized to an array' => [''];
    }

    /**
     * @dataProvider missingOrderTaxProvider
     */
    #[DataProvider('missingOrderTaxProvider')]
    public function testMissingOrderTaxEntryForAPositiveRateIsReported(mixed $orderTax): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-001');
        $fixtureInput[0]['tax'] = $orderTax;

        self::assertSame(
            [[EInvoicingErrorCode::ORDER_TAX_MISSING, ['taxClassId' => '2']]],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: float}>
     */
    public static function missingPriceCumulativeProvider(): iterable
    {
        yield 'net mode' => ['net', 29.97];
        yield 'gross mode' => ['gross', 25.18];
    }

    /**
     * @dataProvider missingPriceCumulativeProvider
     */
    #[DataProvider('missingPriceCumulativeProvider')]
    public function testLineAmountFallsBackToPriceTimesQuantityWithoutPriceCumulative(
        string $userOutputPriceType,
        float $expectedLineNetAmount,
    ): void {
        $fixtureInput = $this->grossOrderInput();
        $fixtureInput[0]['userOutputPriceType'] = $userOutputPriceType;
        $firstItemKey = array_key_first($fixtureInput[0]['items']);
        unset($fixtureInput[0]['items'][$firstItemKey]['priceCumulative']);
        unset($fixtureInput[0]['invoicedAmount']);

        $invoice = $this->build($fixtureInput);

        self::assertSame($expectedLineNetAmount, $invoice->lineItems[0]['lineNetAmount']);
    }

    public function testWithoutInvoicedAmountTheGrandTotalIsThePayableAmount(): void
    {
        $fixtureInput = $this->grossOrderInput();
        unset($fixtureInput[0]['invoicedAmount']);

        $invoice = $this->build($fixtureInput);

        self::assertSame(40.85, $invoice->totals['grandTotalAmount']);
        self::assertSame(40.85, $invoice->totals['duePayableAmount']);
        self::assertSame(0.0, $invoice->totals['roundingAmount']);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function exemptFixtureProvider(): iterable
    {
        yield 'intra-community supply (K)' => ['S4-EINV-001'];
        yield 'export with VAT ID exemption (G)' => ['S4-EINV-006'];
    }

    /**
     * @dataProvider exemptFixtureProvider
     */
    #[DataProvider('exemptFixtureProvider')]
    public function testExemptOrderWithoutTaxEntriesYieldsTaxZero(string $fixtureId): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);

        self::assertSame([], $fixtureInput[0]['tax']);

        $invoice = $this->build($fixtureInput);

        self::assertSame(0.0, $invoice->taxSummaries[0]['taxAmount']);
        self::assertSame(0.0, $invoice->totals['taxTotalAmount']);
        self::assertSame(10.0, $invoice->totals['duePayableAmount']);
    }

    public function testExemptOrderWithChargeWithoutTaxEntriesYieldsTaxZero(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S4-EINV-001');
        $fixtureInput[0]['shippingMethod_amount'] = '5.9000';
        $fixtureInput[0][EInvoicingSnapshotFields::ORDER_SHIPPING_TAX_CATEGORY_ORDER_KEY] = 'K';
        $fixtureInput[0]['invoicedAmount'] = '15.9000';

        $invoice = $this->build($fixtureInput);

        self::assertSame(['K|0.0000' => [15.9, 0.0]], $this->describeTaxSummaries($invoice));
        self::assertSame(15.9, $invoice->totals['duePayableAmount']);
        self::assertSame(0.0, $invoice->totals['roundingAmount']);
    }

    public function testTaxClassInTwoGroupsIsReportedAsAmbiguous(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S2-EINV-010');
        $fixtureInput[0]['shippingMethod_amountTaxedWith'] = ['2' => ['taxRate' => '7', 'amountTaxedHerewith' => 5.9]];

        self::assertSame(
            [[EInvoicingErrorCode::ORDER_TAX_AMBIGUOUS, ['taxClassId' => '2']]],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    public function testCouponInCouponsUsedPreventsTheInvoice(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-003');
        $fixtureInput[0]['couponsUsed'] = [2 => ['title' => 'EINV-Testgutschein 10 EUR', 'amount' => -10]];

        self::assertSame(
            [[EInvoicingErrorCode::UNSUPPORTED_COUPON, []]],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    public function testCouponTotalValuePreventsTheInvoice(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-003');
        $fixtureInput[0]['couponsTotalValue'] = '-10.0000';

        self::assertSame(
            [[EInvoicingErrorCode::UNSUPPORTED_COUPON, []]],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    /**
     * S1-EINV-002: drei Positionen, kein Zuschlag, Grenze 0,03.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function roundingWithinLimitProvider(): iterable
    {
        yield 'exactly at the limit above' => ['132.1200'];
        yield 'exactly at the limit below' => ['132.0600'];
    }

    /**
     * @dataProvider roundingWithinLimitProvider
     */
    #[DataProvider('roundingWithinLimitProvider')]
    public function testRoundingAmountAtTheLimitIsAccepted(string $invoicedAmount): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-002');
        $fixtureInput[0]['invoicedAmount'] = $invoicedAmount;

        $invoice = $this->build($fixtureInput);

        self::assertSame(132.09, $invoice->totals['grandTotalAmount']);
        self::assertSame((float) $invoicedAmount, $invoice->totals['duePayableAmount']);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function roundingAboveLimitProvider(): iterable
    {
        yield 'just above the limit' => ['132.1300', '0.04'];
        yield 'just below the negative limit' => ['132.0500', '-0.04'];
    }

    /**
     * @dataProvider roundingAboveLimitProvider
     */
    #[DataProvider('roundingAboveLimitProvider')]
    public function testRoundingAmountAboveTheLimitIsReported(string $invoicedAmount, string $expectedRoundingAmount): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-002');
        $fixtureInput[0]['invoicedAmount'] = $invoicedAmount;

        self::assertSame(
            [[
                EInvoicingErrorCode::TOTALS_MISMATCH,
                ['invoicedAmount' => number_format((float) $invoicedAmount, 2, '.', ''), 'roundingAmount' => $expectedRoundingAmount],
            ]],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    public function testLimitGrowsWithTheNumberOfCharges(): void
    {
        $fixtureInput = $this->grossOrderInput();
        $fixtureInput[0]['invoicedAmount'] = '40.8800';

        $invoice = $this->build($fixtureInput);

        self::assertSame(0.03, $invoice->totals['roundingAmount']);

        $fixtureInput[0]['invoicedAmount'] = '40.8900';

        self::assertSame(
            [[EInvoicingErrorCode::TOTALS_MISMATCH, ['invoicedAmount' => '40.89', 'roundingAmount' => '0.04']]],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    public function testCouponAndTotalsMismatchAreBothReported(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-003');
        $fixtureInput[0]['couponsUsed'] = [2 => ['title' => 'EINV-Testgutschein 10 EUR', 'amount' => -10]];
        $fixtureInput[0]['couponsTotalValue'] = '-10.0000';
        $fixtureInput[0]['invoicedAmount'] = '11.3000';

        self::assertSame(
            [
                [EInvoicingErrorCode::UNSUPPORTED_COUPON, []],
                [EInvoicingErrorCode::TOTALS_MISMATCH, ['invoicedAmount' => '11.30', 'roundingAmount' => '-11.30']],
            ],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    public function testCouponIsReportedTogetherWithValidationFailures(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-003');
        $fixtureInput[0]['couponsTotalValue'] = '-10.0000';
        unset($fixtureInput[1]['ls_shop_einvoicingSellerName']);

        self::assertSame(
            [
                [EInvoicingErrorCode::MISSING_BT_27, []],
                [EInvoicingErrorCode::UNSUPPORTED_COUPON, []],
            ],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    public function testOpenInvoiceHasNoPrepaidAmountAndTheInvoicedAmountAsPayableAmount(): void
    {
        $invoice = $this->build($this->grossOrderInput());

        self::assertFalse($invoice->payment['paid']);
        self::assertNull($invoice->totals['prepaidAmount']);
        self::assertSame(40.86, $invoice->totals['invoicedAmount']);
        self::assertSame(40.86, $invoice->totals['duePayableAmount']);
        self::assertSame(0.01, $invoice->totals['roundingAmount']);
    }

    public function testPaidInvoiceShowsTheInvoicedAmountAsPrepaidAndZeroAsPayableAmount(): void
    {
        $invoice = $this->build($this->paidInput($this->grossOrderInput()));

        self::assertTrue($invoice->payment['paid']);
        self::assertSame(40.85, $invoice->totals['grandTotalAmount']);
        self::assertSame(40.86, $invoice->totals['invoicedAmount']);
        self::assertSame(40.86, $invoice->totals['prepaidAmount']);
        self::assertSame(0.0, $invoice->totals['duePayableAmount']);
        self::assertSame(0.01, $invoice->totals['roundingAmount']);
        self::assertSame(
            0,
            $this->cents($invoice->totals['grandTotalAmount'])
            - $this->cents((float) $invoice->totals['prepaidAmount'])
            + $this->cents($invoice->totals['roundingAmount'])
            - $this->cents($invoice->totals['duePayableAmount'])
        );
        self::assertNull($invoice->payment['dueDate']);
        self::assertNull($invoice->payment['termsDays']);
        self::assertSame('Der Rechnungsbetrag ist bereits beglichen.', $invoice->payment['termsNote']);
    }

    public function testTotalsMismatchOfAPaidInvoiceNamesTheInvoicedAmount(): void
    {
        $fixtureInput = $this->paidInput(EInvoicingFixtureLoader::loadFixtureInput('S1-EINV-002'));
        $fixtureInput[0]['invoicedAmount'] = '132.1300';

        self::assertSame(
            [[EInvoicingErrorCode::TOTALS_MISMATCH, ['invoicedAmount' => '132.13', 'roundingAmount' => '0.04']]],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    /**
     * Festlegung "bezahlt" auf Statusdimension 2 mit dem Wert `payed`; die
     * Bestellung hat diesen Wert.
     *
     * @param array<int, mixed> $fixtureInput
     *
     * @return array<int, mixed>
     */
    private function paidInput(array $fixtureInput): array
    {
        $fixtureInput[0]['status02'] = 'payed';
        $fixtureInput[1][EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD] = '2';
        $fixtureInput[1][EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD] = serialize(['payed']);

        return $fixtureInput;
    }

    /**
     * Bruttomodus auf Basis von S2-EINV-010: 3 x 9,99 (19 %), 1 x 4,99 (7 %),
     * Versand 5,90 (7 %); Steuer und Rechnungsbetrag wie von Merconis für
     * Bruttopreise berechnet.
     *
     * @return array<int, mixed>
     */
    private function grossOrderInput(): array
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput('S2-EINV-010');
        [$firstItemKey, $secondItemKey] = array_keys($fixtureInput[0]['items']);

        $fixtureInput[0]['userOutputPriceType'] = 'gross';
        $fixtureInput[0]['items'][$firstItemKey]['price'] = '9.9900';
        $fixtureInput[0]['items'][$firstItemKey]['quantity'] = '3.0000';
        $fixtureInput[0]['items'][$firstItemKey]['priceCumulative'] = '29.9700';
        $fixtureInput[0]['items'][$secondItemKey]['price'] = '4.9900';
        $fixtureInput[0]['items'][$secondItemKey]['priceCumulative'] = '4.9900';
        $fixtureInput[0]['tax'] = [
            '2' => ['taxRate' => '19', 'taxAmount' => 4.79],
            '3' => ['taxRate' => '7', 'taxAmount' => 0.71],
        ];
        $fixtureInput[0]['invoicedAmount'] = '40.8600';

        return $fixtureInput;
    }

    /**
     * @param array<int, mixed> $fixtureInput
     */
    private function build(array $fixtureInput): SemanticInvoice
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = $fixtureInput;

        return $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0904',
            new DateTimeImmutable('2026-12-02')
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
        } catch (InvoiceValidationException $invoiceValidationException) {
            return $invoiceValidationException->failureReasons;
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

    /**
     * @return array<string, array{0: float, 1: float}>
     */
    private function describeTaxSummaries(SemanticInvoice $invoice): array
    {
        $taxSummariesByGroup = [];

        foreach ($invoice->taxSummaries as $taxSummary) {
            $groupKey = $taxSummary['taxCategoryCode'] . '|' . number_format($taxSummary['taxRate'], 4, '.', '');
            $taxSummariesByGroup[$groupKey] = [$taxSummary['taxableAmount'], $taxSummary['taxAmount']];
        }

        return $taxSummariesByGroup;
    }

    private function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }

    /**
     * @param list<float> $amounts
     */
    private function sumInCents(array $amounts): int
    {
        return array_sum(array_map(fn (float $amount): int => $this->cents($amount), $amounts));
    }
}
