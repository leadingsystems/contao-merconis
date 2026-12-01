<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Model;

use DateTimeImmutable;

/**
 * Trägt die fachliche Rechnungssicht zwischen Merconis-Snapshot und CII-XML.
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
 *   iban: ?string,
 *   bic: ?string,
 *   email: ?string
 * }
 * @phpstan-type Payment array{
 *   meansCode: string,
 *   dueDate: ?DateTimeImmutable,
 *   termsNote: ?string,
 *   iban: ?string,
 *   bic: ?string,
 *   mandateReference: ?string,
 *   creditorId: ?string,
 *   debtorIban: ?string
 * }
 * @phpstan-type LineItem array{
 *   lineId: string,
 *   name: string,
 *   sellerAssignedId: ?string,
 *   quantity: float,
 *   unitCode: string,
 *   unitNetAmount: float,
 *   unitGrossAmount: float,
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
 *   duePayableAmount: float,
 *   roundingAmount: float,
 *   totalPrepaidAmount: float
 * }
 * @phpstan-type ShipTo array{
 *   name: ?string,
 *   street: ?string,
 *   postalCode: ?string,
 *   city: ?string,
 *   countryCode: string
 * }
 */
final class SemanticInvoice
{
    /**
     * @param Party               $seller
     * @param Party               $buyer
     * @param ShipTo              $shipTo
     * @param Payment             $payment
     * @param list<LineItem>      $lineItems
     * @param list<DocumentCharge> $documentCharges
     * @param list<TaxSummary>    $taxSummaries
     * @param Totals              $totals
     * @param list<string>        $notes
     * @param DateTimeImmutable   $deliveryDate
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
    ) {
    }
}
