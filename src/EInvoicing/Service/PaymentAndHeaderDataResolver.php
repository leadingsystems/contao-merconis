<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use Contao\Config;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\StringUtil;
use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingShopSettingsCallbacks;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Model\EInvoicingFieldMapping;
use LeadingSystems\MerconisBundle\EInvoicing\Model\PaymentAndHeaderData;
use LeadingSystems\MerconisBundle\EInvoicing\Model\PaymentTerms;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SellerAccount;
use LeadingSystems\MerconisBundle\EInvoicing\Support\BankAccountIdentifier;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingCodeLists;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\EInvoicing\Support\LocalizedFieldValueResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Support\RemittanceTemplate;

/**
 * Ermittelt die Zahlungs- und Kopfangaben einer Bestellung
 * (`spec/product/27-e-invoicing.md`, Abschnitt 3.8). Rechnungsmodell,
 * Nachrichten-Platzhalter und Dynamic-Attachment-Scripts beziehen diese
 * Werte ausschließlich hier. Das Rechnungsdatum übergibt der Verbraucher; der
 * Service legt kein eigenes "heute" fest.
 *
 * Zahlungskonditionen stammen nur aus der Zahlungsmethode der Bestellung
 * (Abschnitt 6.2); die Mitgliedergruppe wird nicht gelesen. Verkäuferkonten,
 * Lieferantennummer, Vorlage für den Verwendungszweck und die Festlegung
 * "bezahlt" stammen aus den Grundeinstellungen (Abschnitte 6.1, 6.11, 6.12).
 *
 * Zugesagte Script-Schnittstelle der E-Rechnungs-Schicht (ADR 0008,
 * Entscheidung 1): `resolve()` und `resolvePaymentTerms()` sowie deren
 * Rückgabetypen ändern sich nur kompatibel.
 *
 * @api
 */
final class PaymentAndHeaderDataResolver
{
    public const DEFAULT_TERMS_DAYS_VALUE = '0';

    /**
     * Payment Means Codes, deren E-Rechnung alle Verkäuferkonten enthält; die
     * Liste ist abschließend (Abschnitt 6.11).
     */
    private const SELLER_ACCOUNT_PAYMENT_MEANS_CODES = ['30', '42', '58'];

    /**
     * Payment Means Codes, bei denen mindestens ein Verkäuferkonto Pflicht ist
     * (BR-61, Abschnitt 3.3).
     */
    private const REQUIRED_SELLER_ACCOUNT_PAYMENT_MEANS_CODES = ['30', '58'];

    private const PAYMENT_METHOD_TERMS_DAYS_FIELD = 'einvoicingPaymentTermsDays';
    private const PAYMENT_METHOD_TERMS_NOTE_FIELD = 'einvoicingPaymentTermsNote';
    private const ORDER_DELIVERY_DATE_KEY = 'einvoicingDeliveryDate';
    private const ORDER_CUSTOMER_NUMBER_KEY = 'customerNr';
    private const ORDER_STATUS_KEY_PREFIX = 'status0';
    private const EMPTY_CUSTOMER_NUMBER = '0';
    private const PAID_INVOICE_NOTE_KEY = 'einvoicingPaidInvoiceNote';
    private const FALLBACK_LANGUAGE = 'en';

    private const ACCOUNT_COLUMN_IBAN = 0;
    private const ACCOUNT_COLUMN_BIC = 1;
    private const ACCOUNT_COLUMN_ACCOUNT_NAME = 2;
    private const ACCOUNT_COLUMN_BANK_NAME = 3;

    /** @var list<string> */
    private const SHOP_SETTINGS_FIELDS = [
        EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD,
        EInvoicingShopSettingsCallbacks::SELLER_IDENTIFIER_FIELD,
        EInvoicingShopSettingsCallbacks::REMITTANCE_TEMPLATE_FIELD,
        EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD,
        EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD,
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly EInvoicingFieldMappingResolver $fieldMappingResolver,
        private readonly ContaoFramework $framework,
        private readonly EInvoicingFailureReasonFormatter $languageStringsProvider,
    ) {
    }

