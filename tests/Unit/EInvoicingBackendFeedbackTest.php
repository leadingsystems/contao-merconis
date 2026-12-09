<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\MessageDispatchOutcome;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\MessageDispatchResult;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingBackendFeedback;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFailureTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Backend-Kanal (Impl 0036): Sprache des angemeldeten Backend-Benutzers,
 * Format `[<CODE>] <Beschreibung>` und Wiederherstellung der global geladenen
 * Sprache (`spec/product/27-e-invoicing.md`, Abschnitte 3.6, Regel 6, und
 * 3.9; `spec/product/11-messaging-system.md`, Abschnitt 5.3).
 */
final class EInvoicingBackendFeedbackTest extends TestCase
{
    private const MESSAGE_TYPE_ID = 4;

    private const DELIVERY_FAILURE = 'Expected response code 250 but got code "554".';

    private bool $languageStringsExisted = false;

    private mixed $originalLanguageStrings = null;

    private mixed $originalLanguage = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $this->originalLanguageStrings = $GLOBALS['TL_LANG'] ?? null;
        $this->originalLanguage = $GLOBALS['TL_LANGUAGE'] ?? null;
        EInvoicingLanguageFileLoaderStub::reset();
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

        parent::tearDown();
    }

    public function testFailureReasonsAppearInTheLanguageOfTheGermanBackendUser(): void
    {
        $backendFeedback = $this->createBackendFeedback('de');

        self::assertSame(
            ['[EINVOICING_MISSING_BT_84] Für den Zahlungsart-Code 58 ist mindestens ein Verkäuferkonto mit IBAN (BT-84) erforderlich. Bitte erfassen Sie die Verkäuferkonten in den Grundeinstellungen.'],
            $backendFeedback->describeFailures($this->createHeldBackResult())
        );
        self::assertSame([['einvoicing', 'de', true]], EInvoicingLanguageFileLoaderStub::$calls);
    }

    public function testFailureReasonsAppearInTheLanguageOfTheEnglishBackendUser(): void
    {
        $backendFeedback = $this->createBackendFeedback('en');

        self::assertSame(
            ['[EINVOICING_MISSING_BT_84] Payment means code 58 requires at least one seller account with an IBAN (BT-84). Please enter the seller accounts in the basic settings.'],
            $backendFeedback->describeFailures($this->createHeldBackResult())
        );
    }

    public function testWithoutBackendUserTheSystemOutputLanguageApplies(): void
    {
        $backendFeedback = $this->createBackendFeedback(null);

        $backendFeedback->describeFailures($this->createHeldBackResult());

        self::assertSame([['einvoicing', 'en', true]], EInvoicingLanguageFileLoaderStub::$calls);
    }

    public function testWithTokenOfAnotherUserTheSystemOutputLanguageApplies(): void
    {
        $backendFeedback = $this->createBackendFeedbackForToken($this->createToken($this->createMock(UserInterface::class)));

        $backendFeedback->describeFailures($this->createHeldBackResult());

        self::assertSame([['einvoicing', 'en', true]], EInvoicingLanguageFileLoaderStub::$calls);
    }

    public function testGlobalLanguageIsRestoredAfterTheResolution(): void
    {
        $GLOBALS['TL_LANGUAGE'] = 'en';
        $GLOBALS['TL_LANG'] = ['MSC' => ['textDirection' => 'ltr', 'marker' => 'before']];
        $languageStringsBefore = $GLOBALS['TL_LANG'];
        $backendFeedback = $this->createBackendFeedback('de');

        $backendFeedback->describeFailures($this->createHeldBackResult());
        $backendFeedback->describeHeadline($this->createHeldBackResult(), '2026112084');

        self::assertSame($languageStringsBefore, $GLOBALS['TL_LANG']);
        self::assertSame('en', $GLOBALS['TL_LANGUAGE']);
    }

    public function testEveryFailureReasonIsListedSeparately(): void
    {
        $backendFeedback = $this->createBackendFeedback('de');
        $dispatchResult = new MessageDispatchResult(self::MESSAGE_TYPE_ID, true, false, MessageDispatchOutcome::HELD_BACK, '2026120328', [
            new EInvoicingFailureReason(EInvoicingErrorCode::INVALID_OUTPUT_FORMAT, ['outputFormat' => 'pdf']),
            new EInvoicingFailureReason(EInvoicingErrorCode::ATTACHMENT_NO_FILE, ['scriptFile' => 'files/einvoice.php']),
        ]);

        $failureDescriptions = $backendFeedback->describeFailures($dispatchResult);

        self::assertCount(2, $failureDescriptions);
        self::assertStringStartsWith('[EINVOICING_INVALID_OUTPUT_FORMAT] Die Ausgabeform "pdf" ist ungültig.', $failureDescriptions[0]);
        self::assertStringStartsWith('[EINVOICING_ATTACHMENT_NO_FILE] Der dynamische Anhang "files/einvoice.php" hat keine Datei geliefert.', $failureDescriptions[1]);
    }

    public function testNotDeliveredInvoiceMessageNamesTheDeliveryFailureOnlyOnce(): void
    {
        $backendFeedback = $this->createBackendFeedback('de');
        $dispatchResult = new MessageDispatchResult(
            self::MESSAGE_TYPE_ID,
            true,
            false,
            MessageDispatchOutcome::NOT_DELIVERED,
            '2026120330',
            [new EInvoicingFailureReason(EInvoicingErrorCode::MESSAGE_DELIVERY_FAILED, ['message' => self::DELIVERY_FAILURE])],
            [self::DELIVERY_FAILURE]
        );

        self::assertSame(
            ['[EINVOICING_MESSAGE_DELIVERY_FAILED] Kein Nachrichtenmodell der Rechnungsnachricht konnte zugestellt werden: ' . self::DELIVERY_FAILURE],
            $backendFeedback->describeFailures($dispatchResult)
        );
    }

    public function testDeliveryFailureOfAnotherOrderMessageIsDescribedWithTheMessageOfTheDispatchCall(): void
    {
        $backendFeedback = $this->createBackendFeedback('de');
        $dispatchResult = new MessageDispatchResult(self::MESSAGE_TYPE_ID, false, false, MessageDispatchOutcome::NOT_DELIVERED, null, [], [self::DELIVERY_FAILURE]);

        self::assertTrue($backendFeedback->hasFailure($dispatchResult));
        self::assertSame(
            ['Die Nachricht konnte nicht zugestellt werden: ' . self::DELIVERY_FAILURE],
            $backendFeedback->describeFailures($dispatchResult)
        );
        self::assertSame(
            'Bestellung 2026112084: Der Nachrichtentyp Rechnung (4) konnte nicht zugestellt werden.',
            $backendFeedback->describeHeadline($dispatchResult, '2026112084')
        );
    }

    public function testFailureStateCoversHeldBackNotDeliveredAndFailedDispatchCalls(): void
    {
        $backendFeedback = $this->createBackendFeedback('de');

        self::assertTrue($backendFeedback->hasFailure($this->createHeldBackResult()));
        self::assertTrue($backendFeedback->hasFailure(
            new MessageDispatchResult(self::MESSAGE_TYPE_ID, true, true, MessageDispatchOutcome::NOT_DELIVERED, '1', [], [self::DELIVERY_FAILURE])
        ));
        self::assertTrue($backendFeedback->hasFailure(
            new MessageDispatchResult(self::MESSAGE_TYPE_ID, false, false, MessageDispatchOutcome::SENT, null, [], [self::DELIVERY_FAILURE])
        ));
        self::assertFalse($backendFeedback->hasFailure(
            new MessageDispatchResult(self::MESSAGE_TYPE_ID, true, false, MessageDispatchOutcome::SENT, '1')
        ));
        self::assertFalse($backendFeedback->hasFailure(
            new MessageDispatchResult(self::MESSAGE_TYPE_ID, true, true, MessageDispatchOutcome::SENT_WITHOUT_INVOICE_ATTACHMENTS, '1', [
                new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27),
            ])
        ));
    }

    public function testHeadlineNamesOrderAndMessageTypeInTheLanguageOfTheBackendUser(): void
    {
        self::assertSame(
            'Bestellung 2026112084: Der Nachrichtentyp Rechnung (4) wurde zurückgehalten und nicht versendet.',
            $this->createBackendFeedback('de')->describeHeadline($this->createHeldBackResult(), '2026112084')
        );
        self::assertSame(
            'Order 2026112084: The message type Invoice (4) was held back and not sent.',
            $this->createBackendFeedback('en')->describeHeadline($this->createHeldBackResult(), '2026112084')
        );
        self::assertSame(
            'Bestellung 2026112084: Der Nachrichtentyp Rechnung (4) konnte nicht an alle Empfänger zugestellt werden.',
            $this->createBackendFeedback('de')->describeHeadline(
                new MessageDispatchResult(self::MESSAGE_TYPE_ID, false, false, MessageDispatchOutcome::SENT, null, [], [self::DELIVERY_FAILURE]),
                '2026112084'
            )
        );
    }

    public function testHeadlineWithoutMessageTypeTitleNamesTheId(): void
    {
        $backendFeedback = $this->createBackendFeedback('de', false);

        self::assertSame(
            'Bestellung 2026112084: Der Nachrichtentyp 4 wurde zurückgehalten und nicht versendet.',
            $backendFeedback->describeHeadline($this->createHeldBackResult(), '2026112084')
        );
    }

    private function createHeldBackResult(): MessageDispatchResult
    {
        return new MessageDispatchResult(self::MESSAGE_TYPE_ID, true, false, MessageDispatchOutcome::HELD_BACK, null, [
            new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_84, ['paymentMeansCode' => '58']),
        ]);
    }

    private function createBackendFeedback(?string $backendUserLanguage, bool $messageTypeExists = true): EInvoicingBackendFeedback
    {
        $token = $backendUserLanguage === null
            ? null
            : $this->createToken(EInvoicingFailureTestSupport::createBackendUser($backendUserLanguage));

        return $this->createBackendFeedbackForToken($token, $messageTypeExists);
    }

    private function createBackendFeedbackForToken(?TokenInterface $token, bool $messageTypeExists = true): EInvoicingBackendFeedback
    {
        $framework = EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class));
        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage
            ->method('getToken')
            ->willReturn($token);
        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAssociative')
            ->willReturn($messageTypeExists ? ['id' => '4', 'title_de' => 'Rechnung', 'title_en' => 'Invoice'] : false);

        return new EInvoicingBackendFeedback(new EInvoicingFailureReasonFormatter($framework), $tokenStorage, $connection);
    }

    private function createToken(UserInterface $user): TokenInterface
    {
        $token = $this->createMock(TokenInterface::class);
        $token
            ->method('getUser')
            ->willReturn($user);

        return $token;
    }
}
