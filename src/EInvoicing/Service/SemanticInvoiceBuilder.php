<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\StringUtil;
use Contao\System;
use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Model\EInvoicingFieldMapping;
use LeadingSystems\MerconisBundle\EInvoicing\Model\PaymentAndHeaderData;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingCodeLists;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingOrderReconciliation;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingTaxResolver;

use function LeadingSystems\Helpers\ls_add;
use function LeadingSystems\Helpers\ls_div;
use function LeadingSystems\Helpers\ls_mul;

/**
 * Die Artikelkennung einer Position belegt der Builder mit der Artikelnummer
 * der Bestellung (`artNr`) vor und übergibt sie danach jedem Callback des
 * Merconis-Hooks `einvoicingItemIdentification` (`ITEM_IDENTIFICATION_HOOK`).
 * Signatur: `(array $identification, array $orderItem, array $order): array`
 * mit `$identification = ['sellerAssignedId' => ?string, 'attributes' => list<array{name: string, value: string}>]`;
 * das Ergebnis eines Callbacks geht an den nächsten. Ohne Callback bleibt
 * BT-155 die Artikelnummer der Bestellung, Merkmale entstehen keine.
 */
final class SemanticInvoiceBuilder
{
    public const ITEM_IDENTIFICATION_HOOK = 'einvoicingItemIdentification';

    private const DEFAULT_GUIDELINE_ID = 'urn:cen.eu:en16931:2017';
    private const DEFAULT_INVOICE_TYPE_CODE = '380';
    private const DEFAULT_BILLED_QUANTITY_UNIT_CODE = EInvoicingCodeLists::DEFAULT_UNIT_CODE;
    private const TAX_TYPE_CODE = 'VAT';

    /**
     * @param ContaoFramework|null $framework Löst die Callbacks des Hooks `ITEM_IDENTIFICATION_HOOK` auf; ohne Angabe `System::importStatic()`
     */
    public function __construct(
        private readonly PaymentAndHeaderDataResolver $paymentAndHeaderDataResolver,
        private readonly ?ContaoFramework $framework = null,
    ) {
    }

