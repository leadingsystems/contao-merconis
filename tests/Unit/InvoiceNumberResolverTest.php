<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';
require_once __DIR__ . '/../Support/InvoiceNumberResolutionTestDatabase.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Model\InvoiceNumberResolution;
use LeadingSystems\MerconisBundle\EInvoicing\Model\InvoiceNumberResolutionOutcome;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SentInvoiceMessage;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingMessageTypeDetector;
use LeadingSystems\MerconisBundle\EInvoicing\Service\InvoiceNumberResolver;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFailureTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFallbackLanguageStub;
use LeadingSystems\MerconisBundle\Tests\Support\InvoiceNumberResolutionTestDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ermittlung der Rechnungsnummer bei manueller Erzeugung
 * (`spec/product/27-e-invoicing.md`, Abschnitt 3.8; Impl 0036).
 *
 * Alle Tests prüfen über den `Connection`-Mock zugleich, dass die Ermittlung
 * nichts schreibt; der Zähler des Nachrichtentyps bleibt damit unverändert.
 */
final class InvoiceNumberResolverTest extends TestCase
{
    private const ORDER_NUMBER = '20261202113';

    private const ORDER_ID = 113;

    private const INVOICE_MESSAGE_TYPE_ID = 4;

    private const SECOND_INVOICE_MESSAGE_TYPE_ID = 8;

    private const SENT_AT = 1796207700;

    private const EINVOICING_SCRIPT_PATH = 'files/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_einvoice_01.php';

    private const STANDARD_INVOICE_SCRIPT_PATH = 'files/merconisfiles/theme/dynamicAttachmentFiles/dynamicAttachment_invoice_01.php';

    private const ATTACHED_EINVOICE_PATH = 'files/merconisfiles/dynamicAttachmentFiles/generatedFiles/invoice-2026120225-zugferd.pdf';

    private string $projectDir;

    private InvoiceNumberResolutionTestDatabase $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = sys_get_temp_dir() . '/merconis-invoice-number-resolver-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir . '/files/merconisfiles/dynamicAttachmentFiles', 0775, true);
        mkdir($this->projectDir . '/files/merconisfiles/theme/dynamicAttachmentFiles', 0775, true);
        file_put_contents(
            $this->projectDir . '/' . self::EINVOICING_SCRIPT_PATH,
            "<?php\nclass dynamicAttachment_einvoice_01\n{\n    public const MERCONIS_EINVOICING_SCRIPT = true;\n}\n"
        );
        file_put_contents(
            $this->projectDir . '/' . self::STANDARD_INVOICE_SCRIPT_PATH,
            "<?php\nclass dynamicAttachment_invoice_01\n{\n}\n"
        );

        EInvoicingFallbackLanguageStub::reset();

