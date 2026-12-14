<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Model;

use DateTimeImmutable;

/**
 * Trägt die fachliche Rechnungssicht zwischen Merconis-Snapshot und CII-XML.
 *
 * Als Rechnungsdatensatz (`spec/product/27-e-invoicing.md`, Abschnitt 3.8;
 * ADR 0008, Entscheidung 2) Teil der zugesagten Script-Schnittstelle der
 * E-Rechnungs-Schicht (ADR 0008, Entscheidung 1): Eigenschaften und die
 * Schlüssel der unten beschriebenen Strukturen ändern sich nur kompatibel;
 * weitere Werte kommen nur hinzu. Die Zahlungs- und Kopfangaben stehen in
 * `payment` (Zahlungskonditionen, Konten, BT-83, Status "bezahlt"),
 * `buyer['identifier']` (BT-46), `seller['identifier']` (BT-29) und
 * `deliveryDate` (BT-72); Texte in der Sprache der Rechnung. Je Position
 * trägt `attributes` die Merkmale (BG-32, BT-160/BT-161), die ein Callback
 * des Hooks `einvoicingItemIdentification` liefert; ohne Callback ist die
 * Liste leer.
 *
 * @api
 *
 * @phpstan-type Party array{
 *   name: string,
 *   street: string,
 *   postalCode: string,
 *   city: string,
 *   countryCode: string,
 *   vatId: ?string,
 *   taxNumber: ?string,
 *   electronicAddress: ?string,
 *   electronicAddressScheme: ?string,
 *   identifier: ?string,
 *   email: ?string
 * }
 * @phpstan-type Buyer array{
 *   name: string,
 *   street: string,
 *   addressLine2: ?string,
 *   postalCode: string,
 *   city: string,
 *   countryCode: string,
 *   vatId: ?string,
 *   taxNumber: ?string,
 *   electronicAddress: ?string,
 *   electronicAddressScheme: ?string,
 *   iban: ?string,
 *   bic: ?string,
 *   email: ?string,
 *   identifier: ?string,
 *   contactName: ?string,
 *   contactPhone: ?string
 * }
 * @phpstan-type Payment array{
 *   meansCode: string,
 *   termsDays: ?int,
 *   dueDate: ?DateTimeImmutable,
 *   termsNote: ?string,
 *   sellerAccounts: list<SellerAccount>,
 *   remittanceInformation: string,
 *   paid: bool,
 *   mandateReference: ?string,
 *   creditorId: ?string,
 *   debtorIban: ?string
 * }
 * @phpstan-type LineItem array{
 *   lineId: string,
 *   name: string,
 *   sellerAssignedId: ?string,
 *   attributes?: list<array{name: string, value: string}>,
 *   quantity: float,
 *   unitCode: string,
 *   unitNetAmount: float,
 *   lineNetAmount: float,
 *   taxCategoryCode: string,
 *   taxRate: float,
 *   note: ?string
 * }
 * @phpstan-type DocumentCharge array{
 *   reason: string,
 *   amount: float,
 *   taxCategoryCode: string,
 *   taxRate: float,
 *   isCharge: bool
 * }
 * @phpstan-type TaxSummary array{
 *   taxCategoryCode: string,
 *   taxTypeCode: string,
 *   taxRate: float,
 *   taxableAmount: float,
 *   taxAmount: float,
 *   lineTotalBasisAmount: float,
 *   allowanceChargeBasisAmount: float,
 *   exemptionReason: ?string,
 *   exemptionReasonCode: ?string
 * }
 * @phpstan-type Totals array{
 *   lineTotalAmount: float,
 *   chargeTotalAmount: float,
 *   allowanceTotalAmount: float,
 *   taxBasisTotalAmount: float,
 *   taxTotalAmount: float,
 *   grandTotalAmount: float,
 *   invoicedAmount: float,
 *   prepaidAmount: ?float,
 *   duePayableAmount: float,
 *   roundingAmount: float
 * }
 * @phpstan-type ShipTo array{
 *   name: ?string,
 *   street: ?string,
 *   addressLine2: ?string,
 *   postalCode: ?string,
 *   city: ?string,
 *   countryCode: string
 * }
 */
final class SemanticInvoice
{
    /**
     * @param Party               $seller
     * @param Buyer               $buyer
     * @param ShipTo              $shipTo
     * @param Payment             $payment
     * @param list<LineItem>      $lineItems
     * @param list<DocumentCharge> $documentCharges
     * @param list<TaxSummary>    $taxSummaries
     * @param Totals              $totals
     * @param list<string>        $notes
     * @param DateTimeImmutable   $deliveryDate
     * @param string|null         $buyerReference BT-10
     */
    public function __construct(
        public readonly string $guidelineId,
        public readonly string $invoiceTypeCode,
        public readonly string $invoiceNumber,
        public readonly string $orderNumber,
        public readonly DateTimeImmutable $invoiceDate,
        public readonly DateTimeImmutable $deliveryDate,
        public readonly string $currencyCode,
        public readonly array $seller,
        public readonly array $buyer,
        public readonly array $shipTo,
        public readonly array $payment,
        public readonly array $lineItems,
        public readonly array $documentCharges,
        public readonly array $taxSummaries,
        public readonly array $totals,
        public readonly array $notes = [],
        public readonly ?string $buyerReference = null,
    ) {
    }
}
