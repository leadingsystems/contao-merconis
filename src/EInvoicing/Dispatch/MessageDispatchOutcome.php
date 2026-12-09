<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Dispatch;

/**
 * Ausgang des Versands eines Nachrichtentyps für eine Bestellung
 * (`spec/product/27-e-invoicing.md`, Abschnitte 3.6 und 3.9;
 * `spec/product/11-messaging-system.md`, Abschnitt 5.3).
 */
enum MessageDispatchOutcome: string
{
    /**
     * Mindestens ein Nachrichtenmodell wurde zugestellt, in einer
     * Rechnungsnachricht mit allen Rechnungsanhängen.
     */
    case SENT = 'sent';

    /**
     * Zurückhaltbarer Auslöser einer Rechnungsnachricht: Kein Modell wurde
     * versendet.
     */
    case HELD_BACK = 'held back';

    /**
     * Pflichtiger Auslöser einer Rechnungsnachricht: Mindestens ein Modell
     * wurde ohne alle Rechnungsanhänge zugestellt.
     */
    case SENT_WITHOUT_INVOICE_ATTACHMENTS = 'sent without invoice attachments';

    /**
     * Der Versandaufruf hat für jedes Modell einen Fehler gemeldet.
     */
    case NOT_DELIVERED = 'not delivered';
}