        $this->database = new InvoiceNumberResolutionTestDatabase();
        $this->database->orderIdsByOrderNumber[self::ORDER_NUMBER] = self::ORDER_ID;
        $this->database->messageTypesById = [
            1 => ['id' => '1', 'title_de' => 'Bestellbenachrichtigung', 'title_en' => 'Order notification'],
            self::INVOICE_MESSAGE_TYPE_ID => ['id' => '4', 'title_de' => 'Rechnung', 'title_en' => 'Invoice'],
            self::SECOND_INVOICE_MESSAGE_TYPE_ID => ['id' => '8', 'title_de' => 'Rechnung B2B', 'title_en' => 'Invoice B2B'],
            9 => ['id' => '9', 'title_de' => 'Rechnung old', 'title_en' => 'Invoice old'],
        ];
        $this->database->addMessageModel(1, []);
        $this->database->addMessageModel(self::INVOICE_MESSAGE_TYPE_ID, [
            'dynamicAttachments_de' => [self::EINVOICING_SCRIPT_PATH],
            'dynamicAttachments_en' => [self::EINVOICING_SCRIPT_PATH],
        ]);
        $this->database->addMessageModel(self::SECOND_INVOICE_MESSAGE_TYPE_ID, [
            'dynamicAttachments_de' => [self::EINVOICING_SCRIPT_PATH],
        ]);
        $this->database->addMessageModel(9, ['dynamicAttachments_de' => [self::STANDARD_INVOICE_SCRIPT_PATH]]);
    }

    protected function tearDown(): void
    {
        unlink($this->projectDir . '/' . self::EINVOICING_SCRIPT_PATH);
        unlink($this->projectDir . '/' . self::STANDARD_INVOICE_SCRIPT_PATH);
        rmdir($this->projectDir . '/files/merconisfiles/theme/dynamicAttachmentFiles');
        rmdir($this->projectDir . '/files/merconisfiles/theme');
        rmdir($this->projectDir . '/files/merconisfiles/dynamicAttachmentFiles');
        rmdir($this->projectDir . '/files/merconisfiles');
        rmdir($this->projectDir . '/files');
        rmdir($this->projectDir);

        EInvoicingFallbackLanguageStub::reset();

        parent::tearDown();
    }

    public function testCase1UsesTheAssignedNumberWithMessageTypeAndSentAt(): void
    {
        $this->database->addSentMessage(self::ORDER_ID, 1, '', self::SENT_AT - 60);
        $this->database->addSentMessage(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID, '2026120225', self::SENT_AT);

        $resolution = $this->resolve();

        self::assertSame(InvoiceNumberResolutionOutcome::ASSIGNED_NUMBER, $resolution->outcome);
        self::assertFalse($resolution->isAbort());
        self::assertSame('2026120225', $resolution->invoiceNumber);
        self::assertEquals(
            new SentInvoiceMessage(self::INVOICE_MESSAGE_TYPE_ID, 'Rechnung', '2026120225', self::SENT_AT, null),
            $resolution->sentInvoiceMessage
        );
    }

    public function testCase1AcceptsThePassedNumberIfItEqualsTheAssignedNumber(): void
    {
        $this->database->addSentMessage(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID, '2026120225', self::SENT_AT);

        $resolution = $this->resolve(passedInvoiceNumber: '2026120225');

        self::assertSame(InvoiceNumberResolutionOutcome::ASSIGNED_NUMBER, $resolution->outcome);
        self::assertSame('2026120225', $resolution->invoiceNumber);
    }

    public function testMessageTypeTitleIsTakenInTheFallbackLanguageOfTheShop(): void
    {
        EInvoicingFallbackLanguageStub::$fallbackLanguage = 'en';
        $this->database->addSentMessage(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID, '2026120225', self::SENT_AT);

        self::assertSame('Invoice', $this->resolve()->sentInvoiceMessage?->messageTypeTitle);
    }

    public function testMessageTypeTitleIsNullIfItCannotBeDetermined(): void
    {
        $this->database->messageTypesById[self::INVOICE_MESSAGE_TYPE_ID]['title_de'] = '';
        $this->database->addSentMessage(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID, '2026120225', self::SENT_AT);

        self::assertNull($this->resolve()->sentInvoiceMessage?->messageTypeTitle);

        unset($this->database->messageTypesById[self::INVOICE_MESSAGE_TYPE_ID]);

        self::assertNull($this->resolve()->sentInvoiceMessage?->messageTypeTitle);
    }

    public function testCase2AbortsWithSentAtAndPathOfTheAttachedEInvoice(): void
    {
        $this->database->addSentMessage(
            self::ORDER_ID,
            self::INVOICE_MESSAGE_TYPE_ID,
            '2026120225',
            self::SENT_AT,
            [self::ATTACHED_EINVOICE_PATH]
        );

        $resolution = $this->resolve();

        self::assertSame(InvoiceNumberResolutionOutcome::ABORT_EINVOICE_ALREADY_ATTACHED, $resolution->outcome);
        self::assertTrue($resolution->isAbort());
        self::assertNull($resolution->invoiceNumber);
        self::assertSame(self::SENT_AT, $resolution->sentInvoiceMessage?->sentAt);
        self::assertSame(self::ATTACHED_EINVOICE_PATH, $resolution->sentInvoiceMessage?->attachedEInvoicePath);
        self::assertSame('2026120225', $resolution->sentInvoiceMessage?->invoiceNumber);
    }

    public function testCase2RegeneratesDeliberatelyWithThePassedAssignedNumber(): void
    {
        $this->database->addSentMessage(
            self::ORDER_ID,
            self::INVOICE_MESSAGE_TYPE_ID,
            '2026120225',
            self::SENT_AT,
            [self::ATTACHED_EINVOICE_PATH]
        );

        $resolution = $this->resolve(passedInvoiceNumber: '2026120225');

        self::assertSame(InvoiceNumberResolutionOutcome::REGENERATION_OF_ATTACHED_EINVOICE, $resolution->outcome);
        self::assertSame('2026120225', $resolution->invoiceNumber);
        self::assertSame(self::ATTACHED_EINVOICE_PATH, $resolution->sentInvoiceMessage?->attachedEInvoicePath);
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: string|null}>
     */
    public static function dynamicAttachmentPathsProvider(): iterable
    {
        yield 'no dynamic attachment' => [[], null];
        yield 'standard invoice without e-invoice file name' => [
            ['files/merconisfiles/dynamicAttachmentFiles/generatedFiles/invoice_2026120225.pdf'],
            null,
        ];
        yield 'e-invoice name pattern only in the directory' => [
            ['files/invoice-2026120225-zugferd.pdf/rechnung.pdf'],
            null,
        ];
        yield 'xml instead of pdf' => [['files/generatedFiles/invoice-2026120225-zugferd.xml'], null];
        yield 'e-invoice file name' => [[self::ATTACHED_EINVOICE_PATH], self::ATTACHED_EINVOICE_PATH];
        yield 'several paths, e-invoice second' => [
            [
                'files/merconisfiles/dynamicAttachmentFiles/generatedFiles/invoice_2026120225.pdf',
                self::ATTACHED_EINVOICE_PATH,
            ],
            self::ATTACHED_EINVOICE_PATH,
        ];
    }

    /**
     * @param list<string> $dynamicAttachmentPaths
     */
    #[DataProvider('dynamicAttachmentPathsProvider')]
    public function testAttachedEInvoiceIsDetectedByTheFileNameOfADynamicAttachmentPath(
        array $dynamicAttachmentPaths,
        ?string $expectedAttachedEInvoicePath,
    ): void {
        $this->database->addSentMessage(
            self::ORDER_ID,
            self::INVOICE_MESSAGE_TYPE_ID,
            '2026120225',
            self::SENT_AT,
            $dynamicAttachmentPaths
        );

        $resolution = $this->resolve();

        self::assertSame($expectedAttachedEInvoicePath, $resolution->sentInvoiceMessage?->attachedEInvoicePath);
        self::assertSame(
            $expectedAttachedEInvoicePath === null
                ? InvoiceNumberResolutionOutcome::ASSIGNED_NUMBER
                : InvoiceNumberResolutionOutcome::ABORT_EINVOICE_ALREADY_ATTACHED,
            $resolution->outcome
        );
    }

    public function testSeveralMessageModelsOfOneSendingProcessCountAsOneInvoiceMessage(): void
    {
        $this->database->addSentMessage(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID, '2026120225', self::SENT_AT);
        $this->database->addSentMessage(
            self::ORDER_ID,
            self::INVOICE_MESSAGE_TYPE_ID,
            '2026120225',
            self::SENT_AT,
            [self::ATTACHED_EINVOICE_PATH]
        );

        $resolution = $this->resolve();

        self::assertSame(InvoiceNumberResolutionOutcome::ABORT_EINVOICE_ALREADY_ATTACHED, $resolution->outcome);
        self::assertSame(self::ATTACHED_EINVOICE_PATH, $resolution->sentInvoiceMessage?->attachedEInvoicePath);
    }

    /**
     * @return iterable<string, array{0: string|null}>
     */
    public static function missingCounterNrProvider(): iterable
    {
        yield 'NULL' => [null];
        yield 'empty string' => [''];
        yield 'whitespace' => ['  '];
    }

    #[DataProvider('missingCounterNrProvider')]
    public function testCase3AbortsWithoutPassedNumber(?string $counterNr): void
    {
        $this->database->addSentMessage(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID, $counterNr, self::SENT_AT);

        $resolution = $this->resolve();

        self::assertSame(InvoiceNumberResolutionOutcome::ABORT_NO_INVOICE_NUMBER_ASSIGNED, $resolution->outcome);
        self::assertNull($resolution->invoiceNumber);
        self::assertNull($resolution->sentInvoiceMessage?->invoiceNumber);
        self::assertSame(self::SENT_AT, $resolution->sentInvoiceMessage?->sentAt);
    }

    public function testCase3UsesThePassedNumber(): void
    {
        $this->database->addSentMessage(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID, null, self::SENT_AT);

        $resolution = $this->resolve(passedInvoiceNumber: 'RE-2026-0815');

        self::assertSame(InvoiceNumberResolutionOutcome::PASSED_NUMBER_WITHOUT_COUNTER, $resolution->outcome);
        self::assertSame('RE-2026-0815', $resolution->invoiceNumber);
        self::assertSame('RE-2026-0815', $resolution->passedInvoiceNumber);
        self::assertSame(self::INVOICE_MESSAGE_TYPE_ID, $resolution->sentInvoiceMessage?->messageTypeId);
    }

    /**
     * @return iterable<string, array{0: string|null}>
     */
    public static function passedInvoiceNumberProvider(): iterable
    {
        yield 'without --invoice-number' => [null];
        yield 'with --invoice-number' => ['2026120225'];
    }

    #[DataProvider('passedInvoiceNumberProvider')]
    public function testCase4AbortsIfNoInvoiceMessageWasSentEvenWithPassedNumber(?string $passedInvoiceNumber): void
    {
        $this->database->addSentMessage(self::ORDER_ID, 1, '', self::SENT_AT);
        $this->database->addSentMessage(self::ORDER_ID, 9, '2026120206', self::SENT_AT, ['files/invoice_2026120206.pdf']);
        $this->database->addSentMessage(self::ORDER_ID + 1, self::INVOICE_MESSAGE_TYPE_ID, '2026120226', self::SENT_AT);

        $resolution = $this->resolve(passedInvoiceNumber: $passedInvoiceNumber);

        self::assertSame(InvoiceNumberResolutionOutcome::ABORT_NO_INVOICE_MESSAGE_SENT, $resolution->outcome);
        self::assertNull($resolution->invoiceNumber);
        self::assertNull($resolution->selectedMessageTypeId);
    }

    public function testCase5AbortsWithTheListOfCandidates(): void
    {
        $this->database->addSentMessage(self::ORDER_ID, self::SECOND_INVOICE_MESSAGE_TYPE_ID, null, self::SENT_AT + 60);
        $this->database->addSentMessage(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID, '2026120225', self::SENT_AT);

        $resolution = $this->resolve(passedInvoiceNumber: '2026120225');

        self::assertSame(InvoiceNumberResolutionOutcome::ABORT_MULTIPLE_INVOICE_MESSAGE_TYPES, $resolution->outcome);
        self::assertNull($resolution->invoiceNumber);
        self::assertEquals(
            [
                new SentInvoiceMessage(self::INVOICE_MESSAGE_TYPE_ID, 'Rechnung', '2026120225', self::SENT_AT, null),
                new SentInvoiceMessage(self::SECOND_INVOICE_MESSAGE_TYPE_ID, 'Rechnung B2B', null, self::SENT_AT + 60, null),
            ],
            $resolution->candidates
        );
    }

    public function testCase5AppliesTheOtherCasesToTheSelectedMessageType(): void
    {
        $this->database->addSentMessage(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID, '2026120225', self::SENT_AT);
        $this->database->addSentMessage(self::ORDER_ID, self::SECOND_INVOICE_MESSAGE_TYPE_ID, null, self::SENT_AT + 60);

        $firstTypeResolution = $this->resolve(selectedMessageTypeId: self::INVOICE_MESSAGE_TYPE_ID);
        $secondTypeResolution = $this->resolve(selectedMessageTypeId: self::SECOND_INVOICE_MESSAGE_TYPE_ID);

        self::assertSame(InvoiceNumberResolutionOutcome::ASSIGNED_NUMBER, $firstTypeResolution->outcome);
        self::assertSame('2026120225', $firstTypeResolution->invoiceNumber);
        self::assertSame(InvoiceNumberResolutionOutcome::ABORT_NO_INVOICE_NUMBER_ASSIGNED, $secondTypeResolution->outcome);
        self::assertSame(self::SECOND_INVOICE_MESSAGE_TYPE_ID, $secondTypeResolution->sentInvoiceMessage?->messageTypeId);
    }

    /**
     * @return iterable<string, array{0: int}>
     */
    public static function unsentSelectedMessageTypeProvider(): iterable
    {
        yield 'e-invoicing message type not sent' => [self::SECOND_INVOICE_MESSAGE_TYPE_ID];
        yield 'sent message type without e-invoicing script' => [1];
        yield 'unknown message type' => [77];
    }

    #[DataProvider('unsentSelectedMessageTypeProvider')]
    public function testSelectedMessageTypeWithoutSentInvoiceMessageIsCase4(int $selectedMessageTypeId): void
    {
        $this->database->addSentMessage(self::ORDER_ID, 1, '', self::SENT_AT);
        $this->database->addSentMessage(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID, '2026120225', self::SENT_AT);

        $resolution = $this->resolve(selectedMessageTypeId: $selectedMessageTypeId);

        self::assertSame(InvoiceNumberResolutionOutcome::ABORT_NO_INVOICE_MESSAGE_SENT, $resolution->outcome);
        self::assertSame($selectedMessageTypeId, $resolution->selectedMessageTypeId);
    }

    /**
     * @return iterable<string, array{0: list<string>}>
     */
    public static function assignedNumberCaseProvider(): iterable
    {
        yield 'case 1 (no e-invoice attached)' => [[]];
        yield 'case 2 (e-invoice attached)' => [[self::ATTACHED_EINVOICE_PATH]];
    }

    /**
     * @param list<string> $dynamicAttachmentPaths
     */
    #[DataProvider('assignedNumberCaseProvider')]
    public function testCase6AbortsIfThePassedNumberDiffersFromTheAssignedNumber(array $dynamicAttachmentPaths): void
    {
        $this->database->addSentMessage(
            self::ORDER_ID,
            self::INVOICE_MESSAGE_TYPE_ID,
            '2026120225',
            self::SENT_AT,
            $dynamicAttachmentPaths
        );

        $resolution = $this->resolve(passedInvoiceNumber: '2026120299');

        self::assertSame(InvoiceNumberResolutionOutcome::ABORT_INVOICE_NUMBER_MISMATCH, $resolution->outcome);
        self::assertNull($resolution->invoiceNumber);
        self::assertSame('2026120299', $resolution->passedInvoiceNumber);
        self::assertSame('2026120225', $resolution->sentInvoiceMessage?->invoiceNumber);
    }

    public function testEvaluationUsesTheOrderNumberWithoutEvaluatingSentMessages(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method(self::anything());

        $resolver = new InvoiceNumberResolver(
            EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class)),
            $connection,
            new EInvoicingMessageTypeDetector($connection, $this->projectDir)
        );

        $resolution = $resolver->resolve(' 2026120293 ', true, null, null);

        self::assertSame(InvoiceNumberResolutionOutcome::EVALUATION, $resolution->outcome);
        self::assertFalse($resolution->isAbort());
        self::assertSame('2026120293', $resolution->invoiceNumber);
        self::assertNull($resolution->sentInvoiceMessage);
    }

    /**
     * @return iterable<string, array{0: string|null, 1: int|null, 2: list<string>}>
     */
    public static function evaluationCombinationProvider(): iterable
    {
        yield 'with --invoice-number' => ['2026120225', null, ['--invoice-number']];
        yield 'with --message-type' => [null, 4, ['--message-type']];
        yield 'with both' => ['2026120225', 4, ['--invoice-number', '--message-type']];
    }

    /**
     * @param list<string> $expectedConflictingOptions
     */
    #[DataProvider('evaluationCombinationProvider')]
    public function testEvaluationCannotBeCombinedWithInvoiceNumberOrMessageType(
        ?string $passedInvoiceNumber,
        ?int $selectedMessageTypeId,
        array $expectedConflictingOptions,
    ): void {
        $this->database->addSentMessage(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID, '2026120225', self::SENT_AT);

        $resolution = $this->createResolver()->resolve(self::ORDER_NUMBER, true, $passedInvoiceNumber, $selectedMessageTypeId);

        self::assertSame(InvoiceNumberResolutionOutcome::ABORT_EVALUATION_COMBINED_WITH_OPTIONS, $resolution->outcome);
        self::assertNull($resolution->invoiceNumber);
        self::assertSame($expectedConflictingOptions, $resolution->conflictingOptions);
    }

    public function testUnknownOrderIsAGenerationErrorAsBefore(): void
    {
        try {
            $this->createResolver()->resolve('ORDER-404', false, null, null);
            self::fail('Expected EInvoicingGenerationException.');
        } catch (EInvoicingGenerationException $exception) {
            self::assertSame(EInvoicingErrorCode::ORDER_NOT_FOUND, $exception->failureReasons[0]->code);
            self::assertSame(['orderNumber' => 'ORDER-404'], $exception->failureReasons[0]->parameters);
        }
    }

    public function testMissingOrderNumberIsAGenerationErrorAsBefore(): void
    {
        try {
            $this->createResolver()->resolve('  ', false, null, null);
            self::fail('Expected EInvoicingGenerationException.');
        } catch (EInvoicingGenerationException $exception) {
            self::assertSame(EInvoicingErrorCode::ORDER_NUMBER_MISSING, $exception->failureReasons[0]->code);
        }
    }

    private function resolve(?string $passedInvoiceNumber = null, ?int $selectedMessageTypeId = null): InvoiceNumberResolution
    {
        return $this->createResolver()->resolve(self::ORDER_NUMBER, false, $passedInvoiceNumber, $selectedMessageTypeId);
    }

    private function createResolver(): InvoiceNumberResolver
    {
        $connection = $this->database->configureConnection($this->createMock(Connection::class));

        return new InvoiceNumberResolver(
            EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class)),
            $connection,
            new EInvoicingMessageTypeDetector($connection, $this->projectDir)
        );
    }
}
