<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Model;

/**
 * Ergebnis der Ermittlung der Rechnungsnummer bei manueller Erzeugung
 * (`spec/product/27-e-invoicing.md`, Abschnitt 3.8): entweder die
 * Rechnungsnummer für die Erzeugung oder ein Abbruchgrund mit den für die
 * Ausgabe nötigen Daten.
 */
final class InvoiceNumberResolution
{
    /**
     * @param string|null $invoiceNumber Rechnungsnummer für die Erzeugung; `null` bei Abbruch
     * @param SentInvoiceMessage|null $sentInvoiceMessage Ausgewertete Rechnungsnachricht (Fälle 1, 2, 3 und 6)
     * @param list<SentInvoiceMessage> $candidates Kandidaten bei mehreren E-Rechnungs-Nachrichtentypen (Fall 5)
     * @param string|null $passedInvoiceNumber Mit `--invoice-number` übergebene Nummer (Fall 6)
     * @param int|null $selectedMessageTypeId Mit `--message-type` gewählter Nachrichtentyp (Fall 4)
     * @param list<string> $conflictingOptions Mit `--evaluation` unzulässig kombinierte Optionen
     */
    private function __construct(
        public readonly InvoiceNumberResolutionOutcome $outcome,
        public readonly string $orderNumber,
        public readonly ?string $invoiceNumber = null,
        public readonly ?SentInvoiceMessage $sentInvoiceMessage = null,
        public readonly array $candidates = [],
        public readonly ?string $passedInvoiceNumber = null,
        public readonly ?int $selectedMessageTypeId = null,
        public readonly array $conflictingOptions = [],
    ) {
    }

    public static function assignedNumber(string $orderNumber, SentInvoiceMessage $sentInvoiceMessage): self
    {
        return new self(
            InvoiceNumberResolutionOutcome::ASSIGNED_NUMBER,
            $orderNumber,
            invoiceNumber: $sentInvoiceMessage->invoiceNumber,
            sentInvoiceMessage: $sentInvoiceMessage
        );
    }

    public static function regenerationOfAttachedEInvoice(string $orderNumber, SentInvoiceMessage $sentInvoiceMessage): self
    {
        return new self(
            InvoiceNumberResolutionOutcome::REGENERATION_OF_ATTACHED_EINVOICE,
            $orderNumber,
            invoiceNumber: $sentInvoiceMessage->invoiceNumber,
            sentInvoiceMessage: $sentInvoiceMessage
        );
    }

    public static function passedNumberWithoutCounter(
        string $orderNumber,
        SentInvoiceMessage $sentInvoiceMessage,
        string $passedInvoiceNumber,
    ): self {
        return new self(
            InvoiceNumberResolutionOutcome::PASSED_NUMBER_WITHOUT_COUNTER,
            $orderNumber,
            invoiceNumber: $passedInvoiceNumber,
            sentInvoiceMessage: $sentInvoiceMessage,
            passedInvoiceNumber: $passedInvoiceNumber
        );
    }

    public static function evaluation(string $orderNumber): self
    {
        return new self(InvoiceNumberResolutionOutcome::EVALUATION, $orderNumber, invoiceNumber: $orderNumber);
    }

    public static function einvoiceAlreadyAttached(string $orderNumber, SentInvoiceMessage $sentInvoiceMessage): self
    {
        return new self(
            InvoiceNumberResolutionOutcome::ABORT_EINVOICE_ALREADY_ATTACHED,
            $orderNumber,
            sentInvoiceMessage: $sentInvoiceMessage
        );
    }

    public static function noInvoiceNumberAssigned(string $orderNumber, SentInvoiceMessage $sentInvoiceMessage): self
    {
        return new self(
            InvoiceNumberResolutionOutcome::ABORT_NO_INVOICE_NUMBER_ASSIGNED,
            $orderNumber,
            sentInvoiceMessage: $sentInvoiceMessage
        );
    }

    public static function noInvoiceMessageSent(string $orderNumber, ?int $selectedMessageTypeId): self
    {
        return new self(
            InvoiceNumberResolutionOutcome::ABORT_NO_INVOICE_MESSAGE_SENT,
            $orderNumber,
            selectedMessageTypeId: $selectedMessageTypeId
        );
    }

    /**
     * @param list<SentInvoiceMessage> $candidates
     */
    public static function multipleInvoiceMessageTypes(string $orderNumber, array $candidates): self
    {
        return new self(
            InvoiceNumberResolutionOutcome::ABORT_MULTIPLE_INVOICE_MESSAGE_TYPES,
            $orderNumber,
            candidates: $candidates
        );
    }

    public static function invoiceNumberMismatch(
        string $orderNumber,
        SentInvoiceMessage $sentInvoiceMessage,
        string $passedInvoiceNumber,
    ): self {
        return new self(
            InvoiceNumberResolutionOutcome::ABORT_INVOICE_NUMBER_MISMATCH,
            $orderNumber,
            sentInvoiceMessage: $sentInvoiceMessage,
            passedInvoiceNumber: $passedInvoiceNumber
        );
    }

    /**
     * @param list<string> $conflictingOptions
     */
    public static function evaluationCombinedWithOptions(string $orderNumber, array $conflictingOptions): self
    {
        return new self(
            InvoiceNumberResolutionOutcome::ABORT_EVALUATION_COMBINED_WITH_OPTIONS,
            $orderNumber,
            conflictingOptions: $conflictingOptions
        );
    }

    public function isAbort(): bool
    {
        return $this->outcome->isAbort();
    }
}
