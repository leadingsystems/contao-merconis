<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use Contao\Config;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Monolog\ContaoContext;
use Contao\Email;
use Contao\Idna;
use Contao\Validator;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\InvoiceMessageDispatch;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\InvoiceMessageDispatchContext;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\MessageDispatchOutcome;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\MessageDispatchResult;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonMapper;
use Merconis\Core\ls_shop_languageHelper;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Meldet gescheiterte E-Rechnungs-Erzeugungen und Rechnungsnachrichten je
 * nach Einstiegspunkt (`spec/product/27-e-invoicing.md`, Abschnitte 3.6 und
 * 3.9):
 *
 * - Nachrichtenversand: `tl_log` plus Händlerbenachrichtigung in der
 *   Fallback-Sprache des Shops. In einer Rechnungsnachricht meldet die
 *   Versandschleife einmal je Versandvorgang mit Ausgang und Art des
 *   Auslösers (`reportInvoiceMessageFailure()`); Meldungen der Scripts
 *   sammelt der Versandkontext. Die Händlerbenachrichtigung ist gedrosselt.
 * - Manuelle Erzeugung: nur `tl_log`; die Console-Ausgabe übernimmt der
 *   CLI-Befehl über `formatFailureReasons()`.
 */
class EInvoicingFailureReporter
{
    /**
     * Sprache der Fehlerbeschreibungen und festen Texte in `tl_log` und
     * Console-Ausgabe.
     */
    private const SYSTEM_OUTPUT_LANGUAGE = 'en';

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly LoggerInterface $contaoLogger,
        private readonly EInvoicingFailureReasonFormatter $failureReasonFormatter,
        private readonly EInvoicingMessageTypeContext $messageTypeContext,
        private readonly Connection $connection,
        private readonly InvoiceMessageDispatchContext $dispatchContext,
        private readonly EInvoicingMerchantNotificationThrottle $notificationThrottle,
    ) {
    }

    /**
     * Einstiegspunkt Nachrichtenversand (Dynamic-Attachment-Script). Besteht
     * für die Bestellung ein Versandkontext, werden die Fehlergründe dort
     * gesammelt und mit dem Versandvorgang gemeldet
     * (`spec/product/27-e-invoicing.md`, Abschnitt 3.9). Außerhalb einer
     * Rechnungsnachricht sind Auslöser und Ausgang unbekannt.
     *
     * @param array<string, mixed> $orderData
     * @param string|null $assignedInvoiceNumber Vom Nachrichtenversand vergebene Rechnungsnummer (`counterNr`), sofern vorhanden
     */
    public function reportMessageDispatchFailure(array $orderData, Throwable $throwable, ?string $assignedInvoiceNumber): void
    {
        $activeDispatch = $this->dispatchContext->getActiveDispatchForOrder(
            is_numeric($orderData['id'] ?? null) ? (int) $orderData['id'] : 0
        );

        if ($activeDispatch !== null) {
            $activeDispatch->addFailureReasons(EInvoicingFailureReasonMapper::fromThrowable($throwable));

            return;
        }

        $this->reportMessageDispatch(
            $orderData,
            EInvoicingFailureReasonMapper::fromThrowable($throwable),
            $this->messageTypeContext->getMessageTypeIdForOrder((int) ($orderData['id'] ?? 0)),
            $this->normalizeOptionalValue($assignedInvoiceNumber),
            false,
            null,
            null,
            true
        );
    }

    /**
     * Fehler einer Rechnungsnachricht, gemeldet von der Versandschleife nach
     * Abschluss des Versandvorgangs (`spec/product/27-e-invoicing.md`,
     * Abschnitt 3.9, "Benachrichtigung" und "Zustellfehler"). Bei einer
     * nicht zugestellten Rechnungsnachricht mit manuellem Auslöser gilt die
     * Rückmeldung im Backend; es geht keine Händlerbenachrichtigung hinaus,
     * `tl_log` wird geschrieben.
     *
     * @param array<string, mixed>       $orderData
     * @param MessageDispatchResult|null $dispatchResult Ergebnis des Versandvorgangs; `null`, wenn kein Modell zu versenden war (Ausgang unbekannt)
     */
    public function reportInvoiceMessageFailure(array $orderData, InvoiceMessageDispatch $dispatch, ?MessageDispatchResult $dispatchResult): void
    {
        $outcome = $dispatchResult?->outcome;

        $this->reportMessageDispatch(
            $orderData,
            $dispatchResult?->failureReasons ?? $dispatch->getFailureReasons(),
            $dispatch->messageTypeId,
            $dispatch->getInvoiceNumber(),
            $dispatchResult?->isInvoiceNumberUnused() ?? false,
            $dispatch->mandatoryTrigger,
            $outcome,
            !($outcome === MessageDispatchOutcome::NOT_DELIVERED && $dispatch->manualTrigger)
        );
    }

    /**
     * @param array<string, mixed>          $orderData
     * @param list<EInvoicingFailureReason> $failureReasons
     * @param bool|null                     $mandatoryTrigger `null` außerhalb einer Rechnungsnachricht (Auslöser unbekannt)
     */
    private function reportMessageDispatch(
        array $orderData,
        array $failureReasons,
        ?int $messageTypeId,
        ?string $invoiceNumber,
        bool $invoiceNumberUnused,
        ?bool $mandatoryTrigger,
        ?MessageDispatchOutcome $outcome,
        bool $notifyMerchant,
    ): void {
        $this->framework->initialize();

        $orderNumber = $this->resolveOrderNumber($orderData);
        $fallbackLanguage = (string) $this->framework->getAdapter(ls_shop_languageHelper::class)->getFallbackLanguage();
        $messageType = $this->resolveMessageType($messageTypeId, $fallbackLanguage);
        $invoiceMessage = $mandatoryTrigger !== null;
        $placeholderValues = [
            'orderNumber' => $orderNumber,
            'invoiceNumber' => $invoiceNumber ?? '',
            'messageTypeTitle' => $messageType['title'] ?? '',
            'messageTypeId' => isset($messageType['id']) ? (string) $messageType['id'] : '',
        ];
        $systemOutputTexts = $this->failureReasonFormatter->loadLanguageStrings(self::SYSTEM_OUTPUT_LANGUAGE)['einvoicingMerchantNotification'];
        $logSegments = [
            $invoiceMessage
                ? sprintf('MERCONIS E-INVOICING: Invoice message for order "%s" failed.', $orderNumber)
                : sprintf('MERCONIS E-INVOICING: Failed to generate the e-invoice for order "%s".', $orderNumber),
            'Entry point: message dispatch.',
            sprintf(
                'Message type: %s.',
                $messageType !== null ? sprintf('%s (%d)', $messageType['title'], $messageType['id']) : 'could not be determined'
            ),
        ];

        if ($invoiceMessage && $invoiceNumber !== null) {
            $logSegments[] = $this->replacePlaceholders(
                $systemOutputTexts[$invoiceNumberUnused ? 'invoiceNumberUnused' : 'invoiceNumber'],
                $placeholderValues
            ) . '.';
        }

        if ($outcome !== null) {
            $logSegments[] = $this->describeOutcome($systemOutputTexts, $outcome) . '.';
        }

        $logSegments[] = 'Failure reasons: ' . implode(' | ', $this->failureReasonFormatter->formatAll($failureReasons, self::SYSTEM_OUTPUT_LANGUAGE));

        if ($invoiceMessage) {
            $logSegments[] = $this->replacePlaceholders(
                $systemOutputTexts[$this->selectRegenerationHintKey($mandatoryTrigger, $invoiceNumber)],
                $placeholderValues
            );
        }

        $logSegments[] = $systemOutputTexts['deliveryDateHint'];

        $this->contaoLogger->error(
            implode(' ', $logSegments),
            ['contao' => new ContaoContext('MERCONIS E-INVOICING', ContaoContext::ERROR)]
        );

        if (!$notifyMerchant) {
            return;
        }

        $orderKey = $this->normalizeOptionalValue($orderData['id'] ?? null) ?? $orderNumber;

        if ($this->notificationThrottle->isThrottled($orderKey, $messageTypeId, $failureReasons)) {
            return;
        }

        if ($this->notifyMerchant(
            $orderNumber,
            $messageType,
            $invoiceNumber,
            $invoiceNumberUnused,
            $mandatoryTrigger,
            $outcome,
            $failureReasons,
            $fallbackLanguage,
            $placeholderValues
        )) {
            $this->notificationThrottle->rememberNotification($orderKey, $messageTypeId, $failureReasons);
        }
    }

    /**
     * Einstiegspunkt manuelle Erzeugung (CLI-Befehl). Schreibt nur den
     * `tl_log`-Eintrag; es wird keine Händlerbenachrichtigung versendet.
     */
    public function reportManualGenerationFailure(string $orderNumber, Throwable $throwable): void
    {
        $this->contaoLogger->error(
            sprintf(
                'MERCONIS E-INVOICING: Failed to generate the e-invoice for order "%s". Entry point: manual generation. Failure reasons: %s',
                $this->normalizeOptionalValue($orderNumber) ?? 'n/a',
                implode(' | ', $this->formatFailureReasons($throwable))
            ),
            ['contao' => new ContaoContext('MERCONIS E-INVOICING', ContaoContext::ERROR)]
        );
    }

    /**
     * Liefert jeden Fehlergrund einzeln als `[<CODE>] <Beschreibung>`
     * in der Sprache von `tl_log` und Console-Ausgabe.
     *
     * @return list<string>
     */
    public function formatFailureReasons(Throwable $throwable): array
    {
        return $this->failureReasonFormatter->formatThrowable($throwable, self::SYSTEM_OUTPUT_LANGUAGE);
    }

    /**
     * Versendet eine Text-E-Mail; eigene Methode, damit Tests den
     * Versand ohne Contao-Mailer beobachten können.
     */
    protected function sendEmail(string $recipient, string $subject, string $text): void
    {
        $email = new Email();
        $email->from = $recipient;
        $email->subject = $subject;
        $email->text = $text;
        $email->sendTo($recipient);
    }

    /**
     * @param array{id: int, title: string}|null $messageType
     * @param list<EInvoicingFailureReason>      $failureReasons
     * @param array<string, string>              $placeholderValues
     *
     * @return bool Die Benachrichtigung wurde versendet
     */
    private function notifyMerchant(
        string $orderNumber,
        ?array $messageType,
        ?string $invoiceNumber,
        bool $invoiceNumberUnused,
        ?bool $mandatoryTrigger,
        ?MessageDispatchOutcome $outcome,
        array $failureReasons,
        string $notificationLanguage,
        array $placeholderValues,
    ): bool {
        $merchantEmailAddress = $this->resolveMerchantEmailAddress();

        if ($merchantEmailAddress === null) {
            $this->contaoLogger->error(
                'MERCONIS E-INVOICING: Merchant notification could not be sent because no valid shop email address is configured.',
                ['contao' => new ContaoContext('MERCONIS E-INVOICING', ContaoContext::ERROR)]
            );

            return false;
        }

        $notificationTexts = $this->failureReasonFormatter->loadLanguageStrings($notificationLanguage)['einvoicingMerchantNotification'];

        $textLines = [
            $notificationTexts['introduction'],
            '',
            $notificationTexts['orderNumber'],
            $messageType !== null ? $notificationTexts['messageType'] : $notificationTexts['messageTypeUnknown'],
        ];

        if ($invoiceNumber !== null) {
            $textLines[] = $notificationTexts[$invoiceNumberUnused ? 'invoiceNumberUnused' : 'invoiceNumber'];
        }

        if ($outcome !== null) {
            $textLines[] = $this->describeOutcome($notificationTexts, $outcome);
        }

        $textLines[] = '';
        $textLines[] = $notificationTexts['failureReasons'];

        foreach ($this->failureReasonFormatter->formatAll($failureReasons, $notificationLanguage) as $formattedFailureReason) {
            $textLines[] = $formattedFailureReason;
        }

        $textLines[] = '';
        $textLines[] = $notificationTexts[$this->selectRegenerationHintKey($mandatoryTrigger, $invoiceNumber)];
        $textLines[] = '';
        $textLines[] = $notificationTexts['deliveryDateHint'];

        try {
            $this->sendEmail(
                $merchantEmailAddress,
                $this->replacePlaceholders($notificationTexts['subject'], $placeholderValues),
                $this->replacePlaceholders(implode("\n", $textLines), $placeholderValues)
            );
        } catch (Throwable $sendingFailure) {
            $this->contaoLogger->error(
                sprintf(
                    'MERCONIS E-INVOICING: Merchant notification for order "%s" could not be sent. %s',
                    $orderNumber,
                    implode(' | ', $this->formatFailureReasons($sendingFailure))
                ),
                ['contao' => new ContaoContext('MERCONIS E-INVOICING', ContaoContext::ERROR)]
            );

            return false;
        }

        return true;
    }

    /**
     * Hinweis zum Nachholen (`spec/product/27-e-invoicing.md`, Abschnitt
     * 3.6, Regel 3): Bei zurückhaltbaren Auslösern den Versand erneut
     * auslösen; bei pflichtigen Auslösern und außerhalb einer
     * Rechnungsnachricht die manuelle Erzeugung mit der vergebenen
     * Rechnungsnummer bzw. mit dem Hinweis, eine Nummer anzugeben.
     */
    private function selectRegenerationHintKey(?bool $mandatoryTrigger, ?string $invoiceNumber): string
    {
        if ($mandatoryTrigger === false) {
            return 'retryWithRetainableTrigger';
        }

        return $invoiceNumber !== null ? 'regenerationWithInvoiceNumber' : 'regenerationWithoutInvoiceNumber';
    }

    /**
     * @param array<string, mixed> $notificationTexts
     */
    private function describeOutcome(array $notificationTexts, MessageDispatchOutcome $outcome): string
    {
        $outcomeTextKey = match ($outcome) {
            MessageDispatchOutcome::SENT => 'sent',
            MessageDispatchOutcome::HELD_BACK => 'heldBack',
            MessageDispatchOutcome::SENT_WITHOUT_INVOICE_ATTACHMENTS => 'sentWithoutInvoiceAttachments',
            MessageDispatchOutcome::NOT_DELIVERED => 'notDelivered',
        };

        return $this->replacePlaceholders($notificationTexts['outcome'], ['outcome' => $notificationTexts['outcomes'][$outcomeTextKey]]);
    }

    /**
     * Ermittelt die Bezeichnung des Nachrichtentyps aus der Sprachspalte
     * `title_<sprache>` von `tl_ls_shop_message_type`. Ohne ID, ohne
     * Datensatz oder ohne Bezeichnung gilt der Nachrichtentyp als nicht
     * ermittelbar.
     *
     * @return array{id: int, title: string}|null
     */
    private function resolveMessageType(?int $messageTypeId, string $language): ?array
    {
        if ($messageTypeId === null) {
            return null;
        }

        $messageTypeRecord = $this->connection->fetchAssociative(
            'SELECT * FROM tl_ls_shop_message_type WHERE id = ?',
            [$messageTypeId]
        );

        if ($messageTypeRecord === false) {
            return null;
        }

        $messageTypeTitle = $this->normalizeOptionalValue($messageTypeRecord['title_' . $language] ?? null);

        if ($messageTypeTitle === null) {
            return null;
        }

        return ['id' => $messageTypeId, 'title' => $messageTypeTitle];
    }

    /**
     * @param array<string, string> $placeholderValues
     */
    private function replacePlaceholders(string $text, array $placeholderValues): string
    {
        $placeholderReplacements = [];

        foreach ($placeholderValues as $placeholderName => $placeholderValue) {
            $placeholderReplacements['{' . $placeholderName . '}'] = $placeholderValue;
        }

        return strtr($text, $placeholderReplacements);
    }

    /**
     * @param array<string, mixed> $orderData
     */
    private function resolveOrderNumber(array $orderData): string
    {
        return $this->normalizeOptionalValue($orderData['orderNr'] ?? null)
            ?? $this->normalizeOptionalValue($orderData['id'] ?? null)
            ?? 'n/a';
    }

    private function resolveMerchantEmailAddress(): ?string
    {
        $this->framework->initialize();
        $config = $this->framework->getAdapter(Config::class);
        $merchantEmailAddress = trim((string) $config->get('ls_shop_ownEmailAddress'));

        if ($merchantEmailAddress === '') {
            return null;
        }

        if (!Validator::isEmail(Idna::encodeEmail($merchantEmailAddress))) {
            return null;
        }

        return $merchantEmailAddress;
    }

    private function normalizeOptionalValue(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $normalizedValue = trim((string) $value);

        return $normalizedValue !== '' ? $normalizedValue : null;
    }
}
