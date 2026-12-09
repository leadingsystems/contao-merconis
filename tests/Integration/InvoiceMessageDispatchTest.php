<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/InvoiceMessageDispatchTestSupport.php';

foreach (glob(__DIR__ . '/../Support/InvoiceMessageScripts/*.php') ?: [] as $invoiceMessageTestScript) {
    require_once $invoiceMessageTestScript;
}

use Contao\System;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingOrderMessageHook;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\MessageDispatchOutcome;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\MessageDispatchResult;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\InvoiceMessageTestScriptOutput;
use LeadingSystems\MerconisBundle\Tests\Support\RecordingOrderMessages;
use LeadingSystems\MerconisBundle\Tests\Support\StandardInvoiceScriptTestEnvironment;
use Merconis\Core\dynamicAttachment_s7test_ownrecord;
use Merconis\Core\dynamicAttachment_s7test_record;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LogLevel;

/**
 * Versandschleife des Merconis-Core für Rechnungsnachrichten
 * (`spec/product/27-e-invoicing.md`, Abschnitt 3.9; ADR 0008,
 * Entscheidungen 3 bis 7) und Zustellfehler für alle Nachrichtentypen
 * (`spec/product/11-messaging-system.md`, Abschnitt 5.3) mit der
 * mitgelieferten Standard-PDF, dem E-Rechnungs-Script und Testscripts.
 * Die Zustellstelle ist ersetzt (Impl 0036).
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class InvoiceMessageDispatchTest extends TestCase
{
    use StandardInvoiceScriptTestEnvironment;

    /**
     * Zwei Verkäuferkonten, Gastbestellung, Zahlungsziel 14 Tage.
     */
    private const FIXTURE_ID = 'S7-EINV-003';

    private const MESSAGE_TYPE_ID = 4;

    private const INVOICE_NUMBER = 'RE-2026-0815';

    private const STANDARD_INVOICE_SCRIPT = 'files/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_invoice_01.php';

    private const EINVOICE_SCRIPT = 'files/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_einvoice_01.php';

    private const RECORD_SCRIPT = 'files/test-scripts/dynamicAttachment_s7test_record.php';

    private const NO_FILE_SCRIPT = 'files/test-scripts/dynamicAttachment_s7test_nofile.php';

    private const NO_FETCH_SCRIPT = 'files/test-scripts/dynamicAttachment_s7test_nofetch.php';

    private const UNDECLARED_SCRIPT = 'files/test-scripts/dynamicAttachment_s7test_undeclared.php';

    private const OWN_RECORD_SCRIPT = 'files/test-scripts/dynamicAttachment_s7test_ownrecord.php';

    private const THROWING_SCRIPT = 'files/test-scripts/dynamicAttachment_s7test_throwing.php';

    private const STATIC_ATTACHMENT = 'files/static/agb.pdf';

    private const GENERATED_FILES_DIRECTORIES = [
        'files/merconisfiles/dynamicAttachmentFiles/generatedFiles',
        InvoiceMessageTestScriptOutput::OUTPUT_DIRECTORY,
    ];

    private mixed $previousHooks = null;

    private mixed $previousLanguage = null;

    protected function setUp(): void
    {
        parent::setUp();

        RecordingOrderMessages::defineLogConstants();
        $this->setUpStandardInvoiceScriptEnvironment();
        $this->loadFixture(self::FIXTURE_ID);
        EInvoicingConfigStub::$values['ls_shop_ownEmailAddress'] = 'shop@example.org';
        $this->linkFile(self::STANDARD_INVOICE_SCRIPT, __DIR__ . '/../../src/Resources/contao/installerResources/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_invoice_01.php');
        $this->linkFile(self::EINVOICE_SCRIPT, __DIR__ . '/../../pcf-migrations/002-deploy-dynamic-attachment-einvoice-script/dynamicAttachment_einvoice_01.php');
        $this->linkFile(
            'files/merconisfiles/theme/dynamicAttachmentFiles/images/invoice_background_01.gif',
            __DIR__ . '/../../src/Resources/contao/installerResources/merconisfiles/dynamicAttachmentFiles/images/invoice_background_01.gif'
        );

        foreach (glob(__DIR__ . '/../Support/InvoiceMessageScripts/*.php') ?: [] as $testScriptFile) {
            $this->linkFile('files/test-scripts/' . basename($testScriptFile), $testScriptFile);
        }

        mkdir($this->projectDir . '/' . dirname(self::STATIC_ATTACHMENT), 0775, true);
        file_put_contents($this->projectDir . '/' . self::STATIC_ATTACHMENT, 'static attachment');

        $this->previousHooks = $GLOBALS['MERCONIS_HOOKS'] ?? null;
        unset($GLOBALS['MERCONIS_HOOKS']);
        $this->previousLanguage = $GLOBALS['TL_LANGUAGE'] ?? null;
        $GLOBALS['TL_LANGUAGE'] = 'de';
        dynamicAttachment_s7test_record::$receivedInvoiceRecords = [];
        dynamicAttachment_s7test_ownrecord::$invoiceDate = null;
    }

    protected function tearDown(): void
    {
        if ($this->previousHooks === null) {
            unset($GLOBALS['MERCONIS_HOOKS']);
        } else {
            $GLOBALS['MERCONIS_HOOKS'] = $this->previousHooks;
        }

        if ($this->previousLanguage === null) {
            unset($GLOBALS['TL_LANGUAGE']);
        } else {
            $GLOBALS['TL_LANGUAGE'] = $this->previousLanguage;
        }

        $this->forgetImportedHook();
        $this->tearDownStandardInvoiceScriptEnvironment();

        parent::tearDown();
    }

    public function testAllScriptsCorrectSendTheMessageWithAllInvoiceAttachmentsOfTheSameInvoiceRecord(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::EINVOICE_SCRIPT, self::RECORD_SCRIPT], 'customer@example.org', [self::STATIC_ATTACHMENT]),
        ]);

        $orderMessages->sendMessages();

        self::assertCount(1, $orderMessages->deliveredMessages);
        self::assertCount(4, $orderMessages->deliveredMessages[0]['attachedFiles']);
        self::assertCount(1, $orderMessages->savedMessages);
        self::assertSame(self::INVOICE_NUMBER, $orderMessages->savedMessages[0]['counterNr']);
        self::assertSame(
            [
                'files/merconisfiles/dynamicAttachmentFiles/generatedFiles/invoice_' . self::INVOICE_NUMBER . '.pdf',
                'files/merconisfiles/dynamicAttachmentFiles/generatedFiles/invoice-' . self::INVOICE_NUMBER . '-zugferd.pdf',
            ],
            array_slice($orderMessages->savedMessages[0]['dynamicAttachmentPaths'], 0, 2)
        );
        self::assertSame([self::MESSAGE_TYPE_ID], $orderMessages->dispatchDatesWrittenForMessageTypes);
        self::assertCount(1, dynamicAttachment_s7test_record::$receivedInvoiceRecords);
        self::assertSame(self::INVOICE_NUMBER, dynamicAttachment_s7test_record::$receivedInvoiceRecords[0]->invoiceNumber);
        $this->assertResult($orderMessages, MessageDispatchOutcome::SENT, true, []);
        $this->assertNothingReported();
    }

    public function testScriptWithoutFileHoldsBackTheMessageAndDeletesTheGeneratedFiles(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::NO_FILE_SCRIPT]),
        ]);

        $orderMessages->sendMessages();

        $this->assertHeldBack($orderMessages);
        self::assertSame([self::MESSAGE_TYPE_ID], $orderMessages->counterNrGeneratedForMessageTypes);
        $result = $this->assertResult($orderMessages, MessageDispatchOutcome::HELD_BACK, true, [
            new EInvoicingFailureReason(EInvoicingErrorCode::ATTACHMENT_NO_FILE, ['scriptFile' => self::NO_FILE_SCRIPT]),
        ]);
        self::assertSame(self::INVOICE_NUMBER, $result->invoiceNumber);
        self::assertTrue($result->isInvoiceNumberUnused());
        $this->assertReportedOnce(['EINVOICING_ATTACHMENT_NO_FILE'], self::INVOICE_NUMBER);
        self::assertStringContainsString(
            "\nRechnungsnummer: " . self::INVOICE_NUMBER . " (nicht verwendet; Lücke in der Nummernfolge)\nAusgang: zurückgehalten\n",
            $this->failureReporter->sentEmails[0]['text']
        );
        self::assertStringContainsString(
            'Invoice number: ' . self::INVOICE_NUMBER . ' (not used; gap in the number sequence). Outcome: held back.',
            $this->failureLogEntries()[0]
        );
    }

    public function testDeclaredScriptThatDoesNotRetrieveTheInvoiceRecordHoldsBackTheMessage(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('onStatusChangeImmediately', [
            $this->messageModel(41, [self::RECORD_SCRIPT, self::NO_FETCH_SCRIPT]),
        ]);

        $orderMessages->sendMessages();

        $this->assertHeldBack($orderMessages);
        $this->assertResult($orderMessages, MessageDispatchOutcome::HELD_BACK, true, [
            new EInvoicingFailureReason(EInvoicingErrorCode::ATTACHMENT_RECORD_NOT_USED, ['scriptFile' => self::NO_FETCH_SCRIPT]),
        ]);
        $this->assertReportedOnce(['EINVOICING_ATTACHMENT_RECORD_NOT_USED'], self::INVOICE_NUMBER);
    }

    public function testUndeclaredScriptInAnInvoiceMessageHasNotRetrievedTheInvoiceRecord(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('onStatusChangeCronHourly', [
            $this->messageModel(41, [self::UNDECLARED_SCRIPT]),
            $this->messageModel(42, [self::RECORD_SCRIPT], 'second@example.org'),
        ]);

        $orderMessages->sendMessages();

        $this->assertHeldBack($orderMessages);
        $this->assertResult($orderMessages, MessageDispatchOutcome::HELD_BACK, true, [
            new EInvoicingFailureReason(EInvoicingErrorCode::ATTACHMENT_RECORD_NOT_USED, ['scriptFile' => self::UNDECLARED_SCRIPT]),
        ]);
    }

    public function testScriptWithItsOwnInvoiceRecordCausesDifferentInvoiceRecordsEvenWithTheSameContent(): void
    {
        $this->bootScriptContainer();
        dynamicAttachment_s7test_ownrecord::$invoiceDate = new DateTimeImmutable('2026-12-03 10:00:00');
        $orderMessages = $this->createOrderMessages('onStatusChangeCronDaily', [
            $this->messageModel(41, [self::RECORD_SCRIPT, self::OWN_RECORD_SCRIPT]),
        ]);

        $orderMessages->sendMessages();

        $this->assertHeldBack($orderMessages);
        $this->assertResult($orderMessages, MessageDispatchOutcome::HELD_BACK, true, [
            new EInvoicingFailureReason(EInvoicingErrorCode::ATTACHMENT_RECORD_MISMATCH),
        ]);
        $this->assertReportedOnce(['EINVOICING_ATTACHMENT_RECORD_MISMATCH'], self::INVOICE_NUMBER);
    }

    public function testFailingScriptIsReportedWithItsErrorAndAsScriptWithoutFile(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::RECORD_SCRIPT, self::THROWING_SCRIPT]),
        ]);

        $orderMessages->sendMessages();

        $this->assertHeldBack($orderMessages);
        $this->assertResult($orderMessages, MessageDispatchOutcome::HELD_BACK, true, [
            new EInvoicingFailureReason(EInvoicingErrorCode::RUNTIME_ERROR, ['message' => 'Library failure in project script']),
            new EInvoicingFailureReason(EInvoicingErrorCode::ATTACHMENT_NO_FILE, ['scriptFile' => self::THROWING_SCRIPT]),
        ]);
    }

    public function testConfiguredScriptFileThatDoesNotExistDeliversNoFile(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::RECORD_SCRIPT, 'files/test-scripts/dynamicAttachment_missing.php']),
        ]);

        $orderMessages->sendMessages();

        $this->assertHeldBack($orderMessages);
        $this->assertResult($orderMessages, MessageDispatchOutcome::HELD_BACK, true, [
            new EInvoicingFailureReason(EInvoicingErrorCode::ATTACHMENT_NO_FILE, ['scriptFile' => 'files/test-scripts/dynamicAttachment_missing.php']),
        ]);
    }

    public function testClassicPdfSucceedsButTheEInvoiceFailsWithAnInvalidOutputFormat(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::EINVOICE_SCRIPT], 'customer@example.org', [], '[["einvoicingOutputFormat","pdf"]]'),
        ]);

        $orderMessages->sendMessages();

        $this->assertHeldBack($orderMessages);
        $this->assertResult($orderMessages, MessageDispatchOutcome::HELD_BACK, true, [
            new EInvoicingFailureReason(EInvoicingErrorCode::INVALID_OUTPUT_FORMAT, ['outputFormat' => 'pdf']),
            new EInvoicingFailureReason(EInvoicingErrorCode::ATTACHMENT_NO_FILE, ['scriptFile' => self::EINVOICE_SCRIPT]),
        ]);
        $this->assertReportedOnce(['EINVOICING_INVALID_OUTPUT_FORMAT', 'EINVOICING_ATTACHMENT_NO_FILE'], self::INVOICE_NUMBER);
    }

    public function testFailureOfStepOneWithARetainableTriggerAssignsNoNumber(): void
    {
        EInvoicingConfigStub::$values['ls_shop_einvoicingSellerName'] = '';
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::RECORD_SCRIPT]),
        ]);

        $orderMessages->sendMessages();

        $this->assertHeldBack($orderMessages);
        self::assertSame([], $orderMessages->counterNrGeneratedForMessageTypes);
        self::assertSame([], dynamicAttachment_s7test_record::$receivedInvoiceRecords);
        $result = $this->assertResult($orderMessages, MessageDispatchOutcome::HELD_BACK, true, [
            new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27),
        ]);
        self::assertNull($result->invoiceNumber);
        self::assertFalse($result->isInvoiceNumberUnused());
        $this->assertReportedOnce(['EINVOICING_MISSING_BT_27'], null);

        // Hinweis Review Stage 007: Nachholweg über den eigenen Auslöser, kein Hinweis auf den Zähler.
        $notificationText = $this->failureReporter->sentEmails[0]['text'];
        self::assertStringContainsString("\nAusgang: zurückgehalten\n", $notificationText);
        self::assertStringContainsString('Hinweis zum Nachholen: Bitte korrigieren Sie den Fehler und lösen Sie den Versand erneut aus', $notificationText);
        self::assertStringNotContainsString('Zähler', $notificationText);
        self::assertStringNotContainsString('merconis:einvoice:export', $notificationText);
    }

    public function testFailureOfStepOneWithAMandatoryTriggerSendsTheMessageWithoutInvoiceAttachmentsAndWithTheNumber(): void
    {
        EInvoicingConfigStub::$values['ls_shop_einvoicingSellerName'] = '';
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('asOrderConfirmation', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::EINVOICE_SCRIPT], 'customer@example.org', [self::STATIC_ATTACHMENT]),
        ]);

        $orderMessages->sendMessages();

        self::assertSame([self::MESSAGE_TYPE_ID], $orderMessages->counterNrGeneratedForMessageTypes);
        self::assertCount(1, $orderMessages->deliveredMessages);
        self::assertSame([$this->projectDir . '/' . self::STATIC_ATTACHMENT], $orderMessages->deliveredMessages[0]['attachedFiles']);
        self::assertCount(1, $orderMessages->savedMessages);
        self::assertSame(self::INVOICE_NUMBER, $orderMessages->savedMessages[0]['counterNr']);
        self::assertSame([], $orderMessages->savedMessages[0]['dynamicAttachmentPaths']);
        self::assertSame([self::MESSAGE_TYPE_ID], $orderMessages->dispatchDatesWrittenForMessageTypes);
        $this->assertNoGeneratedFiles();
        $result = $this->assertResult($orderMessages, MessageDispatchOutcome::SENT_WITHOUT_INVOICE_ATTACHMENTS, true, [
            new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27),
        ]);
        self::assertTrue($result->mandatoryTrigger);
        self::assertFalse($result->isInvoiceNumberUnused());
        $this->assertReportedOnce(['EINVOICING_MISSING_BT_27'], self::INVOICE_NUMBER);
        self::assertStringContainsString(
            "\nRechnungsnummer: " . self::INVOICE_NUMBER . "\nAusgang: ohne Rechnungsanhänge versendet\n",
            $this->failureReporter->sentEmails[0]['text']
        );
        self::assertStringContainsString(
            '--invoice-number="' . self::INVOICE_NUMBER . '"',
            $this->failureReporter->sentEmails[0]['text']
        );
    }

    public function testFailedAttachmentWithAMandatoryTriggerSendsTheMessageWithoutAllInvoiceAttachmentsAndDeletesThem(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('asOrderNotice', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::NO_FILE_SCRIPT]),
        ]);

        $orderMessages->sendMessages();

        self::assertCount(1, $orderMessages->deliveredMessages);
        self::assertSame([], $orderMessages->deliveredMessages[0]['attachedFiles']);
        self::assertCount(1, $orderMessages->savedMessages);
        self::assertSame(self::INVOICE_NUMBER, $orderMessages->savedMessages[0]['counterNr']);
        self::assertSame([], $orderMessages->savedMessages[0]['dynamicAttachmentPaths']);
        $this->assertNoGeneratedFiles();
        $this->assertResult($orderMessages, MessageDispatchOutcome::SENT_WITHOUT_INVOICE_ATTACHMENTS, true, [
            new EInvoicingFailureReason(EInvoicingErrorCode::ATTACHMENT_NO_FILE, ['scriptFile' => self::NO_FILE_SCRIPT]),
        ]);
        $this->assertReportedOnce(['EINVOICING_ATTACHMENT_NO_FILE'], self::INVOICE_NUMBER);
    }

    public function testMissingNumberWithDisabledCounterHoldsBackTheMessage(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::RECORD_SCRIPT]),
        ]);
        $orderMessages->counterNrToAssign = null;

        $orderMessages->sendMessages();

        $this->assertHeldBack($orderMessages);
        self::assertSame([], dynamicAttachment_s7test_record::$receivedInvoiceRecords);
        $this->assertResult($orderMessages, MessageDispatchOutcome::HELD_BACK, true, [
            new EInvoicingFailureReason(EInvoicingErrorCode::INVOICE_NUMBER_MISSING),
        ]);
        $this->assertReportedOnce(['EINVOICING_INVOICE_NUMBER_MISSING'], null);
    }

    public function testInvoiceMessageWithoutDeliveredModelIsNotSentAndDeletesItsFiles(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::EINVOICE_SCRIPT]),
        ]);
        $orderMessages->failingReceivers = ['customer@example.org'];

        $orderMessages->sendMessages();

        $this->assertNotDelivered($orderMessages);
        $result = $this->assertResult($orderMessages, MessageDispatchOutcome::NOT_DELIVERED, true, [
            new EInvoicingFailureReason(EInvoicingErrorCode::MESSAGE_DELIVERY_FAILED, ['message' => $this->deliveryFailureMessage()]),
        ]);
        self::assertTrue($result->isInvoiceNumberUnused());
        $this->assertDeliveryFailureLogged(1);

        // Manueller Versand: Rückmeldung im Backend statt Händlerbenachrichtigung; tl_log erklärt die Lücke.
        self::assertSame([], $this->failureReporter->sentEmails);
        self::assertCount(1, $this->failureLogEntries());
        self::assertStringContainsString(
            'Invoice number: ' . self::INVOICE_NUMBER . ' (not used; gap in the number sequence). Outcome: not delivered. Failure reasons: [EINVOICING_MESSAGE_DELIVERY_FAILED]',
            $this->failureLogEntries()[0]
        );
    }

    public function testInvoiceMessageWithAMandatoryTriggerWithoutDeliveredModelIsNotSentEither(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('asOrderConfirmation', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::EINVOICE_SCRIPT]),
        ]);
        $orderMessages->failingReceivers = ['customer@example.org'];

        $orderMessages->sendMessages();

        $this->assertNotDelivered($orderMessages);
        $this->assertResult($orderMessages, MessageDispatchOutcome::NOT_DELIVERED, true, [
            new EInvoicingFailureReason(EInvoicingErrorCode::MESSAGE_DELIVERY_FAILED, ['message' => $this->deliveryFailureMessage()]),
        ]);

        // Automatischer Auslöser: Händlerbenachrichtigung bei Zustellfehlern.
        $this->assertReportedOnce(['EINVOICING_MESSAGE_DELIVERY_FAILED'], self::INVOICE_NUMBER);
        self::assertStringContainsString("\nAusgang: nicht zugestellt\n", $this->failureReporter->sentEmails[0]['text']);
        self::assertStringContainsString('über die manuelle Erzeugung mit der vergebenen Rechnungsnummer', $this->failureReporter->sentEmails[0]['text']);
    }

    public function testInvoiceMessageOfAScheduledTaskWithoutDeliveredModelNotifiesTheMerchant(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('onStatusChangeCronHourly', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::RECORD_SCRIPT]),
        ]);
        $orderMessages->failingReceivers = ['customer@example.org'];

        $orderMessages->sendMessages();

        $this->assertNotDelivered($orderMessages);
        $this->assertReportedOnce(['EINVOICING_MESSAGE_DELIVERY_FAILED'], self::INVOICE_NUMBER);
        self::assertStringContainsString("\nAusgang: nicht zugestellt\n", $this->failureReporter->sentEmails[0]['text']);
        self::assertStringContainsString('lösen Sie den Versand erneut aus', $this->failureReporter->sentEmails[0]['text']);
    }

    /**
     * Drosselung über die Versandschleife: Zwei Läufe der Scheduled Task mit
     * demselben Fehler schreiben je einen `tl_log`-Eintrag und versenden eine
     * Händlerbenachrichtigung.
     */
    public function testRepeatedHeldBackDispatchWithTheSameFailureNotifiesTheMerchantOnce(): void
    {
        $this->bootScriptContainer();

        foreach ([1, 2] as $run) {
            $orderMessages = $this->createOrderMessages('onStatusChangeCronHourly', [
                $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::NO_FILE_SCRIPT]),
            ]);
            $orderMessages->sendMessages();
            $this->assertHeldBack($orderMessages);
        }

        self::assertCount(2, $this->failureLogEntries());
        self::assertCount(1, $this->failureReporter->sentEmails);
    }

    public function testBackendFeedbackOfAHeldBackMessageIsInTheLanguageOfTheBackendUser(): void
    {
        $this->backendUserLanguage = 'en';
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::NO_FILE_SCRIPT]),
        ]);

        $orderMessages->sendMessages();

        self::assertSame(
            [
                self::MESSAGE_TYPE_ID => [
                    'outcome' => 'held back',
                    'headline' => 'Order ' . $this->orderData['orderNr'] . ': The message type Invoice (4) was held back and not sent.',
                    'descriptions' => [
                        '[EINVOICING_ATTACHMENT_NO_FILE] The dynamic attachment "' . self::NO_FILE_SCRIPT . '" did not deliver a file. The invoice attachments of a message are only sent together.',
                    ],
                ],
            ],
            $orderMessages->getBackendFeedback()
        );
    }

    public function testBackendFeedbackNamesTheDeliveryFailureOfAMessageWithoutInvoiceAttachment(): void
    {
        $this->backendUserLanguage = 'de';
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::UNDECLARED_SCRIPT]),
        ]);
        $orderMessages->failingReceivers = ['customer@example.org'];

        $orderMessages->sendMessages();

        $backendFeedback = $orderMessages->getBackendFeedback();
        self::assertSame('not delivered', $backendFeedback[self::MESSAGE_TYPE_ID]['outcome']);
        self::assertSame(
            ['Die Nachricht konnte nicht zugestellt werden: ' . $this->deliveryFailureMessage()],
            $backendFeedback[self::MESSAGE_TYPE_ID]['descriptions']
        );
        self::assertSame([], $this->failureReporter->sentEmails);
    }

    public function testSuccessfulDispatchHasNoBackendFeedback(): void
    {
        $this->backendUserLanguage = 'de';
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::RECORD_SCRIPT]),
        ]);

        $orderMessages->sendMessages();

        self::assertSame([], $orderMessages->getBackendFeedback());
    }

    public function testInvoiceMessageWithOneOfTwoModelsDeliveredKeepsFilesAndNumber(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::RECORD_SCRIPT], 'customer@example.org'),
            $this->messageModel(42, [self::RECORD_SCRIPT], 'failing@example.org'),
        ]);
        $orderMessages->failingReceivers = ['failing@example.org'];

        $orderMessages->sendMessages();

        self::assertSame([self::MESSAGE_TYPE_ID], $orderMessages->counterNrGeneratedForMessageTypes);
        self::assertCount(1, $orderMessages->deliveredMessages);
        self::assertSame('customer@example.org', $orderMessages->deliveredMessages[0]['receiver']);
        self::assertCount(1, $orderMessages->savedMessages);
        self::assertSame(41, $orderMessages->savedMessages[0]['messageModelID']);
        self::assertSame([self::MESSAGE_TYPE_ID], $orderMessages->dispatchDatesWrittenForMessageTypes);
        self::assertCount(1, $this->generatedFiles('files/merconisfiles/dynamicAttachmentFiles/generatedFiles'));
        self::assertCount(2, $this->generatedFiles(InvoiceMessageTestScriptOutput::OUTPUT_DIRECTORY));
        $result = $this->assertResult($orderMessages, MessageDispatchOutcome::SENT, true, []);
        self::assertSame([$this->deliveryFailureMessage()], $result->deliveryFailures);
        self::assertFalse($result->isInvoiceNumberUnused());
        $this->assertDeliveryFailureLogged(1);
    }

    public function testMessageWithoutInvoiceAttachmentAndOnlyModelNotDeliveredIsNotSaved(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::UNDECLARED_SCRIPT]),
        ]);
        $orderMessages->failingReceivers = ['customer@example.org'];

        $orderMessages->sendMessages();

        self::assertSame([], $orderMessages->savedMessages);
        self::assertSame([], $orderMessages->dispatchDatesWrittenForMessageTypes);
        $result = $this->assertResult($orderMessages, MessageDispatchOutcome::NOT_DELIVERED, false, []);
        self::assertSame([$this->deliveryFailureMessage()], $result->deliveryFailures);
        $this->assertDeliveryFailureLogged(1);
        self::assertSame([], $this->failureReporter->sentEmails);
    }

    public function testMessageWithoutInvoiceAttachmentAndOneOfTwoModelsDeliveredSavesTheDeliveredModel(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('asOrderNotice', [
            $this->messageModel(41, [], 'failing@example.org'),
            $this->messageModel(42, [], 'merchant@example.org'),
        ]);
        $orderMessages->failingReceivers = ['failing@example.org'];

        $orderMessages->sendMessages();

        self::assertCount(1, $orderMessages->savedMessages);
        self::assertSame(42, $orderMessages->savedMessages[0]['messageModelID']);
        self::assertSame([self::MESSAGE_TYPE_ID], $orderMessages->dispatchDatesWrittenForMessageTypes);
        $this->assertResult($orderMessages, MessageDispatchOutcome::SENT, false, []);
        $this->assertDeliveryFailureLogged(1);
    }

    public function testMessageWithoutInvoiceAttachmentIsSentUnchangedWithoutChecks(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::UNDECLARED_SCRIPT], 'customer@example.org', [self::STATIC_ATTACHMENT]),
        ]);

        $orderMessages->sendMessages();

        self::assertCount(1, $orderMessages->deliveredMessages);
        self::assertCount(2, $orderMessages->deliveredMessages[0]['attachedFiles']);
        self::assertCount(1, $orderMessages->savedMessages);
        self::assertCount(1, $orderMessages->savedMessages[0]['dynamicAttachmentPaths']);
        $this->assertResult($orderMessages, MessageDispatchOutcome::SENT, false, []);
        $this->assertNothingReported();
    }

    public function testInvoiceMessageWithoutModelToSendAssignsNoNumberAndHasNoResult(): void
    {
        $this->bootScriptContainer();
        $messageModel = $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::RECORD_SCRIPT]);
        $messageModel['senderAddress'] = 'no-email-address';
        $orderMessages = $this->createOrderMessages('manual', [$messageModel]);

        $orderMessages->sendMessages();

        $this->assertHeldBack($orderMessages);
        self::assertSame([], $orderMessages->counterNrGeneratedForMessageTypes);
        self::assertSame([], dynamicAttachment_s7test_record::$receivedInvoiceRecords);
        self::assertSame([], $orderMessages->getDispatchResults());
        $this->assertNothingReported();
        self::assertNull($this->dispatchContext->getActiveDispatchForOrder((int) $this->orderData['id']));
    }

    public function testRestockAndWithdrawalTriggersAreNoInvoiceMessages(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('asWithdrawalConfirmation', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::UNDECLARED_SCRIPT]),
        ]);

        $orderMessages->sendMessages();

        self::assertCount(1, $orderMessages->savedMessages);
        self::assertCount(2, $orderMessages->savedMessages[0]['dynamicAttachmentPaths']);
        $this->assertResult($orderMessages, MessageDispatchOutcome::SENT, false, []);
    }

    /**
     * Rechnungsdatum 31.12. um 23:59:59; der Hook läuft erst am 01.01. Die
     * Platzhalter rechnen ab dem Rechnungsdatum des Versandkontexts
     * (`spec/product/27-e-invoicing.md`, Abschnitt 6.2).
     */
    public function testPlaceholdersOfAnInvoiceMessageCountFromTheInvoiceDateOfTheDispatchOverMidnight(): void
    {
        $clock = new class implements ClockInterface {
            private int $calls = 0;

            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable($this->calls++ === 0 ? '2026-12-31 23:59:59' : '2027-01-01 00:00:30');
            }
        };
        $this->bootScriptContainer($clock);
        $this->registerHook($clock);
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::STANDARD_INVOICE_SCRIPT, self::RECORD_SCRIPT]),
        ]);

        $orderMessages->sendMessages();

        self::assertCount(1, $orderMessages->savedMessages);
        self::assertSame('Rechnung ' . self::INVOICE_NUMBER, $orderMessages->savedMessages[0]['subject']);
        self::assertSame('Fällig am 14.01.2027', $orderMessages->savedMessages[0]['bodyRawtext']);
        self::assertSame(
            self::INVOICE_NUMBER . '|2026-12-31 23:59:59',
            array_values(array_filter(
                $orderMessages->attachmentContentsAtDelivery[0],
                static fn (string $path): bool => str_starts_with($path, InvoiceMessageTestScriptOutput::OUTPUT_DIRECTORY),
                ARRAY_FILTER_USE_KEY
            ))[0]
        );
    }

    public function testDispatchContextExistsOnlyDuringTheDispatch(): void
    {
        $this->bootScriptContainer();
        $orderMessages = $this->createOrderMessages('manual', [
            $this->messageModel(41, [self::RECORD_SCRIPT]),
        ]);

        $orderMessages->sendMessages();

        self::assertNull($this->dispatchContext->getActiveDispatchForOrder((int) $this->orderData['id']));
        self::assertNotSame(
            dynamicAttachment_s7test_record::$receivedInvoiceRecords[0],
            $this->invoiceRecordService->getInvoiceRecord($this->orderData, self::INVOICE_NUMBER)
        );
    }

    /**
     * @param list<array<string, mixed>> $messageModels
     */
    private function createOrderMessages(string $sendWhen, array $messageModels): RecordingOrderMessages
    {
        $messageModelsById = [];

        foreach ($messageModels as $messageModel) {
            $messageModelsById[$messageModel['id']] = $messageModel;
        }

        return RecordingOrderMessages::create(
            $this->orderData,
            [self::MESSAGE_TYPE_ID => ['id' => self::MESSAGE_TYPE_ID, 'alias' => 'invoice', 'sendWhen' => $sendWhen, 'useCounter' => '1']],
            $messageModelsById
        );
    }

    /**
     * @param list<string> $dynamicAttachments
     * @param list<string> $attachments
     *
     * @return array<string, mixed>
     */
    private function messageModel(
        int $id,
        array $dynamicAttachments,
        string $receiver = 'customer@example.org',
        array $attachments = [],
        string $flexParameters = '',
    ): array {
        return [
            'id' => $id,
            'pid' => self::MESSAGE_TYPE_ID,
            'flex_parameters' => $flexParameters,
            'senderAddress' => 'shop@example.org',
            'useHTML' => '',
            'useRawtext' => '1',
            'externalImages' => '',
            'sendToCustomerAddress1' => '',
            'customerDataType1' => '',
            'customerDataField1' => '',
            'sendToCustomerAddress2' => '',
            'customerDataType2' => '',
            'customerDataField2' => '',
            'sendToMemberAddress' => '',
            'sendToSpecificAddress' => '1',
            'specificAddress' => $receiver,
            'messageLanguage' => 'de',
            'multilanguage' => [
                'subject' => 'Rechnung ##counterNr##',
                'content_rawtext' => 'Fällig am ##einvoicingPaymentDueDate##',
                'dynamicAttachments' => serialize($dynamicAttachments),
                'attachments' => serialize($attachments),
            ],
        ];
    }

    private function registerHook(ClockInterface $clock): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAssociative')
            ->willReturnCallback(fn (string $query): array|false => str_contains($query, 'tl_ls_shop_payment_methods') ? $this->paymentMethod : false);

        System::getContainer()->set(EInvoicingOrderMessageHook::class, new EInvoicingOrderMessageHook(
            $this->messageTypeContext,
            $this->createPaymentAndHeaderDataResolver($connection),
            $clock,
            $this->dispatchContext
        ));
        $GLOBALS['MERCONIS_HOOKS']['beforeSendingOrderMessage'] = [[EInvoicingOrderMessageHook::class, 'beforeSendingOrderMessage']];
        $this->forgetImportedHook();
    }

    /**
     * `System::importStatic()` behält importierte Instanzen über Tests hinweg.
     */
    private function forgetImportedHook(): void
    {
        $staticObjects = new \ReflectionProperty(System::class, 'arrStaticObjects');
        $importedObjects = $staticObjects->getValue();
        unset($importedObjects[EInvoicingOrderMessageHook::class]);
        $staticObjects->setValue(null, $importedObjects);
    }

    private function linkFile(string $relativePath, string $sourceFile): void
    {
        $targetPath = $this->projectDir . '/' . $relativePath;

        if (!is_dir(dirname($targetPath))) {
            mkdir(dirname($targetPath), 0775, true);
        }

        symlink((string) realpath($sourceFile), $targetPath);
    }

    /**
     * @param list<EInvoicingFailureReason> $expectedFailureReasons
     */
    private function assertResult(
        RecordingOrderMessages $orderMessages,
        MessageDispatchOutcome $expectedOutcome,
        bool $expectedInvoiceMessage,
        array $expectedFailureReasons,
    ): MessageDispatchResult {
        $results = $orderMessages->getDispatchResults();

        self::assertCount(1, $results);
        self::assertSame(self::MESSAGE_TYPE_ID, $results[0]->messageTypeId);
        self::assertSame($expectedOutcome, $results[0]->outcome);
        self::assertSame($expectedInvoiceMessage, $results[0]->invoiceMessage);
        self::assertEquals($expectedFailureReasons, $results[0]->failureReasons);

        return $results[0];
    }

    private function assertHeldBack(RecordingOrderMessages $orderMessages): void
    {
        self::assertSame([], $orderMessages->deliveredMessages);
        self::assertSame([], $orderMessages->savedMessages);
        self::assertSame([], $orderMessages->dispatchDatesWrittenForMessageTypes);
        $this->assertNoGeneratedFiles();
    }

    private function assertNotDelivered(RecordingOrderMessages $orderMessages): void
    {
        self::assertSame([], $orderMessages->deliveredMessages);
        self::assertSame([], $orderMessages->savedMessages);
        self::assertSame([], $orderMessages->dispatchDatesWrittenForMessageTypes);
        self::assertSame([self::MESSAGE_TYPE_ID], $orderMessages->counterNrGeneratedForMessageTypes);
        $this->assertNoGeneratedFiles();
    }

    private function assertNoGeneratedFiles(): void
    {
        foreach (self::GENERATED_FILES_DIRECTORIES as $generatedFilesDirectory) {
            self::assertSame([], $this->generatedFiles($generatedFilesDirectory), $generatedFilesDirectory);
        }
    }

    /**
     * @return list<string>
     */
    private function generatedFiles(string $relativeDirectory): array
    {
        return array_values(array_filter(
            glob($this->projectDir . '/' . $relativeDirectory . '/*') ?: [],
            'is_file'
        ));
    }

    /**
     * @param list<string> $expectedCodes
     */
    private function assertReportedOnce(array $expectedCodes, ?string $expectedInvoiceNumber): void
    {
        $failureLogEntries = $this->failureLogEntries();

        self::assertCount(1, $failureLogEntries);
        self::assertCount(1, $this->failureReporter->sentEmails);

        foreach ($expectedCodes as $expectedCode) {
            self::assertStringContainsString('[' . $expectedCode . ']', $failureLogEntries[0]);
            self::assertStringContainsString('[' . $expectedCode . ']', $this->failureReporter->sentEmails[0]['text']);
        }

        self::assertStringContainsString('Message type: Rechnung (4).', $failureLogEntries[0]);

        if ($expectedInvoiceNumber === null) {
            self::assertStringNotContainsString('Rechnungsnummer: ', $this->failureReporter->sentEmails[0]['text']);
        } else {
            self::assertStringContainsString('Rechnungsnummer: ' . $expectedInvoiceNumber, $this->failureReporter->sentEmails[0]['text']);
        }
    }

    /**
     * `tl_log`-Einträge des Fehler-Reporters (Abschnitt 3.6, Regel 5).
     *
     * @return list<string>
     */
    private function failureLogEntries(): array
    {
        return array_values(array_map(
            static fn (array $record): string => $record['message'],
            array_filter(
                $this->contaoLogger->records,
                static fn (array $record): bool => str_starts_with($record['message'], 'MERCONIS E-INVOICING:')
            )
        ));
    }

    private function assertNothingReported(): void
    {
        self::assertSame([], array_values(array_filter(
            $this->contaoLogger->records,
            static fn (array $record): bool => $record['level'] === LogLevel::ERROR
        )));
        self::assertSame([], $this->failureReporter->sentEmails);
    }

    private function assertDeliveryFailureLogged(int $expectedCount): void
    {
        $deliveryFailureEntries = array_values(array_filter(
            $this->contaoLogger->records,
            static fn (array $record): bool => $record['level'] === LogLevel::ERROR && str_contains($record['message'], 'could not be delivered')
        ));

        self::assertCount($expectedCount, $deliveryFailureEntries);
        self::assertStringContainsString($this->deliveryFailureMessage(), $deliveryFailureEntries[0]['message']);
    }

    private function deliveryFailureMessage(): string
    {
        return 'Expected response code 250 but got code "554", with message "554 5.7.1 Relay access denied".';
    }
}
