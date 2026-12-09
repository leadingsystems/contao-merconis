<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Contao;

use Contao\Config;
use Contao\Date;
use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\InvoiceMessageDispatchContext;
use LeadingSystems\MerconisBundle\EInvoicing\Model\PaymentTerms;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingMessageTypeContext;
use LeadingSystems\MerconisBundle\EInvoicing\Service\PaymentAndHeaderDataResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Support\LocalizedFieldValueResolver;
use Psr\Clock\ClockInterface;

/**
 * Als öffentlicher Service registriert, damit `System::importStatic()` die
 * Container-Instanz liefert und Hook und Fehler-Reporter denselben
 * `EInvoicingMessageTypeContext` verwenden.
 */
final class EInvoicingOrderMessageHook
{
    private const HTML_CONTENT_FIELD = 'content_html';

    private const RAWTEXT_CONTENT_FIELD = 'content_rawtext';

    public function __construct(
        private readonly EInvoicingMessageTypeContext $messageTypeContext,
        private readonly PaymentAndHeaderDataResolver $paymentAndHeaderDataResolver,
        private readonly ClockInterface $clock,
        private readonly InvoiceMessageDispatchContext $dispatchContext,
    ) {
    }

    /**
     * Hinterlegt den Nachrichtentyp für den Fehler-Reporter und ersetzt
     * E-Invoicing-Platzhalter, bevor die Merconis-Wildcards für Betreff und
     * Nachrichtentexte ausgewertet werden. Die Zahlungskonditionen stammen
     * aus `PaymentAndHeaderDataResolver`, in der Sprache der Nachricht. In
     * einer Rechnungsnachricht ist das Bezugsdatum das Rechnungsdatum des
     * Versandkontexts und der Status "bezahlt" der seines
     * Rechnungsdatensatzes, sonst der Versandtag und der Status der
     * übergebenen Bestellung (`spec/product/27-e-invoicing.md`,
     * Abschnitt 6.2). Bei einer als bezahlt geltenden Rechnung sind
     * Zahlungsziel und Fälligkeitsdatum leer und der Text ist der feste Text
     * (Abschnitt 6.12). Die Werte sind dekodierter Text; der HTML-Body
     * erhält sie HTML-maskiert, der Plaintext-Body mit maskiertem `<` und der
     * Betreff unverändert.
     *
     * @param array<string, mixed> $messageModel
     * @param array<string, mixed> $order
     *
     * @return array<string, mixed>
     */
    public function beforeSendingOrderMessage(array $messageModel, array $order): array
    {
        $this->messageTypeContext->remember(
            $this->optionalPositiveInt($order['id'] ?? null),
            $this->optionalPositiveInt($messageModel['pid'] ?? null)
        );

        if (!isset($messageModel['multilanguage']) || !is_array($messageModel['multilanguage'])) {
            return $messageModel;
        }

        $paymentTerms = $this->resolvePaymentTerms($messageModel, $order);
        $replacements = [
            'einvoicingPaymentTermsDays' => $paymentTerms->termsDays === null ? '' : (string) $paymentTerms->termsDays,
            'einvoicingPaymentTermsNote' => $paymentTerms->termsNote ?? '',
            'einvoicingPaymentDueDate' => $paymentTerms->dueDate === null ? '' : $this->formatDueDate($paymentTerms->dueDate),
        ];

        foreach (['subject', self::HTML_CONTENT_FIELD, self::RAWTEXT_CONTENT_FIELD] as $field) {
            if (!array_key_exists($field, $messageModel['multilanguage'])) {
                continue;
            }

            $messageModel['multilanguage'][$field] = $this->replacePlaceholders(
                $messageModel['multilanguage'][$field],
                match ($field) {
                    self::HTML_CONTENT_FIELD => $this->escapeForHtml($replacements),
                    self::RAWTEXT_CONTENT_FIELD => $this->escapeForRawtextTemplate($replacements),
                    default => $replacements,
                }
            );
        }

        return $messageModel;
    }

