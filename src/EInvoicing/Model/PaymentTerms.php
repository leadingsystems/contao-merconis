<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Model;

use DateTimeImmutable;

/**
 * Aufgelöste Zahlungskonditionen (`spec/product/27-e-invoicing.md`,
 * Abschnitt 6.2): Zahlungsziel in Tagen, Zahlungsbedingungen-Text (BT-20) in
 * der angefragten Sprache und Fälligkeitsdatum (BT-9) ab dem übergebenen
 * Rechnungsdatum. Bei einer als bezahlt ausgewiesenen Rechnung (Abschnitt
 * 6.12) sind Zahlungsziel und Fälligkeitsdatum `null`, der Text ist der feste
 * Text in der angefragten Sprache.
 *
 * Teil der zugesagten Script-Schnittstelle der E-Rechnungs-Schicht
 * (ADR 0008, Entscheidung 1). Verbraucher behandeln `null` bei Zahlungsziel
 * und Fälligkeitsdatum als "nicht auszuweisen".
 *
 * @api
 */
final class PaymentTerms
{
    public function __construct(
        public readonly ?int $termsDays,
        public readonly ?string $termsNote,
        public readonly ?DateTimeImmutable $dueDate,
    ) {
    }
}
