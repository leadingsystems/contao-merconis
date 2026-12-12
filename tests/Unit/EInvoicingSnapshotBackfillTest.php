<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingSnapshotBackfillTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\Command\EInvoiceSnapshotBackfillCommand;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingCheckoutSnapshotHook;
use LeadingSystems\MerconisBundle\EInvoicing\Snapshot\EInvoicingSnapshotBackfillAction;
use LeadingSystems\MerconisBundle\EInvoicing\Snapshot\EInvoicingSnapshotBackfiller;
use LeadingSystems\MerconisBundle\EInvoicing\Snapshot\EInvoicingSnapshotBackfillOrderRepository;
use LeadingSystems\MerconisBundle\EInvoicing\Snapshot\EInvoicingSnapshotDeriver;
use LeadingSystems\MerconisBundle\EInvoicing\Snapshot\EInvoicingUnitCodeDerivation;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingCodeLists;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingArraySnapshotRecordLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingSnapshotBackfillTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingSnapshotHookObjectRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Snapshot-Nachtrag (Patch Session 022): Gleichheit mit dem Snapshot beim
 * Bestellabschluss, nur fehlende Werte, Trockenlauf, Transaktion je
 * Bestellung, nicht bestimmbare Werte, Systemprotokoll und Kennzeichnung.
 */
final class EInvoicingSnapshotBackfillTest extends TestCase
{
    private const NOW = '2026-12-12 10:00:00';

    private const PAYMENT_METHOD_ID = 14;

    private const MEMBER_ID = 5;

    private const TAX_CLASS_STANDARD = 1;

    private const TAX_CLASS_ZERO_RATED = 2;

    private const TAX_CLASS_AUTO_ZERO = 3;

    private Connection $connection;

    private EInvoicingArraySnapshotRecordLoader $recordLoader;

    /**
     * @var \ArrayObject<int, string>
     */
    private \ArrayObject $loggedInfos;

    /**
     * @var \ArrayObject<int, string>
     */
    private \ArrayObject $loggedErrors;

    /**
     * @var \ArrayObject<int, string>
     */
    private \ArrayObject $loggedWarnings;

    private bool $infoLogFails = false;

    private bool $errorLogFails = false;

    private mixed $originalConfig = null;

    private bool $configExisted = false;

    private mixed $originalHooks = null;

    private bool $hooksExisted = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configExisted = array_key_exists('TL_CONFIG', $GLOBALS);
        $this->originalConfig = $GLOBALS['TL_CONFIG'] ?? null;
        $this->hooksExisted = array_key_exists('MERCONIS_HOOKS', $GLOBALS);
        $this->originalHooks = $GLOBALS['MERCONIS_HOOKS'] ?? null;
        $GLOBALS['TL_CONFIG'] = $this->shopSettings();
        unset($GLOBALS['MERCONIS_HOOKS']);
        EInvoicingSnapshotHookObjectRegistry::$hookObjects = [];