    /**
     * @param array<string, mixed> $messageModel
     * @param array<string, mixed> $order
     */
    private function resolvePaymentTerms(array $messageModel, array $order): PaymentTerms
    {
        $language = $this->resolveLanguage($messageModel, $order);
        $dispatch = $this->dispatchContext->getActiveDispatchForOrder($this->optionalPositiveInt($order['id'] ?? null) ?? 0);

        if ($dispatch === null || $dispatch->messageTypeId !== $this->optionalPositiveInt($messageModel['pid'] ?? null)) {
            return $this->paymentAndHeaderDataResolver->resolvePaymentTerms($order, $this->clock->now(), $language);
        }

        $invoiceRecord = $dispatch->getInvoiceRecord();

        if ($invoiceRecord === null) {
            return $this->paymentAndHeaderDataResolver->resolvePaymentTerms($order, $dispatch->invoiceDate, $language);
        }

        return $this->paymentAndHeaderDataResolver->resolvePaymentTermsWithPaidStatus(
            $order,
            $dispatch->invoiceDate,
            $language,
            (bool) $invoiceRecord->payment['paid']
        );
    }

    /**
     * @param array<string, mixed> $messageModel
     * @param array<string, mixed> $order
     */
    private function resolveLanguage(array $messageModel, array $order): string
    {
        $messageLanguage = $this->optionalString($messageModel['messageLanguage'] ?? null);

        if ($messageLanguage !== null) {
            return LocalizedFieldValueResolver::normalizeLanguage($messageLanguage);
        }

        $orderLanguage = $this->optionalString($order['customerLanguage'] ?? null);

        if ($orderLanguage !== null) {
            return LocalizedFieldValueResolver::normalizeLanguage($orderLanguage);
        }

        return 'en';
    }

    private function formatDueDate(DateTimeImmutable $dueDate): string
    {
        $dateFormat = (string) Config::get('dateFormat');

        if ($dateFormat === '') {
            $dateFormat = 'Y-m-d';
        }

        return Date::parse($dateFormat, $dueDate->getTimestamp());
    }

    /**
     * @param array<string, string> $replacements
     */
    private function replacePlaceholders(mixed $value, array $replacements): string
    {
        $text = is_scalar($value) ? (string) $value : '';

        foreach ($replacements as $placeholder => $replacement) {
            $text = preg_replace_callback(
                '/(&#35;&#35;' . preg_quote($placeholder, '/') . '&#35;&#35;)|(##' . preg_quote($placeholder, '/') . '##)/siU',
                static fn (): string => $replacement,
                $text
            ) ?? $text;
        }

        return $text;
    }

    /**
     * `ENT_HTML401`, weil nicht jeder Mail-Client `&apos;` darstellt.
     *
     * @param array<string, string> $replacements
     *
     * @return array<string, string>
     */
    private function escapeForHtml(array $replacements): array
    {
        return array_map(
            static fn (string $replacement): string => htmlspecialchars($replacement, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8'),
            $replacements
        );
    }

    /**
     * Das Rawtext-Template wendet `strip_tags()` an und würde ab einem rohen `<`
     * Text entfernen. `&#60;` ist die Speicherform von Contao; `Contao\Email`
     * dekodiert den Plaintext-Body beim Versand.
     *
     * @param array<string, string> $replacements
     *
     * @return array<string, string>
     */
    private function escapeForRawtextTemplate(array $replacements): array
    {
        return array_map(
            static fn (string $replacement): string => str_replace('<', '&#60;', $replacement),
            $replacements
        );
    }

    private function optionalPositiveInt(mixed $value): ?int
    {
        $normalizedValue = $this->optionalString($value);

        if ($normalizedValue === null || !ctype_digit($normalizedValue) || (int) $normalizedValue <= 0) {
            return null;
        }

        return (int) $normalizedValue;
    }

    private function optionalString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $normalizedValue = trim((string) $value);

        return $normalizedValue === '' ? null : $normalizedValue;
    }
}
