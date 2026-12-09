<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';
require_once __DIR__ . '/../Support/EInvoicingTestServices.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingOrderMessageHook;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\InvoiceMessageDispatch;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\InvoiceMessageDispatchContext;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\MessageDispatchOutcome;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\MessageDispatchResult;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingMerchantNotificationThrottle;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingMessageTypeContext;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFailureTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFallbackLanguageStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingRecordingFailureReporter;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingTestServices;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Clock\MockClock;

final class EInvoicingFailureReporterTest extends TestCase
{
    use EInvoicingTestServices;

    private const ORDER_ID = 84;

    private const ORDER_NUMBER = '2026112084';

    private const INVOICE_NUMBER = '2026112019';

    private const INVOICE_MESSAGE_TYPE_ID = 4;

    private const RUNTIME_ERROR_WITHOUT_MESSAGE = '[EINVOICING_RUNTIME_ERROR] An unexpected error occurred during e-invoice generation.';

    private const DELIVERY_DATE_HINT_DE = 'Hinweis zum Lieferdatum: Wird die Rechnung nicht im Kalendermonat der Leistung ausgestellt, '
        . 'tragen Sie vor der Erzeugung das Lieferdatum an der Bestellung ein (Feld "Lieferdatum (BT-72)"). '
        . 'Ohne Eintrag gilt das Rechnungsdatum als Lieferdatum.';

    private const DELIVERY_DATE_HINT_EN = 'Note on the delivery date: If the invoice is not issued in the calendar month of the supply, '
        . 'enter the delivery date on the order before generating the invoice (field "Delivery date (BT-72)"). '
        . 'Without an entry, the invoice date is used as the delivery date.';

    private bool $languageStringsExisted = false;

    private mixed $originalLanguageStrings = null;

    private mixed $originalLanguage = null;

    /**
     * @var list<string>
     */
    private array $loggedErrors = [];

    private EInvoicingMessageTypeContext $messageTypeContext;

    private InvoiceMessageDispatchContext $dispatchContext;

    private MockObject&Connection $connection;

    private MockClock $clock;

    private EInvoicingMerchantNotificationThrottle $notificationThrottle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new MockClock(new \DateTimeImmutable('2026-12-03 10:00:00'));
        $this->notificationThrottle = EInvoicingFailureTestSupport::createNotificationThrottle($this->clock);

