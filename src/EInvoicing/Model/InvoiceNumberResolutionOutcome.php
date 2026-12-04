<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Model;

/**
 * Ergebnisse der Ermittlung der Rechnungsnummer bei manueller Erzeugung
 * (`spec/product/27-e-invoicing.md`, Abschnitt 3.8).
 */
enum InvoiceNumberResolutionOutcome: string
{
    /** Fall 1: Rechnungsnachricht ohne angehängte E-Rechnung, vergebene Nummer. */
    case ASSIGNED_NUMBER = 'assigned_number';

    /** Fall 2 mit `--invoice-number` gleich der vergebenen Nummer: bewusste Neuerzeugung. */
    case REGENERATION_OF_ATTACHED_EINVOICE = 'regeneration_of_attached_einvoice';

    /** Fall 3 mit `--invoice-number`: Rechnungsnachricht ohne Nummer versendet. */
    case PASSED_NUMBER_WITHOUT_COUNTER = 'passed_number_without_counter';

    /** Evaluierung: Bestellnummer als Rechnungsnummer, keine gültige Rechnungsnummer. */
    case EVALUATION = 'evaluation';

    /** Fall 2 ohne `--invoice-number`: E-Rechnung bereits angehängt. */
    case ABORT_EINVOICE_ALREADY_ATTACHED = 'abort_einvoice_already_attached';

    /** Fall 3 ohne `--invoice-number`: Rechnungsnachricht ohne Nummer versendet. */
    case ABORT_NO_INVOICE_NUMBER_ASSIGNED = 'abort_no_invoice_number_assigned';

    /** Fall 4: keine Rechnungsnachricht versendet. */
    case ABORT_NO_INVOICE_MESSAGE_SENT = 'abort_no_invoice_message_sent';

    /** Fall 5: mehrere E-Rechnungs-Nachrichtentypen versendet, kein `--message-type`. */
    case ABORT_MULTIPLE_INVOICE_MESSAGE_TYPES = 'abort_multiple_invoice_message_types';

    /** Fall 6: `--invoice-number` weicht von der vergebenen Nummer ab. */
    case ABORT_INVOICE_NUMBER_MISMATCH = 'abort_invoice_number_mismatch';

    /** `--evaluation` zusammen mit `--invoice-number` oder `--message-type`. */
    case ABORT_EVALUATION_COMBINED_WITH_OPTIONS = 'abort_evaluation_combined_with_options';

    public function isAbort(): bool
    {
        return match ($this) {
            self::ASSIGNED_NUMBER,
            self::REGENERATION_OF_ATTACHED_EINVOICE,
            self::PASSED_NUMBER_WITHOUT_COUNTER,
            self::EVALUATION => false,
            default => true,
        };
    }
}
