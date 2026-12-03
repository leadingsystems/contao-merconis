<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Model;

use DateTimeImmutable;

/**
 * Zahlungs- und Kopfangaben einer Rechnung (`spec/product/27-e-invoicing.md`,
 * Abschnitt 3.8): Zahlungskonditionen (Abschnitt 6.2), Kundennummer BT-46
 * (Abschnitt 6.10; `null`, wenn keine auszuweisen ist), Lieferdatum BT-72
 * (Abschnitt 6.8), die nach dem Payment Means Code auszugebenden
 * Verkäuferkonten (Abschnitt 6.11), Lieferantennummer BT-29 (Abschnitt 6.1),
 * Verwendungszweck BT-83 (Abschnitt 6.11) und der Status "bezahlt"
 * (Abschnitt 6.12).
 *
 * Bei "bezahlt" enthalten die Zahlungskonditionen kein Zahlungsziel und kein
 * Fälligkeitsdatum; der Text ist der feste Text in der angefragten Sprache.
 *
 * Teil der zugesagten Script-Schnittstelle der E-Rechnungs-Schicht
 * (ADR 0008, Entscheidung 1); weitere Angaben kommen nur als zusätzliche
 * Eigenschaften hinzu.
 *
 * @api
 */
final class PaymentAndHeaderData
{
    /**
     * @param list<SellerAccount> $sellerAccounts        Auszugebende Konten in der Reihenfolge der Grundeinstellungen; leer, wenn der Code keine Konten erhält
     * @param bool                $sellerAccountRequired Der Code verlangt mindestens ein Konto (BT-84, Abschnitt 3.3)
     * @param string|null         $remittanceInformation BT-83; `null` nur, wenn keine Rechnungsnummer übergeben wurde
     */
    public function __construct(
        public readonly PaymentTerms $paymentTerms,
        public readonly ?string $customerNumber,
        public readonly DateTimeImmutable $deliveryDate,
        public readonly array $sellerAccounts,
        public readonly bool $sellerAccountRequired,
        public readonly ?string $sellerIdentifier,
        public readonly ?string $remittanceInformation,
        public readonly bool $paid,
    ) {
    }
}
