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
     * (Abschnitt 6.12).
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

        foreach (['subject', 'content_html', 'content_rawtext'] as $field) {
            if (!array_key_exists($field, $messageModel['multilanguage'])) {
                continue;
            }

            $messageModel['multilanguage'][$field] = $this->replacePlaceholders(
                $messageModel['multilanguage'][$field],
                $replacements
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
            $text = preg_replace(
                '/(&#35;&#35;' . preg_quote($placeholder, '/') . '&#35;&#35;)|(##' . preg_quote($placeholder, '/') . '##)/siU',
                $replacement,
                $text
            ) ?? $text;
        }

        return $text;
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
