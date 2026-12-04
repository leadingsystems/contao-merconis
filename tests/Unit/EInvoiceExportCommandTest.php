<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\Command\EInvoiceExportCommand;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Model\GeneratedZugferdDocument;
use LeadingSystems\MerconisBundle\EInvoicing\Model\InvoiceNumberResolution;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SentInvoiceMessage;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingDocumentWriter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFailureReporter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingMessageTypeContext;
use LeadingSystems\MerconisBundle\EInvoicing\Service\InvoiceNumberResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\OrderEInvoicingDocumentGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingEntryPoint;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFailureTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingRecordingFailureReporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

final class EInvoiceExportCommandTest extends TestCase
{
    private const SENT_AT = 1796207700;

    private string $projectDir;

    private bool $languageStringsExisted = false;

    private mixed $originalLanguageStrings = null;

    /**
     * @var list<string>
     */
    private array $loggedErrors = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = sys_get_temp_dir() . '/merconis-einvoice-command-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);

        $this->languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $this->originalLanguageStrings = $GLOBALS['TL_LANG'] ?? null;
        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingConfigStub::$values = ['ls_shop_ownEmailAddress' => 'shop@example.org'];
        $this->loggedErrors = [];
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

    public function testEvaluationExportsWithTheOrderNumberAndMarksItAsNoValidInvoiceNumber(): void
    {
        $invoiceNumberResolver = $this->createMock(InvoiceNumberResolver::class);
        $invoiceNumberResolver
            ->expects(self::once())
            ->method('resolve')
            ->with('ORDER-1001', true, null, null)
            ->willReturn(InvoiceNumberResolution::evaluation('ORDER-1001'));

        $documentGenerator = $this->createMock(OrderEInvoicingDocumentGenerator::class);
        $documentGenerator
            ->expects(self::once())
            ->method('generateForOrderNumber')
            ->with('ORDER-1001', 'ORDER-1001', null, null, EInvoicingEntryPoint::MANUAL_GENERATION)
            ->willReturn(new GeneratedZugferdDocument(
                'invoice-ORDER-1001-zugferd.pdf',
                '<xml>payload</xml>',
                '%PDF-test'
            ));

        $failureReporter = $this->createMock(EInvoicingFailureReporter::class);
        $failureReporter->expects(self::never())->method('formatFailureReasons');
        $failureReporter->expects(self::never())->method('reportManualGenerationFailure');
        $failureReporter->expects(self::never())->method('reportMessageDispatchFailure');

        $command = new EInvoiceExportCommand(
            $invoiceNumberResolver,
            $documentGenerator,
            new EInvoicingDocumentWriter($this->projectDir),
            $failureReporter
        );

        $commandTester = new CommandTester($command);
        $exitCode = $commandTester->execute([
            'order-number' => 'ORDER-1001',
            '--evaluation' => true,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertFileExists($this->projectDir . '/files/einvoice-export/invoice-ORDER-1001-zugferd.xml');
        self::assertFileExists($this->projectDir . '/files/einvoice-export/invoice-ORDER-1001-zugferd.pdf');
        self::assertSame(
            '<xml>payload</xml>',
            (string) file_get_contents($this->projectDir . '/files/einvoice-export/invoice-ORDER-1001-zugferd.xml')
        );
        self::assertSame(
            '%PDF-test',
            (string) file_get_contents($this->projectDir . '/files/einvoice-export/invoice-ORDER-1001-zugferd.pdf')
        );
        self::assertSame(
            [
                'Order number: ORDER-1001',
                'Invoice number: ORDER-1001',
                'Evaluation mode: the order number is used as invoice number. This is NOT a valid invoice number.',
                'Export completed successfully.',
                'XML: files/einvoice-export/invoice-ORDER-1001-zugferd.xml',
                'PDF: files/einvoice-export/invoice-ORDER-1001-zugferd.pdf',
            ],
            $this->displayLines($commandTester)
        );
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: bool, 2: string|null, 3: int|null}>
     */
    public static function optionProvider(): iterable
    {
        yield 'no option' => [[], false, null, null];
        yield '--evaluation' => [['--evaluation' => true], true, null, null];
        yield '--invoice-number' => [['--invoice-number' => ' 2026120225 '], false, '2026120225', null];
        yield 'empty --invoice-number' => [['--invoice-number' => ' '], false, null, null];
        yield '--message-type' => [['--message-type' => '4'], false, null, 4];
        yield 'all options' => [
            ['--evaluation' => true, '--invoice-number' => '2026120225', '--message-type' => '8'],
            true,
            '2026120225',
            8,
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('optionProvider')]
    public function testPassesTheOptionsToTheInvoiceNumberResolver(
        array $options,
        bool $expectedEvaluation,
        ?string $expectedInvoiceNumber,
        ?int $expectedMessageTypeId,
    ): void {
        $invoiceNumberResolver = $this->createMock(InvoiceNumberResolver::class);
        $invoiceNumberResolver
            ->expects(self::once())
            ->method('resolve')
            ->with('20261202113', $expectedEvaluation, $expectedInvoiceNumber, $expectedMessageTypeId)
            ->willReturn(InvoiceNumberResolution::noInvoiceMessageSent('20261202113', null));

        $commandTester = new CommandTester($this->createCommandWithRecordingReporter($invoiceNumberResolver));

        self::assertSame(Command::FAILURE, $commandTester->execute(['order-number' => ' 20261202113 '] + $options));
    }

    public function testCase1ExportsWithTheAssignedNumberAndNamesMessageTypeAndSentAt(): void
    {
        $sentInvoiceMessage = new SentInvoiceMessage(4, 'Rechnung', '2026120225', self::SENT_AT, null);
        $commandTester = $this->executeSuccessfulExport(
            InvoiceNumberResolution::assignedNumber('20261202113', $sentInvoiceMessage),
            '2026120225'
        );

        self::assertSame(
            [
                'Order number: 20261202113',
                'Invoice number: 2026120225 (assigned when the invoice message was sent)',
                'Message type: Rechnung (4)',
                'Sent on: ' . date('Y-m-d H:i:s', self::SENT_AT),
                'Export completed successfully.',
                'XML: files/einvoice-export/invoice-2026120225-zugferd.xml',
                'PDF: files/einvoice-export/invoice-2026120225-zugferd.pdf',
            ],
            $this->displayLines($commandTester)
        );
    }

    public function testMessageTypeWithoutTitleIsNamedByItsId(): void
    {
        $sentInvoiceMessage = new SentInvoiceMessage(4, null, '2026120225', self::SENT_AT, null);
        $commandTester = $this->executeSuccessfulExport(
            InvoiceNumberResolution::assignedNumber('20261202113', $sentInvoiceMessage),
            '2026120225'
        );

        self::assertContains('Message type: title not available (4)', $this->displayLines($commandTester));
    }

    public function testCase2RegenerationNamesTheExistingFile(): void
    {
        $sentInvoiceMessage = new SentInvoiceMessage(
            4,
            'Rechnung',
            '2026120224',
            self::SENT_AT,
            'files/merconisfiles/dynamicAttachmentFiles/generatedFiles/invoice-2026120224-zugferd.pdf'
        );
        $commandTester = $this->executeSuccessfulExport(
            InvoiceNumberResolution::regenerationOfAttachedEInvoice('20261202111', $sentInvoiceMessage),
            '2026120224'
        );

        self::assertContains(
            'The e-invoice attached to the invoice message is generated again deliberately. Existing file: '
            . 'files/merconisfiles/dynamicAttachmentFiles/generatedFiles/invoice-2026120224-zugferd.pdf',
            $this->displayLines($commandTester)
        );
    }

    public function testCase3WithPassedNumberWarnsAboutCounterAndMerchantResponsibility(): void
    {
        $sentInvoiceMessage = new SentInvoiceMessage(4, 'Rechnung', null, self::SENT_AT, null);
        $commandTester = $this->executeSuccessfulExport(
            InvoiceNumberResolution::passedNumberWithoutCounter('20261202113', $sentInvoiceMessage, 'RE-2026-0815'),
            'RE-2026-0815'
        );

        $displayLines = $this->displayLines($commandTester);

        self::assertContains('Invoice number: RE-2026-0815 (passed with --invoice-number)', $displayLines);
        self::assertContains(
            'WARNING: The invoice message was sent without an invoice number. The invoice counter of the message type is not continued. '
            . 'The merchant is responsible for a correct and unique invoice number.',
            $displayLines
        );
    }

    /**
     * @return iterable<string, array{0: InvoiceNumberResolution, 1: list<string>}>
     */
    public static function operatorAbortProvider(): iterable
    {
        $sentAt = date('Y-m-d H:i:s', self::SENT_AT);

        yield 'case 2: e-invoice already attached' => [
            InvoiceNumberResolution::einvoiceAlreadyAttached('20261202111', new SentInvoiceMessage(
                4,
                'Rechnung',
                '2026120224',
                self::SENT_AT,
                'files/merconisfiles/dynamicAttachmentFiles/generatedFiles/invoice-2026120224-zugferd.pdf'
            )),
            [
                'The invoice message Rechnung (4) for order "20261202111" was sent on ' . $sentAt . ' with the e-invoice attached: '
                . 'files/merconisfiles/dynamicAttachmentFiles/generatedFiles/invoice-2026120224-zugferd.pdf',
                'To generate it again deliberately, pass the assigned invoice number: --invoice-number=2026120224',
            ],
        ];
        yield 'case 3: no invoice number assigned' => [
            InvoiceNumberResolution::noInvoiceNumberAssigned(
                '20261202113',
                new SentInvoiceMessage(4, 'Rechnung', null, self::SENT_AT, null)
            ),
            [
                'The invoice message Rechnung (4) for order "20261202113" was sent on ' . $sentAt . ' without an invoice number (counter disabled).',
                'Pass the invoice number with --invoice-number=<number>. The invoice counter is not continued; '
                . 'the merchant is responsible for a correct and unique invoice number.',
            ],
        ];
        yield 'case 4: no invoice message sent' => [
            InvoiceNumberResolution::noInvoiceMessageSent('2026120293', null),
            [
                'No invoice message has been sent for order "2026120293".',
                'Send the invoice message regularly in the back end (orders); the invoice number is assigned there. '
                . 'An invoice number cannot be passed in this case. Use --evaluation to evaluate the e-invoice without a valid invoice number.',
            ],
        ];
        yield 'case 4: selected message type not sent' => [
            InvoiceNumberResolution::noInvoiceMessageSent('2026120293', 8),
            [
                'No invoice message of the e-invoicing message type with ID 8 has been sent for order "2026120293".',
                'Send the invoice message regularly in the back end (orders); the invoice number is assigned there. '
                . 'An invoice number cannot be passed in this case. Use --evaluation to evaluate the e-invoice without a valid invoice number.',
            ],
        ];
        yield 'case 5: several e-invoicing message types' => [
            InvoiceNumberResolution::multipleInvoiceMessageTypes('20261202113', [
                new SentInvoiceMessage(4, 'Rechnung', '2026120225', self::SENT_AT, null),
                new SentInvoiceMessage(8, 'Rechnung B2B', null, self::SENT_AT, null),
            ]),
            [
                'Invoice messages of several e-invoicing message types have been sent for order "20261202113". Select one with --message-type=<ID>:',
                '- Rechnung (4): invoice number 2026120225, sent on ' . $sentAt,
                '- Rechnung B2B (8): invoice number none, sent on ' . $sentAt,
            ],
        ];
        yield 'case 6: passed number differs' => [
            InvoiceNumberResolution::invoiceNumberMismatch(
                '20261202113',
                new SentInvoiceMessage(4, 'Rechnung', '2026120225', self::SENT_AT, null),
                '2026120299'
            ),
            [
                'The invoice number passed with --invoice-number ("2026120299") differs from the invoice number assigned when the invoice message '
                . 'Rechnung (4) for order "20261202113" was sent: 2026120225',
            ],
        ];
        yield 'evaluation combined with --invoice-number' => [
            InvoiceNumberResolution::evaluationCombinedWithOptions('2026120293', ['--invoice-number']),
            ['The option --evaluation cannot be combined with --invoice-number.'],
        ];
        yield 'evaluation combined with both options' => [
            InvoiceNumberResolution::evaluationCombinedWithOptions('2026120293', ['--invoice-number', '--message-type']),
            ['The option --evaluation cannot be combined with --invoice-number or --message-type.'],
        ];
    }

    /**
     * @param list<string> $expectedDisplayLines
     */
    #[DataProvider('operatorAbortProvider')]
    public function testOperatorAbortFailsWithoutSystemLogMerchantNotificationOrGeneration(
        InvoiceNumberResolution $invoiceNumberResolution,
        array $expectedDisplayLines,
    ): void {
        $invoiceNumberResolver = $this->createMock(InvoiceNumberResolver::class);
        $invoiceNumberResolver->method('resolve')->willReturn($invoiceNumberResolution);

        $documentGenerator = $this->createMock(OrderEInvoicingDocumentGenerator::class);
        $documentGenerator->expects(self::never())->method('generateForOrderNumber');

        $failureReporter = $this->createRecordingFailureReporter();
        $commandTester = new CommandTester(new EInvoiceExportCommand(
            $invoiceNumberResolver,
            $documentGenerator,
            new EInvoicingDocumentWriter($this->projectDir),
            $failureReporter
        ));

        $exitCode = $commandTester->execute(['order-number' => $invoiceNumberResolution->orderNumber]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame($expectedDisplayLines, $this->displayLines($commandTester));
        self::assertSame([], $this->loggedErrors);
        self::assertSame([], $failureReporter->sentEmails);
        self::assertDirectoryDoesNotExist($this->projectDir . '/files/einvoice-export');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidMessageTypeOptionProvider(): iterable
    {
        yield 'text' => ['Rechnung'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-4'];
        yield 'decimal' => ['4.5'];
    }

    #[DataProvider('invalidMessageTypeOptionProvider')]
    public function testInvalidMessageTypeOptionAbortsBeforeTheDetermination(string $messageTypeOption): void
    {
        $invoiceNumberResolver = $this->createMock(InvoiceNumberResolver::class);
        $invoiceNumberResolver->expects(self::never())->method('resolve');

        $failureReporter = $this->createRecordingFailureReporter();
        $commandTester = new CommandTester(new EInvoiceExportCommand(
            $invoiceNumberResolver,
            $this->createMock(OrderEInvoicingDocumentGenerator::class),
            new EInvoicingDocumentWriter($this->projectDir),
            $failureReporter
        ));

        $exitCode = $commandTester->execute(['order-number' => '20261202113', '--message-type' => $messageTypeOption]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame(
            [sprintf('The option --message-type expects the ID of a message type (positive integer), "%s" given.', $messageTypeOption)],
            $this->displayLines($commandTester)
        );
        self::assertSame([], $this->loggedErrors);
        self::assertSame([], $failureReporter->sentEmails);
    }

    public function testCase1GenerationFailureIsReportedAfterTheDeterminedNumberWithSystemLogButWithoutMerchantNotification(): void
    {
        [$exitCode, $displayLines, $failureReporter] = $this->executeWithGenerationFailure(
            new InvoiceValidationException([
                new EInvoicingFailureReason(EInvoicingErrorCode::UNSUPPORTED_COUPON),
            ])
        );

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame(
            [
                'Order number: ORDER-404',
                'Invoice number: INV-404 (assigned when the invoice message was sent)',
                'Message type: Rechnung (4)',
                'Sent on: ' . date('Y-m-d H:i:s', self::SENT_AT),
                'Export failed for order "ORDER-404".',
            ],
            array_slice($displayLines, 0, 5)
        );
        self::assertStringStartsWith('[EINVOICING_UNSUPPORTED_COUPON] ', $displayLines[5]);
        self::assertCount(6, $displayLines);
        self::assertSame([], $failureReporter->sentEmails);
        self::assertCount(1, $this->loggedErrors);
        self::assertStringStartsWith(
            'MERCONIS E-INVOICING: Failed to generate the e-invoice for order "ORDER-404". Entry point: manual generation. Failure reasons: '
            . '[EINVOICING_UNSUPPORTED_COUPON] ',
            $this->loggedErrors[0]
        );
    }

    public function testPrintsEverySimultaneousValidationReasonOnItsOwnLineWithCode(): void
    {
        [$exitCode, $displayLines, $failureReporter] = $this->executeWithGenerationFailure(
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
            array_slice($displayLines, 4)
        );
        self::assertSame([], $failureReporter->sentEmails);
        self::assertSame(
            [
                'MERCONIS E-INVOICING: Failed to generate the e-invoice for order "ORDER-404". Entry point: manual generation. Failure reasons: '
                . '[EINVOICING_MISSING_BT_89] Payment means code 59 requires the mandate reference (BT-89).'
                . ' | [EINVOICING_MISSING_BT_91] Payment means code 59 requires the buyer IBAN (BT-91).',
            ],
            $this->loggedErrors
        );
    }

    public function testFailureNeverNotifiesTheMerchantEvenIfAMessageTypeContextExists(): void
    {
        [$exitCode, , $failureReporter] = $this->executeWithGenerationFailure(
            EInvoicingGenerationException::forReason(EInvoicingErrorCode::ORDER_NOT_FOUND, ['orderNumber' => 'ORDER-404']),
            404
        );

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame([], $failureReporter->sentEmails);
        self::assertCount(1, $this->loggedErrors);
        self::assertStringNotContainsString('Message type', $this->loggedErrors[0]);
    }

    public function testUnknownOrderDuringTheDeterminationIsReportedAsGenerationErrorAsBefore(): void
    {
        $invoiceNumberResolver = $this->createMock(InvoiceNumberResolver::class);
        $invoiceNumberResolver
            ->method('resolve')
            ->willThrowException(
                EInvoicingGenerationException::forReason(EInvoicingErrorCode::ORDER_NOT_FOUND, ['orderNumber' => 'ORDER-404'])
            );

        $documentGenerator = $this->createMock(OrderEInvoicingDocumentGenerator::class);
        $documentGenerator->expects(self::never())->method('generateForOrderNumber');

        $failureReporter = $this->createRecordingFailureReporter();
        $commandTester = new CommandTester(new EInvoiceExportCommand(
            $invoiceNumberResolver,
            $documentGenerator,
            new EInvoicingDocumentWriter($this->projectDir),
            $failureReporter
        ));

        self::assertSame(Command::FAILURE, $commandTester->execute(['order-number' => 'ORDER-404']));
        self::assertSame(
            [
                'Export failed for order "ORDER-404".',
                '[EINVOICING_ORDER_NOT_FOUND] No order with the order number "ORDER-404" was found.',
            ],
            $this->displayLines($commandTester)
        );
        self::assertCount(1, $this->loggedErrors);
        self::assertSame([], $failureReporter->sentEmails);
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
            array_slice($displayLines, 4)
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
            array_slice($displayLines, 4)
        );
    }

    public function testOptionsAndHelpDescribeTheCallVariantsAndTheEvaluationMode(): void
    {
        $command = $this->createCommandWithRecordingReporter($this->createMock(InvoiceNumberResolver::class));
        $definition = $command->getDefinition();

        self::assertFalse($definition->getOption('evaluation')->acceptValue());
        self::assertTrue($definition->getOption('message-type')->isValueRequired());
        self::assertTrue($definition->getOption('invoice-number')->isValueRequired());
        self::assertSame(
            'Setup mode without a valid invoice number: uses the order number as invoice number.',
            $definition->getOption('evaluation')->getDescription()
        );
        self::assertSame(
            'Invoice number to embed into the document. Required if the invoice message was sent without an invoice number; '
            . 'otherwise it must match the assigned invoice number.',
            $definition->getOption('invoice-number')->getDescription()
        );

        $help = $command->getProcessedHelp();

        self::assertStringContainsString('does not continue the counter of the message type', $help);
        self::assertStringContainsString('merconis:einvoice:export <order-number> --invoice-number=<number>', $help);
        self::assertStringContainsString('merconis:einvoice:export <order-number> --message-type=<ID>', $help);
        self::assertStringContainsString('merconis:einvoice:export <order-number> --evaluation', $help);
        self::assertStringContainsString('Setup mode for evaluating the e-invoice without a valid invoice number.', $help);
        self::assertStringContainsString('Cannot be combined with --invoice-number or --message-type.', $help);
    }

    private function executeSuccessfulExport(
        InvoiceNumberResolution $invoiceNumberResolution,
        string $expectedInvoiceNumber,
    ): CommandTester {
        $invoiceNumberResolver = $this->createMock(InvoiceNumberResolver::class);
        $invoiceNumberResolver->method('resolve')->willReturn($invoiceNumberResolution);

        $documentGenerator = $this->createMock(OrderEInvoicingDocumentGenerator::class);
        $documentGenerator
            ->expects(self::once())
            ->method('generateForOrderNumber')
            ->with($invoiceNumberResolution->orderNumber, $expectedInvoiceNumber, null, null, EInvoicingEntryPoint::MANUAL_GENERATION)
            ->willReturn(new GeneratedZugferdDocument(
                'invoice-' . $expectedInvoiceNumber . '-zugferd.pdf',
                '<xml>payload</xml>',
                '%PDF-test'
            ));

        $failureReporter = $this->createRecordingFailureReporter();
        $commandTester = new CommandTester(new EInvoiceExportCommand(
            $invoiceNumberResolver,
            $documentGenerator,
            new EInvoicingDocumentWriter($this->projectDir),
            $failureReporter
        ));

        self::assertSame(Command::SUCCESS, $commandTester->execute(['order-number' => $invoiceNumberResolution->orderNumber]));
        self::assertSame([], $this->loggedErrors);
        self::assertSame([], $failureReporter->sentEmails);

        return $commandTester;
    }

    /**
     * @return array{0: int, 1: list<string>, 2: EInvoicingRecordingFailureReporter}
     */
    private function executeWithGenerationFailure(Throwable $generationFailure, ?int $contextOrderId = null): array
    {
        $invoiceNumberResolver = $this->createMock(InvoiceNumberResolver::class);
        $invoiceNumberResolver
            ->method('resolve')
            ->willReturn(InvoiceNumberResolution::assignedNumber(
                'ORDER-404',
                new SentInvoiceMessage(4, 'Rechnung', 'INV-404', self::SENT_AT, null)
            ));

        $documentGenerator = $this->createMock(OrderEInvoicingDocumentGenerator::class);
        $documentGenerator
            ->expects(self::once())
            ->method('generateForOrderNumber')
            ->with('ORDER-404', 'INV-404', null, null, EInvoicingEntryPoint::MANUAL_GENERATION)
            ->willThrowException($generationFailure);

        $failureReporter = $this->createRecordingFailureReporter($contextOrderId);

        $command = new EInvoiceExportCommand(
            $invoiceNumberResolver,
            $documentGenerator,
            new EInvoicingDocumentWriter($this->projectDir),
            $failureReporter
        );

        $commandTester = new CommandTester($command);
        $exitCode = $commandTester->execute([
            'order-number' => 'ORDER-404',
        ]);

        return [$exitCode, $this->displayLines($commandTester), $failureReporter];
    }

    private function createCommandWithRecordingReporter(InvoiceNumberResolver $invoiceNumberResolver): EInvoiceExportCommand
    {
        return new EInvoiceExportCommand(
            $invoiceNumberResolver,
            $this->createMock(OrderEInvoicingDocumentGenerator::class),
            new EInvoicingDocumentWriter($this->projectDir),
            $this->createRecordingFailureReporter()
        );
    }

    /**
     * Reporter mit protokolliertem Systemprotokoll (`$this->loggedErrors`)
     * und protokolliertem E-Mail-Versand.
     */
    private function createRecordingFailureReporter(?int $contextOrderId = null): EInvoicingRecordingFailureReporter
    {
        $framework = EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class));
        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->method('error')
            ->willReturnCallback(function (string $message): void {
                $this->loggedErrors[] = $message;
            });

        $messageTypeContext = new EInvoicingMessageTypeContext();

        if ($contextOrderId !== null) {
            $messageTypeContext->remember($contextOrderId, 4);
        }

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('fetchAssociative');

        return new EInvoicingRecordingFailureReporter(
            $framework,
            $logger,
            new EInvoicingFailureReasonFormatter($framework),
            $messageTypeContext,
            $connection
        );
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