    /**
     * Lädt die Zahlungsmethode der Bestellung, das wirksame Feldmapping und die
     * Grundeinstellungen. Ohne Rechnungsnummer bleibt BT-83 `null`.
     *
     * @param array<string, mixed> $order Bestellung wie `ls_shop_generalHelper::getOrder()`
     *
     * @throws EInvoicingGenerationException Die Mapping-Datei der Käuferdaten ist nicht auswertbar
     */
    public function resolve(
        array $order,
        DateTimeImmutable $invoiceDate,
        string $language,
        ?string $invoiceNumber = null,
    ): PaymentAndHeaderData {
        return $this->resolveWithRecords(
            $order,
            $invoiceDate,
            $language,
            $this->loadPaymentMethod($order),
            $this->fieldMappingResolver->resolve(),
            $this->loadShopSettings(),
            $invoiceNumber
        );
    }

    /**
     * Nur die Zahlungskonditionen, bei "bezahlt" nach Abschnitt 6.12. Liest
     * die Mapping-Datei nicht, damit eine fehlerhafte Datei keine Nachricht
     * ohne Rechnungsbezug verhindert.
     *
     * Wirft nicht.
     *
     * @param array<string, mixed> $order Bestellung wie `ls_shop_generalHelper::getOrder()`
     */
    public function resolvePaymentTerms(array $order, DateTimeImmutable $invoiceDate, string $language): PaymentTerms
    {
        return $this->buildPaymentTerms(
            $this->loadPaymentMethod($order),
            $invoiceDate,
            $language,
            $this->isPaid($order, $this->loadShopSettings())
        );
    }

    /**
     * Wie `resolvePaymentTerms()`, aber mit einem bereits festgelegten
     * Status "bezahlt", z. B. dem des Rechnungsdatensatzes eines
     * Versandvorgangs (`spec/product/27-e-invoicing.md`, Abschnitt 6.2,
     * "Bezugsdatum der Platzhalter").
     *
     * Wirft nicht.
     *
     * @param array<string, mixed> $order Bestellung wie `ls_shop_generalHelper::getOrder()`
     */
    public function resolvePaymentTermsWithPaidStatus(
        array $order,
        DateTimeImmutable $invoiceDate,
        string $language,
        bool $isPaid,
    ): PaymentTerms {
        return $this->buildPaymentTerms(
            $this->loadPaymentMethod($order),
            $invoiceDate,
            $language,
            $isPaid
        );
    }

    /**
     * Für das Rechnungsmodell, das Zahlungsmethode, Feldmapping und
     * Grundeinstellungen bereits geladen hat. Nicht Teil der zugesagten
     * Schnittstelle.
     *
     * Wirft nicht.
     *
     * @internal
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $paymentMethod Datensatz aus `tl_ls_shop_payment_methods`
     * @param array<string, mixed> $shopSettings  Grundeinstellungen (`localconfig.php`); fehlende Schlüssel gelten als nicht gesetzt
     */
    public function resolveWithRecords(
        array $order,
        DateTimeImmutable $invoiceDate,
        string $language,
        array $paymentMethod,
        EInvoicingFieldMapping $fieldMapping,
        array $shopSettings,
        ?string $invoiceNumber,
    ): PaymentAndHeaderData {
        $paymentMeansCode = $this->resolvePaymentMeansCode($order, $paymentMethod);
        $customerNumber = $this->resolveCustomerNumber($order, $fieldMapping);
        $isPaid = $this->isPaid($order, $shopSettings);

        return new PaymentAndHeaderData(
            $this->buildPaymentTerms($paymentMethod, $invoiceDate, $language, $isPaid),
            $customerNumber,
            $this->resolveDeliveryDate($order, $invoiceDate),
            in_array($paymentMeansCode, self::SELLER_ACCOUNT_PAYMENT_MEANS_CODES, true)
                ? $this->resolveSellerAccounts($shopSettings)
                : [],
            in_array($paymentMeansCode, self::REQUIRED_SELLER_ACCOUNT_PAYMENT_MEANS_CODES, true),
            $this->optionalDecodedString($shopSettings[EInvoicingShopSettingsCallbacks::SELLER_IDENTIFIER_FIELD] ?? null),
            $invoiceNumber === null ? null : $this->resolveRemittanceInformation($shopSettings, $invoiceNumber, $customerNumber),
            $isPaid
        );
    }