    /**
     * Zahlungskonditionen, Kundennummer (BT-46), Lieferdatum (BT-72),
     * Verkäuferkonten, Lieferantennummer (BT-29), Verwendungszweck (BT-83) und
     * Status "bezahlt" übernimmt das Modell aus `PaymentAndHeaderDataResolver`,
     * in der Sprache der Rechnung (Kundensprache).
     *
     * @param array<string, mixed>                   $orderData
     * @param array<string, mixed>                   $shopSettings
     * @param array<string, mixed>                   $paymentMethod
     * @param array<string, mixed>                   $shippingMethod
     * @param array<int|string, array<string, mixed>> $taxRateDataById
     * @param EInvoicingFieldMapping|null            $fieldMapping Wirksames Feldmapping der Käuferdaten; ohne Angabe das Standardmapping
     *
     * @throws InvoiceValidationException
     * @throws \UnexpectedValueException Ein Callback des Hooks `ITEM_IDENTIFICATION_HOOK` liefert kein Array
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
        $paymentAndHeaderData = $this->paymentAndHeaderDataResolver->resolveWithRecords(
            $orderData,
            $invoiceDate,
            $this->resolveLanguage($orderData),
            $paymentMethod,
            $fieldMapping,
            $shopSettings,
            $invoiceNumber
        );

        $currencyCode = strtoupper($this->requireValue($shopSettings, 'ls_shop_currencyCode', EInvoicingErrorCode::MISSING_BT_5, $violations));

        $seller = $this->buildSeller($shopSettings, $paymentAndHeaderData, $violations);
        $buyer = $this->buildBuyer($orderData, $personalData, $fieldMapping, $paymentAndHeaderData, $violations);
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
        $payment = $this->buildPayment($orderData, $shopSettings, $paymentMethod, $paymentAndHeaderData, $violations);
        $deliveryDate = $paymentAndHeaderData->deliveryDate;

        $isGrossMode = $this->isGrossMode($orderData, $vatExemptionStatus);
        $taxClassIdsByTaxGroup = [];
        $lineItems = $this->buildLineItems($orderData, $isGrossMode, $taxClassIdsByTaxGroup, $violations);
        $documentCharges = $this->buildDocumentCharges($orderData, $isGrossMode, $taxClassIdsByTaxGroup, $violations);
        $taxSummaries = $this->buildTaxSummaries($orderData, $lineItems, $documentCharges, $taxClassIdsByTaxGroup, $violations);
        $totals = $this->buildTotals($orderData, $lineItems, $documentCharges, $taxSummaries, $paymentAndHeaderData->paid);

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
    private function buildSeller(array $shopSettings, PaymentAndHeaderData $paymentAndHeaderData, array &$violations): array
    {
        $vatId = $this->optionalString($shopSettings['ls_shop_ownVATID'] ?? null);
        $taxNumber = $this->optionalString($this->decodedShopSetting($shopSettings, 'ls_shop_einvoicingSellerTaxNumber'));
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
            'name' => $this->requireDecodedShopSetting($shopSettings, 'ls_shop_einvoicingSellerName', EInvoicingErrorCode::MISSING_BT_27, $violations),
            'street' => $this->requireDecodedShopSetting($shopSettings, 'ls_shop_einvoicingSellerStreet', EInvoicingErrorCode::MISSING_BT_35, $violations),
            'postalCode' => $this->requireDecodedShopSetting($shopSettings, 'ls_shop_einvoicingSellerPostalCode', EInvoicingErrorCode::MISSING_BT_38, $violations),
            'city' => $this->requireDecodedShopSetting($shopSettings, 'ls_shop_einvoicingSellerCity', EInvoicingErrorCode::MISSING_BT_37, $violations),
            'countryCode' => strtoupper($this->requireValue($shopSettings, 'ls_shop_country', EInvoicingErrorCode::MISSING_BT_40, $violations)),
            'vatId' => $vatId,
            'taxNumber' => $taxNumber,
            'electronicAddress' => $this->requireDecodedShopSetting(
                $shopSettings,
                'ls_shop_einvoicingSellerElectronicAddress',
                EInvoicingErrorCode::MISSING_BT_34,
                $violations
            ),
            'electronicAddressScheme' => $electronicAddressScheme ?? '',
            'identifier' => $paymentAndHeaderData->sellerIdentifier,
            'email' => $this->optionalString($this->decodedShopSetting($shopSettings, 'ls_shop_ownEmailAddress')),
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
        PaymentAndHeaderData $paymentAndHeaderData,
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
            'identifier' => $paymentAndHeaderData->customerNumber,
            'contactName' => $company !== null ? $personName : null,
            'contactPhone' => $this->mappedValue($personalData, $fieldMapping, EInvoicingFieldMapping::PHONE),
        ];
    }

    /**
     * Bei abweichender Lieferadresse stammen Name, Straße, Adresszusatz, PLZ
     * und Ort nur aus den Feldern der Lieferadresse, ohne Rückfall auf die
     * Rechnungsadresse (Spec 27, Abschnitte 6.7 und 6.10); ein leeres Feld
     * bleibt `null`. Nur das Land (BT-80) fällt auf Rechnungs- und Steuerland
     * zurück (Abschnitt 7.1).
     *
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

        return [
            'name' => $this->resolveShipToName($personalData, $fieldMapping, $useAlternativeAddress),
            'street' => $this->resolveShipToValue(
                $personalData,
                $fieldMapping,
                EInvoicingFieldMapping::STREET,
                EInvoicingFieldMapping::STREET_ALTERNATIVE,
                $useAlternativeAddress
            ),
            'addressLine2' => $this->resolveShipToValue(
                $personalData,
                $fieldMapping,
                EInvoicingFieldMapping::ADDRESS_LINE_2,
                EInvoicingFieldMapping::ADDRESS_LINE_2_ALTERNATIVE,
                $useAlternativeAddress
            ),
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
        PaymentAndHeaderData $paymentAndHeaderData,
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

        /*
         * Die Mandatsreferenz stammt aus einem Textfeld des Mitglieds ohne
         * `decodeEntities`; Snapshot und Rückgriff auf das Mitglied liefern sie
         * in der Speicherform von Contao (z. B. `&#40;`, `&#39;`).
         */
        $mandateReference = $this->optionalString(
            $this->decodedStoredText($orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] ?? null)
        );
        $creditorId = $this->optionalString(
            $this->decodedShopSetting($shopSettings, EInvoicingSnapshotFields::SHOP_SETTINGS_CREDITOR_ID_FIELD)
        );
        $debtorIban = $this->optionalString(
            $orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] ?? null
        );

        if ($paymentAndHeaderData->sellerAccountRequired && $paymentAndHeaderData->sellerAccounts === []) {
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
            'termsDays' => $paymentAndHeaderData->paymentTerms->termsDays,
            'dueDate' => $paymentAndHeaderData->paymentTerms->dueDate,
            'termsNote' => $paymentAndHeaderData->paymentTerms->termsNote,
            'sellerAccounts' => $paymentAndHeaderData->sellerAccounts,
            'remittanceInformation' => (string) $paymentAndHeaderData->remittanceInformation,
            'paid' => $paymentAndHeaderData->paid,
            'mandateReference' => $mandateReference,
            'creditorId' => $creditorId,
            'debtorIban' => $debtorIban,
        ];
    }

    /**
     * Nettomodus: Preis und Positionsbetrag der Bestellung (Spec 27,
     * Abschnitt 9.1). Bruttomodus: beide durch (1 + Satz/100) geteilt,
     * BT-146 auf vier, BT-131 auf zwei Nachkommastellen (Abschnitt 9.2).
     *
     * @param array<string, mixed>                       $orderData
     * @param array<string, array<string, string>>       $taxClassIdsByTaxGroup Steuerklassen je Gruppe (Kategorie, Satz)
     * @param list<EInvoicingFailureReason>              $violations
     *
     * @return list<array<string, mixed>>
     */
    private function buildLineItems(
        array $orderData,
        bool $isGrossMode,
        array &$taxClassIdsByTaxGroup,
        array &$violations,
    ): array {
        $lineItems = [];
        $items = is_array($orderData['items'] ?? null) ? $orderData['items'] : [];

        foreach ($items as $lineId => $item) {
            if (!is_array($item)) {
                continue;
            }

            $taxRate = $this->floatValue($item['taxPercentage'] ?? null);

            $lineIdParameter = ['lineId' => (string) $lineId];

            if ($taxRate === null) {
                $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_152, $lineIdParameter);
                continue;
            }

            $taxCategoryCode = $this->resolveLineItemTaxCategoryCode($item, (string) $lineId, $violations);

            $quantity = $this->floatValue($item['quantity'] ?? null);

            if ($quantity === null) {
                $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_129, $lineIdParameter);
                continue;
            }

            if ($quantity <= 0) {
                $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::INVALID_BT_129, $lineIdParameter);
                continue;
            }

            $articleNumber = $this->optionalString($this->decodedStoredText($item['artNr'] ?? null));
            $itemName = $this->resolveItemName($item, $articleNumber);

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
            $unitNetAmount = $isGrossMode ? $this->money4($this->netFromGross($unitPrice, $taxRate)) : $this->money4($unitPrice);

            $this->assignTaxClassToTaxGroup(
                $taxClassIdsByTaxGroup,
                $taxCategoryCode,
                $taxRate,
                (string) ($item['taxClass'] ?? '')
            );

            $itemIdentification = $this->resolveItemIdentification($item, $orderData, $articleNumber);

            $lineItems[] = [
                'lineId' => (string) $lineId,
                'name' => $itemName,
                'sellerAssignedId' => $itemIdentification['sellerAssignedId'],
                'attributes' => $itemIdentification['attributes'],
                'quantity' => $quantity,
                'unitCode' => $this->resolveUnitCode($item),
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
     * @param list<EInvoicingFailureReason>        $violations
     *
     * @return list<array<string, mixed>>
     */
    private function buildDocumentCharges(
        array $orderData,
        bool $isGrossMode,
        array &$taxClassIdsByTaxGroup,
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
     * BT-112 = BT-109 + BT-110; BT-113 nur bei "bezahlt", dann der
     * Rechnungsbetrag der Bestellung; BT-115 = Rechnungsbetrag - BT-113;
     * BT-114 = Rechnungsbetrag - BT-112 fließt nur in den Zahlbetrag (Spec 27,
     * Abschnitte 6.12 und 9.3). Ohne Rechnungsbetrag gilt BT-112 als
     * Rechnungsbetrag.
     *
     * @param array<string, mixed>    $orderData
     * @param list<array<string, mixed>> $lineItems
     * @param list<array<string, mixed>> $documentCharges
     * @param list<array<string, mixed>> $taxSummaries
     *
     * @return array<string, float|null>
     */
    private function buildTotals(array $orderData, array $lineItems, array $documentCharges, array $taxSummaries, bool $isPaid): array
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
        $orderInvoicedAmount = $this->floatValue($orderData['invoicedAmount'] ?? null);
        $invoicedAmount = $orderInvoicedAmount === null ? $grandTotalAmount : $this->money($orderInvoicedAmount);
        $prepaidAmount = $isPaid ? $invoicedAmount : null;

        return [
            'lineTotalAmount' => $lineTotalAmount,
            'chargeTotalAmount' => $chargeTotalAmount,
            'allowanceTotalAmount' => $allowanceTotalAmount,
            'taxBasisTotalAmount' => $taxBasisTotalAmount,
            'taxTotalAmount' => $taxTotalAmount,
            'grandTotalAmount' => $grandTotalAmount,
            'invoicedAmount' => $invoicedAmount,
            'prepaidAmount' => $prepaidAmount,
            'duePayableAmount' => $this->money($invoicedAmount - ($prepaidAmount ?? 0.0)),
            'roundingAmount' => $this->money($invoicedAmount - $grandTotalAmount),
        ];
    }

    /**
     * Ein Zuschlag entsteht nur bei einem Betrag > 0 in der Bestellung.
     *
     * @param array<string, array<string, string>> $taxClassIdsByTaxGroup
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
     * @param list<EInvoicingFailureReason> $violations
     */
    private function resolveLineItemTaxCategoryCode(array $item, string $lineId, array &$violations): string
    {
        $extendedInfo = is_array($item['extendedInfo'] ?? null) ? $item['extendedInfo'] : [];
        $taxCategoryCode = $this->optionalString($extendedInfo[EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE] ?? null);

        if ($taxCategoryCode === null) {
            $violations[] = new EInvoicingFailureReason(EInvoicingErrorCode::SNAPSHOT_MISSING_BT_151, ['lineId' => $lineId]);

            return 'S';
        }

        return strtoupper($taxCategoryCode);
    }

    /**
     * BT-153: erste Quelle, die nach dem Dekodieren und Trimmen nicht leer
     * ist; ersatzweise die bereits dekodierte Artikelnummer. Produkttitel und
     * Artikelnummer speichert Contao mit `decodeEntities` (`<` als `&#60;`);
     * `&amp;` kann aus Altdaten oder Importen stammen.
     *
     * @param array<string, mixed> $item
     */
    private function resolveItemName(array $item, ?string $articleNumber): ?string
    {
        $extendedInfo = is_array($item['extendedInfo'] ?? null) ? $item['extendedInfo'] : [];

        return $this->optionalString($this->decodedStoredText($extendedInfo['_productTitle_customerLanguage'] ?? null))
            ?? $this->optionalString($this->decodedStoredText($extendedInfo['_productTitle'] ?? null))
            ?? $this->optionalString($this->decodedStoredText($item['productTitle'] ?? null))
            ?? $articleNumber;
    }

    /**
     * BT-155 und Merkmale (BG-32, BT-160/BT-161) nach den Callbacks des Hooks
     * `ITEM_IDENTIFICATION_HOOK`. Übernommen werden die Werte als Klartext,
     * getrimmt; eine leere Artikelkennung ergibt kein BT-155, ein Merkmal ohne
     * Namen oder Wert entfällt.
     *
     * @param array<string, mixed> $item
     * @param array<string, mixed> $orderData
     *
     * @return array{sellerAssignedId: ?string, attributes: list<array{name: string, value: string}>}
     *
     * @throws \UnexpectedValueException Ein Callback liefert kein Array
     */
    private function resolveItemIdentification(array $item, array $orderData, ?string $articleNumber): array
    {
        $identification = ['sellerAssignedId' => $articleNumber, 'attributes' => []];
        $hookCallbacks = $GLOBALS['MERCONIS_HOOKS'][self::ITEM_IDENTIFICATION_HOOK] ?? [];

        if (!is_array($hookCallbacks) || $hookCallbacks === []) {
            return $identification;
        }

        $systemAdapter = $this->framework?->getAdapter(System::class);

        foreach ($hookCallbacks as $hookCallback) {
            $hookObject = $systemAdapter !== null
                ? $systemAdapter->importStatic($hookCallback[0])
                : System::importStatic($hookCallback[0]);
            $identification = $hookObject->{$hookCallback[1]}($identification, $item, $orderData);

            if (!is_array($identification)) {
                throw new \UnexpectedValueException(sprintf(
                    'The callback %s::%s of the Merconis hook "%s" must return an array.',
                    is_object($hookCallback[0]) ? get_class($hookCallback[0]) : (string) $hookCallback[0],
                    (string) $hookCallback[1],
                    self::ITEM_IDENTIFICATION_HOOK
                ));
            }
        }

        $attributes = [];

        foreach (is_array($identification['attributes'] ?? null) ? $identification['attributes'] : [] as $attribute) {
            $attributeName = is_array($attribute) ? $this->optionalString($attribute['name'] ?? null) : null;
            $attributeValue = is_array($attribute) ? $this->optionalString($attribute['value'] ?? null) : null;

            if ($attributeName !== null && $attributeValue !== null) {
                $attributes[] = ['name' => $attributeName, 'value' => $attributeValue];
            }
        }

        return [
            'sellerAssignedId' => $this->optionalString($identification['sellerAssignedId'] ?? null),
            'attributes' => $attributes,
        ];
    }

    /**
     * @param array<string, mixed> $item
     */
    private function resolveUnitCode(array $item): string
    {
        $extendedInfo = is_array($item['extendedInfo'] ?? null) ? $item['extendedInfo'] : [];
        $unitCode = EInvoicingCodeLists::normalizeCode($extendedInfo[EInvoicingSnapshotFields::ITEM_UNIT_CODE] ?? null);

        if ($unitCode === null || !EInvoicingCodeLists::hasUnitCode($unitCode)) {
            return self::DEFAULT_BILLED_QUANTITY_UNIT_CODE;
        }

        return $unitCode;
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
     * @param array<string, mixed>          $shopSettings
     * @param list<EInvoicingFailureReason> $violations
     */
    private function requireDecodedShopSetting(
        array $shopSettings,
        string $key,
        EInvoicingErrorCode $missingValueCode,
        array &$violations,
    ): string {
        return $this->requireString($this->decodedShopSetting($shopSettings, $key), $missingValueCode, $violations);
    }

    /**
     * Die Verkäuferstammdaten sind Textfelder ohne `decodeEntities`; Contao
     * speichert sie mit HTML-Entities (z. B. `&#40;`, `&#39;`, `&amp;`). Das
     * Modell enthält den eingegebenen Text.
     *
     * @param array<string, mixed> $shopSettings
     */
    private function decodedShopSetting(array $shopSettings, string $key): mixed
    {
        return $this->decodedStoredText($shopSettings[$key] ?? null);
    }

    private function decodedStoredText(mixed $storedValue): mixed
    {
        return is_string($storedValue) ? StringUtil::decodeEntities($storedValue) : $storedValue;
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
     * @param array<string, mixed> $personalData
     */
    private function resolveShipToName(array $personalData, EInvoicingFieldMapping $fieldMapping, bool $useAlternativeAddress): ?string
    {
        $company = $this->resolveShipToValue(
            $personalData,
            $fieldMapping,
            EInvoicingFieldMapping::COMPANY,
            EInvoicingFieldMapping::COMPANY_ALTERNATIVE,
            $useAlternativeAddress
        );

        if ($company !== null) {
            return $company;
        }

        return $this->joinValues([
            $this->resolveShipToValue(
                $personalData,
                $fieldMapping,
                EInvoicingFieldMapping::FIRSTNAME,
                EInvoicingFieldMapping::FIRSTNAME_ALTERNATIVE,
                $useAlternativeAddress
            ),
            $this->resolveShipToValue(
                $personalData,
                $fieldMapping,
                EInvoicingFieldMapping::LASTNAME,
                EInvoicingFieldMapping::LASTNAME_ALTERNATIVE,
                $useAlternativeAddress
            ),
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
        return $this->mappedValue($personalData, $fieldMapping, $useAlternativeAddress ? $alternativeKey : $billingKey);
    }

    /**
     * @param array<string, mixed> $personalData
     */
    private function mappedValue(array $personalData, EInvoicingFieldMapping $fieldMapping, string $key): ?string
    {
        return $fieldMapping->resolveValue($personalData, $key);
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