        $this->connection = EInvoicingSnapshotBackfillTestSupport::createConnection();
        $this->recordLoader = new EInvoicingArraySnapshotRecordLoader([
            'tl_ls_shop_payment_methods' => [
                self::PAYMENT_METHOD_ID => ['id' => self::PAYMENT_METHOD_ID, 'einvoicingPaymentMeansCode' => '58'],
            ],
            'tl_ls_shop_steuersaetze' => [
                self::TAX_CLASS_STANDARD => ['id' => self::TAX_CLASS_STANDARD, 'einvoicingTaxCategory' => 'auto'],
                self::TAX_CLASS_ZERO_RATED => ['id' => self::TAX_CLASS_ZERO_RATED, 'einvoicingTaxCategory' => 'Z'],
                self::TAX_CLASS_AUTO_ZERO => ['id' => self::TAX_CLASS_AUTO_ZERO, 'einvoicingTaxCategory' => 'auto'],
            ],
            'tl_ls_shop_product' => [
                7 => ['id' => 7, 'einvoicingUnitCode' => 'KGM'],
                8 => ['id' => 8, 'einvoicingUnitCode' => ''],
            ],
            'tl_member' => [
                self::MEMBER_ID => [
                    'id' => self::MEMBER_ID,
                    'lsShopEinvoicingMandateReference' => 'MANDATE-5',
                    'lsShopEinvoicingDebtorIban' => 'DE02120300000000202051',
                ],
            ],
        ]);
        $this->loggedInfos = new \ArrayObject();
        $this->loggedErrors = new \ArrayObject();
        $this->loggedWarnings = new \ArrayObject();
        $this->infoLogFails = false;
        $this->errorLogFails = false;
    }

    protected function tearDown(): void
    {
        if ($this->configExisted) {
            $GLOBALS['TL_CONFIG'] = $this->originalConfig;
        } else {
            unset($GLOBALS['TL_CONFIG']);
        }

        if ($this->hooksExisted) {
            $GLOBALS['MERCONIS_HOOKS'] = $this->originalHooks;
        } else {
            unset($GLOBALS['MERCONIS_HOOKS']);
        }

        EInvoicingSnapshotHookObjectRegistry::$hookObjects = [];

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, string>, 2: array{taxCountry: string, isVatExempt: bool, isEuCountry: bool, vatExemptionStatus: string}, 3: int, 4: string}>
     */
    public static function checkoutScenarioProvider(): iterable
    {
        yield 'domestic buyer with SEPA direct debit' => [
            '59',
            ['country' => 'de', 'VATID' => ''],
            ['taxCountry' => 'DE', 'isVatExempt' => false, 'isEuCountry' => true, 'vatExemptionStatus' => 'not_exempt_eu'],
            self::TAX_CLASS_STANDARD,
            '19',
        ];
        yield 'EU buyer with VAT ID' => [
            '58',
            ['country' => 'at', 'VATID' => 'ATU12345678'],
            ['taxCountry' => 'AT', 'isVatExempt' => true, 'isEuCountry' => true, 'vatExemptionStatus' => 'exempt_eu'],
            self::TAX_CLASS_STANDARD,
            '0',
        ];
        yield 'buyer outside the EU' => [
            '58',
            ['country' => 'ch', 'VATID' => ''],
            ['taxCountry' => 'CH', 'isVatExempt' => false, 'isEuCountry' => false, 'vatExemptionStatus' => 'not_exempt_non_eu'],
            self::TAX_CLASS_STANDARD,
            '0',
        ];
    }

    /**
     * Anforderung 11: Für eine neue Bestellung ergibt der Nachtrag nach dem
     * Leeren der Snapshot-Werte dieselben Werte wie der Bestellabschluss.
     *
     * @dataProvider checkoutScenarioProvider
     *
     * @param array<string, string> $personalData
     * @param array{taxCountry: string, isVatExempt: bool, isEuCountry: bool, vatExemptionStatus: string} $checkoutTaxContext
     */
    #[DataProvider('checkoutScenarioProvider')]
    public function testBackfillOfANewOrderEqualsTheSnapshotOfTheOrderCompletion(
        string $meansCode,
        array $personalData,
        array $checkoutTaxContext,
        int $chargeTaxClassId,
        string $chargeTaxRate,
    ): void {
        $this->recordLoader->records['tl_ls_shop_payment_methods'][self::PAYMENT_METHOD_ID]['einvoicingPaymentMeansCode'] = $meansCode;
        $checkoutHook = new EInvoicingCheckoutSnapshotHook(
            new EInvoicingSnapshotDeriver($this->recordLoader),
            static fn (): array => $checkoutTaxContext
        );
        $baseExtendedInfo = ['_code' => 'ART-7', 'vendorOriginalData' => ['vendor_nr' => '8118', 'quantity_unit' => 'PCE'], 'otherKey' => 'kept'];
        $checkoutItems = [
            $checkoutHook->storeCartItemInOrder(
                ['taxClass' => self::TAX_CLASS_STANDARD, 'taxPercentage' => $chargeTaxRate, 'extendedInfo' => $baseExtendedInfo],
                $this->product(7)
            ),
            $checkoutHook->storeCartItemInOrder(
                ['taxClass' => self::TAX_CLASS_ZERO_RATED, 'taxPercentage' => '0', 'extendedInfo' => ['_code' => 'ART-8']],
                $this->product(8)
            ),
        ];
        $orderId = EInvoicingSnapshotBackfillTestSupport::insertOrder(
            $this->connection,
            $this->orderRow('202612120', $chargeTaxClassId, $chargeTaxRate),
            $this->customerData($personalData),
            [
                $this->itemRow('7-0', 'ART-7', self::TAX_CLASS_STANDARD, $chargeTaxRate, $checkoutItems[0]['extendedInfo']),
                $this->itemRow('8-3', 'ART-8', self::TAX_CLASS_ZERO_RATED, '0', $checkoutItems[1]['extendedInfo']),
            ]
        );
        $persistedOrder = $this->repository()->loadOrder($orderId);
        $this->connection->update(
            'tl_ls_shop_orders',
            $checkoutHook->buildOrderSnapshotColumns(
                ['paymentMethod' => ['id' => self::PAYMENT_METHOD_ID], 'customerNr' => self::MEMBER_ID],
                $persistedOrder
            ),
            ['id' => $orderId]
        );
        $checkoutSnapshot = EInvoicingSnapshotBackfillTestSupport::readSnapshot($this->connection, $orderId);

        EInvoicingSnapshotBackfillTestSupport::clearSnapshot($this->connection, $orderId);
        $backfiller = $this->backfiller();
        $backfiller->write($backfiller->plan($orderId, $this->shopSettings()), 1765530000);

        self::assertSame($checkoutSnapshot, EInvoicingSnapshotBackfillTestSupport::readSnapshot($this->connection, $orderId));
        self::assertNotSame('', $checkoutSnapshot['order']['einvoicingTaxCountry']);
        self::assertSame('kept', EInvoicingSnapshotBackfillTestSupport::readExtendedInfos($this->connection, $orderId)[1]['otherKey']);
    }

    public function testExistingValuesAreNeverOverwrittenAndOnlyMissingValuesAreAdded(): void
    {
        $vendorOriginalData = ['vendor_nr' => '8118', 'article_nr' => 'ART-7', 'quantity_unit' => 'PCE', 'packaging_unit_size' => '10.0000'];
        $orderId = $this->insertOrderWithoutSnapshot(
            orderColumns: ['paymentMethod_einvoicingPaymentMeansCode' => '30', 'shippingMethod_einvoicingTaxCategory' => 'Z'],
            firstItemExtendedInfo: [
                'einvoicingTaxCategory' => 'E',
                'vendorOriginalData' => $vendorOriginalData,
                '_attributes' => ['color' => 'red'],
            ]
        );
        $extendedInfosBefore = EInvoicingSnapshotBackfillTestSupport::readExtendedInfos($this->connection, $orderId);

        $exitCode = $this->executeCommand(['--order-id' => [(string) $orderId], '--execute' => true])->getStatusCode();

        $snapshot = EInvoicingSnapshotBackfillTestSupport::readSnapshot($this->connection, $orderId);
        $extendedInfosAfter = EInvoicingSnapshotBackfillTestSupport::readExtendedInfos($this->connection, $orderId);
        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame('30', $snapshot['order']['paymentMethod_einvoicingPaymentMeansCode']);
        self::assertSame('Z', $snapshot['order']['shippingMethod_einvoicingTaxCategory']);
        self::assertSame('S', $snapshot['order']['paymentMethod_einvoicingTaxCategory']);
        self::assertSame('DE', $snapshot['order']['einvoicingTaxCountry']);
        self::assertSame('E', $snapshot['items'][1]['einvoicingTaxCategory']);
        self::assertSame('KGM', $snapshot['items'][1]['einvoicingUnitCode']);
        self::assertSame('Z', $snapshot['items'][2]['einvoicingTaxCategory']);
        self::assertSame($vendorOriginalData, $extendedInfosAfter[1]['vendorOriginalData']);
        self::assertSame(
            array_diff_key($extendedInfosBefore[1], ['einvoicingUnitCode' => true]),
            array_diff_key($extendedInfosAfter[1], ['einvoicingUnitCode' => true])
        );
    }

    public function testExistingUnitCodeIsNeverOverwritten(): void
    {
        $orderId = $this->insertOrderWithoutSnapshot(firstItemExtendedInfo: ['einvoicingUnitCode' => 'XPK']);

        $this->executeCommand(['--order-id' => [(string) $orderId], '--execute' => true]);

        self::assertSame('XPK', EInvoicingSnapshotBackfillTestSupport::readSnapshot($this->connection, $orderId)['items'][1]['einvoicingUnitCode']);
    }

    public function testDryRunWritesNothingAndShowsExistingDerivedValueAndActionPerOrderAndItem(): void
    {
        $orderId = $this->insertOrderWithoutSnapshot(firstItemExtendedInfo: ['einvoicingTaxCategory' => 'S']);
        $tablesBefore = EInvoicingSnapshotBackfillTestSupport::dumpTables($this->connection);

        $commandTester = $this->executeCommand(['--order-number' => ['202612121']]);

        self::assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        self::assertSame($tablesBefore, EInvoicingSnapshotBackfillTestSupport::dumpTables($this->connection));
        self::assertSame([], $this->loggedInfos->getArrayCopy());
        $display = $commandTester->getDisplay();
        self::assertStringContainsString('Mode: dry run. Nothing is written', $display);
        self::assertStringContainsString(sprintf('Order 202612121 (ID %d)', $orderId), $display);
        self::assertMatchesRegularExpression('/\| order\s+\| paymentMethod_einvoicingPaymentMeansCode \|\s+\| 58\s+\| add /', $display);
        self::assertMatchesRegularExpression('/\| item 1 \(ART-7\)\s+\| einvoicingTaxCategory\s+\| S\s+\| S\s+\| present, unchanged /', $display);
        self::assertMatchesRegularExpression('/\| item 1 \(ART-7\)\s+\| einvoicingUnitCode\s+\|\s+\| KGM\s+\| add\s+\| origin: product field \(prefill\)/', $display);
        self::assertMatchesRegularExpression('/\| item 2 \(ART-8\)\s+\| einvoicingUnitCode\s+\|\s+\| H87\s+\| add\s+\| origin: default H87/', $display);
        self::assertStringContainsString('Dry run finished. Nothing was written.', $display);
    }

    public function testFailingOrderIsRolledBackCompletelyWhileTheOtherOrdersAreWritten(): void
    {
        $failingOrderId = $this->insertOrderWithoutSnapshot('202612121');
        $succeedingOrderId = $this->insertOrderWithoutSnapshot('202612122');
        $tablesBefore = EInvoicingSnapshotBackfillTestSupport::dumpTables($this->connection);
        $this->connection->executeStatement(sprintf(
            'CREATE TRIGGER fail_item_update BEFORE UPDATE ON tl_ls_shop_orders_items WHEN OLD.pid = %d AND OLD.itemPosition = 2
             BEGIN SELECT RAISE(ABORT, \'simulated item write failure\'); END',
            $failingOrderId
        ));

        $commandTester = $this->executeCommand([
            '--order-id' => [(string) $failingOrderId, (string) $succeedingOrderId],
            '--execute' => true,
        ]);

        $tablesAfter = EInvoicingSnapshotBackfillTestSupport::dumpTables($this->connection);
        self::assertSame(Command::FAILURE, $commandTester->getStatusCode());
        self::assertSame($tablesBefore['tl_ls_shop_orders'][0], $tablesAfter['tl_ls_shop_orders'][0]);
        self::assertSame(
            array_slice($tablesBefore['tl_ls_shop_orders_items'], 0, 2),
            array_slice($tablesAfter['tl_ls_shop_orders_items'], 0, 2)
        );
        self::assertSame('58', $tablesAfter['tl_ls_shop_orders'][1]['paymentMethod_einvoicingPaymentMeansCode']);
        self::assertSame(
            (new DateTimeImmutable(self::NOW))->getTimestamp(),
            (int) $tablesAfter['tl_ls_shop_orders'][1]['einvoicingSnapshotBackfilledAt']
        );
        self::assertStringContainsString('writing failed, no value was written for this order', $commandTester->getDisplay());
        self::assertStringContainsString('1 of 2 selected order(s) failed.', $commandTester->getDisplay());
        self::assertCount(1, $this->loggedErrors);
        self::assertStringContainsString('Backfilling the e-invoicing snapshot of order "202612121"', $this->loggedErrors[0]);
        self::assertCount(1, $this->loggedInfos);
        self::assertStringContainsString('order "202612122"', $this->loggedInfos[0]);
    }

    public function testUndeterminableTaxCategoryStaysEmptyAndIsReported(): void
    {
        $orderId = $this->insertOrderWithoutSnapshot(secondItemTaxClassId: self::TAX_CLASS_AUTO_ZERO);

        $commandTester = $this->executeCommand(['--order-id' => [(string) $orderId], '--execute' => true]);

        $snapshot = EInvoicingSnapshotBackfillTestSupport::readSnapshot($this->connection, $orderId);
        self::assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        self::assertArrayNotHasKey('einvoicingTaxCategory', $snapshot['items'][2]);
        self::assertSame('S', $snapshot['items'][1]['einvoicingTaxCategory']);
        self::assertMatchesRegularExpression(
            '/\| item 2 \(ART-8\)\s+\| einvoicingTaxCategory\s+\|\s+\|\s+\| not determinable \| tax category not determinable \(rule 6\)/',
            $commandTester->getDisplay()
        );
        self::assertStringContainsString(
            'Values not determinable: item 2 (ART-8) einvoicingTaxCategory (tax category not determinable (rule 6)',
            $this->loggedInfos[0]
        );
    }

    public function testMissingPaymentMeansCodeStaysEmptyAndIsReported(): void
    {
        $this->recordLoader->records['tl_ls_shop_payment_methods'][self::PAYMENT_METHOD_ID]['einvoicingPaymentMeansCode'] = '';
        $orderId = $this->insertOrderWithoutSnapshot();

        $backfiller = $this->backfiller();
        $plan = $backfiller->plan($orderId, $this->shopSettings());
        $backfiller->write($plan, 1765530000);
        $backfiller->logBackfill($plan);

        self::assertSame('', EInvoicingSnapshotBackfillTestSupport::readSnapshot($this->connection, $orderId)['order']['paymentMethod_einvoicingPaymentMeansCode']);
        self::assertSame(
            ['paymentMethod_einvoicingPaymentMeansCode'],
            array_map(
                static fn ($entry): string => $entry->field,
                $plan->entriesWithAction(EInvoicingSnapshotBackfillAction::UNDETERMINABLE)
            )
        );
        self::assertStringContainsString('Values not determinable: order paymentMethod_einvoicingPaymentMeansCode (the payment method has no payment means code)', $this->loggedInfos[0]);
    }

    public function testChargeWithoutAmountAndWithoutTaxEntryIsNotRequired(): void
    {
        $orderId = $this->insertOrderWithoutSnapshot();
        $this->connection->update('tl_ls_shop_orders', ['shippingMethod_amount' => '0', 'shippingMethod_amountTaxedWith' => serialize([])], ['id' => $orderId]);

        $plan = $this->backfiller()->plan($orderId, $this->shopSettings());

        self::assertSame(
            ['shippingMethod_einvoicingTaxCategory'],
            array_map(static fn ($entry): string => $entry->field, $plan->entriesWithAction(EInvoicingSnapshotBackfillAction::NOT_REQUIRED))
        );
        self::assertSame([], $plan->entriesWithAction(EInvoicingSnapshotBackfillAction::UNDETERMINABLE));
    }

    public function testSepaPairIsAddedOnlyAsCompletePairFromTheMember(): void
    {
        $this->recordLoader->records['tl_ls_shop_payment_methods'][self::PAYMENT_METHOD_ID]['einvoicingPaymentMeansCode'] = '59';
        $orderId = $this->insertOrderWithoutSnapshot();

        $backfiller = $this->backfiller();
        $backfiller->write($backfiller->plan($orderId, $this->shopSettings()), 1765530000);

        $orderSnapshot = EInvoicingSnapshotBackfillTestSupport::readSnapshot($this->connection, $orderId)['order'];
        self::assertSame('MANDATE-5', $orderSnapshot['einvoicingMandateReference']);
        self::assertSame('DE02120300000000202051', $orderSnapshot['einvoicingDebtorIban']);
        self::assertSame('DE98ZZZ09999999999', $orderSnapshot['einvoicingCreditorId']);
    }

    public function testIncompleteSepaPairInTheSnapshotIsLeftUnchanged(): void
    {
        $this->recordLoader->records['tl_ls_shop_payment_methods'][self::PAYMENT_METHOD_ID]['einvoicingPaymentMeansCode'] = '59';
        $orderId = $this->insertOrderWithoutSnapshot(orderColumns: ['einvoicingMandateReference' => 'OLD-MANDATE']);

        $plan = $this->backfiller()->plan($orderId, $this->shopSettings());

        self::assertArrayNotHasKey('einvoicingMandateReference', $plan->orderColumnsToAdd);
        self::assertArrayNotHasKey('einvoicingDebtorIban', $plan->orderColumnsToAdd);
        self::assertSame(
            ['einvoicingDebtorIban'],
            array_map(static fn ($entry): string => $entry->field, $plan->entriesWithAction(EInvoicingSnapshotBackfillAction::UNDETERMINABLE))
        );
    }

    public function testIncompleteSepaPairOfTheMemberIsNotAdded(): void
    {
        $this->recordLoader->records['tl_ls_shop_payment_methods'][self::PAYMENT_METHOD_ID]['einvoicingPaymentMeansCode'] = '59';
        $this->recordLoader->records['tl_member'][self::MEMBER_ID]['lsShopEinvoicingDebtorIban'] = '';
        $orderId = $this->insertOrderWithoutSnapshot();

        $plan = $this->backfiller()->plan($orderId, $this->shopSettings());

        self::assertArrayNotHasKey('einvoicingMandateReference', $plan->orderColumnsToAdd);
        self::assertArrayNotHasKey('einvoicingDebtorIban', $plan->orderColumnsToAdd);
        self::assertSame('DE98ZZZ09999999999', $plan->orderColumnsToAdd['einvoicingCreditorId']);
    }

    public function testUnitCodeHookReplacesTheProductPrefillAndItsOriginIsShown(): void
    {
        $GLOBALS['MERCONIS_HOOKS']['einvoicingBackfillItemUnitCode'][] = ['Test\UnitCodeHook', 'provideUnitCode'];
        EInvoicingSnapshotHookObjectRegistry::$hookObjects['Test\UnitCodeHook'] = new class() {
            /**
             * @param array<string, mixed> $orderItem
             * @param array<string, mixed> $order
             */
            public function provideUnitCode(EInvoicingUnitCodeDerivation $derivation, array $orderItem, array $order): EInvoicingUnitCodeDerivation
            {
                if ($orderItem['artNr'] !== 'ART-7' || $order['orderNr'] !== '202612121' || $derivation->unitCode !== 'KGM') {
                    return $derivation;
                }

                return new EInvoicingUnitCodeDerivation('XPA', 'test vendor', 'unit "PAK"', true);
            }
        };
        $orderId = $this->insertOrderWithoutSnapshot();

        $commandTester = $this->executeCommand(['--order-id' => [(string) $orderId], '--execute' => true]);

        $snapshot = EInvoicingSnapshotBackfillTestSupport::readSnapshot($this->connection, $orderId);
        self::assertSame('XPA', $snapshot['items'][1]['einvoicingUnitCode']);
        self::assertSame('H87', $snapshot['items'][2]['einvoicingUnitCode']);
        self::assertStringContainsString('[CURRENT DATA, NOT ORDER TIME] origin: test vendor; source unit: unit "PAK"', $commandTester->getDisplay());
        self::assertStringContainsString(
            'item 1 (ART-7) einvoicingUnitCode = "XPA" ([CURRENT DATA, NOT ORDER TIME] origin: test vendor; source unit: unit "PAK")',
            $this->loggedInfos[0]
        );
        self::assertStringNotContainsString('WARNING: No listener', $commandTester->getDisplay());
        self::assertSame([], $this->loggedWarnings->getArrayCopy());
    }

    /**
     * Ohne Callback des Hooks für den Einheitencode warnt der Trockenlauf am
     * Anfang und am Ende, schreibt aber nichts ins Systemprotokoll.
     */
    public function testMissingUnitCodeHookListenerIsWarnedInTheDryRunWithoutSystemLogEntry(): void
    {
        $this->insertOrderWithoutSnapshot();

        $commandTester = $this->executeCommand(['--order-number' => ['202612121']]);

        self::assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        self::assertSame(
            2,
            substr_count($commandTester->getDisplay(), 'WARNING: No listener is registered for the Merconis hook "einvoicingBackfillItemUnitCode".')
        );
        self::assertStringContainsString('Unit codes added with --execute are never overwritten by a later run.', $commandTester->getDisplay());
        self::assertSame([], $this->loggedWarnings->getArrayCopy());
    }

    /**
     * Ohne Callback des Hooks für den Einheitencode warnt der Befehl mit
     * `--execute`, schreibt einen Hinweis ins Systemprotokoll und trägt die
     * Werte trotzdem nach.
     */
    public function testMissingUnitCodeHookListenerIsWarnedAndLoggedOnExecutionWhileValuesAreWritten(): void
    {
        $orderId = $this->insertOrderWithoutSnapshot();

        $commandTester = $this->executeCommand(['--order-id' => [(string) $orderId], '--execute' => true]);

        self::assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        self::assertStringContainsString('WARNING: No listener is registered for the Merconis hook "einvoicingBackfillItemUnitCode".', $commandTester->getDisplay());
        self::assertCount(1, $this->loggedWarnings);
        self::assertStringContainsString(
            'runs with --execute, but no listener is registered for the Merconis hook "einvoicingBackfillItemUnitCode"',
            $this->loggedWarnings[0]
        );
        self::assertSame('KGM', EInvoicingSnapshotBackfillTestSupport::readSnapshot($this->connection, $orderId)['items'][1]['einvoicingUnitCode']);
    }

    public function testExecutionWritesSystemLogEntryAndMarksTheOrderWithTheTimeOfTheBackfill(): void
    {
        $orderId = $this->insertOrderWithoutSnapshot();

        $commandTester = $this->executeCommand(['--order-number' => ['202612121'], '--execute' => true]);

        $orderRow = $this->connection->fetchAssociative('SELECT * FROM tl_ls_shop_orders WHERE id = ?', [$orderId]);
        self::assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        self::assertSame((new DateTimeImmutable(self::NOW))->getTimestamp(), (int) $orderRow['einvoicingSnapshotBackfilledAt']);
        self::assertCount(1, $this->loggedInfos);
        self::assertStringStartsWith(
            sprintf('MERCONIS E-INVOICING: The e-invoicing snapshot of order "202612121" (ID %d) was backfilled by the console command. Added values: order paymentMethod_einvoicingPaymentMeansCode = "58", ', $orderId),
            $this->loggedInfos[0]
        );
        self::assertStringEndsWith('Values not determinable: (none).', $this->loggedInfos[0]);
        self::assertStringContainsString('Added 9 value(s) and marked the order as backfilled.', $commandTester->getDisplay());
    }

    public function testOrderWithoutValuesToAddIsNeitherWrittenNorMarked(): void
    {
        $orderId = $this->insertOrderWithoutSnapshot();
        $this->executeCommand(['--order-id' => [(string) $orderId], '--execute' => true]);
        $this->connection->update('tl_ls_shop_orders', ['einvoicingSnapshotBackfilledAt' => null], ['id' => $orderId]);
        $this->loggedInfos->exchangeArray([]);

        $commandTester = $this->executeCommand(['--order-id' => [(string) $orderId], '--execute' => true]);

        self::assertStringContainsString('Nothing to add; the order is unchanged.', $commandTester->getDisplay());
        self::assertNull($this->connection->fetchOne('SELECT einvoicingSnapshotBackfilledAt FROM tl_ls_shop_orders WHERE id = ?', [$orderId]));
        self::assertSame([], $this->loggedInfos->getArrayCopy());
    }

    public function testNoProcessingWithoutExplicitSelection(): void
    {
        $this->insertOrderWithoutSnapshot();
        $tablesBefore = EInvoicingSnapshotBackfillTestSupport::dumpTables($this->connection);

        $commandTester = $this->executeCommand(['--execute' => true]);

        self::assertSame(Command::FAILURE, $commandTester->getStatusCode());
        self::assertStringContainsString('No order selected. Pass at least one --order-number or --order-id.', $commandTester->getDisplay());
        self::assertSame($tablesBefore, EInvoicingSnapshotBackfillTestSupport::dumpTables($this->connection));
    }

    public function testUnknownOrderFailsWhileTheOtherSelectedOrdersAreProcessed(): void
    {
        $orderId = $this->insertOrderWithoutSnapshot();

        $commandTester = $this->executeCommand(['--order-number' => ['999'], '--order-id' => ['abc', (string) $orderId], '--execute' => true]);

        self::assertSame(Command::FAILURE, $commandTester->getStatusCode());
        self::assertStringContainsString('Order 999: not found.', $commandTester->getDisplay());
        self::assertStringContainsString('Order ID abc: not found.', $commandTester->getDisplay());
        self::assertStringContainsString('2 of 3 selected order(s) failed.', $commandTester->getDisplay());
        self::assertSame('58', EInvoicingSnapshotBackfillTestSupport::readSnapshot($this->connection, $orderId)['order']['paymentMethod_einvoicingPaymentMeansCode']);
    }

    public function testUnreadableExtendedInfoFailsTheOrderWithoutWriting(): void
    {
        $orderId = $this->insertOrderWithoutSnapshot();
        $this->connection->update('tl_ls_shop_orders_items', ['extendedInfo' => 'a:1:{broken'], ['pid' => $orderId, 'itemPosition' => 2]);
        $tablesBefore = EInvoicingSnapshotBackfillTestSupport::dumpTables($this->connection);

        $commandTester = $this->executeCommand(['--order-id' => [(string) $orderId], '--execute' => true]);

        self::assertSame(Command::FAILURE, $commandTester->getStatusCode());
        self::assertStringContainsString(
            'the snapshot values could not be derived, no value was written for this order: The stored extendedInfo of item 2',
            $commandTester->getDisplay()
        );
        self::assertSame($tablesBefore, EInvoicingSnapshotBackfillTestSupport::dumpTables($this->connection));
        self::assertCount(1, $this->loggedErrors);
        self::assertStringStartsWith(
            sprintf('MERCONIS E-INVOICING: Backfilling the e-invoicing snapshot of the order with the ID %d failed while deriving the snapshot values.', $orderId),
            $this->loggedErrors[0]
        );
    }

    /**
     * Scheitert die Ableitung, nennt der Fehlereintrag im Systemprotokoll eine
     * nach Bestellnummer ausgewählte Bestellung mit ihrer Nummer; der
     * Trockenlauf schreibt keinen Fehlereintrag.
     */
    public function testDerivationFailureIsLoggedWithTheOrderNumberOnExecutionOnly(): void
    {
        $orderId = $this->insertOrderWithoutSnapshot();
        $this->connection->update('tl_ls_shop_orders_items', ['extendedInfo' => 'a:1:{broken'], ['pid' => $orderId, 'itemPosition' => 2]);

        $dryRunExitCode = $this->executeCommand(['--order-number' => ['202612121']])->getStatusCode();

        self::assertSame(Command::FAILURE, $dryRunExitCode);
        self::assertSame([], $this->loggedErrors->getArrayCopy());

        $this->executeCommand(['--order-number' => ['202612121'], '--execute' => true]);

        self::assertCount(1, $this->loggedErrors);
        self::assertStringContainsString(
            sprintf('of order "202612121" (ID %d) failed while deriving the snapshot values. No value was written for this order.', $orderId),
            $this->loggedErrors[0]
        );
    }

    /**
     * Scheitert der Eintrag ins Systemprotokoll nach dem Commit, meldet die
     * Konsole die geschriebenen Werte und den fehlenden Eintrag; die Bestellung
     * gilt nicht als gescheitert und nicht als ungeschrieben.
     */
    public function testFailingSystemLogEntryAfterTheCommitIsNotReportedAsWriteFailure(): void
    {
        $orderId = $this->insertOrderWithoutSnapshot();
        $this->infoLogFails = true;

        $commandTester = $this->executeCommand(['--order-id' => [(string) $orderId], '--execute' => true]);

        $display = $commandTester->getDisplay();
        self::assertSame(Command::FAILURE, $commandTester->getStatusCode());
        self::assertStringContainsString('Added 9 value(s) and marked the order as backfilled.', $display);
        self::assertStringContainsString('the values were written, but the system log entry could not be written: log table unavailable', $display);
        self::assertStringContainsString('1 order(s) were written and marked as backfilled, but their system log entry is missing.', $display);
        self::assertStringNotContainsString('no value was written', $display);
        self::assertStringNotContainsString('selected order(s) failed', $display);
        self::assertSame([], $this->loggedErrors->getArrayCopy());
        self::assertSame('58', EInvoicingSnapshotBackfillTestSupport::readSnapshot($this->connection, $orderId)['order']['paymentMethod_einvoicingPaymentMeansCode']);
        self::assertSame(
            (new DateTimeImmutable(self::NOW))->getTimestamp(),
            (int) $this->connection->fetchOne('SELECT einvoicingSnapshotBackfilledAt FROM tl_ls_shop_orders WHERE id = ?', [$orderId])
        );
    }

    /**
     * Wirft der Log-Handler beim Fehlereintrag einer gescheiterten Bestellung
     * (Ableitung bzw. Schreiben), meldet die Konsole die Bestellung und den
     * fehlenden Fehlereintrag; die übrigen Bestellungen werden weiter
     * verarbeitet, und der Exit-Code bleibt ungleich 0.
     */
    public function testThrowingFailureLogHandlerDoesNotStopTheRemainingOrders(): void
    {
        $derivationFailingOrderId = $this->insertOrderWithoutSnapshot('202612121');
        $writeFailingOrderId = $this->insertOrderWithoutSnapshot('202612122');
        $succeedingOrderId = $this->insertOrderWithoutSnapshot('202612123');
        $this->connection->update('tl_ls_shop_orders_items', ['extendedInfo' => 'a:1:{broken'], ['pid' => $derivationFailingOrderId, 'itemPosition' => 2]);
        $this->connection->executeStatement(sprintf(
            'CREATE TRIGGER fail_item_update BEFORE UPDATE ON tl_ls_shop_orders_items WHEN OLD.pid = %d AND OLD.itemPosition = 2
             BEGIN SELECT RAISE(ABORT, \'simulated item write failure\'); END',
            $writeFailingOrderId
        ));
        $this->errorLogFails = true;

        $commandTester = $this->executeCommand([
            '--order-id' => [(string) $derivationFailingOrderId, (string) $writeFailingOrderId, (string) $succeedingOrderId],
            '--execute' => true,
        ]);

        $display = $commandTester->getDisplay();
        self::assertSame(Command::FAILURE, $commandTester->getStatusCode());
        self::assertStringContainsString(
            sprintf('Order ID %d (ID %d): the snapshot values could not be derived, no value was written for this order', $derivationFailingOrderId, $derivationFailingOrderId),
            $display
        );
        self::assertStringContainsString(
            sprintf('Order ID %d (ID %d): the failure could not be written to the system log: error log handler unavailable', $derivationFailingOrderId, $derivationFailingOrderId),
            $display
        );
        self::assertStringContainsString(
            sprintf('Order 202612122 (ID %d): writing failed, no value was written for this order', $writeFailingOrderId),
            $display
        );
        self::assertStringContainsString(
            sprintf('Order 202612122 (ID %d): the failure could not be written to the system log: error log handler unavailable', $writeFailingOrderId),
            $display
        );
        self::assertSame(1, substr_count($display, 'Added 9 value(s) and marked the order as backfilled.'));
        self::assertStringContainsString('2 of 3 selected order(s) failed.', $display);
        self::assertSame('58', EInvoicingSnapshotBackfillTestSupport::readSnapshot($this->connection, $succeedingOrderId)['order']['paymentMethod_einvoicingPaymentMeansCode']);
        self::assertNull($this->connection->fetchOne('SELECT einvoicingSnapshotBackfilledAt FROM tl_ls_shop_orders WHERE id = ?', [$writeFailingOrderId]));
        self::assertCount(1, $this->loggedInfos);
    }

    /**
     * Eine doppelt ausgewählte Bestellung wird einmal verarbeitet und einmal
     * gezählt, auch eine doppelt genannte unbekannte Bestellung.
     */
    public function testOrderSelectedTwiceIsProcessedAndCountedOnce(): void
    {
        $orderId = $this->insertOrderWithoutSnapshot();

        $commandTester = $this->executeCommand([
            '--order-number' => ['202612121', '999', '999'],
            '--order-id' => [(string) $orderId],
            '--execute' => true,
        ]);

        $display = $commandTester->getDisplay();
        self::assertSame(Command::FAILURE, $commandTester->getStatusCode());
        self::assertSame(1, substr_count($display, 'Order 999: not found.'));
        self::assertStringContainsString('Order 999: selected more than once, processed only once.', $display);
        self::assertStringContainsString(sprintf('Order ID %d: selected more than once, processed only once.', $orderId), $display);
        self::assertSame(1, substr_count($display, 'Added 9 value(s) and marked the order as backfilled.'));
        self::assertStringContainsString('1 of 2 selected order(s) failed.', $display);
        self::assertCount(1, $this->loggedInfos);
    }

    public function testOrdersDcaShowsTheBackfillMarkReadOnlyWithLanguageKeys(): void
    {
        $ordersDcaContents = (string) file_get_contents(__DIR__ . '/../../src/Resources/contao/dca/tl_ls_shop_orders.php');

        self::assertStringContainsString("einvoicingDebtorIban,\n\t\t\teinvoicingSnapshotBackfilledAt;", $ordersDcaContents);
        self::assertMatchesRegularExpression(
            "/'einvoicingSnapshotBackfilledAt' => array\\(.*?'eval' => array\\('rgxp' => 'datim', 'readonly' => true, 'disabled' => true, [^)]*\\),\\s*'sql'\\s*=> \"int\\(10\\) unsigned NULL\"/s",
            $ordersDcaContents
        );

        $languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $originalLanguageStrings = $GLOBALS['TL_LANG'] ?? null;

        try {
            foreach (['de', 'en'] as $language) {
                $GLOBALS['TL_LANG'] = [];
                require __DIR__ . '/../../src/Resources/contao/languages/' . $language . '/tl_ls_shop_orders.php';

                self::assertCount(2, $GLOBALS['TL_LANG']['tl_ls_shop_orders']['einvoicingSnapshotBackfilledAt']);
            }
        } finally {
            if ($languageStringsExisted) {
                $GLOBALS['TL_LANG'] = $originalLanguageStrings;
            } else {
                unset($GLOBALS['TL_LANG']);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function shopSettings(): array
    {
        return [
            'ls_shop_country' => 'de',
            'ls_shop_ownVATID' => 'DE123456789',
            'ls_shop_euCountrycodes' => implode(',', EInvoicingCodeLists::DEFAULT_EU_COUNTRIES),
            'ls_shop_einvoicingSellerCreditorId' => 'DE98ZZZ09999999999',
        ];
    }

    /**
     * @param array<string, string> $orderColumns
     * @param array<string, mixed>  $firstItemExtendedInfo
     */
    private function insertOrderWithoutSnapshot(
        string $orderNumber = '202612121',
        array $orderColumns = [],
        array $firstItemExtendedInfo = [],
        int $secondItemTaxClassId = self::TAX_CLASS_ZERO_RATED,
    ): int {
        return EInvoicingSnapshotBackfillTestSupport::insertOrder(
            $this->connection,
            $orderColumns + $this->orderRow($orderNumber, self::TAX_CLASS_STANDARD, '19'),
            $this->customerData(['country' => 'de', 'VATID' => '']),
            [
                $this->itemRow('7-0', 'ART-7', self::TAX_CLASS_STANDARD, '19', $firstItemExtendedInfo + ['_code' => 'ART-7', 'otherKey' => 'kept']),
                $this->itemRow('8-3', 'ART-8', $secondItemTaxClassId, '0', ['_code' => 'ART-8']),
            ]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function orderRow(string $orderNumber, int $chargeTaxClassId, string $chargeTaxRate): array
    {
        $chargeTaxedWith = serialize([$chargeTaxClassId => ['taxRate' => $chargeTaxRate, 'amountTaxedHerewith' => '4.90']]);

        return [
            'orderNr' => $orderNumber,
            'orderIdentificationHash' => 'hash-' . $orderNumber,
            'customerNr' => self::MEMBER_ID,
            'paymentMethod_id' => self::PAYMENT_METHOD_ID,
            'paymentMethod_amount' => '2.50',
            'paymentMethod_amountTaxedWith' => $chargeTaxedWith,
            'shippingMethod_amount' => '4.90',
            'shippingMethod_amountTaxedWith' => $chargeTaxedWith,
            'totalValueOfGoodsTaxedWith' => serialize([]),
            'couponsUsed' => serialize([]),
            'totalTaxedWith' => serialize([]),
            'tax' => serialize([]),
        ];
    }

    /**
     * @param array<string, string> $personalData
     *
     * @return array<string, array<string, string>>
     */
    private function customerData(array $personalData): array
    {
        return [
            'personalData' => $personalData + ['firstname' => 'Erika', 'lastname' => 'Muster'],
            'personalData_originalOptionValues' => ['country' => $personalData['country']],
        ];
    }

    /**
     * @param array<string, mixed> $extendedInfo
     *
     * @return array<string, mixed>
     */
    private function itemRow(string $productVariantId, string $articleNumber, int $taxClassId, string $taxPercentage, array $extendedInfo): array
    {
        return [
            'productVariantID' => $productVariantId,
            'artNr' => $articleNumber,
            'isVariant' => '',
            'taxClass' => $taxClassId,
            'taxPercentage' => $taxPercentage,
            'extendedInfo' => $extendedInfo,
        ];
    }

    private function product(int $productId): object
    {
        return new class($productId) {
            public function __construct(public int $ls_ID)
            {
            }
        };
    }

    private function repository(): EInvoicingSnapshotBackfillOrderRepository
    {
        return new EInvoicingSnapshotBackfillOrderRepository($this->connection);
    }

    private function backfiller(): EInvoicingSnapshotBackfiller
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function (string $message): void {
            if ($this->infoLogFails) {
                throw new \RuntimeException('log table unavailable');
            }

            $this->loggedInfos->append($message);
        });
        $logger->method('error')->willReturnCallback(function (string $message): void {
            if ($this->errorLogFails) {
                throw new \RuntimeException('error log handler unavailable');
            }

            $this->loggedErrors->append($message);
        });
        $logger->method('warning')->willReturnCallback(function (string $message): void {
            $this->loggedWarnings->append($message);
        });

        return new EInvoicingSnapshotBackfiller(
            $this->repository(),
            new EInvoicingSnapshotDeriver($this->recordLoader),
            EInvoicingSnapshotBackfillTestSupport::configureFramework($this->createMock(ContaoFramework::class)),
            $logger
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function executeCommand(array $input): CommandTester
    {
        $commandTester = new CommandTester(new EInvoiceSnapshotBackfillCommand(
            $this->backfiller(),
            $this->repository(),
            $this->createMock(ContaoFramework::class),
            new MockClock(new DateTimeImmutable(self::NOW))
        ));
        $commandTester->execute($input);

        return $commandTester;
    }
}