    /**
     * Offen: Zahlungsziel (leer gilt als Vorgabewert 0), Text der
     * Zahlungsmethode und Fälligkeitsdatum = Rechnungsdatum + Zahlungsziel.
     * Bezahlt: kein Zahlungsziel, kein Fälligkeitsdatum, fester Text.
     *
     * @param array<string, mixed> $paymentMethod
     */
    private function buildPaymentTerms(
        array $paymentMethod,
        DateTimeImmutable $invoiceDate,
        string $language,
        bool $isPaid,
    ): PaymentTerms {
        if ($isPaid) {
            return new PaymentTerms(null, $this->paidInvoiceNote($language), null);
        }

        $termsDays = (int) (
            $this->optionalString($paymentMethod[self::PAYMENT_METHOD_TERMS_DAYS_FIELD] ?? null)
            ?? self::DEFAULT_TERMS_DAYS_VALUE
        );

        return new PaymentTerms(
            $termsDays,
            $this->optionalDecodedString(
                LocalizedFieldValueResolver::resolve($paymentMethod, self::PAYMENT_METHOD_TERMS_NOTE_FIELD, $language)
            ),
            $invoiceDate->add(new DateInterval('P' . $termsDays . 'D'))
        );
    }

    private function paidInvoiceNote(string $language): string
    {
        $languageStrings = $this->languageStringsProvider->loadLanguageStrings(
            LocalizedFieldValueResolver::normalizeLanguage($language) ?: self::FALLBACK_LANGUAGE
        );

        return $languageStrings[self::PAID_INVOICE_NOTE_KEY];
    }

    /**
     * "Bezahlt", wenn die Bestellung in der festgelegten Statusdimension einen
     * der festgelegten Werte hat (Abschnitt 6.12). Ohne gültige Dimension oder
     * ohne Werte gilt die Rechnung als offen.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $shopSettings
     */
    private function isPaid(array $order, array $shopSettings): bool
    {
        $paidStatusDimension = $this->optionalString(
            $shopSettings[EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD] ?? null
        );

        if (!in_array($paidStatusDimension, EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSIONS, true)) {
            return false;
        }

        $orderStatus = $this->optionalString($order[self::ORDER_STATUS_KEY_PREFIX . $paidStatusDimension] ?? null);

        if ($orderStatus === null) {
            return false;
        }

        return in_array(
            $orderStatus,
            $this->paidStatusValues($shopSettings[EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD] ?? null),
            true
        );
    }

    /**
     * Die Mehrfachauswahl speichert Contao serialisiert; ein bereits
     * entpacktes Array wird unverändert gelesen.
     *
     * @return list<string>
     */
    private function paidStatusValues(mixed $storedValues): array
    {
        $normalizedValues = [];

        foreach (StringUtil::deserialize($storedValues, true) as $paidStatusValue) {
            $normalizedValue = $this->optionalString($paidStatusValue);

            if ($normalizedValue !== null) {
                $normalizedValues[] = $normalizedValue;
            }
        }

        return $normalizedValues;
    }

