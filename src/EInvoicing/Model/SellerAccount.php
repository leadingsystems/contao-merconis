<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Model;

/**
 * Verkäuferkonto aus den Grundeinstellungen (`spec/product/27-e-invoicing.md`,
 * Abschnitte 6.1 und 6.11): IBAN (BT-84), Kontoinhaber (BT-85) und BIC
 * (BT-86). IBAN und BIC sind normalisiert; leere optionale Angaben sind
 * `null`.
 *
 * Der Bankname ist keine Angabe der E-Rechnung (EN 16931 kennt kein Feld
 * dafür); er steht nur für Rechnungsscripts bereit, die ihn ausgeben.
 *
 * Teil der zugesagten Script-Schnittstelle der E-Rechnungs-Schicht
 * (ADR 0008, Entscheidung 1).
 *
 * @api
 */
final class SellerAccount
{
    public function __construct(
        public readonly string $iban,
        public readonly ?string $bic,
        public readonly ?string $accountName,
        public readonly ?string $bankName = null,
    ) {
    }
}
