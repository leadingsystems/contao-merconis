<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Model;

/**
 * Gesendete Nachricht eines E-Rechnungs-Nachrichtentyps zu einer Bestellung
 * (`tl_ls_shop_messages_sent`), zusammengefasst je Nachrichtentyp.
 */
final class SentInvoiceMessage
{
    /**
     * @param string|null $messageTypeTitle Bezeichnung in der Fallback-Sprache des Shops; `null`, wenn nicht ermittelbar
     * @param string|null $invoiceNumber Beim Versand vergebene Rechnungsnummer (`counterNr`); `null` bei deaktiviertem Zähler
     * @param int $sentAt Versandzeitpunkt (Unix-Timestamp)
     * @param string|null $attachedEInvoicePath Pfad der angehängten E-Rechnung; `null`, wenn keine angehängt ist
     */
    public function __construct(
        public readonly int $messageTypeId,
        public readonly ?string $messageTypeTitle,
        public readonly ?string $invoiceNumber,
        public readonly int $sentAt,
        public readonly ?string $attachedEInvoicePath,
    ) {
    }
}