    /**
     * Konten aus der JSON-Liste `[IBAN, BIC, Kontoinhaber, Bankname]` in der
     * gespeicherten Reihenfolge; Zeilen ohne Spalte Bankname haben keinen
     * Banknamen. Bei der Erzeugung wird nur normalisiert, nicht geprüft
     * (Abschnitt 6.1). Ein nicht lesbarer Wert und Zeilen ohne IBAN ergeben
     * kein Konto.
     *
     * @param array<string, mixed> $shopSettings
     *
     * @return list<SellerAccount>
     */
    private function resolveSellerAccounts(array $shopSettings): array
    {
        $storedAccounts = $this->optionalString($shopSettings[EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] ?? null);

        if ($storedAccounts === null) {
            return [];
        }

        $accountRows = json_decode($storedAccounts, true);

        if (!is_array($accountRows)) {
            return [];
        }

        $sellerAccounts = [];

        foreach ($accountRows as $accountRow) {
            if (!is_array($accountRow)) {
                continue;
            }

            $iban = $this->normalizedBankAccountIdentifier($accountRow[self::ACCOUNT_COLUMN_IBAN] ?? null);

            if ($iban === null) {
                continue;
            }

            $sellerAccounts[] = new SellerAccount(
                $iban,
                $this->normalizedBankAccountIdentifier($accountRow[self::ACCOUNT_COLUMN_BIC] ?? null),
                $this->optionalDecodedString($accountRow[self::ACCOUNT_COLUMN_ACCOUNT_NAME] ?? null),
                $this->optionalDecodedString($accountRow[self::ACCOUNT_COLUMN_BANK_NAME] ?? null)
            );
        }

        return $sellerAccounts;
    }

    private function normalizedBankAccountIdentifier(mixed $value): ?string
    {
        $identifier = $this->optionalString($value);

        if ($identifier === null) {
            return null;
        }

        $normalizedIdentifier = BankAccountIdentifier::normalize($identifier);

        return $normalizedIdentifier === '' ? null : $normalizedIdentifier;
    }

    /**
     * BT-83 aus der Vorlage (Abschnitt 6.11). Ein fehlender Eintrag gilt als
     * Vorgabe `{invoiceNumber}`. Ein leerer Platzhalter entfällt samt
     * überzähliger Leerzeichen; ist das Ergebnis leer, gilt die
     * Rechnungsnummer.
     *
     * Die gespeicherte Vorlage wird vor dem Einsetzen dekodiert; die bereits
     * dekodierte Kundennummer und die Rechnungsnummer werden unverändert
     * eingesetzt und nicht ein zweites Mal dekodiert.
     *
     * @param array<string, mixed> $shopSettings
     */
    private function resolveRemittanceInformation(array $shopSettings, string $invoiceNumber, ?string $customerNumber): string
    {
        $storedTemplate = $shopSettings[EInvoicingShopSettingsCallbacks::REMITTANCE_TEMPLATE_FIELD] ?? null;
        $template = is_scalar($storedTemplate)
            ? StringUtil::decodeEntities((string) $storedTemplate)
            : RemittanceTemplate::DEFAULT_TEMPLATE;

        $remittanceInformation = $this->replaceRemittancePlaceholder(
            $template,
            RemittanceTemplate::PLACEHOLDER_INVOICE_NUMBER,
            $invoiceNumber
        );
        $remittanceInformation = trim($this->replaceRemittancePlaceholder(
            $remittanceInformation,
            RemittanceTemplate::PLACEHOLDER_CUSTOMER_NUMBER,
            $customerNumber ?? ''
        ));

        return $remittanceInformation === '' ? $invoiceNumber : $remittanceInformation;
    }

    /**
     * Ein leerer Wert entfernt den Platzhalter; Leerzeichen auf beiden Seiten
     * werden dann zu einem zusammengefasst, Leerzeichen auf nur einer Seite
     * entfallen.
     */
    private function replaceRemittancePlaceholder(string $template, string $placeholder, string $value): string
    {
        $value = trim($value);

        if ($value !== '') {
            return str_replace($placeholder, $value, $template);
        }

        return preg_replace_callback(
            '/(\h*)' . preg_quote($placeholder, '/') . '(\h*)/u',
            static fn (array $placeholderMatch): string => $placeholderMatch[1] !== '' && $placeholderMatch[2] !== '' ? ' ' : '',
            $template
        ) ?? $template;
    }

