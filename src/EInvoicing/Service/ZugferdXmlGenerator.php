<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use horstoeko\zugferd\ZugferdDocumentBuilder;
use horstoeko\zugferd\ZugferdProfiles;
use horstoeko\zugferd\ZugferdSettings;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingCodeLists;

final class ZugferdXmlGenerator
{
    private const UNIT_NET_AMOUNT_DECIMALS = 4;

    private const QUANTITY_DECIMALS = 4;

    public function generate(SemanticInvoice $invoice): string
    {
        // Die Bibliothek gibt Einzelpreise sonst mit zwei Nachkommastellen aus;
        // BT-146 hat im Bruttomodus vier (Spec 27, Abschnitt 9.2).
        ZugferdSettings::setUnitAmountDecimals(self::UNIT_NET_AMOUNT_DECIMALS);
        // Mengen ebenso: BT-129 ohne Rundung in der gespeicherten Genauigkeit
        // der Bestellposition, decimal(12,4) (Spec 27, Abschnitt 9.3).
        ZugferdSettings::setQuantityDecimals(self::QUANTITY_DECIMALS);

        $builder = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_EN16931);

        $builder
            ->setDocumentInformation(
                $invoice->invoiceNumber,
                $invoice->invoiceTypeCode,
                $invoice->invoiceDate,
                $invoice->currencyCode
            )
            ->setDocumentSupplyChainEvent($invoice->deliveryDate)
            ->setDocumentGeneralPaymentInformation(
                $invoice->payment['meansCode'] === EInvoicingCodeLists::SEPA_DIRECT_DEBIT_CODE ? $invoice->payment['creditorId'] : null,
                $invoice->invoiceNumber
            )
            ->setDocumentSeller($invoice->seller['name'])
            ->setDocumentSellerAddress(
                $invoice->seller['street'],
                null,
                null,
                $invoice->seller['postalCode'],
                $invoice->seller['city'],
                $invoice->seller['countryCode']
            )
            ->setDocumentSellerCommunication(
                $invoice->seller['electronicAddressScheme'],
                $invoice->seller['electronicAddress']
            )
            ->setDocumentBuyer($invoice->buyer['name'], $invoice->buyer['identifier'])
            ->setDocumentBuyerAddress(
                $invoice->buyer['street'],
                $invoice->buyer['addressLine2'],
                null,
                $invoice->buyer['postalCode'],
                $invoice->buyer['city'],
                $invoice->buyer['countryCode']
            )
        ;

        $builder
            ->setDocumentShipTo(
                $invoice->shipTo['name'],
                null,
                null
            )
            ->setDocumentShipToAddress(
                $invoice->shipTo['street'],
                $invoice->shipTo['addressLine2'],
                null,
                $invoice->shipTo['postalCode'],
                $invoice->shipTo['city'],
                $invoice->shipTo['countryCode']
            )
        ;

        if ($invoice->seller['vatId'] !== null) {
            $builder->addDocumentSellerTaxRegistration('VA', $invoice->seller['vatId']);
        }

        if ($invoice->buyer['vatId'] !== null) {
            $builder->addDocumentBuyerTaxRegistration('VA', $invoice->buyer['vatId']);
        }

        if ($invoice->buyer['email'] !== null) {
            $builder->setDocumentBuyerCommunication('EM', $invoice->buyer['email']);
        }

        if ($invoice->buyer['contactName'] !== null || $invoice->buyer['contactPhone'] !== null) {
            $builder->setDocumentBuyerContact(
                $invoice->buyer['contactName'],
                null,
                $invoice->buyer['contactPhone'],
                null,
                null
            );
        }

        if ($invoice->buyerReference !== null) {
            $builder->setDocumentBuyerReference($invoice->buyerReference);
        }

        // Bankverbindung des Verkäufers (BT-84, BT-86) nur bei Überweisung,
        // auch wenn sie gepflegt ist (Spec 27, Abschnitt 6.1).
        $transfersSellerBankAccount = EInvoicingCodeLists::usesSellerBankAccount($invoice->payment['meansCode']);

        $builder->addDocumentPaymentMean(
            $invoice->payment['meansCode'],
            null,
            null,
            null,
            null,
            $invoice->payment['meansCode'] === EInvoicingCodeLists::SEPA_DIRECT_DEBIT_CODE ? $invoice->payment['debtorIban'] : null,
            $transfersSellerBankAccount ? $invoice->payment['iban'] : null,
            null,
            null,
            $transfersSellerBankAccount ? $invoice->payment['bic'] : null
        );

        if (
            $invoice->payment['termsNote'] !== null
            || $invoice->payment['dueDate'] !== null
            || $invoice->payment['mandateReference'] !== null
        ) {
            $builder->addDocumentPaymentTerm(
                $invoice->payment['termsNote'],
                $invoice->payment['dueDate'],
                $invoice->payment['mandateReference']
            );
        }

        foreach ($invoice->notes as $note) {
            $builder->addDocumentNote($note);
        }

        foreach ($invoice->lineItems as $lineItem) {
            $builder
                ->addNewPosition($lineItem['lineId'])
                ->setDocumentPositionProductDetails(
                    $lineItem['name'],
                    null,
                    $lineItem['sellerAssignedId']
                )
                ->setDocumentPositionNetPrice($lineItem['unitNetAmount'])
                ->setDocumentPositionQuantity($lineItem['quantity'], $lineItem['unitCode'])
                ->addDocumentPositionTax(
                    $lineItem['taxCategoryCode'],
                    'VAT',
                    $lineItem['taxRate']
                )
                ->setDocumentPositionLineSummation($lineItem['lineNetAmount'])
            ;

            if ($lineItem['note'] !== null) {
                $builder->setDocumentPositionNote($lineItem['note']);
            }
        }

        foreach ($invoice->documentCharges as $documentCharge) {
            $builder->addDocumentAllowanceCharge(
                $documentCharge['amount'],
                $documentCharge['isCharge'],
                $documentCharge['taxCategoryCode'],
                'VAT',
                $documentCharge['taxRate'],
                null,
                null,
                null,
                null,
                null,
                null,
                $documentCharge['reason']
            );
        }

        foreach ($invoice->taxSummaries as $taxSummary) {
            $builder->addDocumentTax(
                $taxSummary['taxCategoryCode'],
                $taxSummary['taxTypeCode'],
                $taxSummary['taxableAmount'],
                $taxSummary['taxAmount'],
                $taxSummary['taxRate'],
                $taxSummary['exemptionReason'],
                $taxSummary['exemptionReasonCode'],
                $taxSummary['lineTotalBasisAmount'],
                $taxSummary['allowanceChargeBasisAmount']
            );
        }

        $builder->setDocumentSummation(
            $invoice->totals['grandTotalAmount'],
            $invoice->totals['duePayableAmount'],
            $invoice->totals['lineTotalAmount'],
            $invoice->totals['chargeTotalAmount'],
            $invoice->totals['allowanceTotalAmount'],
            $invoice->totals['taxBasisTotalAmount'],
            $invoice->totals['taxTotalAmount'],
            $invoice->totals['roundingAmount']
        );

        return $builder->getContent();
    }
}
