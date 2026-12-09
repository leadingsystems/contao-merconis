<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\Command\EInvoiceExportCommand;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\InvoiceMessageDispatchContext;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingDocumentWriter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFailureReporter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingMessageTypeContext;
use LeadingSystems\MerconisBundle\EInvoicing\Service\IssuedEInvoiceFinder;
use LeadingSystems\MerconisBundle\EInvoicing\Service\OrderEInvoicingDocumentGenerator;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFailureTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingRecordingFailureReporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

/**
 * Ablauf und Fehlerausgabe des Console-Befehls ohne Erzeugung; die
 * Ausgabeformen mit echter Erzeugung prüft
 * `EInvoiceExportCommandOutputFormatTest`.
 */
final class EInvoiceExportCommandTest extends TestCase
{
    private const NOW = '2026-12-03 10:00:00';

    private string $projectDir;

    private bool $languageStringsExisted = false;

    private mixed $originalLanguageStrings = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = sys_get_temp_dir() . '/merconis-einvoice-command-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);

        $this->languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $this->originalLanguageStrings = $GLOBALS['TL_LANG'] ?? null;
        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingConfigStub::$values = ['ls_shop_ownEmailAddress' => 'shop@example.org'];
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);

        if ($this->languageStringsExisted) {
            $GLOBALS['TL_LANG'] = $this->originalLanguageStrings;
        } else {
            unset($GLOBALS['TL_LANG']);
        }

        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingConfigStub::$values = [];

        parent::tearDown();
    }

    public function testRecordIsBuiltWithTheOrderNumberFallbackAndTheTimeOfTheClock(): void
    {
        $documentGenerator = $this->createMock(OrderEInvoicingDocumentGenerator::class);
        $documentGenerator
            ->expects(self::once())
            ->method('buildInvoiceRecordForOrderNumber')
            ->with('ORDER-1001', null, new DateTimeImmutable(self::NOW))
            ->willThrowException(EInvoicingGenerationException::forReason(EInvoicingErrorCode::ORDER_NOT_FOUND, ['orderNumber' => 'ORDER-1001']));

        $commandTester = new CommandTester($this->createCommand($documentGenerator, $this->createMock(EInvoicingFailureReporter::class)));

        self::assertSame(Command::FAILURE, $commandTester->execute(['order-number' => ' ORDER-1001 ']));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidFormatProvider(): iterable
    {
        yield 'other value' => ['pdf'];
        yield 'upper case' => ['XML'];
        yield 'empty value' => [''];
    }

    /**
     * @dataProvider invalidFormatProvider
     */
    #[DataProvider('invalidFormatProvider')]
    public function testInvalidFormatIsReportedWithoutGenerationAndWithoutFile(string $format): void
    {
        $documentGenerator = $this->createMock(OrderEInvoicingDocumentGenerator::class);
        $documentGenerator->expects(self::never())->method('buildInvoiceRecordForOrderNumber');
        $documentGenerator->expects(self::never())->method('generateFromInvoiceRecord');
        $documentGenerator->expects(self::never())->method('generateXmlFromInvoiceRecord');
        [$failureReporter, $loggedErrors] = $this->createRecordingFailureReporter();

        $commandTester = new CommandTester($this->createCommand($documentGenerator, $failureReporter));
        $exitCode = $commandTester->execute(['order-number' => 'ORDER-404', '--format' => $format]);

        $expectedReason = '[EINVOICING_INVALID_OUTPUT_FORMAT] The output format "' . $format . '" is invalid. '
            . 'Allowed are "hybrid" and "xml" in the flexible parameter "einvoicingOutputFormat" of the message model, '
            . 'and "hybrid", "xml" and "both" in the option --format of the console command.';

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame(['Export failed for order "ORDER-404".', $expectedReason], $this->displayLines($commandTester));
        self::assertSame(
            ['MERCONIS E-INVOICING: Failed to generate the e-invoice for order "ORDER-404". Entry point: manual generation. Failure reasons: ' . $expectedReason],
            $loggedErrors->getArrayCopy()
        );
        self::assertSame([], $failureReporter->sentEmails);
        self::assertDirectoryDoesNotExist($this->projectDir . '/files/einvoice-export');
    }

    public function testFormatOptionDefaultsToBothAndNamesTheValues(): void
    {
        $formatOption = $this->createCommand(
            $this->createMock(OrderEInvoicingDocumentGenerator::class),
            $this->createMock(EInvoicingFailureReporter::class)
        )->getDefinition()->getOption('format');

        self::assertSame('both', $formatOption->getDefault());
        self::assertSame(
            'Output format: "hybrid" (hybrid PDF only), "xml" (pure CII XML only) or "both" (both files).',
            $formatOption->getDescription()
        );
    }

    /**
     * @return iterable<string, array{0: array<string, string>}>
     */
    public static function alreadyIssuedInputProvider(): iterable
    {
        yield 'same invoice number' => [['--invoice-number' => '2026120331']];
        yield 'other invoice number' => [['--invoice-number' => '2026120399']];
        yield 'without invoice number' => [[]];
        yield 'format hybrid' => [['--invoice-number' => '2026120331', '--format' => 'hybrid']];
        yield 'format xml' => [['--format' => 'xml']];
        yield 'format both' => [['--invoice-number' => '2026120399', '--format' => 'both']];
    }

    /**
     * Duplikatschutz (`spec/product/27-e-invoicing.md`, Abschnitt 3.6,
     * "Bereits ausgestellte Rechnung"; Impl 0035).
     *
     * @dataProvider alreadyIssuedInputProvider
     *
     * @param array<string, string> $options
     */
    #[DataProvider('alreadyIssuedInputProvider')]
    public function testAlreadyIssuedEInvoiceIsRejectedWithAllPathsWithoutGenerationAndWithoutFile(array $options): void
    {
        $documentGenerator = $this->createMock(OrderEInvoicingDocumentGenerator::class);
        $documentGenerator->expects(self::never())->method('buildInvoiceRecordForOrderNumber');
        $documentGenerator->expects(self::never())->method('generateFromInvoiceRecord');
        $documentGenerator->expects(self::never())->method('generateXmlFromInvoiceRecord');
        [$failureReporter, $loggedErrors] = $this->createRecordingFailureReporter();
        $generatedFiles = 'files/merconisfiles/dynamicAttachmentFiles/generatedFiles/';

        $commandTester = new CommandTester($this->createCommand($documentGenerator, $failureReporter, [
            serialize([$generatedFiles . 'invoice-2026120331-zugferd.pdf', $generatedFiles . 'invoice_2026120331.pdf']),
            serialize([$generatedFiles . 'invoice-2026120331-1a2b3c4d.xml']),
        ]));
        $exitCode = $commandTester->execute(['order-number' => '20261203114'] + $options);

        $expectedReason = '[EINVOICING_ALREADY_ISSUED] An e-invoice has already been sent for this order: '
            . $generatedFiles . 'invoice-2026120331-zugferd.pdf, ' . $generatedFiles . 'invoice-2026120331-1a2b3c4d.xml. '
            . 'The stored file serves as the duplicate. No further e-invoice is generated, neither with a different invoice number nor without an invoice number.';

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame(['Export failed for order "20261203114".', $expectedReason], $this->displayLines($commandTester));
        self::assertSame(
            ['MERCONIS E-INVOICING: Failed to generate the e-invoice for order "20261203114". Entry point: manual generation. Failure reasons: ' . $expectedReason],
            $loggedErrors->getArrayCopy()
        );
        self::assertSame([], $failureReporter->sentEmails);
        self::assertDirectoryDoesNotExist($this->projectDir . '/files/einvoice-export');
    }

    public function testMessageWithoutEInvoiceFileLeavesTheGenerationPossible(): void
    {
        $documentGenerator = $this->createMock(OrderEInvoicingDocumentGenerator::class);
        $documentGenerator
            ->expects(self::once())
            ->method('buildInvoiceRecordForOrderNumber')
            ->with('20261203112', '20261203B1', new DateTimeImmutable(self::NOW))
            ->willThrowException(EInvoicingGenerationException::forReason(EInvoicingErrorCode::ORDER_NOT_FOUND, ['orderNumber' => '20261203112']));
        [$failureReporter] = $this->createRecordingFailureReporter();

        $commandTester = new CommandTester($this->createCommand($documentGenerator, $failureReporter, [
            serialize([]),
            serialize(['files/merconisfiles/dynamicAttachmentFiles/generatedFiles/invoice_20261203B1.pdf']),
        ]));
        $commandTester->execute(['order-number' => '20261203112', '--invoice-number' => '20261203B1']);

        self::assertStringNotContainsString('EINVOICING_ALREADY_ISSUED', $commandTester->getDisplay());
    }

    public function testInvalidFormatIsReportedBeforeTheDuplicateProtection(): void
    {
        [$failureReporter] = $this->createRecordingFailureReporter();

        $commandTester = new CommandTester($this->createCommand(
            $this->createMock(OrderEInvoicingDocumentGenerator::class),
            $failureReporter,
            [serialize(['files/merconisfiles/dynamicAttachmentFiles/generatedFiles/invoice-2026120331-zugferd.pdf'])]
        ));

        self::assertSame(Command::FAILURE, $commandTester->execute(['order-number' => '20261203114', '--format' => 'pdf']));
        self::assertStringContainsString('[EINVOICING_INVALID_OUTPUT_FORMAT]', $commandTester->getDisplay());
        self::assertStringNotContainsString('EINVOICING_ALREADY_ISSUED', $commandTester->getDisplay());
    }

    public function testPrintsEverySimultaneousValidationReasonOnItsOwnLineWithCode(): void
    {
        [$exitCode, $displayLines, $failureReporter, $loggedErrors] = $this->executeWithGenerationFailure(
            new InvoiceValidationException([
                new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_89, ['paymentMeansCode' => '59']),
                new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_91, ['paymentMeansCode' => '59']),
            ])
        );

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame(
            [
                'Export failed for order "ORDER-404".',
                '[EINVOICING_MISSING_BT_89] Payment means code 59 requires the mandate reference (BT-89).',
                '[EINVOICING_MISSING_BT_91] Payment means code 59 requires the buyer IBAN (BT-91).',
            ],
            $displayLines
        );
        self::assertSame([], $failureReporter->sentEmails);
        self::assertSame(
            [
                'MERCONIS E-INVOICING: Failed to generate the e-invoice for order "ORDER-404". Entry point: manual generation. Failure reasons: '
                . '[EINVOICING_MISSING_BT_89] Payment means code 59 requires the mandate reference (BT-89).'
                . ' | [EINVOICING_MISSING_BT_91] Payment means code 59 requires the buyer IBAN (BT-91).',
            ],
            $loggedErrors
        );
    }

    public function testFailureNeverNotifiesTheMerchantEvenIfAMessageTypeContextExists(): void
    {
        [$exitCode, , $failureReporter, $loggedErrors] = $this->executeWithGenerationFailure(
            EInvoicingGenerationException::forReason(EInvoicingErrorCode::ORDER_NOT_FOUND, ['orderNumber' => 'ORDER-404']),
            404
        );

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame([], $failureReporter->sentEmails);
        self::assertCount(1, $loggedErrors);
        self::assertStringNotContainsString('Message type', $loggedErrors[0]);
    }

    public function testInvoiceNumberOptionDescribesRegenerationAndTheDevelopmentDefault(): void
    {
        $command = $this->createCommand(
            $this->createMock(OrderEInvoicingDocumentGenerator::class),
            $this->createMock(EInvoicingFailureReporter::class)
        );

        self::assertSame(
            'Invoice number to embed into the document. To regenerate an e-invoice that failed during message dispatch, '
            . 'pass the invoice number assigned there. Defaults to the order number, which is intended for development and evaluation only.',
            $command->getDefinition()->getOption('invoice-number')->getDescription()
        );
    }

    public function testPrintsOwnGenerationErrorWithCodeAndParameter(): void
    {
        [$exitCode, $displayLines] = $this->executeWithGenerationFailure(
            EInvoicingGenerationException::forReason(EInvoicingErrorCode::ORDER_NOT_FOUND, ['orderNumber' => 'ORDER-404'])
        );

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame(
            [
                'Export failed for order "ORDER-404".',
                '[EINVOICING_ORDER_NOT_FOUND] No order with the order number "ORDER-404" was found.',
            ],
            $displayLines
        );
    }

    public function testPrintsForeignErrorAsRuntimeErrorWithLiteralOriginalMessage(): void
    {
        [$exitCode, $displayLines] = $this->executeWithGenerationFailure(
            new \RuntimeException('Library failure in <ram:ID>')
        );

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame(
            [
                'Export failed for order "ORDER-404".',
                '[EINVOICING_RUNTIME_ERROR] An unexpected error occurred during e-invoice generation: Library failure in <ram:ID>',
            ],
            $displayLines
        );
    }

    public function testPrintsForeignErrorWithoutMessageWithoutEmptyParameter(): void
    {
        [$exitCode, $displayLines] = $this->executeWithGenerationFailure(new \RuntimeException(''));

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame(
            [
                'Export failed for order "ORDER-404".',
                '[EINVOICING_RUNTIME_ERROR] An unexpected error occurred during e-invoice generation.',
            ],
            $displayLines
        );
    }

    /**
     * @return array{0: int, 1: list<string>, 2: EInvoicingRecordingFailureReporter, 3: list<string>}
     */
    private function executeWithGenerationFailure(Throwable $generationFailure, ?int $contextOrderId = null): array
    {
        $documentGenerator = $this->createMock(OrderEInvoicingDocumentGenerator::class);
        $documentGenerator
            ->expects(self::once())
            ->method('buildInvoiceRecordForOrderNumber')
            ->with('ORDER-404', 'INV-404', new DateTimeImmutable(self::NOW))
            ->willThrowException($generationFailure);

        $framework = EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class));
        $loggedErrors = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->method('error')
            ->willReturnCallback(static function (string $message) use (&$loggedErrors): void {
                $loggedErrors[] = $message;
            });

        $messageTypeContext = new EInvoicingMessageTypeContext();

        if ($contextOrderId !== null) {
            $messageTypeContext->remember($contextOrderId, 4);
        }

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('fetchAssociative');

        $failureReporter = new EInvoicingRecordingFailureReporter(
            $framework,
            $logger,
            new EInvoicingFailureReasonFormatter($framework),
            $messageTypeContext,
            $connection,
            new InvoiceMessageDispatchContext(),
            EInvoicingFailureTestSupport::createNotificationThrottle()
        );

        $commandTester = new CommandTester($this->createCommand($documentGenerator, $failureReporter));
        $exitCode = $commandTester->execute([
            'order-number' => 'ORDER-404',
            '--invoice-number' => 'INV-404',
        ]);

        return [$exitCode, $this->displayLines($commandTester), $failureReporter, $loggedErrors];
    }

    /**
     * @param list<string> $serializedAttachmentPathLists Abgelegte dynamische Anhänge der gesendeten Nachrichten zur Bestellung
     */
    private function createCommand(
        OrderEInvoicingDocumentGenerator $documentGenerator,
        EInvoicingFailureReporter $failureReporter,
        array $serializedAttachmentPathLists = [],
    ): EInvoiceExportCommand {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn($serializedAttachmentPathLists);

        return new EInvoiceExportCommand(
            $documentGenerator,
            new EInvoicingDocumentWriter($this->projectDir),
            $failureReporter,
            new MockClock(new DateTimeImmutable(self::NOW)),
            new IssuedEInvoiceFinder($connection)
        );
    }

    /**
     * @return array{0: EInvoicingRecordingFailureReporter, 1: \ArrayObject<int, string>}
     */
    private function createRecordingFailureReporter(): array
    {
        $framework = EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class));
        $loggedErrors = new \ArrayObject();
        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->method('error')
            ->willReturnCallback(static function (string $message) use ($loggedErrors): void {
                $loggedErrors->append($message);
            });

        return [
            new EInvoicingRecordingFailureReporter(
                $framework,
                $logger,
                new EInvoicingFailureReasonFormatter($framework),
                new EInvoicingMessageTypeContext(),
                $this->createMock(Connection::class),
                new InvoiceMessageDispatchContext(),
                EInvoicingFailureTestSupport::createNotificationThrottle()
            ),
            $loggedErrors,
        ];
    }

    /**
     * @return list<string>
     */
    private function displayLines(CommandTester $commandTester): array
    {
        return array_values(array_filter(
            array_map('rtrim', explode("\n", $commandTester->getDisplay())),
            static fn (string $displayLine): bool => $displayLine !== ''
        ));
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
                continue;
            }

            unlink($item->getPathname());
        }

        rmdir($path);
    }
}