    /**
     * Gleiche Quelle wie das Rechnungsmodell: Code aus dem Checkout-Snapshot,
     * sonst von der Zahlungsmethode.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $paymentMethod
     */
    private function resolvePaymentMeansCode(array $order, array $paymentMethod): ?string
    {
        return EInvoicingCodeLists::normalizeCode($order[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] ?? null)
            ?? EInvoicingCodeLists::normalizeCode($paymentMethod[EInvoicingSnapshotFields::PAYMENT_METHOD_MEANS_CODE_FIELD] ?? null);
    }

    /**
     * BT-46: Mapping-Eintrag `customerNumber`, ohne Eintrag die Kundennummer
     * der Bestellung. Ein leerer Wert und `0` gelten in beiden Fällen als
     * leer (`spec/product/27-e-invoicing.md`, Abschnitt 6.10).
     *
     * @param array<string, mixed> $order
     */
    private function resolveCustomerNumber(array $order, EInvoicingFieldMapping $fieldMapping): ?string
    {
        $customerNumber = $fieldMapping->usesOrderCustomerNumber()
            ? $this->optionalString($order[self::ORDER_CUSTOMER_NUMBER_KEY] ?? null)
            : $fieldMapping->resolveValue($this->personalData($order), EInvoicingFieldMapping::CUSTOMER_NUMBER);

        return $customerNumber === self::EMPTY_CUSTOMER_NUMBER ? null : $customerNumber;
    }

    /**
     * BT-72: Händler-Override an der Bestellung, sonst das Rechnungsdatum
     * (`spec/product/27-e-invoicing.md`, Abschnitt 6.8).
     *
     * @param array<string, mixed> $order
     */
    private function resolveDeliveryDate(array $order, DateTimeImmutable $invoiceDate): DateTimeImmutable
    {
        return $this->resolveOrderDateValue($order[self::ORDER_DELIVERY_DATE_KEY] ?? null) ?? $invoiceDate;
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
     * @param array<string, mixed> $order
     *
     * @return array<string, mixed>
     */
    private function loadPaymentMethod(array $order): array
    {
        $paymentMethodId = (int) ($order['paymentMethod_id'] ?? 0);

        if ($paymentMethodId <= 0) {
            return [];
        }

        $paymentMethod = $this->connection->fetchAssociative(
            'SELECT * FROM tl_ls_shop_payment_methods WHERE id = ?',
            [$paymentMethodId]
        );

        return is_array($paymentMethod) ? $paymentMethod : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function loadShopSettings(): array
    {
        $this->framework->initialize();

        $config = $this->framework->getAdapter(Config::class);
        $shopSettings = [];

        foreach (self::SHOP_SETTINGS_FIELDS as $shopSettingsField) {
            $shopSettings[$shopSettingsField] = $config->get($shopSettingsField);
        }

        return $shopSettings;
    }

    /**
     * @param array<string, mixed> $order
     *
     * @return array<string, mixed>
     */
    private function personalData(array $order): array
    {
        $customerData = is_array($order['customerData'] ?? null) ? $order['customerData'] : [];

        return is_array($customerData['personalData'] ?? null) ? $customerData['personalData'] : [];
    }

    private function optionalString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $normalizedValue = trim((string) $value);

        return $normalizedValue === '' ? null : $normalizedValue;
    }

    /**
     * Händlertexte speichert Contao mit HTML-Entities (z. B. `&#40;`, `&#39;`,
     * `&amp;`). Datensatz, Platzhalter und Scripts erhalten den eingegebenen
     * Text; was nach dem Dekodieren leer ist, gilt als nicht gesetzt.
     */
    private function optionalDecodedString(mixed $value): ?string
    {
        $storedText = $this->optionalString($value);

        return $storedText === null ? null : $this->optionalString(StringUtil::decodeEntities($storedText));
    }
}