        $this->languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $this->originalLanguageStrings = $GLOBALS['TL_LANG'] ?? null;
        $this->originalLanguage = $GLOBALS['TL_LANGUAGE'] ?? null;
        $GLOBALS['TL_LANGUAGE'] = 'en';
        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingFallbackLanguageStub::reset();
        EInvoicingConfigStub::$values = ['ls_shop_ownEmailAddress' => 'shop@example.org'];
        $this->messageTypeContext = new EInvoicingMessageTypeContext();
        $this->dispatchContext = new InvoiceMessageDispatchContext();
        $this->connection = $this->createMock(Connection::class);
        $this->connection
            ->method('fetchAssociative')
            ->willReturnCallback(static fn (string $query, array $parameters): array|false => $parameters === [self::INVOICE_MESSAGE_TYPE_ID]
                ? ['id' => self::INVOICE_MESSAGE_TYPE_ID, 'title' => 'Rechnung', 'title_de' => 'Rechnung', 'title_en' => 'Invoice']
                : false);
    }

    protected function tearDown(): void
    {
        if ($this->languageStringsExisted) {
            $GLOBALS['TL_LANG'] = $this->originalLanguageStrings;
        } else {
            unset($GLOBALS['TL_LANG']);
        }

        if ($this->originalLanguage === null) {
            unset($GLOBALS['TL_LANGUAGE']);
        } else {
            $GLOBALS['TL_LANGUAGE'] = $this->originalLanguage;
        }

        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingFallbackLanguageStub::reset();
        EInvoicingConfigStub::$values = [];

        parent::tearDown();
    }

    public function testMerchantNotificationIsWrittenInTheFallbackLanguageWithAllDetails(): void
    {
        $this->messageTypeContext->remember(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID);
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);

        self::assertCount(1, $reporter->sentEmails);
        self::assertSame('shop@example.org', $reporter->sentEmails[0]['recipient']);
        self::assertSame('Fehler im Nachrichtenversand der E-Rechnung zu Bestellung 2026112084', $reporter->sentEmails[0]['subject']);
        self::assertSame(
            implode("\n", [
                'Beim Nachrichtenversand ist in einer Rechnungsnachricht ein Fehler aufgetreten.',
                '',
                'Bestellnummer: 2026112084',
                'Nachrichtentyp: Rechnung (4)',
                'Rechnungsnummer: 2026112019',
                '',
                'Fehlergründe:',
                '[EINVOICING_MISSING_BT_89] Für den Zahlungsart-Code 59 ist die Mandatsreferenz (BT-89) erforderlich.',
                '[EINVOICING_MISSING_BT_91] Für den Zahlungsart-Code 59 ist die IBAN des Käufers (BT-91) erforderlich.',
                '',
                'Hinweis zum Nachholen: Bitte korrigieren Sie den Fehler und erzeugen Sie die E-Rechnung anschließend über die manuelle Erzeugung '
                . 'mit der vergebenen Rechnungsnummer. Die Datei stellen Sie dem Kunden selbst zu: '
                . 'vendor/bin/contao-console merconis:einvoice:export "2026112084" --invoice-number="2026112019"',
                '',
                self::DELIVERY_DATE_HINT_DE,
            ]),
            $reporter->sentEmails[0]['text']
        );
        self::assertContains(['einvoicing', 'de', true], EInvoicingLanguageFileLoaderStub::$calls);
    }

    public function testMerchantNotificationFollowsAnEnglishFallbackLanguage(): void
    {
        EInvoicingFallbackLanguageStub::$fallbackLanguage = 'en';
        $GLOBALS['TL_LANGUAGE'] = 'de';
        $this->messageTypeContext->remember(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID);
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);

        self::assertSame('Error in the e-invoice message dispatch for order 2026112084', $reporter->sentEmails[0]['subject']);
        self::assertStringContainsString("\nMessage type: Invoice (4)\n", $reporter->sentEmails[0]['text']);
        self::assertStringContainsString("\nInvoice number: 2026112019\n", $reporter->sentEmails[0]['text']);
        self::assertStringContainsString(
            "\n[EINVOICING_MISSING_BT_89] Payment means code 59 requires the mandate reference (BT-89).\n",
            $reporter->sentEmails[0]['text']
        );
        self::assertNotContains(['einvoicing', 'de', true], EInvoicingLanguageFileLoaderStub::$calls);
    }

    public function testMerchantNotificationWithoutInvoiceNumberAsksForAnInvoiceNumberOnRegeneration(): void
    {
        $this->messageTypeContext->remember(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID);
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure(
            $this->createOrderData(),
            EInvoicingGenerationException::forReason(EInvoicingErrorCode::INVOICE_NUMBER_MISSING),
            null
        );

        self::assertSame(
            implode("\n", [
                'Beim Nachrichtenversand ist in einer Rechnungsnachricht ein Fehler aufgetreten.',
                '',
                'Bestellnummer: 2026112084',
                'Nachrichtentyp: Rechnung (4)',
                '',
                'Fehlergründe:',
                '[EINVOICING_INVOICE_NUMBER_MISSING] Es wurde keine Rechnungsnummer übergeben.',
                '',
                'Hinweis zum Nachholen: Beim Nachrichtenversand wurde keine Rechnungsnummer vergeben (z. B. weil der Zähler des Nachrichtentyps deaktiviert ist). '
                . 'Bitte korrigieren Sie den Fehler und erzeugen Sie die E-Rechnung anschließend über die manuelle Erzeugung; dabei ist eine Rechnungsnummer anzugeben. '
                . 'Die Datei stellen Sie dem Kunden selbst zu: vendor/bin/contao-console merconis:einvoice:export "2026112084" --invoice-number="<Rechnungsnummer>"',
                '',
                self::DELIVERY_DATE_HINT_DE,
            ]),
            $reporter->sentEmails[0]['text']
        );
    }

    public function testBlankInvoiceNumberIsTreatedAsMissing(): void
    {
        $this->messageTypeContext->remember(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID);
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), '  ');

        self::assertStringNotContainsString('Rechnungsnummer: ', $reporter->sentEmails[0]['text']);
        self::assertStringContainsString('--invoice-number="<Rechnungsnummer>"', $reporter->sentEmails[0]['text']);
    }

    public function testMerchantNotificationContainsAHintWhenNoMessageTypeContextExists(): void
    {
        $this->connection->expects(self::never())->method('fetchAssociative');
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);

        self::assertStringContainsString("\nNachrichtentyp: konnte nicht ermittelt werden\n", $reporter->sentEmails[0]['text']);
        self::assertStringNotContainsString('Rechnung (4)', $reporter->sentEmails[0]['text']);
        self::assertStringContainsString('Message type: could not be determined.', $this->loggedErrors[0]);
    }

    public function testContextOfAnEarlierOrderDoesNotReachTheNotification(): void
    {
        $this->messageTypeContext->remember(83, self::INVOICE_MESSAGE_TYPE_ID);
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);

        self::assertStringContainsString("\nNachrichtentyp: konnte nicht ermittelt werden\n", $reporter->sentEmails[0]['text']);
        self::assertStringContainsString('Message type: could not be determined.', $this->loggedErrors[0]);
    }

    public function testUnknownMessageTypeRecordIsReportedAsNotDeterminable(): void
    {
        $this->messageTypeContext->remember(self::ORDER_ID, 999);
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);

        self::assertStringContainsString("\nNachrichtentyp: konnte nicht ermittelt werden\n", $reporter->sentEmails[0]['text']);
    }

    public function testMessageTypeContextStoredByTheHookArrivesAtTheReporter(): void
    {
        $hook = new EInvoicingOrderMessageHook(
            $this->messageTypeContext,
            $this->createPaymentAndHeaderDataResolver(),
            new MockClock(new \DateTimeImmutable('2026-12-03 10:00:00')),
            $this->dispatchContext
        );
        $hook->beforeSendingOrderMessage(
            ['pid' => (string) self::INVOICE_MESSAGE_TYPE_ID, 'messageLanguage' => 'de'],
            ['id' => (string) self::ORDER_ID]
        );
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);

        self::assertStringContainsString("\nNachrichtentyp: Rechnung (4)\n", $reporter->sentEmails[0]['text']);
        self::assertStringContainsString('Message type: Rechnung (4).', $this->loggedErrors[0]);
    }

    public function testScriptFailureDuringAnInvoiceMessageIsCollectedInTheDispatchContextInsteadOfReported(): void
    {
        $dispatch = new InvoiceMessageDispatch(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID, false, new \DateTimeImmutable('2026-12-03 10:00:00'));
        $this->dispatchContext->activate($dispatch);
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);

        self::assertSame([], $reporter->sentEmails);
        self::assertSame([], $this->loggedErrors);
        self::assertSame(
            [EInvoicingErrorCode::MISSING_BT_89, EInvoicingErrorCode::MISSING_BT_91],
            array_map(static fn (EInvoicingFailureReason $failureReason): EInvoicingErrorCode => $failureReason->code, $dispatch->getFailureReasons())
        );
    }

    public function testDispatchContextOfAnotherOrderDoesNotCollectTheFailure(): void
    {
        $this->dispatchContext->activate(new InvoiceMessageDispatch(83, self::INVOICE_MESSAGE_TYPE_ID, false, new \DateTimeImmutable('2026-12-03 10:00:00')));
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);

        self::assertCount(1, $reporter->sentEmails);
        self::assertCount(1, $this->loggedErrors);
    }

    /**
     * Zurückgehaltene manuelle Nachricht mit einem Fehler in Schritt 1: keine
     * Nummer, Ausgang "zurückgehalten" und der Hinweis, den Versand erneut
     * auszulösen, statt der manuellen Erzeugung
     * (`spec/product/27-e-invoicing.md`, Abschnitt 3.6, Regel 3).
     */
    public function testHeldBackMessageWithoutNumberNamesTheOutcomeAndTheRetryOverTheOwnTrigger(): void
    {
        $reporter = $this->createReporter();
        $dispatch = $this->createDispatch(false, true, null, [$this->createMissingSellerAccountReason()]);

        $reporter->reportInvoiceMessageFailure($this->createOrderData(), $dispatch, $this->createDispatchResult($dispatch, MessageDispatchOutcome::HELD_BACK));

        self::assertCount(1, $reporter->sentEmails);
        self::assertSame(
            implode("\n", [
                'Beim Nachrichtenversand ist in einer Rechnungsnachricht ein Fehler aufgetreten.',
                '',
                'Bestellnummer: 2026112084',
                'Nachrichtentyp: Rechnung (4)',
                'Ausgang: zurückgehalten',
                '',
                'Fehlergründe:',
                '[EINVOICING_MISSING_BT_84] Für den Zahlungsart-Code 58 ist mindestens ein Verkäuferkonto mit IBAN (BT-84) erforderlich. '
                . 'Bitte erfassen Sie die Verkäuferkonten in den Grundeinstellungen.',
                '',
                'Hinweis zum Nachholen: Bitte korrigieren Sie den Fehler und lösen Sie den Versand erneut aus, je nach Auslöser über die Schaltfläche '
                . 'in der Bestellübersicht, durch erneutes Speichern der Bestellung oder durch den nächsten Lauf der Scheduled Task.',
                '',
                self::DELIVERY_DATE_HINT_DE,
            ]),
            $reporter->sentEmails[0]['text']
        );
        self::assertStringNotContainsString('Zähler', $reporter->sentEmails[0]['text']);
        self::assertStringNotContainsString('merconis:einvoice:export', $reporter->sentEmails[0]['text']);
        self::assertSame(
            [
                'MERCONIS E-INVOICING: Invoice message for order "2026112084" failed. Entry point: message dispatch. '
                . 'Message type: Rechnung (4). Outcome: held back. Failure reasons: '
                . '[EINVOICING_MISSING_BT_84] Payment means code 58 requires at least one seller account with an IBAN (BT-84). '
                . 'Please enter the seller accounts in the basic settings. '
                . 'How to catch up: Please correct the error and trigger the dispatch again, depending on the trigger via the button in the order overview, '
                . 'by saving the order again or with the next run of the scheduled task. '
                . self::DELIVERY_DATE_HINT_EN,
            ],
            $this->loggedErrors
        );
    }

    /**
     * Zurückgehalten nach der Nummernvergabe: Die Nummer ist eine Lücke;
     * Benachrichtigung und `tl_log` nennen sie als nicht verwendet
     * (Abschnitt 3.6, Regel 5).
     */
    public function testHeldBackMessageAfterNumberAssignmentNamesTheUnusedNumber(): void
    {
        $reporter = $this->createReporter();

        $this->reportHeldBackMessage($reporter, [
            new EInvoicingFailureReason(EInvoicingErrorCode::ATTACHMENT_NO_FILE, ['scriptFile' => 'files/a.php']),
            new EInvoicingFailureReason(EInvoicingErrorCode::ATTACHMENT_RECORD_MISMATCH),
        ]);

        self::assertCount(1, $reporter->sentEmails);
        self::assertStringContainsString(
            "\nRechnungsnummer: 2026112019 (nicht verwendet; Lücke in der Nummernfolge)\nAusgang: zurückgehalten\n",
            $reporter->sentEmails[0]['text']
        );
        self::assertStringContainsString(
            "\n[EINVOICING_ATTACHMENT_NO_FILE] Der dynamische Anhang \"files/a.php\" hat keine Datei geliefert.",
            $reporter->sentEmails[0]['text']
        );
        self::assertStringContainsString("\n[EINVOICING_ATTACHMENT_RECORD_MISMATCH] ", $reporter->sentEmails[0]['text']);
        self::assertStringContainsString('Hinweis zum Nachholen: Bitte korrigieren Sie den Fehler und lösen Sie den Versand erneut aus', $reporter->sentEmails[0]['text']);
        self::assertSame(
            'MERCONIS E-INVOICING: Invoice message for order "2026112084" failed. Entry point: message dispatch. '
            . 'Message type: Rechnung (4). Invoice number: 2026112019 (not used; gap in the number sequence). Outcome: held back. Failure reasons: '
            . '[EINVOICING_ATTACHMENT_NO_FILE] The dynamic attachment "files/a.php" did not deliver a file. The invoice attachments of a message are only sent together.'
            . ' | [EINVOICING_ATTACHMENT_RECORD_MISMATCH] The invoice attachments of the message are based on different invoice records. Every script must use the invoice record of the dispatch instead of determining its own.'
            . ' How to catch up: Please correct the error and trigger the dispatch again, depending on the trigger via the button in the order overview, '
            . 'by saving the order again or with the next run of the scheduled task. '
            . self::DELIVERY_DATE_HINT_EN,
            $this->loggedErrors[0]
        );
    }

    public function testMandatoryTriggerSentWithoutInvoiceAttachmentsNamesTheManualGenerationWithTheNumber(): void
    {
        $reporter = $this->createReporter();
        $dispatch = $this->createDispatch(true, false, self::INVOICE_NUMBER, [$this->createMissingSellerAccountReason()]);

        $reporter->reportInvoiceMessageFailure(
            $this->createOrderData(),
            $dispatch,
            $this->createDispatchResult($dispatch, MessageDispatchOutcome::SENT_WITHOUT_INVOICE_ATTACHMENTS)
        );

        self::assertStringContainsString(
            "\nRechnungsnummer: 2026112019\nAusgang: ohne Rechnungsanhänge versendet\n",
            $reporter->sentEmails[0]['text']
        );
        self::assertStringEndsWith(
            "\n\nHinweis zum Nachholen: Bitte korrigieren Sie den Fehler und erzeugen Sie die E-Rechnung anschließend über die manuelle Erzeugung "
            . 'mit der vergebenen Rechnungsnummer. Die Datei stellen Sie dem Kunden selbst zu: '
            . 'vendor/bin/contao-console merconis:einvoice:export "2026112084" --invoice-number="2026112019"'
            . "\n\n" . self::DELIVERY_DATE_HINT_DE,
            $reporter->sentEmails[0]['text']
        );
        self::assertStringContainsString(
            'Invoice number: 2026112019. Outcome: sent without invoice attachments. Failure reasons: ',
            $this->loggedErrors[0]
        );
        self::assertStringEndsWith(
            'How to catch up: Please correct the error and then generate the e-invoice manually with the assigned invoice number. '
            . 'You deliver the file to the customer yourself: vendor/bin/contao-console merconis:einvoice:export "2026112084" --invoice-number="2026112019" '
            . self::DELIVERY_DATE_HINT_EN,
            $this->loggedErrors[0]
        );
    }

    public function testMandatoryTriggerWithoutNumberAsksForAnInvoiceNumberOnManualGeneration(): void
    {
        $reporter = $this->createReporter();
        $dispatch = $this->createDispatch(true, false, null, [new EInvoicingFailureReason(EInvoicingErrorCode::INVOICE_NUMBER_MISSING)]);

        $reporter->reportInvoiceMessageFailure(
            $this->createOrderData(),
            $dispatch,
            $this->createDispatchResult($dispatch, MessageDispatchOutcome::SENT_WITHOUT_INVOICE_ATTACHMENTS)
        );

        self::assertStringNotContainsString('Rechnungsnummer: ', $reporter->sentEmails[0]['text']);
        self::assertStringContainsString("\nAusgang: ohne Rechnungsanhänge versendet\n", $reporter->sentEmails[0]['text']);
        self::assertStringContainsString(
            'Hinweis zum Nachholen: Beim Nachrichtenversand wurde keine Rechnungsnummer vergeben (z. B. weil der Zähler des Nachrichtentyps deaktiviert ist).',
            $reporter->sentEmails[0]['text']
        );
        self::assertStringContainsString('--invoice-number="<Rechnungsnummer>"', $reporter->sentEmails[0]['text']);
        self::assertStringNotContainsString('Invoice number: ', $this->loggedErrors[0]);
        self::assertStringContainsString('--invoice-number="<invoice number>"', $this->loggedErrors[0]);
    }

    /**
     * Zustellfehler: Bei automatischen Auslösern geht eine
     * Händlerbenachrichtigung hinaus (Abschnitt 3.9, "Zustellfehler").
     */
    public function testNotDeliveredMessageWithAMandatoryTriggerNotifiesTheMerchant(): void
    {
        $reporter = $this->createReporter();
        $dispatch = $this->createDispatch(true, false, self::INVOICE_NUMBER, [
            new EInvoicingFailureReason(EInvoicingErrorCode::MESSAGE_DELIVERY_FAILED, ['message' => '554 Relay access denied']),
        ]);

        $reporter->reportInvoiceMessageFailure(
            $this->createOrderData(),
            $dispatch,
            $this->createDispatchResult($dispatch, MessageDispatchOutcome::NOT_DELIVERED, ['554 Relay access denied'])
        );

        self::assertCount(1, $reporter->sentEmails);
        self::assertStringContainsString(
            "\nRechnungsnummer: 2026112019 (nicht verwendet; Lücke in der Nummernfolge)\nAusgang: nicht zugestellt\n",
            $reporter->sentEmails[0]['text']
        );
        self::assertStringContainsString(
            "\n[EINVOICING_MESSAGE_DELIVERY_FAILED] Kein Nachrichtenmodell der Rechnungsnachricht konnte zugestellt werden: 554 Relay access denied\n",
            $reporter->sentEmails[0]['text']
        );
        self::assertStringContainsString('über die manuelle Erzeugung mit der vergebenen Rechnungsnummer', $reporter->sentEmails[0]['text']);
        self::assertStringContainsString('Outcome: not delivered.', $this->loggedErrors[0]);
    }

    public function testNotDeliveredMessageWithAnAutomaticRetainableTriggerNotifiesTheMerchantWithTheRetryHint(): void
    {
        $reporter = $this->createReporter();
        $dispatch = $this->createDispatch(false, false, self::INVOICE_NUMBER, [
            new EInvoicingFailureReason(EInvoicingErrorCode::MESSAGE_DELIVERY_FAILED, ['message' => '554 Relay access denied']),
        ]);

        $reporter->reportInvoiceMessageFailure(
            $this->createOrderData(),
            $dispatch,
            $this->createDispatchResult($dispatch, MessageDispatchOutcome::NOT_DELIVERED, ['554 Relay access denied'])
        );

        self::assertCount(1, $reporter->sentEmails);
        self::assertStringContainsString("\nAusgang: nicht zugestellt\n", $reporter->sentEmails[0]['text']);
        self::assertStringContainsString('Hinweis zum Nachholen: Bitte korrigieren Sie den Fehler und lösen Sie den Versand erneut aus', $reporter->sentEmails[0]['text']);
    }

    /**
     * Zustellfehler beim manuellen Versand: Es gilt die Rückmeldung im
     * Backend; `tl_log` erklärt die Lücke trotzdem (Abschnitt 3.6, Regel 5).
     */
    public function testNotDeliveredMessageWithTheManualTriggerOnlyWritesTheLogEntry(): void
    {
        $reporter = $this->createReporter();
        $dispatch = $this->createDispatch(false, true, self::INVOICE_NUMBER, [
            new EInvoicingFailureReason(EInvoicingErrorCode::MESSAGE_DELIVERY_FAILED, ['message' => '554 Relay access denied']),
        ]);

        $reporter->reportInvoiceMessageFailure(
            $this->createOrderData(),
            $dispatch,
            $this->createDispatchResult($dispatch, MessageDispatchOutcome::NOT_DELIVERED, ['554 Relay access denied'])
        );

        self::assertSame([], $reporter->sentEmails);
        self::assertCount(1, $this->loggedErrors);
        self::assertStringContainsString(
            'Invoice number: 2026112019 (not used; gap in the number sequence). Outcome: not delivered. Failure reasons: [EINVOICING_MESSAGE_DELIVERY_FAILED]',
            $this->loggedErrors[0]
        );
    }

    public function testHeldBackManualMessageNotifiesTheMerchantDespiteTheBackendFeedback(): void
    {
        $reporter = $this->createReporter();
        $dispatch = $this->createDispatch(false, true, self::INVOICE_NUMBER, [$this->createMissingSellerAccountReason()]);

        $reporter->reportInvoiceMessageFailure($this->createOrderData(), $dispatch, $this->createDispatchResult($dispatch, MessageDispatchOutcome::HELD_BACK));

        self::assertCount(1, $reporter->sentEmails);
    }

    /**
     * Kein Modell war zu versenden (Hook, Absender, Empfänger): Der Ausgang
     * ist unbekannt; der Hinweis richtet sich nach dem Auslöser.
     */
    public function testInvoiceMessageWithoutResultOmitsTheOutcome(): void
    {
        $reporter = $this->createReporter();
        $dispatch = $this->createDispatch(false, true, null, [$this->createMissingSellerAccountReason()]);

        $reporter->reportInvoiceMessageFailure($this->createOrderData(), $dispatch, null);

        self::assertStringNotContainsString('Ausgang: ', $reporter->sentEmails[0]['text']);
        self::assertStringContainsString('Hinweis zum Nachholen: Bitte korrigieren Sie den Fehler und lösen Sie den Versand erneut aus', $reporter->sentEmails[0]['text']);
        self::assertStringNotContainsString('Outcome: ', $this->loggedErrors[0]);
    }

    /**
     * @return iterable<string, array{0: bool, 1: bool, 2: string|null, 3: MessageDispatchOutcome|null}>
     */
    public static function deliveryDateHintCaseProvider(): iterable
    {
        yield 'held back, manual, without number' => [false, true, null, MessageDispatchOutcome::HELD_BACK];
        yield 'held back, automatic, with gap' => [false, false, self::INVOICE_NUMBER, MessageDispatchOutcome::HELD_BACK];
        yield 'sent without invoice attachments, with number' => [true, false, self::INVOICE_NUMBER, MessageDispatchOutcome::SENT_WITHOUT_INVOICE_ATTACHMENTS];
        yield 'sent without invoice attachments, without number' => [true, false, null, MessageDispatchOutcome::SENT_WITHOUT_INVOICE_ATTACHMENTS];
        yield 'not delivered, mandatory' => [true, false, self::INVOICE_NUMBER, MessageDispatchOutcome::NOT_DELIVERED];
        yield 'not delivered, automatic retainable' => [false, false, self::INVOICE_NUMBER, MessageDispatchOutcome::NOT_DELIVERED];
        yield 'without result' => [false, true, null, null];
    }

    /**
     * Hinweis zum Lieferdatum (`spec/product/27-e-invoicing.md`, Abschnitt
     * 3.6, Regeln 3 und 5; Abschnitt 6.8): als letzter Absatz der
     * Händlerbenachrichtigung und am Ende des `tl_log`-Eintrags, unabhängig
     * von Ausgang, Auslöser und Rechnungsnummer.
     *
     * @dataProvider deliveryDateHintCaseProvider
     */
    #[DataProvider('deliveryDateHintCaseProvider')]
    public function testDeliveryDateHintEndsTheNotificationAndTheLogEntry(
        bool $mandatoryTrigger,
        bool $manualTrigger,
        ?string $invoiceNumber,
        ?MessageDispatchOutcome $outcome,
    ): void {
        $reporter = $this->createReporter();
        $dispatch = $this->createDispatch($mandatoryTrigger, $manualTrigger, $invoiceNumber, [$this->createMissingSellerAccountReason()]);

        $reporter->reportInvoiceMessageFailure(
            $this->createOrderData(),
            $dispatch,
            $outcome !== null ? $this->createDispatchResult($dispatch, $outcome) : null
        );

        self::assertCount(1, $reporter->sentEmails);
        self::assertStringEndsWith("\n\n" . self::DELIVERY_DATE_HINT_DE, $reporter->sentEmails[0]['text']);
        self::assertSame(1, substr_count($reporter->sentEmails[0]['text'], 'Hinweis zum Lieferdatum'));
        self::assertCount(1, $this->loggedErrors);
        self::assertStringEndsWith(' ' . self::DELIVERY_DATE_HINT_EN, $this->loggedErrors[0]);
    }

    public function testDeliveryDateHintFollowsAnEnglishFallbackLanguage(): void
    {
        EInvoicingFallbackLanguageStub::$fallbackLanguage = 'en';
        $reporter = $this->createReporter();
        $dispatch = $this->createDispatch(false, true, null, [$this->createMissingSellerAccountReason()]);

        $reporter->reportInvoiceMessageFailure($this->createOrderData(), $dispatch, $this->createDispatchResult($dispatch, MessageDispatchOutcome::HELD_BACK));

        self::assertStringEndsWith("\n\n" . self::DELIVERY_DATE_HINT_EN, $reporter->sentEmails[0]['text']);
        self::assertStringNotContainsString('Lieferdatum', $reporter->sentEmails[0]['text']);
    }

    /**
     * Beim manuellen Versand ohne Zustellung entfällt die Benachrichtigung;
     * `tl_log` enthält den Hinweis trotzdem (Regel 5).
     */
    public function testDeliveryDateHintIsLoggedEvenWithoutNotification(): void
    {
        $reporter = $this->createReporter();
        $dispatch = $this->createDispatch(false, true, self::INVOICE_NUMBER, [
            new EInvoicingFailureReason(EInvoicingErrorCode::MESSAGE_DELIVERY_FAILED, ['message' => '554 Relay access denied']),
        ]);

        $reporter->reportInvoiceMessageFailure(
            $this->createOrderData(),
            $dispatch,
            $this->createDispatchResult($dispatch, MessageDispatchOutcome::NOT_DELIVERED, ['554 Relay access denied'])
        );

        self::assertSame([], $reporter->sentEmails);
        self::assertStringEndsWith(' ' . self::DELIVERY_DATE_HINT_EN, $this->loggedErrors[0]);
    }

    public function testManualGenerationLogEntryHasNoDeliveryDateHint(): void
    {
        $reporter = $this->createReporter();

        $reporter->reportManualGenerationFailure(self::ORDER_NUMBER, $this->createSepaValidationException());

        self::assertStringNotContainsString('delivery date', $this->loggedErrors[0]);
    }

    /**
     * Drosselung (Abschnitt 3.6, Regel 3; Impl 0036): gleiche Bestellung,
     * gleicher Nachrichtentyp und gleiche Fehlercodes höchstens einmal in
     * 24 Stunden; `tl_log` bei jedem Versuch.
     */
    public function testSameFailureCodesWithin24HoursSendNoSecondNotificationButAreLoggedEveryTime(): void
    {
        $reporter = $this->createReporter();

        $this->reportHeldBackMessage($reporter, [$this->createMissingSellerAccountReason()]);
        $this->clock->modify('+23 hours 59 minutes 59 seconds');
        $this->reportHeldBackMessage($reporter, [$this->createMissingSellerAccountReason()]);

        self::assertCount(1, $reporter->sentEmails);
        self::assertCount(2, $this->loggedErrors);
        self::assertSame($this->loggedErrors[0], $this->loggedErrors[1]);
    }

    public function testChangedFailureCodesSendANewNotificationImmediately(): void
    {
        $reporter = $this->createReporter();

        $this->reportHeldBackMessage($reporter, [$this->createMissingSellerAccountReason()]);
        $this->clock->modify('+1 minute');
        $this->reportHeldBackMessage($reporter, [
            $this->createMissingSellerAccountReason(),
            new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27),
        ]);
        $this->reportHeldBackMessage($reporter, [new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27)]);

        self::assertCount(3, $reporter->sentEmails);
        self::assertCount(3, $this->loggedErrors);
    }

    public function testSameFailureCodesAreNotifiedAgainAfter24Hours(): void
    {
        $reporter = $this->createReporter();

        $this->reportHeldBackMessage($reporter, [$this->createMissingSellerAccountReason()]);
        $this->clock->modify('+24 hours');
        $this->reportHeldBackMessage($reporter, [$this->createMissingSellerAccountReason()]);
        $this->clock->modify('+1 hour');
        $this->reportHeldBackMessage($reporter, [$this->createMissingSellerAccountReason()]);

        self::assertCount(2, $reporter->sentEmails);
        self::assertCount(3, $this->loggedErrors);
    }

    public function testThrottlingIsSeparatedByOrderAndMessageType(): void
    {
        $reporter = $this->createReporter();

        $this->reportHeldBackMessage($reporter, [$this->createMissingSellerAccountReason()]);
        $this->reportHeldBackMessage($reporter, [$this->createMissingSellerAccountReason()], self::ORDER_ID + 1);
        $this->reportHeldBackMessage($reporter, [$this->createMissingSellerAccountReason()], self::ORDER_ID, 5);

        self::assertCount(3, $reporter->sentEmails);
    }

    public function testThrottlingAlsoAppliesOutsideOfAnInvoiceMessage(): void
    {
        $this->messageTypeContext->remember(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID);
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);
        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);

        self::assertCount(1, $reporter->sentEmails);
        self::assertCount(2, $this->loggedErrors);
    }

    public function testFailedNotificationIsNotCountedForThrottling(): void
    {
        $reporter = $this->createReporter();
        $reporter->emailSendingFailure = new \RuntimeException('Mail transport unavailable');

        $this->reportHeldBackMessage($reporter, [$this->createMissingSellerAccountReason()]);
        $reporter->emailSendingFailure = null;
        $this->reportHeldBackMessage($reporter, [$this->createMissingSellerAccountReason()]);

        self::assertCount(1, $reporter->sentEmails);
    }

    public function testGlobalLanguageIsUnchangedAfterTheNotification(): void
    {
        $GLOBALS['TL_LANG'] = ['MSC' => ['textDirection' => 'ltr', 'marker' => 'before']];
        $languageStringsBefore = $GLOBALS['TL_LANG'];
        $this->messageTypeContext->remember(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID);
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);

        self::assertCount(1, $reporter->sentEmails);
        self::assertSame($languageStringsBefore, $GLOBALS['TL_LANG']);
        self::assertSame('en', $GLOBALS['TL_LANGUAGE']);
    }

    public function testMessageDispatchLogEntryUsesEnglishTextsAndTheMessageTypeInTheFallbackLanguage(): void
    {
        $this->messageTypeContext->remember(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID);
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);

        self::assertSame(
            [
                'MERCONIS E-INVOICING: Failed to generate the e-invoice for order "2026112084". Entry point: message dispatch. '
                . 'Message type: Rechnung (4). Failure reasons: '
                . '[EINVOICING_MISSING_BT_89] Payment means code 59 requires the mandate reference (BT-89).'
                . ' | [EINVOICING_MISSING_BT_91] Payment means code 59 requires the buyer IBAN (BT-91). '
                . self::DELIVERY_DATE_HINT_EN,
            ],
            $this->loggedErrors
        );
    }

    public function testManualGenerationOnlyWritesTheLogEntryWithoutMessageType(): void
    {
        $this->messageTypeContext->remember(self::ORDER_ID, self::INVOICE_MESSAGE_TYPE_ID);
        $this->connection->expects(self::never())->method('fetchAssociative');
        $reporter = $this->createReporter();

        $reporter->reportManualGenerationFailure(self::ORDER_NUMBER, $this->createSepaValidationException());

        self::assertSame([], $reporter->sentEmails);
        self::assertSame(
            [
                'MERCONIS E-INVOICING: Failed to generate the e-invoice for order "2026112084". Entry point: manual generation. Failure reasons: '
                . '[EINVOICING_MISSING_BT_89] Payment means code 59 requires the mandate reference (BT-89).'
                . ' | [EINVOICING_MISSING_BT_91] Payment means code 59 requires the buyer IBAN (BT-91).',
            ],
            $this->loggedErrors
        );
        self::assertSame([['einvoicing', 'en', true]], EInvoicingLanguageFileLoaderStub::$calls);
    }

    public function testManualGenerationWithBlankOrderNumberIsLoggedAsNotAvailable(): void
    {
        $reporter = $this->createReporter();

        $reporter->reportManualGenerationFailure(' ', EInvoicingGenerationException::forReason(EInvoicingErrorCode::ORDER_NUMBER_MISSING));

        self::assertStringStartsWith('MERCONIS E-INVOICING: Failed to generate the e-invoice for order "n/a". Entry point: manual generation.', $this->loggedErrors[0]);
    }

    public function testOrderIdIsUsedAsOrderNumberWhenTheOrderNumberIsMissing(): void
    {
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure(['id' => '84'], $this->createSepaValidationException(), null);

        self::assertStringContainsString('for order "84".', $this->loggedErrors[0]);
        self::assertStringContainsString("\nBestellnummer: 84\n", $reporter->sentEmails[0]['text']);
    }

    public function testThrowableWithoutMessageIsReportedAsRuntimeErrorWithoutEmptyParameter(): void
    {
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure(['orderNr' => '2026102690'], new \RuntimeException(''), null);

        self::assertStringEndsWith('Failure reasons: ' . self::RUNTIME_ERROR_WITHOUT_MESSAGE . ' ' . self::DELIVERY_DATE_HINT_EN, $this->loggedErrors[0]);
        self::assertStringContainsString(
            "\n[EINVOICING_RUNTIME_ERROR] Bei der Erzeugung der E-Rechnung ist ein unerwarteter Fehler aufgetreten.\n",
            $reporter->sentEmails[0]['text']
        );
        self::assertStringNotContainsString('{message}', $reporter->sentEmails[0]['text']);
        self::assertStringNotContainsString('aufgetreten: ', $reporter->sentEmails[0]['text']);
        self::assertStringNotContainsString('generation: ', $this->loggedErrors[0]);
    }

    public function testForeignThrowableIsReportedAsRuntimeErrorWithOriginalMessage(): void
    {
        $reporter = $this->createReporter();

        self::assertSame(
            ['[EINVOICING_RUNTIME_ERROR] An unexpected error occurred during e-invoice generation: Library failure'],
            $reporter->formatFailureReasons(new \RuntimeException('Library failure'))
        );
    }

    public function testFormatsFailureReasonsInEnglishIndependentOfTheCurrentLanguage(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'de';
        $reporter = $this->createReporter();

        $formattedFailureReasons = $reporter->formatFailureReasons($this->createSepaValidationException());

        self::assertSame('de', $GLOBALS['TL_LANGUAGE']);
        self::assertSame([['einvoicing', 'en', true]], EInvoicingLanguageFileLoaderStub::$calls);
        self::assertSame(
            '[EINVOICING_MISSING_BT_89] Payment means code 59 requires the mandate reference (BT-89).',
            $formattedFailureReasons[0]
        );
    }

    public function testMissingShopEmailAddressSkipsTheNotificationAndLogsIt(): void
    {
        EInvoicingConfigStub::$values = ['ls_shop_ownEmailAddress' => ''];
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);

        self::assertSame([], $reporter->sentEmails);
        self::assertCount(2, $this->loggedErrors);
        self::assertSame(
            'MERCONIS E-INVOICING: Merchant notification could not be sent because no valid shop email address is configured.',
            $this->loggedErrors[1]
        );
    }

    public function testInvalidShopEmailAddressSkipsTheNotificationAndLogsIt(): void
    {
        EInvoicingConfigStub::$values = ['ls_shop_ownEmailAddress' => 'no-email-address'];
        $reporter = $this->createReporter();

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);

        self::assertSame([], $reporter->sentEmails);
        self::assertCount(2, $this->loggedErrors);
    }

    public function testFailedMerchantNotificationIsLoggedWithFormattedReason(): void
    {
        $reporter = $this->createReporter();
        $reporter->emailSendingFailure = new \RuntimeException('Mail transport unavailable');

        $reporter->reportMessageDispatchFailure($this->createOrderData(), $this->createSepaValidationException(), self::INVOICE_NUMBER);

        self::assertSame([], $reporter->sentEmails);
        self::assertCount(2, $this->loggedErrors);
        self::assertSame(
            'MERCONIS E-INVOICING: Merchant notification for order "2026112084" could not be sent. '
            . '[EINVOICING_RUNTIME_ERROR] An unexpected error occurred during e-invoice generation: Mail transport unavailable',
            $this->loggedErrors[1]
        );
    }

    /**
     * @return array<string, string>
     */
    private function createOrderData(): array
    {
        return ['id' => (string) self::ORDER_ID, 'orderNr' => self::ORDER_NUMBER];
    }

    private function createSepaValidationException(): InvoiceValidationException
    {
        return new InvoiceValidationException([
            new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_89, ['paymentMeansCode' => '59']),
            new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_91, ['paymentMeansCode' => '59']),
        ]);
    }

    private function createReporter(): EInvoicingRecordingFailureReporter
    {
        $framework = EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class));
        $loggedErrors = &$this->loggedErrors;

        $logger = new class($loggedErrors) extends AbstractLogger {
            /**
             * @param list<string> $loggedErrors
             */
            public function __construct(private array &$loggedErrors)
            {
            }

            public function log($level, $message, array $context = []): void
            {
                $this->loggedErrors[] = (string) $message;
            }
        };

        return new EInvoicingRecordingFailureReporter(
            $framework,
            $logger,
            new EInvoicingFailureReasonFormatter($framework),
            $this->messageTypeContext,
            $this->connection,
            $this->dispatchContext,
            $this->notificationThrottle
        );
    }

    /**
     * Versandkontext nach Abschluss eines Versandvorgangs mit Fehlergründen
     * und vergebener Nummer.
     *
     * @param list<EInvoicingFailureReason> $failureReasons
     */
    private function createDispatch(
        bool $mandatoryTrigger,
        bool $manualTrigger,
        ?string $invoiceNumber,
        array $failureReasons,
        int $orderId = self::ORDER_ID,
        int $messageTypeId = self::INVOICE_MESSAGE_TYPE_ID,
    ): InvoiceMessageDispatch {
        $dispatch = new InvoiceMessageDispatch($orderId, $messageTypeId, $mandatoryTrigger, new \DateTimeImmutable('2026-12-03 10:00:00'), $manualTrigger);
        $dispatch->setInvoiceNumber($invoiceNumber);
        $dispatch->addFailureReasons($failureReasons);

        return $dispatch;
    }

    /**
     * @param list<string> $deliveryFailures
     */
    private function createDispatchResult(InvoiceMessageDispatch $dispatch, MessageDispatchOutcome $outcome, array $deliveryFailures = []): MessageDispatchResult
    {
        return new MessageDispatchResult(
            $dispatch->messageTypeId,
            true,
            $dispatch->mandatoryTrigger,
            $outcome,
            $dispatch->getInvoiceNumber(),
            $dispatch->getFailureReasons(),
            $deliveryFailures
        );
    }

    /**
     * Meldet einen Fehler der Schritte 1 bis 4 einer zurückhaltbaren
     * Rechnungsnachricht (Ausgang "zurückgehalten").
     *
     * @param list<EInvoicingFailureReason> $failureReasons
     */
    private function reportHeldBackMessage(
        EInvoicingRecordingFailureReporter $reporter,
        array $failureReasons,
        int $orderId = self::ORDER_ID,
        int $messageTypeId = self::INVOICE_MESSAGE_TYPE_ID,
    ): void {
        $dispatch = $this->createDispatch(false, false, self::INVOICE_NUMBER, $failureReasons, $orderId, $messageTypeId);

        $reporter->reportInvoiceMessageFailure(
            ['id' => (string) $orderId, 'orderNr' => self::ORDER_NUMBER],
            $dispatch,
            $this->createDispatchResult($dispatch, MessageDispatchOutcome::HELD_BACK)
        );
    }

    private function createMissingSellerAccountReason(): EInvoicingFailureReason
    {
        return new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_84, ['paymentMeansCode' => '58']);
    }
}
