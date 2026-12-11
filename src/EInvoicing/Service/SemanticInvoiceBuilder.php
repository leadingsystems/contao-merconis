<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Model\EInvoicingFieldMapping;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingCodeLists;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingOrderReconciliation;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingTaxResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Support\PaymentTermsResolver;

use function LeadingSystems\Helpers\ls_add;
use function LeadingSystems\Helpers\ls_div;
use function LeadingSystems\Helpers\ls_mul;

final class SemanticInvoiceBuilder
{
    private const DEFAULT_GUIDELINE_ID = 'urn:cen.eu:en16931:2017';
    private const DEFAULT_INVOICE_TYPE_CODE = '380';
    private const TAX_TYPE_CODE = 'VAT';

    /**
     * @param array<string, mixed>                   $orderData
     * @param array<string, mixed>                   $shopSettings
     * @param array<string, mixed>                   $paymentMethod
     * @param array<string, mixed>                   $shippingMethod
     * @param array<int|string, array<string, mixed>> $taxRateDataById
     * @param EInvoicingFieldMapping|null            $fieldMapping Wirksames Feldmapping der Käuferdaten; ohne Angabe das Standardmapping
     *
     * @throws InvoiceValidationException
     */
    public function build(
        array $orderData,
        array $shopSettings,
        array $paymentMethod,
        array $shippingMethod,
        array $taxRateDataById,
        string $invoiceNumber,
        DateTimeImmutable $invoiceDate,
        ?EInvoicingFieldMapping $fieldMapping = null,
    ): SemanticInvoice {
        $violations = [];
        $fieldMapping ??= EInvoicingFieldMapping::standard();
        $personalData = $this->arrayValue($this->arrayValue($orderData, 'customerData'), 'personalData');

        $invoiceNumber = $this->requireString($invoiceNumber, EInvoicingErrorCode::MISSING_BT_1, $violations);
        $currencyCode = strtoupper($this->requireValue($shopSettings, 'ls_shop_currencyCode', EInvoicingErrorCode::MISSING_BT_5, $violations));

        $seller = $this->buildSeller($shopSettings, $violations);
        $buyer = $this->buildBuyer($orderData, $personalData, $fieldMapping, $violations);
        $taxCountry = strtoupper($this->requireString(
            $orderData[EInvoicingSnapshotFields::ORDER_TAX_COUNTRY_ORDER_KEY] ?? null,
            EInvoicingErrorCode::SNAPSHOT_MISSING_TAX_COUNTRY,
            $violations
        ));
        $vatExemptionStatus = $this->requireString(
            $orderData[EInvoicingSnapshotFields::ORDER_VAT_EXEMPTION_STATUS_ORDER_KEY] ?? null,
            EInvoicingErrorCode::SNAPSHOT_MISSING_VAT_EXEMPTION_STATUS,
            $violations
        );

        if ($vatExemptionStatus !== '' && !in_array($vatExemptionStatus, [
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_EXEMPT_EU,
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_EXEMPT_NON_EU,
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_NOT_EXEMPT_EU,
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_NOT_EXEMPT_NON_EU,
        ], true)) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::SNAPSHOT_INVALID_VAT_EXEMPTION_STATUS);
        }

        $shipTo = $this->buildShipTo($orderData, $personalData, $fieldMapping, $taxCountry, $violations);
        $payment = $this->buildPayment($orderData, $shopSettings, $paymentMethod, $invoiceDate, $violations);
        $deliveryDate = $this->resolveDeliveryDate($orderData, $invoiceDate);

        $isGrossMode = $this->isGrossMode($orderData, $vatExemptionStatus);
        $taxClassIdsByTaxGroup = [];
        $usedTaxCategoryCodes = [];
        $lineItems = $this->buildLineItems($orderData, $isGrossMode, $taxClassIdsByTaxGroup, $usedTaxCategoryCodes, $violations);
        $documentCharges = $this->buildDocumentCharges($orderData, $isGrossMode, $taxClassIdsByTaxGroup, $usedTaxCategoryCodes, $violations);

        if (in_array(EInvoicingCodeLists::REVERSE_CHARGE_VAT_CATEGORY_CODE, $usedTaxCategoryCodes, true) && $buyer['vatId'] === null) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_48);
        }

        $taxSummaries = $this->buildTaxSummaries($orderData, $lineItems, $documentCharges, $taxClassIdsByTaxGroup, $violations);
        $totals = $this->buildTotals($orderData, $lineItems, $documentCharges, $taxSummaries);

        if ($lineItems === []) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BG_25);
        }

        if ($taxSummaries === []) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BG_23);
        }

        $couponViolations = EInvoicingOrderReconciliation::findCouponFailureReasons($orderData);

        if ($violations !== []) {
            throw new InvoiceValidationException([...$violations, ...$couponViolations]);
        }

        $semanticInvoice = new SemanticInvoice(
            self::DEFAULT_GUIDELINE_ID,
            self::DEFAULT_INVOICE_TYPE_CODE,
            $invoiceNumber,
            (string) ($orderData['orderNr'] ?? ''),
            $invoiceDate,
            $deliveryDate,
            $currencyCode,
            $seller,
            $buyer,
            $shipTo,
            $payment,
            $lineItems,
            $documentCharges,
            $taxSummaries,
            $totals,
            [],
            $this->mappedValue($personalData, $fieldMapping, EInvoicingFieldMapping::BUYER_REFERENCE)
        );

        $reconciliationViolations = [
            ...$couponViolations,
            ...EInvoicingOrderReconciliation::findTotalsFailureReasons($semanticInvoice),
        ];

        if ($reconciliationViolations !== []) {
            throw new InvoiceValidationException($reconciliationViolations);
        }

        return $semanticInvoice;
    }

    /**
     * @param array<string, mixed>          $shopSettings
     * @param list<EInvoicingFailureReason> $violations
     *
     * @return array<string, mixed>
     */
    private function buildSeller(array $shopSettings, array &$violations): array
    {
        $vatId = $this->optionalString($shopSettings['ls_shop_ownVATID'] ?? null);
        $taxNumber = $this->optionalString($shopSettings['ls_shop_einvoicingSellerTaxNumber'] ?? null);
        $electronicAddressScheme = EInvoicingCodeLists::normalizeCode(
            $shopSettings['ls_shop_einvoicingSellerElectronicAddressScheme'] ?? null
        );

        if ($vatId === null && $taxNumber === null) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_31_OR_BT_32);
        }

        if ($electronicAddressScheme === null) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_34_1);
        } elseif (!EInvoicingCodeLists::hasElectronicAddressScheme($electronicAddressScheme)) {
            $violations[] = new EInvoicingFailureReason(
                EInvoicingErrorCode::INVALID_BT_34_1,
                ['scheme' => $electronicAddressScheme]
            );
        }

        return [
            'name' => $this->requireValue($shopSettings, 'ls_shop_einvoicingSellerName', EInvoicingErrorCode::MISSING_BT_27, $violations),
            'street' => $this->requireValue($shopSettings, 'ls_shop_einvoicingSellerStreet', EInvoicingErrorCode::MISSING_BT_35, $violations),
            'postalCode' => $this->requireValue($shopSettings, 'ls_shop_einvoicingSellerPostalCode', EInvoicingErrorCode::MISSING_BT_38, $violations),
            'city' => $this->requireValue($shopSettings, 'ls_shop_einvoicingSellerCity', EInvoicingErrorCode::MISSING_BT_37, $violations),
            'countryCode' => strtoupper($this->requireValue($shopSettings, 'ls_shop_country', EInvoicingErrorCode::MISSING_BT_40, $violations)),
            'vatId' => $vatId,
            'taxNumber' => $taxNumber,
            'electronicAddress' => $this->requireValue(
                $shopSettings,
                'ls_shop_einvoicingSellerElectronicAddress',
                EInvoicingErrorCode::MISSING_BT_34,
                $violations
            ),
            'electronicAddressScheme' => $electronicAddressScheme ?? '',
            'iban' => $this->optionalString($shopSettings['ls_shop_einvoicingSellerIban'] ?? null),
            'bic' => $this->optionalString($shopSettings['ls_shop_einvoicingSellerBic'] ?? null),
            'email' => $this->optionalString($shopSettings['ls_shop_ownEmailAddress'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed>          $orderData
     * @param array<string, mixed>          $personalData
     * @param list<EInvoicingFailureReason> $violations
     *
     * @return array<string, mixed>
     */
    private function buildBuyer(
        array $orderData,
        array $personalData,
        EInvoicingFieldMapping $fieldMapping,
        array &$violations,
    ): array {
        $originalValues = $this->arrayValue($this->arrayValue($orderData, 'customerData'), 'personalData_originalOptionValues');

        $company = $this->mappedValue($personalData, $fieldMapping, EInvoicingFieldMapping::COMPANY);
        $personName = $this->joinValues([
            $this->mappedValue($personalData, $fieldMapping, EInvoicingFieldMapping::FIRSTNAME),
            $this->mappedValue($personalData, $fieldMapping, EInvoicingFieldMapping::LASTNAME),
        ]);
        $countryCode = $this->optionalString($originalValues['country'] ?? null);

        $buyerName = $company ?? $personName;

        if ($buyerName === null) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_44);
        }

        if ($countryCode === null) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_55);
        }

        return [
            'name' => $buyerName ?? '',
            'street' => $this->requireString(
                $this->mappedValue($personalData, $fieldMapping, EInvoicingFieldMapping::STREET),
                EInvoicingErrorCode::MISSING_BT_50,
                $violations
            ),
            'addressLine2' => $this->mappedValue($personalData, $fieldMapping, EInvoicingFieldMapping::ADDRESS_LINE_2),
            'postalCode' => $this->requireString(
                $this->mappedValue($personalData, $fieldMapping, EInvoicingFieldMapping::POSTAL),
                EInvoicingErrorCode::MISSING_BT_53,
                $violations
            ),
            'city' => $this->requireString(
                $this->mappedValue($personalData, $fieldMapping, EInvoicingFieldMapping::CITY),
                EInvoicingErrorCode::MISSING_BT_52,
                $violations
            ),
            'countryCode' => strtoupper((string) $countryCode),
            'vatId' => $this->optionalString($personalData['VATID'] ?? null),
            'taxNumber' => null,
            'electronicAddress' => null,
            'electronicAddressScheme' => null,
            'iban' => null,
            'bic' => null,
            'email' => $this->mappedValue($personalData, $fieldMapping, EInvoicingFieldMapping::EMAIL),
            'identifier' => $this->resolveBuyerIdentifier($orderData, $personalData, $fieldMapping),
            'contactName' => $company !== null ? $personName : null,
            'contactPhone' => $this->mappedValue($personalData, $fieldMapping, EInvoicingFieldMapping::PHONE),
        ];
    }

    /**
     * BT-46: Mapping-Eintrag `customerNumber`, ohne Eintrag die Kundennummer
     * der Bestellung. Gastbestellungen tragen `customerNr` = 0 und haben
     * keine Kundennummer (`spec/product/10-order-management.md`, Abschnitt 1.2).
     *
     * @param array<string, mixed> $orderData
     * @param array<string, mixed> $personalData
     */
    private function resolveBuyerIdentifier(array $orderData, array $personalData, EInvoicingFieldMapping $fieldMapping): ?string
    {
        if (!$fieldMapping->usesOrderCustomerNumber()) {
            return $this->mappedValue($personalData, $fieldMapping, EInvoicingFieldMapping::CUSTOMER_NUMBER);
        }

        $customerNumber = $this->optionalString($orderData['customerNr'] ?? null);

        return $customerNumber === '0' ? null : $customerNumber;
    }

    /**
     * @param array<string, mixed>          $orderData
     * @param array<string, mixed>          $personalData
     * @param list<EInvoicingFailureReason> $violations
     *
     * @return array<string, mixed>
     */
    private function buildShipTo(
        array $orderData,
        array $personalData,
        EInvoicingFieldMapping $fieldMapping,
        string $taxCountry,
        array &$violations,
    ): array {
        $originalValues = $this->arrayValue($this->arrayValue($orderData, 'customerData'), 'personalData_originalOptionValues');
        $useAlternativeAddress = $this->isTruthy(
            $originalValues['useDeviantShippingAddress'] ?? $personalData['useDeviantShippingAddress'] ?? null
        );

        $shipToCountry = null;

        if ($useAlternativeAddress) {
            $shipToCountry = $this->optionalString($originalValues['country_alternative'] ?? $personalData['country_alternative'] ?? null);
        }

        if ($shipToCountry === null) {
            $shipToCountry = $this->optionalString($originalValues['country'] ?? null);
        }

        if ($shipToCountry !== null) {
            $shipToCountry = strtoupper($shipToCountry);
        }

        if ($shipToCountry === null || !preg_match('/^[A-Z]{2}$/', $shipToCountry)) {
            if ($taxCountry !== '') {
                $shipToCountry = $taxCountry;
            } else {
                $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_80);
                $shipToCountry = '';
            }
        }

        $addressLine2Key = $useAlternativeAddress
            ? EInvoicingFieldMapping::ADDRESS_LINE_2_ALTERNATIVE
            : EInvoicingFieldMapping::ADDRESS_LINE_2;

        return [
            'name' => $this->resolveShipToName($personalData, $fieldMapping, $useAlternativeAddress),
            'street' => $this->resolveShipToValue(
                $personalData,
                $fieldMapping,
                EInvoicingFieldMapping::STREET,
                EInvoicingFieldMapping::STREET_ALTERNATIVE,
                $useAlternativeAddress
            ),
            'addressLine2' => $this->mappedValue($personalData, $fieldMapping, $addressLine2Key),
            'postalCode' => $this->resolveShipToValue(
                $personalData,
                $fieldMapping,
                EInvoicingFieldMapping::POSTAL,
                EInvoicingFieldMapping::POSTAL_ALTERNATIVE,
                $useAlternativeAddress
            ),
            'city' => $this->resolveShipToValue(
                $personalData,
                $fieldMapping,
                EInvoicingFieldMapping::CITY,
                EInvoicingFieldMapping::CITY_ALTERNATIVE,
                $useAlternativeAddress
            ),
            'countryCode' => $shipToCountry,
        ];
    }

    /**
     * Zahlungskonditionen (BT-9, BT-20) nur aus der Zahlungsmethode
     * (Spec 27, Abschnitt 6.2). Die IBAN des Verkäufers (BT-84) ist nur bei
     * den Überweisungs-Codes Pflicht (Abschnitt 3.3).
     *
     * @param array<string, mixed>          $shopSettings
     * @param array<string, mixed>          $paymentMethod
     * @param list<EInvoicingFailureReason> $violations
     *
     * @return array<string, mixed>
     */
    private function buildPayment(
        array $orderData,
        array $shopSettings,
        array $paymentMethod,
        DateTimeImmutable $invoiceDate,
        array &$violations,
    ): array {
        $meansCode = EInvoicingCodeLists::normalizeCode(
            $orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] ?? null
        );

        if ($meansCode === null) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::SNAPSHOT_MISSING_BT_81);
            $meansCode = EInvoicingCodeLists::normalizeCode(
                $paymentMethod[EInvoicingSnapshotFields::PAYMENT_METHOD_MEANS_CODE_FIELD] ?? null
            );
        }

        if ($meansCode === null) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_81);
            $meansCode = EInvoicingCodeLists::DEFAULT_PAYMENT_MEANS_CODE;
        } elseif (!EInvoicingCodeLists::hasPaymentMeansCode($meansCode)) {
            $violations[] = new EInvoicingFailureReason(
                EInvoicingErrorCode::INVALID_BT_81,
                ['paymentMeansCode' => $meansCode]
            );
            $meansCode = EInvoicingCodeLists::DEFAULT_PAYMENT_MEANS_CODE;
        }

        $language = $this->resolveLanguage($orderData);
        $termsNote = PaymentTermsResolver::resolveTermsNote($paymentMethod, $language);
        $dueDate = PaymentTermsResolver::resolveDueDate(
            $invoiceDate,
            PaymentTermsResolver::resolveTermsDays($paymentMethod)
        );

        $iban = $this->optionalString($shopSettings['ls_shop_einvoicingSellerIban'] ?? null);
        $bic = $this->optionalString($shopSettings['ls_shop_einvoicingSellerBic'] ?? null);
        $mandateReference = $this->optionalString(
            $orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] ?? null
        );
        $creditorId = $this->optionalString(
            $shopSettings[EInvoicingSnapshotFields::SHOP_SETTINGS_CREDITOR_ID_FIELD] ?? null
        );
        $debtorIban = $this->optionalString(
            $orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] ?? null
        );

        if (EInvoicingCodeLists::usesSellerBankAccount($meansCode) && $iban === null) {
            $violations[] = new EInvoicingFailureReason(
                EInvoicingErrorCode::MISSING_BT_84,
                ['paymentMeansCode' => $meansCode]
            );
        }

        if ($meansCode === EInvoicingCodeLists::SEPA_DIRECT_DEBIT_CODE) {
            if ($mandateReference === null) {
                $violations[] = new EInvoicingFailureReason(
                    EInvoicingErrorCode::MISSING_BT_89,
                    ['paymentMeansCode' => $meansCode]
                );
            }

            if ($creditorId === null) {
                $violations[] = new EInvoicingFailureReason(
                    EInvoicingErrorCode::MISSING_BT_90,
                    ['paymentMeansCode' => $meansCode]
                );
            }

            if ($debtorIban === null) {
                $violations[] = new EInvoicingFailureReason(
                    EInvoicingErrorCode::MISSING_BT_91,
                    ['paymentMeansCode' => $meansCode]
                );
            }
        }

        if (in_array($meansCode, ['48', '54', '55'], true)) {
            $violations[] = new EInvoicingFailureReason(
                EInvoicingErrorCode::UNSUPPORTED_BT_81,
                ['paymentMeansCode' => $meansCode]
            );
        }

        return [
            'meansCode' => $meansCode,
            'dueDate' => $dueDate,
            'termsNote' => $termsNote,
            'iban' => $iban,
            'bic' => $bic,
            'mandateReference' => $mandateReference,
            'creditorId' => $creditorId,
            'debtorIban' => $debtorIban,
        ];
    }

    /**
     * Nettomodus: Preis und Positionsbetrag der Bestellung (Spec 27,
     * Abschnitt 9.1). Bruttomodus: BT-131 ist der Positionsbetrag geteilt
     * durch (1 + Satz/100) auf zwei, BT-146 ist BT-131 geteilt durch die
     * Menge auf vier Nachkommastellen (Abschnitt 9.2).
     *
     * @param array<string, mixed>                       $orderData
     * @param array<string, array<string, string>>       $taxClassIdsByTaxGroup Steuerklassen je Gruppe (Kategorie, Satz)
     * @param list<string>                               $usedTaxCategoryCodes  Steuerkategorien aus dem Snapshot
     * @param list<EInvoicingFailureReason>              $violations
     *
     * @return list<array<string, mixed>>
     */
    private function buildLineItems(
        array $orderData,
        bool $isGrossMode,
        array &$taxClassIdsByTaxGroup,
        array &$usedTaxCategoryCodes,
        array &$violations,
    ): array {
        $lineItems = [];
        $items = is_array($orderData['items'] ?? null) ? $orderData['items'] : [];

        foreach ($items as $lineId => $item) {
            if (!is_array($item)) {
                continue;
            }

            $unitCode = $this->resolveUnitCode($item);
            $this->validateUnitCode($unitCode, $item, (string) $lineId, $violations);

            $taxRate = $this->floatValue($item['taxPercentage'] ?? null);

            $lineIdParameter = ['lineId' => (string) $lineId];

            if ($taxRate === null) {
                $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_152, $lineIdParameter);
                continue;
            }

            $taxCategoryCode = $this->resolveLineItemTaxCategoryCode($item, (string) $lineId, $taxRate, $usedTaxCategoryCodes, $violations);

            $quantity = $this->floatValue($item['quantity'] ?? null);

            if ($quantity === null) {
                $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_129, $lineIdParameter);
                continue;
            }

            if ($quantity <= 0) {
                $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::INVALID_BT_129, $lineIdParameter);
                continue;
            }

            $itemName = $this->resolveItemName($item);

            if ($itemName === null) {
                $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_153, $lineIdParameter);
                continue;
            }

            $unitPrice = $this->floatValue($item['price'] ?? null);

            if ($unitPrice === null) {
                $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_146, $lineIdParameter);
                continue;
            }

            $lineAmount = $this->floatValue($item['priceCumulative'] ?? null) ?? (float) ls_mul($unitPrice, $quantity);
            $lineNetAmount = $isGrossMode ? $this->money($this->netFromGross($lineAmount, $taxRate)) : $this->money($lineAmount);
            $unitNetAmount = $isGrossMode ? $this->money4((float) ls_div($lineNetAmount, $quantity)) : $this->money4($unitPrice);

            $this->assignTaxClassToTaxGroup(
                $taxClassIdsByTaxGroup,
                $taxCategoryCode,
                $taxRate,
                (string) ($item['taxClass'] ?? '')
            );

            $lineItems[] = [
                'lineId' => (string) $lineId,
                'name' => $itemName,
                'sellerAssignedId' => $this->optionalString($item['artNr'] ?? null),
                'quantity' => $quantity,
                'unitCode' => (string) $unitCode,
                'unitNetAmount' => $unitNetAmount,
                'lineNetAmount' => $lineNetAmount,
                'taxCategoryCode' => $taxCategoryCode,
                'taxRate' => $taxRate,
                'note' => null,
            ];
        }

        return $lineItems;
    }

    /**
     * Quelle der Zuschläge sind die Beträge der Bestellung in deren Preisart,
     * nicht die Gebühr der Methode (Impl 0027).
     *
     * @param array<string, mixed>                 $orderData
     * @param array<string, array<string, string>> $taxClassIdsByTaxGroup
     * @param list<string>                         $usedTaxCategoryCodes
     * @param list<EInvoicingFailureReason>        $violations
     *
     * @return list<array<string, mixed>>
     */
    private function buildDocumentCharges(
        array $orderData,
        bool $isGrossMode,
        array &$taxClassIdsByTaxGroup,
        array &$usedTaxCategoryCodes,
        array &$violations,
    ): array {
        $charges = [];

        $paymentCharge = $this->buildDocumentCharge(
            'Zahlungsgebühr',
            $orderData['paymentMethod_amount'] ?? null,
            $orderData['paymentMethod_amountTaxedWith'] ?? null,
            $this->optionalString($orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_TAX_CATEGORY_ORDER_KEY] ?? null),
            $isGrossMode,
            $taxClassIdsByTaxGroup,
            $usedTaxCategoryCodes,
            $violations
        );

        if ($paymentCharge !== null) {
            $charges[] = $paymentCharge;
        }

        $shippingCharge = $this->buildDocumentCharge(
            'Versandkosten',
            $orderData['shippingMethod_amount'] ?? null,
            $orderData['shippingMethod_amountTaxedWith'] ?? null,
            $this->optionalString($orderData[EInvoicingSnapshotFields::ORDER_SHIPPING_TAX_CATEGORY_ORDER_KEY] ?? null),
            $isGrossMode,
            $taxClassIdsByTaxGroup,
            $usedTaxCategoryCodes,
            $violations
        );

        if ($shippingCharge !== null) {
            $charges[] = $shippingCharge;
        }

        return $charges;
    }

    /**
     * BT-116 ist die Summe der Positionsnettobeträge und Zuschläge der Gruppe,
     * BT-117 die Summe der Steuer der Bestellung über die Steuerklassen der
     * Gruppe (Spec 27, Abschnitt 9.3). Fehlt der Eintrag einer Steuerklasse
     * in `tax`, trägt sie bei Satz 0 nichts bei (Impl 0031); bei Satz > 0 und
     * bei einer Steuerklasse in mehreren Gruppen entsteht kein Modell.
     *
     * @param array<string, mixed>                 $orderData
     * @param list<array<string, mixed>>           $lineItems
     * @param list<array<string, mixed>>           $documentCharges
     * @param array<string, array<string, string>> $taxClassIdsByTaxGroup
     * @param list<EInvoicingFailureReason>        $violations
     *
     * @return list<array<string, mixed>>
     */
    private function buildTaxSummaries(
        array $orderData,
        array $lineItems,
        array $documentCharges,
        array $taxClassIdsByTaxGroup,
        array &$violations,
    ): array {
        $groups = [];

        foreach ($lineItems as $lineItem) {
            $groupKey = $this->taxGroupKey((string) $lineItem['taxCategoryCode'], (float) $lineItem['taxRate']);

            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = $this->createEmptyTaxSummary(
                    (string) $lineItem['taxCategoryCode'],
                    (float) $lineItem['taxRate']
                );
            }

            $groups[$groupKey]['lineTotalBasisAmount'] = $this->money(
                $groups[$groupKey]['lineTotalBasisAmount'] + (float) $lineItem['lineNetAmount']
            );
        }

        foreach ($documentCharges as $documentCharge) {
            $groupKey = $this->taxGroupKey((string) $documentCharge['taxCategoryCode'], (float) $documentCharge['taxRate']);

            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = $this->createEmptyTaxSummary(
                    (string) $documentCharge['taxCategoryCode'],
                    (float) $documentCharge['taxRate']
                );
            }

            $amount = (float) $documentCharge['amount'];

            if ((bool) $documentCharge['isCharge']) {
                $groups[$groupKey]['allowanceChargeBasisAmount'] = $this->money(
                    $groups[$groupKey]['allowanceChargeBasisAmount'] + $amount
                );
            } else {
                $groups[$groupKey]['allowanceChargeBasisAmount'] = $this->money(
                    $groups[$groupKey]['allowanceChargeBasisAmount'] - $amount
                );
            }
        }

        $orderTaxByTaxClassId = $this->resolveOrderTaxByTaxClassId($orderData);
        $ambiguousTaxClassIds = $this->findAmbiguousTaxClassIds($taxClassIdsByTaxGroup);

        foreach ($ambiguousTaxClassIds as $ambiguousTaxClassId) {
            $violations[] = new EInvoicingFailureReason(
                EInvoicingErrorCode::ORDER_TAX_AMBIGUOUS,
                ['taxClassId' => $ambiguousTaxClassId]
            );
        }

        foreach ($groups as $groupKey => &$group) {
            $group['taxableAmount'] = $this->money($group['lineTotalBasisAmount'] + $group['allowanceChargeBasisAmount']);
            $groupTaxAmount = 0.0;

            foreach ($taxClassIdsByTaxGroup[$groupKey] ?? [] as $taxClassId) {
                if (in_array($taxClassId, $ambiguousTaxClassIds, true)) {
                    continue;
                }

                if (array_key_exists($taxClassId, $orderTaxByTaxClassId)) {
                    $groupTaxAmount = (float) ls_add($groupTaxAmount, $orderTaxByTaxClassId[$taxClassId]);
                    continue;
                }

                if ((float) $group['taxRate'] > 0.0) {
                    $violations[] = new EInvoicingFailureReason(
                        EInvoicingErrorCode::ORDER_TAX_MISSING,
                        ['taxClassId' => $taxClassId]
                    );
                }
            }

            $group['taxAmount'] = $this->money($groupTaxAmount);
        }
        unset($group);

        return array_values($groups);
    }

    /**
     * Steuerbeträge, die Merconis für die Bestellung je Steuerklasse
     * berechnet hat (`tax.<Steuerklassen-ID>.taxAmount`).
     *
     * @param array<string, mixed> $orderData
     *
     * @return array<string, float>
     */
    private function resolveOrderTaxByTaxClassId(array $orderData): array
    {
        $orderTax = is_array($orderData['tax'] ?? null) ? $orderData['tax'] : [];
        $orderTaxByTaxClassId = [];

        foreach ($orderTax as $taxClassId => $taxEntry) {
            $taxAmount = is_array($taxEntry) ? $this->floatValue($taxEntry['taxAmount'] ?? null) : null;

            if ($taxAmount !== null) {
                $orderTaxByTaxClassId[(string) $taxClassId] = $taxAmount;
            }
        }

        return $orderTaxByTaxClassId;
    }

    /**
     * @param array<string, array<string, string>> $taxClassIdsByTaxGroup
     *
     * @return list<string>
     */
    private function findAmbiguousTaxClassIds(array $taxClassIdsByTaxGroup): array
    {
        $taxGroupCountByTaxClassId = [];

        foreach ($taxClassIdsByTaxGroup as $taxClassIds) {
            foreach ($taxClassIds as $taxClassId) {
                $taxGroupCountByTaxClassId[$taxClassId] = ($taxGroupCountByTaxClassId[$taxClassId] ?? 0) + 1;
            }
        }

        return array_values(array_map(
            'strval',
            array_keys(array_filter(
                $taxGroupCountByTaxClassId,
                static fn (int $taxGroupCount): bool => $taxGroupCount > 1
            ))
        ));
    }

    /**
     * @param array<string, array<string, string>> $taxClassIdsByTaxGroup
     */
    private function assignTaxClassToTaxGroup(
        array &$taxClassIdsByTaxGroup,
        string $taxCategoryCode,
        float $taxRate,
        string $taxClassId,
    ): void {
        $taxClassIdsByTaxGroup[$this->taxGroupKey($taxCategoryCode, $taxRate)][$taxClassId] = $taxClassId;
    }

    private function netFromGross(float $grossAmount, float $taxRate): float
    {
        return (float) ls_div($grossAmount, ls_add(1, ls_div($taxRate, 100)));
    }

    /**
     * @param array<string, mixed> $orderData
     */
    private function resolveDeliveryDate(array $orderData, DateTimeImmutable $invoiceDate): DateTimeImmutable
    {
        $deliveryDateOverride = $this->resolveOrderDateValue($orderData['einvoicingDeliveryDate'] ?? null);

        if ($deliveryDateOverride instanceof DateTimeImmutable) {
            return $deliveryDateOverride;
        }

        return $invoiceDate;
    }

    private function resolveOrderDateValue(mixed $value): ?DateTimeImmutable
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            $timestamp = (int) $value;

            if ($timestamp <= 0) {
                return null;
            }

            return (new DateTimeImmutable())->setTimestamp($timestamp);
        }

        $dateValue = $this->optionalString($value);

        if ($dateValue === null) {
            return null;
        }

        foreach (['Y-m-d', 'Y-m-d H:i:s'] as $format) {
            $resolvedDate = DateTimeImmutable::createFromFormat('!' . $format, $dateValue);

            if ($resolvedDate instanceof DateTimeImmutable) {
                return $resolvedDate;
            }
        }

        return null;
    }

    /**
     * BT-112 = BT-109 + BT-110; BT-115 ist der Rechnungsbetrag der Bestellung;
     * BT-114 = BT-115 - BT-112 fließt nur in den Zahlbetrag (Spec 27,
     * Abschnitt 9.3). Ohne Rechnungsbetrag gilt BT-112 als Zahlbetrag.
     *
     * @param array<string, mixed>    $orderData
     * @param list<array<string, mixed>> $lineItems
     * @param list<array<string, mixed>> $documentCharges
     * @param list<array<string, mixed>> $taxSummaries
     *
     * @return array<string, float>
     */
    private function buildTotals(array $orderData, array $lineItems, array $documentCharges, array $taxSummaries): array
    {
        $lineTotalAmount = $this->money(array_sum(array_map(
            static fn (array $lineItem): float => (float) $lineItem['lineNetAmount'],
            $lineItems
        )));
        $chargeTotalAmount = $this->money(array_sum(array_map(
            static fn (array $charge): float => (bool) $charge['isCharge'] ? (float) $charge['amount'] : 0.0,
            $documentCharges
        )));
        $allowanceTotalAmount = $this->money(array_sum(array_map(
            static fn (array $charge): float => (bool) $charge['isCharge'] ? 0.0 : (float) $charge['amount'],
            $documentCharges
        )));
        $taxBasisTotalAmount = $this->money(array_sum(array_map(
            static fn (array $taxSummary): float => (float) $taxSummary['taxableAmount'],
            $taxSummaries
        )));
        $taxTotalAmount = $this->money(array_sum(array_map(
            static fn (array $taxSummary): float => (float) $taxSummary['taxAmount'],
            $taxSummaries
        )));

        $grandTotalAmount = $this->money($taxBasisTotalAmount + $taxTotalAmount);
        $invoicedAmount = $this->floatValue($orderData['invoicedAmount'] ?? null);
        $duePayableAmount = $invoicedAmount === null ? $grandTotalAmount : $this->money($invoicedAmount);

        return [
            'lineTotalAmount' => $lineTotalAmount,
            'chargeTotalAmount' => $chargeTotalAmount,
            'allowanceTotalAmount' => $allowanceTotalAmount,
            'taxBasisTotalAmount' => $taxBasisTotalAmount,
            'taxTotalAmount' => $taxTotalAmount,
            'grandTotalAmount' => $grandTotalAmount,
            'duePayableAmount' => $duePayableAmount,
            'roundingAmount' => $this->money($duePayableAmount - $grandTotalAmount),
        ];
    }

    /**
     * Ein Zuschlag entsteht nur bei einem Betrag > 0 in der Bestellung.
     *
     * @param array<string, array<string, string>> $taxClassIdsByTaxGroup
     * @param list<string>                         $usedTaxCategoryCodes
     * @param list<EInvoicingFailureReason>        $violations
     *
     * @return array<string, mixed>|null
     */
    private function buildDocumentCharge(
        string $reason,
        mixed $amountValue,
        mixed $taxedWithValue,
        ?string $taxCategorySnapshot,
        bool $isGrossMode,
        array &$taxClassIdsByTaxGroup,
        array &$usedTaxCategoryCodes,
        array &$violations,
    ): ?array {
        $amount = $this->floatValue($amountValue);

        if ($amount === null || $amount <= 0.0) {
            return null;
        }

        $taxedWith = is_array($taxedWithValue) ? $taxedWithValue : [];
        $taxEntry = $this->firstTaxedAmountEntry($taxedWith);

        $chargeReasonParameter = ['chargeReason' => $reason];

        if ($taxEntry === null) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_103, $chargeReasonParameter);
            return null;
        }

        $taxRate = $this->floatValue($taxEntry['taxRate'] ?? null);

        if ($taxRate === null) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_103, $chargeReasonParameter);
            return null;
        }

        $taxCategoryCode = strtoupper($taxCategorySnapshot ?? '');

        if ($taxCategoryCode === '') {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::SNAPSHOT_MISSING_BT_102, $chargeReasonParameter);
            return null;
        }

        $usedTaxCategoryCodes[] = $taxCategoryCode;

        $this->validateTaxCategory(
            $taxCategoryCode,
            $taxRate,
            EInvoicingErrorCode::INVALID_BT_102,
            EInvoicingErrorCode::UNSUPPORTED_BT_102,
            $chargeReasonParameter,
            $reason,
            $violations
        );

        $this->assignTaxClassToTaxGroup(
            $taxClassIdsByTaxGroup,
            $taxCategoryCode,
            $taxRate,
            (string) $taxEntry['_taxClassId']
        );

        return [
            'reason' => $reason,
            'amount' => $isGrossMode ? $this->money($this->netFromGross($amount, $taxRate)) : $this->money($amount),
            'taxCategoryCode' => $taxCategoryCode,
            'taxRate' => $taxRate,
            'isCharge' => true,
        ];
    }

    /**
     * @param array<string, mixed>          $item
     * @param list<string>                  $usedTaxCategoryCodes
     * @param list<EInvoicingFailureReason> $violations
     */
    private function resolveLineItemTaxCategoryCode(
        array $item,
        string $lineId,
        float $taxRate,
        array &$usedTaxCategoryCodes,
        array &$violations,
    ): string {
        $extendedInfo = is_array($item['extendedInfo'] ?? null) ? $item['extendedInfo'] : [];
        $taxCategoryCode = $this->optionalString($extendedInfo[EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE] ?? null);

        if ($taxCategoryCode === null) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::SNAPSHOT_MISSING_BT_151, ['lineId' => $lineId]);

            return 'S';
        }

        $taxCategoryCode = strtoupper($taxCategoryCode);
        $articleNumber = $this->optionalString($item['artNr'] ?? null) ?? $lineId;
        $usedTaxCategoryCodes[] = $taxCategoryCode;

        $this->validateTaxCategory(
            $taxCategoryCode,
            $taxRate,
            EInvoicingErrorCode::INVALID_BT_151,
            EInvoicingErrorCode::UNSUPPORTED_BT_151,
            ['articleNumber' => $articleNumber],
            $articleNumber,
            $violations
        );

        return $taxCategoryCode;
    }

    /**
     * Prüft die Steuerkategorie aus dem Snapshot (Spec 27, Abschnitte 3.3,
     * 7.2 und 13): Zugehörigkeit zur Codeliste vor Unterstützung vor der
     * Kombination mit dem Steuersatz; ein Wert erhält genau einen Fehlercode
     * (Impl 0024).
     *
     * @param array<string, string>         $positionParameter Artikelnummer bzw. Art des Zuschlags
     * @param list<EInvoicingFailureReason> $violations
     */
    private function validateTaxCategory(
        string $taxCategoryCode,
        float $taxRate,
        EInvoicingErrorCode $invalidCode,
        EInvoicingErrorCode $unsupportedCode,
        array $positionParameter,
        string $position,
        array &$violations,
    ): void {
        $categoryParameters = [...$positionParameter, 'taxCategory' => $taxCategoryCode];

        if (!EInvoicingCodeLists::hasVatCategoryCode($taxCategoryCode)) {
            $violations[] = new EInvoicingFailureReason($invalidCode, $categoryParameters);

            return;
        }

        if (!EInvoicingCodeLists::isSupportedVatCategoryCode($taxCategoryCode)) {
            $violations[] = new EInvoicingFailureReason($unsupportedCode, $categoryParameters);

            return;
        }

        $requiresZeroRate = in_array($taxCategoryCode, EInvoicingCodeLists::ZERO_RATE_VAT_CATEGORY_CODES, true);

        if ($requiresZeroRate === ($taxRate > 0.0)) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::TAX_CATEGORY_RATE_MISMATCH, [
                'position' => $position,
                'taxCategory' => $taxCategoryCode,
                'taxRate' => number_format($taxRate, 2, '.', ''),
            ]);
        }
    }

    /**
     * @param array<string, mixed> $item
     */
    private function resolveItemName(array $item): ?string
    {
        $extendedInfo = is_array($item['extendedInfo'] ?? null) ? $item['extendedInfo'] : [];

        return $this->optionalString($extendedInfo['_productTitle_customerLanguage'] ?? null)
            ?? $this->optionalString($extendedInfo['_productTitle'] ?? null)
            ?? $this->optionalString($item['productTitle'] ?? null)
            ?? $this->optionalString($item['artNr'] ?? null);
    }

    /**
     * Effektiver Mengeneinheitencode aus dem Positions-Snapshot, ohne
     * Ersatzwert (Spec 27, Abschnitte 6.6 und 8.1).
     *
     * @param array<string, mixed> $item
     */
    private function resolveUnitCode(array $item): ?string
    {
        $extendedInfo = is_array($item['extendedInfo'] ?? null) ? $item['extendedInfo'] : [];

        return EInvoicingCodeLists::normalizeCode($extendedInfo[EInvoicingSnapshotFields::ITEM_UNIT_CODE] ?? null);
    }

    /**
     * Leerer oder fehlender Code (auch bei Altbestellungen) und Code außerhalb
     * der Codeliste ergeben je Position einen Fehlergrund (Spec 27,
     * Abschnitte 3.3 und 6.6).
     *
     * @param array<string, mixed>          $item
     * @param list<EInvoicingFailureReason> $violations
     */
    private function validateUnitCode(?string $unitCode, array $item, string $lineId, array &$violations): void
    {
        $positionParameters = [
            'artNr' => $this->optionalString($item['artNr'] ?? null) ?? $lineId,
            'itemPosition' => $lineId,
        ];

        if ($unitCode === null) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_130, $positionParameters);

            return;
        }

        if (!EInvoicingCodeLists::hasUnitCode($unitCode)) {
            $violations[] = new EInvoicingFailureReason(
                EInvoicingErrorCode::INVALID_BT_130,
                [...$positionParameters, 'unitCode' => $unitCode]
            );
        }
    }

    /**
     * Bruttomodus genau dann, wenn der Ausgabepreistyp der Bestellung brutto
     * ist und keine USt-IdNr.-Befreiung vorliegt (Spec 27, Abschnitt 9).
     * Preiseingabetyp und aktuelle Shop-Konfiguration fließen nicht ein.
     *
     * @param array<string, mixed> $orderData
     */
    private function isGrossMode(array $orderData, string $vatExemptionStatus): bool
    {
        $userOutputPriceType = strtolower($this->optionalString($orderData['userOutputPriceType'] ?? null) ?? '');

        if ($userOutputPriceType !== 'gross') {
            return false;
        }

        return !in_array($vatExemptionStatus, [
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_EXEMPT_EU,
            EInvoicingTaxResolver::VAT_EXEMPTION_STATUS_EXEMPT_NON_EU,
        ], true);
    }

    /**
     * @param array<string, mixed>          $values
     * @param list<EInvoicingFailureReason> $violations
     */
    private function requireValue(array $values, string $key, EInvoicingErrorCode $missingValueCode, array &$violations): string
    {
        return $this->requireString($values[$key] ?? null, $missingValueCode, $violations);
    }

    /**
     * @param list<EInvoicingFailureReason> $violations
     */
    private function requireString(mixed $value, EInvoicingErrorCode $missingValueCode, array &$violations): string
    {
        $value = $this->optionalString($value);

        if ($value === null) {
            $violations[] = new EInvoicingFailureReason($missingValueCode);
            return '';
        }

        return $value;
    }

    private function optionalString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function floatValue(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return (float) str_replace(',', '.', $value);
    }

    /**
     * @param array<string, mixed> $orderData
     */
    private function resolveLanguage(array $orderData): string
    {
        return $this->optionalString($orderData['customerLanguage'] ?? null) ?? 'en';
    }

    /**
     * Name der Lieferanschrift (BT-70, Spec 27, Abschnitt 6.7): Bei
     * abweichender Lieferadresse als Ganzes aus der Lieferadresse, sobald dort
     * Firma, Vorname oder Nachname gefüllt ist; einzelne leere Namensfelder
     * werden nicht aus der Rechnungsadresse ergänzt. Erst wenn alle drei leer
     * sind, gilt der Name der Rechnungsadresse.
     *
     * @param array<string, mixed> $personalData
     */
    private function resolveShipToName(array $personalData, EInvoicingFieldMapping $fieldMapping, bool $useAlternativeAddress): ?string
    {
        if ($useAlternativeAddress) {
            $alternativeName = $this->resolvePartyName(
                $personalData,
                $fieldMapping,
                EInvoicingFieldMapping::COMPANY_ALTERNATIVE,
                EInvoicingFieldMapping::FIRSTNAME_ALTERNATIVE,
                EInvoicingFieldMapping::LASTNAME_ALTERNATIVE
            );

            if ($alternativeName !== null) {
                return $alternativeName;
            }
        }

        return $this->resolvePartyName(
            $personalData,
            $fieldMapping,
            EInvoicingFieldMapping::COMPANY,
            EInvoicingFieldMapping::FIRSTNAME,
            EInvoicingFieldMapping::LASTNAME
        );
    }

    /**
     * Firma, sonst Vor- und Nachname einer Adresse.
     *
     * @param array<string, mixed> $personalData
     */
    private function resolvePartyName(
        array $personalData,
        EInvoicingFieldMapping $fieldMapping,
        string $companyKey,
        string $firstnameKey,
        string $lastnameKey,
    ): ?string {
        return $this->mappedValue($personalData, $fieldMapping, $companyKey)
            ?? $this->joinValues([
                $this->mappedValue($personalData, $fieldMapping, $firstnameKey),
                $this->mappedValue($personalData, $fieldMapping, $lastnameKey),
            ]);
    }

    /**
     * @param array<string, mixed> $personalData
     */
    private function resolveShipToValue(
        array $personalData,
        EInvoicingFieldMapping $fieldMapping,
        string $billingKey,
        string $alternativeKey,
        bool $useAlternativeAddress,
    ): ?string {
        if ($useAlternativeAddress) {
            $alternativeValue = $this->mappedValue($personalData, $fieldMapping, $alternativeKey);

            if ($alternativeValue !== null) {
                return $alternativeValue;
            }
        }

        return $this->mappedValue($personalData, $fieldMapping, $billingKey);
    }

    /**
     * Wert eines Mapping-Schlüssels: Die Formularfelder werden in der
     * angegebenen Reihenfolge mit Leerzeichen verbunden, leere und in der
     * Bestellung fehlende Felder übersprungen.
     *
     * @param array<string, mixed> $personalData
     */
    private function mappedValue(array $personalData, EInvoicingFieldMapping $fieldMapping, string $key): ?string
    {
        $formFields = $fieldMapping->formFields($key);

        if ($formFields === null) {
            return null;
        }

        return $this->joinValues(array_map(
            fn (string $formField): ?string => $this->optionalString($personalData[$formField] ?? null),
            $formFields
        ));
    }

    /**
     * @param list<?string> $values
     */
    private function joinValues(array $values): ?string
    {
        $values = array_filter($values, static fn (?string $value): bool => $value !== null);

        return $values === [] ? null : implode(' ', $values);
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function arrayValue(array $values, string $key): array
    {
        return is_array($values[$key] ?? null) ? $values[$key] : [];
    }

    private function isTruthy(mixed $value): bool
    {
        $value = $this->optionalString($value);

        return $value !== null && !in_array(strtolower($value), ['0', 'false', 'off', 'no'], true);
    }

    private function money(float $amount): float
    {
        return round($amount, 2);
    }

    private function money4(float $amount): float
    {
        return round($amount, 4);
    }

    /**
     * @param string $taxCategoryCode
     *
     * @return array<string, mixed>
     */
    private function createEmptyTaxSummary(string $taxCategoryCode, float $taxRate): array
    {
        return [
            'taxCategoryCode' => $taxCategoryCode,
            'taxTypeCode' => self::TAX_TYPE_CODE,
            'taxRate' => $taxRate,
            'taxableAmount' => 0.0,
            'taxAmount' => 0.0,
            'lineTotalBasisAmount' => 0.0,
            'allowanceChargeBasisAmount' => 0.0,
            'exemptionReason' => $this->defaultExemptionReason($taxCategoryCode),
            'exemptionReasonCode' => null,
        ];
    }

    private function defaultExemptionReason(string $taxCategoryCode): ?string
    {
        return match (strtoupper($taxCategoryCode)) {
            'K' => 'Intra-community supply',
            'G' => 'Export outside the EU',
            'AE' => 'Reverse charge',
            default => null,
        };
    }

    private function taxGroupKey(string $taxCategoryCode, float $taxRate): string
    {
        return $taxCategoryCode . '|' . number_format($taxRate, 4, '.', '');
    }

    /**
     * @param array<int|string, mixed> $taxedWith
     *
     * @return array<string, mixed>|null
     */
    private function firstTaxedAmountEntry(array $taxedWith): ?array
    {
        foreach ($taxedWith as $taxClassId => $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $entry['_taxClassId'] = (string) $taxClassId;

            return $entry;
        }

        return null;
    }
}
