<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';

use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mengeneinheitencode je Position (BT-130) aus dem Positions-Snapshot ohne
 * Ersatzwert (Spec 27, Abschnitte 3.3, 6.6 und 8.1; Impl 0043).
 */
final class SemanticInvoiceBuilderUnitCodeTest extends TestCase
{
    private const SINGLE_LINE_FIXTURE = 'S1-EINV-001';
    private const MULTI_LINE_FIXTURE = 'S1-EINV-002';

    /**
     * @param \Closure(array<string, mixed>): array<string, mixed>          $mutateItem
     * @param list<array{0: EInvoicingErrorCode, 1: array<string, string>}> $expectedFailureReasons
     */
    #[DataProvider('singleLineUnitCodeProvider')]
    public function testUnitCodeOfALineItemIsRequiredAndCheckedAgainstTheCodeList(
        \Closure $mutateItem,
        array $expectedFailureReasons,
    ): void {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput(self::SINGLE_LINE_FIXTURE);
        $firstItemKey = array_key_first($fixtureInput[0]['items']);
        $fixtureInput[0]['items'][$firstItemKey] = $mutateItem($fixtureInput[0]['items'][$firstItemKey]);

        self::assertSame($expectedFailureReasons, $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput)));
    }

    /**
     * @return iterable<string, array{0: \Closure, 1: list<array{0: EInvoicingErrorCode, 1: array<string, string>}>}>
     */
    public static function singleLineUnitCodeProvider(): iterable
    {
        $position = ['artNr' => 'S1-EINV-001-produkt-1', 'itemPosition' => '1'];

        yield 'empty code' => [static function (array $item): array {
            $item['extendedInfo'][EInvoicingSnapshotFields::ITEM_UNIT_CODE] = '';

            return $item;
        }, [[EInvoicingErrorCode::MISSING_BT_130, $position]]];

        yield 'whitespace only' => [static function (array $item): array {
            $item['extendedInfo'][EInvoicingSnapshotFields::ITEM_UNIT_CODE] = '   ';

            return $item;
        }, [[EInvoicingErrorCode::MISSING_BT_130, $position]]];

        yield 'key missing (order before the snapshot field)' => [static function (array $item): array {
            unset($item['extendedInfo'][EInvoicingSnapshotFields::ITEM_UNIT_CODE]);

            return $item;
        }, [[EInvoicingErrorCode::MISSING_BT_130, $position]]];

        yield 'code outside the code list' => [static function (array $item): array {
            $item['extendedInfo'][EInvoicingSnapshotFields::ITEM_UNIT_CODE] = 'XYZ1';

            return $item;
        }, [[EInvoicingErrorCode::INVALID_BT_130, [...$position, 'unitCode' => 'XYZ1']]]];

        yield 'invalid code is reported normalized' => [static function (array $item): array {
            $item['extendedInfo'][EInvoicingSnapshotFields::ITEM_UNIT_CODE] = ' pce ';

            return $item;
        }, [[EInvoicingErrorCode::INVALID_BT_130, [...$position, 'unitCode' => 'PCE']]]];

        yield 'line item without article number is named by its position' => [static function (array $item): array {
            $item['artNr'] = '';
            $item['extendedInfo'][EInvoicingSnapshotFields::ITEM_UNIT_CODE] = '';

            return $item;
        }, [[EInvoicingErrorCode::MISSING_BT_130, ['artNr' => '1', 'itemPosition' => '1']]]];
    }

    public function testEveryAffectedLineItemIsReportedIndividually(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput(self::MULTI_LINE_FIXTURE);
        $fixtureInput[0]['items'][1]['extendedInfo'][EInvoicingSnapshotFields::ITEM_UNIT_CODE] = '';
        unset($fixtureInput[0]['items'][2]['extendedInfo'][EInvoicingSnapshotFields::ITEM_UNIT_CODE]);
        $fixtureInput[0]['items'][3]['extendedInfo'][EInvoicingSnapshotFields::ITEM_UNIT_CODE] = 'PCS';

        self::assertSame(
            [
                [EInvoicingErrorCode::MISSING_BT_130, ['artNr' => 'S1-EINV-002-produkt-1', 'itemPosition' => '1']],
                [EInvoicingErrorCode::MISSING_BT_130, ['artNr' => 'S1-EINV-002-produkt-2', 'itemPosition' => '2']],
                [EInvoicingErrorCode::INVALID_BT_130, ['artNr' => 'S1-EINV-002-produkt-3', 'itemPosition' => '3', 'unitCode' => 'PCS']],
            ],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    public function testOnlyTheAffectedLineItemIsReported(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput(self::MULTI_LINE_FIXTURE);
        $fixtureInput[0]['items'][2]['extendedInfo'][EInvoicingSnapshotFields::ITEM_UNIT_CODE] = '';

        self::assertSame(
            [[EInvoicingErrorCode::MISSING_BT_130, ['artNr' => 'S1-EINV-002-produkt-2', 'itemPosition' => '2']]],
            $this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput))
        );
    }

    /**
     * Der Code wird zusätzlich zu anderen Fehlern derselben Position gemeldet.
     */
    public function testMissingUnitCodeIsReportedAlongsideOtherLineItemFailures(): void
    {
        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput(self::SINGLE_LINE_FIXTURE);
        $firstItemKey = array_key_first($fixtureInput[0]['items']);
        $fixtureInput[0]['items'][$firstItemKey]['extendedInfo'][EInvoicingSnapshotFields::ITEM_UNIT_CODE] = '';
        unset($fixtureInput[0]['items'][$firstItemKey]['quantity']);

        self::assertSame(
            [
                [EInvoicingErrorCode::MISSING_BT_130, ['artNr' => 'S1-EINV-001-produkt-1', 'itemPosition' => '1']],
                [EInvoicingErrorCode::MISSING_BT_129, ['lineId' => '1']],
            ],
            array_slice($this->describeFailureReasons($this->buildExpectingFailureReasons($fixtureInput)), 0, 2)
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validUnitCodeProvider(): iterable
    {
        yield 'piece' => ['H87'];
        yield 'metre' => ['MTR'];
        yield 'kilogram' => ['KGM'];
        yield 'roll (Rec. 21)' => ['XRO'];
        yield 'lower case is normalized' => ['mtr'];
    }

    #[DataProvider('validUnitCodeProvider')]
    public function testValidUnitCodeFromTheSnapshotIsTransferred(string $snapshotUnitCode): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput(self::SINGLE_LINE_FIXTURE);
        $firstItemKey = array_key_first($orderData['items']);
        $orderData['items'][$firstItemKey]['extendedInfo'][EInvoicingSnapshotFields::ITEM_UNIT_CODE] = $snapshotUnitCode;

        $invoice = (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0130',
            new DateTimeImmutable('2026-12-11'),
            $fieldMapping
        );

        self::assertSame(strtoupper($snapshotUnitCode), $invoice->lineItems[0]['unitCode']);
    }

    public function testThereIsNoFallbackToPiece(): void
    {
        self::assertStringNotContainsString(
            'H87',
            (string) file_get_contents(__DIR__ . '/../../src/EInvoicing/Service/SemanticInvoiceBuilder.php')
        );

        $fixtureInput = EInvoicingFixtureLoader::loadFixtureInput(self::SINGLE_LINE_FIXTURE);
        $firstItemKey = array_key_first($fixtureInput[0]['items']);
        unset($fixtureInput[0]['items'][$firstItemKey]['extendedInfo'][EInvoicingSnapshotFields::ITEM_UNIT_CODE]);

        self::assertSame(
            [EInvoicingErrorCode::MISSING_BT_130],
            array_map(
                static fn (EInvoicingFailureReason $failureReason): EInvoicingErrorCode => $failureReason->code,
                $this->buildExpectingFailureReasons($fixtureInput)
            )
        );
    }

    /**
     * @param array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: array<int|string, array<string, mixed>>, 5?: mixed} $fixtureInput
     *
     * @return list<EInvoicingFailureReason>
     */
    private function buildExpectingFailureReasons(array $fixtureInput): array
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = $fixtureInput;

        try {
            (new SemanticInvoiceBuilder())->build(
                $orderData,
                $shopSettings,
                $paymentMethod,
                $shippingMethod,
                $taxRates,
                'RE-2026-0130',
                new DateTimeImmutable('2026-12-11'),
                $fixtureInput[5] ?? null
            );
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
}
