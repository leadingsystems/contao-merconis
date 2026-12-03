<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Dispatch;

use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;

/**
 * Ergebnis des Versands eines Nachrichtentyps für eine Bestellung, das die
 * Versandschleife ihren Aufrufern bereitstellt (ADR 0008, Entscheidung 6),
 * z. B. für die Rückmeldung im Backend.
 */
final class MessageDispatchResult
{
    /**
     * @param list<EInvoicingFailureReason> $failureReasons    Fehlergründe der Rechnungsnachricht (Schritte 1 bis 4 und Zustellung)
     * @param list<string>                  $deliveryFailures  Meldungen der gescheiterten Versandaufrufe, je Modell
     * @param string|null                   $invoiceNumber     Vergebene Rechnungsnummer (`counterNr`), sofern vorhanden
     */
    public function __construct(
        public readonly int $messageTypeId,
        public readonly bool $invoiceMessage,
        public readonly bool $mandatoryTrigger,
        public readonly MessageDispatchOutcome $outcome,
        public readonly ?string $invoiceNumber,
        public readonly array $failureReasons = [],
        public readonly array $deliveryFailures = [],
    ) {
    }

    /**
     * Die vergebene Rechnungsnummer wurde nicht verwendet und ist eine Lücke
     * in der Nummernfolge (`spec/product/27-e-invoicing.md`, Abschnitt 3.9,
     * "Rechnungsnummer").
     */
    public function isInvoiceNumberUnused(): bool
    {
        return $this->invoiceMessage
            && $this->invoiceNumber !== null
            && ($this->outcome === MessageDispatchOutcome::HELD_BACK || $this->outcome === MessageDispatchOutcome::NOT_DELIVERED);
    }
}
