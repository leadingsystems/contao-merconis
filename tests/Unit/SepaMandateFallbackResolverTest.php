<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Monolog\ContaoContext;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SepaMandateFallback;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SepaMandateFallbackResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingEntryPoint;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFailureTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * Verhaltensregel zum Rückgriff auf die Mandatsdaten des Mitglieds
 * (Patch-Thema OA-13): Auslöser, paarweiser Rückgriff, Gastbestellung,
 * Zurückschreiben, Protokoll und Fehler beim Zurückschreiben.
 */
final class SepaMandateFallbackResolverTest extends TestCase
{
    private const ORDER_ID = 91;

    private const ORDER_NUMBER = '2026113091';

    private const ORDER_IDENTIFICATION_HASH = 'order-hash-91';

    private const MEMBER_ID = 2;

    private const MEMBER_MANDATE_REFERENCE = 'MANDATE-2026-0002';

    private const MEMBER_DEBTOR_IBAN = 'DE44500105175407324931';

    private bool $languageStringsExisted = false;

    private mixed $originalLanguageStrings = null;

    private mixed $originalMerconisGlobals = null;

    /**
     * @var list<array{level: string, message: string, context: array<string, mixed>}>
     */
    private array $logEntries = [];

    private MockObject&Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $this->originalLanguageStrings = $GLOBALS['TL_LANG'] ?? null;
        $this->originalMerconisGlobals = $GLOBALS['merconis_globals'] ?? null;
        EInvoicingLanguageFileLoaderStub::reset();
        $this->connection = $this->createMock(Connection::class);
    }

    protected function tearDown(): void
    {
        if ($this->languageStringsExisted) {
            $GLOBALS['TL_LANG'] = $this->originalLanguageStrings;
        } else {
            unset($GLOBALS['TL_LANG']);
        }

        if ($this->originalMerconisGlobals === null) {
            unset($GLOBALS['merconis_globals']);
        } else {
            $GLOBALS['merconis_globals'] = $this->originalMerconisGlobals;
        }

        EInvoicingLanguageFileLoaderStub::reset();

        parent::tearDown();
    }

    /**
     * @dataProvider snapshotWithoutFallbackProvider
     *
     * @param array<string, mixed> $orderOverrides
     */
    public function testSnapshotAppliesWithoutMemberLookup(array $orderOverrides): void
    {
        $this->connection->expects(self::never())->method('fetchAssociative');

        self::assertNull($this->createResolver()->resolve($this->createOrderData($orderOverrides)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function snapshotWithoutFallbackProvider(): iterable
    {
        yield 'Zahlungsart-Code 58' => [[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY => '58']];
        yield 'Zahlungsart-Code fehlt im Snapshot' => [[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY => '']];
        yield 'vollständiges Snapshot-Paar' => [[
            EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY => 'MANDATE-SNAPSHOT',
            EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY => 'DE89370400440532013000',
        ]];
        yield 'Gastbestellung mit leerer Kundennummer' => [['customerNr' => '']];
        yield 'Gastbestellung mit Kundennummer 0' => [['customerNr' => '0']];
    }

    public function testMissingMemberRecordMeansNoFallback(): void
    {
        $this->connection
            ->expects(self::once())
            ->method('fetchAssociative')
            ->with(self::stringContains('`tl_member`'), [self::MEMBER_ID])
            ->willReturn(false);

        self::assertNull($this->createResolver()->resolve($this->createOrderData()));
    }

    public function testEmptySnapshotIsReplacedByTheCompleteMemberPair(): void
    {
        $this->expectMemberRecord(self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN);
        $orderData = $this->createOrderData();

        $sepaMandateFallback = $this->createResolver()->resolve($orderData);

        self::assertInstanceOf(SepaMandateFallback::class, $sepaMandateFallback);
        self::assertTrue($sepaMandateFallback->isMemberPairComplete());
        self::assertSame(self::ORDER_ID, $sepaMandateFallback->orderId);
        self::assertSame(self::ORDER_NUMBER, $sepaMandateFallback->orderNumber);
        self::assertSame(self::MEMBER_ID, $sepaMandateFallback->memberId);
        self::assertNull($sepaMandateFallback->snapshotMandateReference);
        self::assertNull($sepaMandateFallback->snapshotDebtorIban);

        $effectiveOrderData = $sepaMandateFallback->applyToOrderData($orderData);

        self::assertSame(self::MEMBER_MANDATE_REFERENCE, $effectiveOrderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY]);
        self::assertSame(self::MEMBER_DEBTOR_IBAN, $effectiveOrderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY]);
    }

    public function testHalfSnapshotPairIsReplacedAsAWhole(): void
    {
        $this->expectMemberRecord(self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN);
        $orderData = $this->createOrderData([
            EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY => 'MANDATE-SNAPSHOT-OLD',
        ]);

        $sepaMandateFallback = $this->createResolver()->resolve($orderData);

        self::assertInstanceOf(SepaMandateFallback::class, $sepaMandateFallback);
        self::assertSame('MANDATE-SNAPSHOT-OLD', $sepaMandateFallback->snapshotMandateReference);
        self::assertNull($sepaMandateFallback->snapshotDebtorIban);

        $effectiveOrderData = $sepaMandateFallback->applyToOrderData($orderData);

        self::assertSame(self::MEMBER_MANDATE_REFERENCE, $effectiveOrderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY]);
        self::assertSame(self::MEMBER_DEBTOR_IBAN, $effectiveOrderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY]);
    }

    public function testIncompleteMemberPairIsNeverMixedWithSnapshotValues(): void
    {
        $this->expectMemberRecord('', self::MEMBER_DEBTOR_IBAN);
        $orderData = $this->createOrderData([
            EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY => 'MANDATE-SNAPSHOT-OLD',
        ]);

        $sepaMandateFallback = $this->createResolver()->resolve($orderData);

        self::assertInstanceOf(SepaMandateFallback::class, $sepaMandateFallback);
        self::assertFalse($sepaMandateFallback->isMemberPairComplete());

        $effectiveOrderData = $sepaMandateFallback->applyToOrderData($orderData);

        self::assertSame('', $effectiveOrderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY]);
        self::assertSame(self::MEMBER_DEBTOR_IBAN, $effectiveOrderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY]);
    }

    public function testWriteBackStoresTheMemberPairLogsItAndClearsTheOrderCache(): void
    {
        $GLOBALS['merconis_globals']['order'][self::ORDER_ID] = ['cached' => true];
        $GLOBALS['merconis_globals']['order'][self::ORDER_IDENTIFICATION_HASH] = ['cached' => true];
        $this->connection
            ->expects(self::once())
            ->method('update')
            ->with(
                'tl_ls_shop_orders',
                [
                    EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_COLUMN => self::MEMBER_MANDATE_REFERENCE,
                    EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_COLUMN => self::MEMBER_DEBTOR_IBAN,
                ],
                ['id' => self::ORDER_ID]
            )
            ->willReturn(1);

        $this->createResolver()->writeBackToOrderSnapshot(
            $this->createFallback(self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN, null, null),
            EInvoicingEntryPoint::MANUAL_GENERATION
        );

        self::assertSame(
            [[
                'level' => LogLevel::INFO,
                'message' => 'MERCONIS E-INVOICING: The SEPA mandate data of order "2026113091" was taken from member 2 and written back to the order snapshot. Entry point: manual generation. Taken over: mandate reference (BT-89) "MANDATE-2026-0002", buyer IBAN (BT-91) "DE44500105175407324931". Previous snapshot values: mandate reference "", buyer IBAN "".',
                'contaoAction' => ContaoContext::GENERAL,
            ]],
            $this->describeLogEntries()
        );
        self::assertArrayNotHasKey(self::ORDER_ID, $GLOBALS['merconis_globals']['order']);
        self::assertArrayNotHasKey(self::ORDER_IDENTIFICATION_HASH, $GLOBALS['merconis_globals']['order']);
    }

    public function testWriteBackLogsThePreviousValuesOfAHalfSnapshotPair(): void
    {
        $this->connection->method('update')->willReturn(1);

        $this->createResolver()->writeBackToOrderSnapshot(
            $this->createFallback(self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN, 'MANDATE-SNAPSHOT-OLD', null),
            EInvoicingEntryPoint::MESSAGE_DISPATCH
        );

        self::assertCount(1, $this->logEntries);
        self::assertStringContainsString('Entry point: message dispatch.', $this->logEntries[0]['message']);
        self::assertStringContainsString(
            'Previous snapshot values: mandate reference "MANDATE-SNAPSHOT-OLD", buyer IBAN "".',
            $this->logEntries[0]['message']
        );
    }

    public function testIncompleteMemberPairIsNeverWrittenBack(): void
    {
        $this->connection->expects(self::never())->method('update');

        $this->createResolver()->writeBackToOrderSnapshot(
            $this->createFallback(self::MEMBER_MANDATE_REFERENCE, null, null, null),
            EInvoicingEntryPoint::MANUAL_GENERATION
        );

        self::assertSame([], $this->logEntries);
    }

    public function testDatabaseFailureDuringWriteBackIsLoggedAndNotRethrown(): void
    {
        $GLOBALS['merconis_globals']['order'][self::ORDER_ID] = ['cached' => true];
        $this->connection
            ->method('update')
            ->willThrowException(new DbalException('Lock wait timeout exceeded'));

        $this->createResolver()->writeBackToOrderSnapshot(
            $this->createFallback(self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN, null, null),
            EInvoicingEntryPoint::MESSAGE_DISPATCH
        );

        self::assertSame(
            [[
                'level' => LogLevel::ERROR,
                'message' => 'MERCONIS E-INVOICING: The SEPA mandate data of order "2026113091" taken from member 2 could not be written back to the order snapshot. The generated e-invoice is not affected. Entry point: message dispatch. Values not written: mandate reference (BT-89) "MANDATE-2026-0002", buyer IBAN (BT-91) "DE44500105175407324931". Failure reasons: [EINVOICING_RUNTIME_ERROR] An unexpected error occurred during e-invoice generation: Lock wait timeout exceeded',
                'contaoAction' => ContaoContext::ERROR,
            ]],
            $this->describeLogEntries()
        );
        self::assertArrayHasKey(self::ORDER_ID, $GLOBALS['merconis_globals']['order']);
    }

    public function testWriteBackWithoutAffectedOrderRecordIsLoggedAsFailure(): void
    {
        $this->connection->method('update')->willReturn(0);

        $this->createResolver()->writeBackToOrderSnapshot(
            $this->createFallback(self::MEMBER_MANDATE_REFERENCE, self::MEMBER_DEBTOR_IBAN, null, null),
            EInvoicingEntryPoint::MANUAL_GENERATION
        );

        self::assertCount(1, $this->logEntries);
        self::assertSame(LogLevel::ERROR, $this->logEntries[0]['level']);
        self::assertStringEndsWith(
            'Failure reasons: [EINVOICING_ORDER_ID_NOT_FOUND] No order with the ID 91 was found.',
            $this->logEntries[0]['message']
        );
    }

    private function expectMemberRecord(string $mandateReference, string $debtorIban): void
    {
        $this->connection
            ->expects(self::once())
            ->method('fetchAssociative')
            ->with(self::stringContains('`tl_member`'), [self::MEMBER_ID])
            ->willReturn([
                EInvoicingSnapshotFields::MEMBER_MANDATE_REFERENCE_FIELD => $mandateReference,
                EInvoicingSnapshotFields::MEMBER_DEBTOR_IBAN_FIELD => $debtorIban,
            ]);
    }

    /**
     * @param array<string, mixed> $orderOverrides
     *
     * @return array<string, mixed>
     */
    private function createOrderData(array $orderOverrides = []): array
    {
        return array_replace(
            [
                'id' => (string) self::ORDER_ID,
                'orderNr' => self::ORDER_NUMBER,
                'orderIdentificationHash' => self::ORDER_IDENTIFICATION_HASH,
                'customerNr' => (string) self::MEMBER_ID,
                EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY => '59',
                EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY => '',
                EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY => '',
            ],
            $orderOverrides
        );
    }

    private function createFallback(
        ?string $memberMandateReference,
        ?string $memberDebtorIban,
        ?string $snapshotMandateReference,
        ?string $snapshotDebtorIban,
    ): SepaMandateFallback {
        return new SepaMandateFallback(
            self::ORDER_ID,
            self::ORDER_NUMBER,
            self::ORDER_IDENTIFICATION_HASH,
            self::MEMBER_ID,
            $memberMandateReference,
            $memberDebtorIban,
            $snapshotMandateReference,
            $snapshotDebtorIban
        );
    }

    /**
     * @return list<array{level: string, message: string, contaoAction: string|null}>
     */
    private function describeLogEntries(): array
    {
        return array_map(
            static fn (array $logEntry): array => [
                'level' => $logEntry['level'],
                'message' => $logEntry['message'],
                'contaoAction' => ($logEntry['context']['contao'] ?? null) instanceof ContaoContext
                    ? $logEntry['context']['contao']->getAction()
                    : null,
            ],
            $this->logEntries
        );
    }

    private function createResolver(): SepaMandateFallbackResolver
    {
        $framework = EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class));
        $logEntries = &$this->logEntries;

        $logger = new class($logEntries) extends AbstractLogger {
            /**
             * @param list<array{level: string, message: string, context: array<string, mixed>}> $logEntries
             */
            public function __construct(private array &$logEntries)
            {
            }

            public function log($level, $message, array $context = []): void
            {
                $this->logEntries[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        return new SepaMandateFallbackResolver(
            $this->connection,
            $logger,
            new EInvoicingFailureReasonFormatter($framework)
        );
    }
}
