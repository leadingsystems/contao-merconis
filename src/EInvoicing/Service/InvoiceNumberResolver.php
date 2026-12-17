<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Model\InvoiceNumberResolution;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SentInvoiceMessage;
use Merconis\Core\ls_shop_languageHelper;

/**
 * Ermittelt die Rechnungsnummer für die manuelle Erzeugung aus den
 * gesendeten Nachrichten der Bestellung (`spec/product/27-e-invoicing.md`,
 * Abschnitt 3.8). Vergibt keine Rechnungsnummer und schreibt nichts.
 */
class InvoiceNumberResolver
{
    private const ATTACHED_EINVOICE_FILE_NAME_PATTERN = '/^invoice-.+-zugferd\.pdf$/';

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly Connection $connection,
        private readonly EInvoicingMessageTypeDetector $messageTypeDetector,
    ) {
    }

    /**
     * @param string|null $passedInvoiceNumber Wert von `--invoice-number`; `null`, wenn nicht angegeben
     * @param int|null $selectedMessageTypeId Wert von `--message-type`; `null`, wenn nicht angegeben
     *
     * @throws EInvoicingGenerationException Bestellnummer fehlt oder Bestellung nicht gefunden
     */
    public function resolve(
        string $orderNumber,
        bool $evaluation,
        ?string $passedInvoiceNumber,
        ?int $selectedMessageTypeId,
    ): InvoiceNumberResolution {
        $normalizedOrderNumber = trim($orderNumber);

        if ($evaluation) {
            $conflictingOptions = [];

            if ($passedInvoiceNumber !== null) {
                $conflictingOptions[] = '--invoice-number';
            }

            if ($selectedMessageTypeId !== null) {
                $conflictingOptions[] = '--message-type';
            }

            return $conflictingOptions !== []
                ? InvoiceNumberResolution::evaluationCombinedWithOptions($normalizedOrderNumber, $conflictingOptions)
                : InvoiceNumberResolution::evaluation($normalizedOrderNumber);
        }

        $sentInvoiceMessages = $this->loadSentInvoiceMessages($this->findOrderId($normalizedOrderNumber));

        if ($selectedMessageTypeId !== null) {
            $sentInvoiceMessages = array_values(array_filter(
                $sentInvoiceMessages,
                static fn (SentInvoiceMessage $sentInvoiceMessage): bool => $sentInvoiceMessage->messageTypeId === $selectedMessageTypeId
            ));
        }

        if ($sentInvoiceMessages === []) {
            return InvoiceNumberResolution::noInvoiceMessageSent($normalizedOrderNumber, $selectedMessageTypeId);
        }

        if (count($sentInvoiceMessages) > 1) {
            return InvoiceNumberResolution::multipleInvoiceMessageTypes($normalizedOrderNumber, $sentInvoiceMessages);
        }

        $sentInvoiceMessage = $sentInvoiceMessages[0];

        if ($sentInvoiceMessage->invoiceNumber === null) {
            return $passedInvoiceNumber === null
                ? InvoiceNumberResolution::noInvoiceNumberAssigned($normalizedOrderNumber, $sentInvoiceMessage)
                : InvoiceNumberResolution::passedNumberWithoutCounter($normalizedOrderNumber, $sentInvoiceMessage, $passedInvoiceNumber);
        }

        if ($passedInvoiceNumber !== null && $passedInvoiceNumber !== $sentInvoiceMessage->invoiceNumber) {
            return InvoiceNumberResolution::invoiceNumberMismatch($normalizedOrderNumber, $sentInvoiceMessage, $passedInvoiceNumber);
        }

        if ($sentInvoiceMessage->attachedEInvoicePath !== null) {
            return $passedInvoiceNumber === null
                ? InvoiceNumberResolution::einvoiceAlreadyAttached($normalizedOrderNumber, $sentInvoiceMessage)
                : InvoiceNumberResolution::regenerationOfAttachedEInvoice($normalizedOrderNumber, $sentInvoiceMessage);
        }

        return InvoiceNumberResolution::assignedNumber($normalizedOrderNumber, $sentInvoiceMessage);
    }

    /**
     * @throws EInvoicingGenerationException
     */
    private function findOrderId(string $orderNumber): int
    {
        if ($orderNumber === '') {
            throw EInvoicingGenerationException::forReason(EInvoicingErrorCode::ORDER_NUMBER_MISSING);
        }

        $orderId = $this->connection->fetchOne('SELECT id FROM tl_ls_shop_orders WHERE orderNr = ?', [$orderNumber]);

        if ($orderId === false || $orderId === null) {
            throw EInvoicingGenerationException::forReason(EInvoicingErrorCode::ORDER_NOT_FOUND, ['orderNumber' => $orderNumber]);
        }

        return (int) $orderId;
    }

    /**
     * Fasst die gesendeten Nachrichten je Nachrichtentyp zusammen und behält
     * nur E-Rechnungs-Nachrichtentypen. Ein Nachrichtentyp wird je Bestellung
     * nur einmal versendet; mehrere Nachrichtenmodelle desselben Versands
     * tragen dieselbe Zählernummer, daher gelten Nummer und Versandzeitpunkt
     * der ersten Nachricht.
     *
     * @return list<SentInvoiceMessage>
     */
    private function loadSentInvoiceMessages(int $orderId): array
    {
        $sentMessages = $this->connection->fetchAllAssociative(
            'SELECT messageTypeID, counterNr, dynamicAttachmentPaths, tstamp FROM tl_ls_shop_messages_sent WHERE orderID = ? ORDER BY tstamp, id',
            [$orderId]
        );

        $sentMessagesByMessageTypeId = [];

        foreach ($sentMessages as $sentMessage) {
            $sentMessagesByMessageTypeId[(int) $sentMessage['messageTypeID']][] = $sentMessage;
        }

        $sentInvoiceMessages = [];
        $fallbackLanguage = null;

        foreach ($sentMessagesByMessageTypeId as $messageTypeId => $sentMessagesOfMessageType) {
            if (!$this->messageTypeDetector->isEInvoicingMessageType($messageTypeId)) {
                continue;
            }

            $fallbackLanguage ??= $this->resolveFallbackLanguage();
            $firstSentMessage = $sentMessagesOfMessageType[0];

            $sentInvoiceMessages[] = new SentInvoiceMessage(
                $messageTypeId,
                $this->resolveMessageTypeTitle($messageTypeId, $fallbackLanguage),
                $this->normalizeOptionalValue($firstSentMessage['counterNr']),
                (int) $firstSentMessage['tstamp'],
                $this->findAttachedEInvoicePath($sentMessagesOfMessageType)
            );
        }

        return $sentInvoiceMessages;
    }

    /**
     * @param list<array<string, mixed>> $sentMessagesOfMessageType
     */
    private function findAttachedEInvoicePath(array $sentMessagesOfMessageType): ?string
    {
        foreach ($sentMessagesOfMessageType as $sentMessage) {
            foreach (StringUtil::deserialize($sentMessage['dynamicAttachmentPaths'], true) as $dynamicAttachmentPath) {
                if (
                    is_string($dynamicAttachmentPath)
                    && preg_match(self::ATTACHED_EINVOICE_FILE_NAME_PATTERN, basename($dynamicAttachmentPath)) === 1
                ) {
                    return $dynamicAttachmentPath;
                }
            }
        }

        return null;
    }

    private function resolveFallbackLanguage(): string
    {
        $this->framework->initialize();

        return (string) $this->framework->getAdapter(ls_shop_languageHelper::class)->getFallbackLanguage();
    }

    private function resolveMessageTypeTitle(int $messageTypeId, string $language): ?string
    {
        $messageTypeRecord = $this->connection->fetchAssociative(
            'SELECT * FROM tl_ls_shop_message_type WHERE id = ?',
            [$messageTypeId]
        );

        if ($messageTypeRecord === false) {
            return null;
        }

        return $this->normalizeOptionalValue($messageTypeRecord['title_' . $language] ?? null);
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
