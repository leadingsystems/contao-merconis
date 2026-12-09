<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use Contao\BackendUser;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\MessageDispatchOutcome;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\MessageDispatchResult;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Dritter Kanal neben Händlerbenachrichtigung und `tl_log`/Console
 * (Impl 0036, "Backend-Kanal"): Rückmeldung im Backend nach einem Versand in
 * der Sprache des angemeldeten Backend-Benutzers
 * (`spec/product/27-e-invoicing.md`, Abschnitte 3.6, Regel 6, und 3.9;
 * `spec/product/11-messaging-system.md`, Abschnitt 5.3). Fehlergründe
 * erscheinen als `[<CODE>] <Beschreibung>`; die global geladene Sprache
 * bleibt unverändert.
 */
final class EInvoicingBackendFeedback
{
    /**
     * Sprache ohne angemeldeten Backend-Benutzer, wie in `tl_log` und
     * Console-Ausgabe.
     */
    private const LANGUAGE_WITHOUT_BACKEND_USER = 'en';

    public function __construct(
        private readonly EInvoicingFailureReasonFormatter $failureReasonFormatter,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Connection $connection,
    ) {
    }

    /**
     * Der Versand hat einen Fehler, der im Backend zurückgemeldet wird: Die
     * Rechnungsnachricht wurde zurückgehalten oder kein Modell zugestellt,
     * oder der Versandaufruf mindestens eines Modells ist gescheitert.
     */
    public function hasFailure(MessageDispatchResult $dispatchResult): bool
    {
        return $dispatchResult->outcome === MessageDispatchOutcome::HELD_BACK
            || $dispatchResult->outcome === MessageDispatchOutcome::NOT_DELIVERED
            || $dispatchResult->deliveryFailures !== [];
    }

    /**
     * Fehlerbeschreibungen: je Fehlergrund `[<CODE>] <Beschreibung>`, dazu je
     * gescheitertem Versandaufruf eine Beschreibung, soweit kein Fehlergrund
     * der Rechnungsnachricht ihn bereits nennt.
     *
     * @return list<string>
     */
    public function describeFailures(MessageDispatchResult $dispatchResult): array
    {
        $backendUserLanguage = $this->resolveBackendUserLanguage();
        $failureDescriptions = $this->failureReasonFormatter->formatAll($dispatchResult->failureReasons, $backendUserLanguage);

        if ($dispatchResult->deliveryFailures === [] || $this->namesDeliveryFailures($dispatchResult->failureReasons)) {
            return $failureDescriptions;
        }

        $feedbackTexts = $this->loadFeedbackTexts($backendUserLanguage);

        foreach ($dispatchResult->deliveryFailures as $deliveryFailure) {
            $failureDescriptions[] = strtr($feedbackTexts['deliveryFailure'], ['{message}' => $deliveryFailure]);
        }

        return $failureDescriptions;
    }

    /**
     * Überschrift der Fehlermeldung nach der Weiterleitung, damit sie in der
     * Bestellübersicht der Bestellung und dem Nachrichtentyp zugeordnet
     * werden kann.
     */
    public function describeHeadline(MessageDispatchResult $dispatchResult, string $orderNumber): string
    {
        $backendUserLanguage = $this->resolveBackendUserLanguage();
        $feedbackTexts = $this->loadFeedbackTexts($backendUserLanguage);
        $headlineKey = match (true) {
            $dispatchResult->outcome === MessageDispatchOutcome::HELD_BACK => 'headlineHeldBack',
            $dispatchResult->outcome === MessageDispatchOutcome::NOT_DELIVERED => 'headlineNotDelivered',
            default => 'headlinePartlyDelivered',
        };

        return strtr($feedbackTexts[$headlineKey], [
            '{orderNumber}' => $orderNumber,
            '{messageType}' => $this->resolveMessageTypeLabel($dispatchResult->messageTypeId, $backendUserLanguage),
        ]);
    }

    /**
     * @param list<EInvoicingFailureReason> $failureReasons
     */
    private function namesDeliveryFailures(array $failureReasons): bool
    {
        foreach ($failureReasons as $failureReason) {
            if ($failureReason->code === EInvoicingErrorCode::MESSAGE_DELIVERY_FAILED) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function loadFeedbackTexts(string $language): array
    {
        return $this->failureReasonFormatter->loadLanguageStrings($language)['einvoicingBackendFeedback'];
    }

    private function resolveBackendUserLanguage(): string
    {
        $backendUser = $this->tokenStorage->getToken()?->getUser();

        if (!$backendUser instanceof BackendUser) {
            return self::LANGUAGE_WITHOUT_BACKEND_USER;
        }

        $backendUserLanguage = trim((string) $backendUser->language);

        return $backendUserLanguage !== '' ? $backendUserLanguage : self::LANGUAGE_WITHOUT_BACKEND_USER;
    }

    /**
     * Bezeichnung des Nachrichtentyps in der Sprache des Backend-Benutzers
     * im Format `<Bezeichnung> (<ID>)`; ohne Bezeichnung nur die ID.
     */
    private function resolveMessageTypeLabel(int $messageTypeId, string $language): string
    {
        $messageTypeRecord = $this->connection->fetchAssociative(
            'SELECT * FROM tl_ls_shop_message_type WHERE id = ?',
            [$messageTypeId]
        );
        $messageTypeTitle = $messageTypeRecord === false ? '' : trim((string) ($messageTypeRecord['title_' . $language] ?? ''));

        return $messageTypeTitle !== '' ? sprintf('%s (%d)', $messageTypeTitle, $messageTypeId) : (string) $messageTypeId;
    }
}
