<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use Contao\Config;
use Contao\CoreBundle\Framework\ContaoFramework;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingShopSettingsCallbacks;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Model\GeneratedXmlDocument;
use LeadingSystems\MerconisBundle\EInvoicing\Model\GeneratedZugferdDocument;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SepaMandateFallback;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingEntryPoint;
use Merconis\Core\ls_shop_generalHelper;
use WeakMap;

class OrderEInvoicingDocumentGenerator
{
    /**
     * @var WeakMap<SemanticInvoice, SepaMandateFallback>|null
     */
    private ?WeakMap $pendingSepaMandateFallbacks = null;

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly Connection $connection,
        private readonly SemanticInvoiceBuilder $semanticInvoiceBuilder,
        private readonly ZugferdDocumentGenerator $documentGenerator,
        private readonly SepaMandateFallbackResolver $sepaMandateFallbackResolver,
        private readonly EInvoicingFieldMappingResolver $fieldMappingResolver,
    ) {
    }

    /**
     * @param EInvoicingEntryPoint $entryPoint Einstiegspunkt für das Protokoll beim Zurückschreiben der Mandatsdaten
     *
     * @throws EInvoicingGenerationException
     * @throws InvoiceValidationException
     */
    public function generateForOrderNumber(
        string $orderNumber,
        ?string $invoiceNumber = null,
        ?DateTimeImmutable $invoiceDate = null,
        ?string $visibleHtml = null,
        EInvoicingEntryPoint $entryPoint = EInvoicingEntryPoint::MANUAL_GENERATION,
    ): GeneratedZugferdDocument {
        $normalizedOrderNumber = trim($orderNumber);

        return $this->generateForOrderId(
            $this->resolveOrderIdForOrderNumber($normalizedOrderNumber),
            $invoiceNumber ?? $normalizedOrderNumber,
            $invoiceDate,
            $visibleHtml,
            $entryPoint
        );
    }

    /**
     * Rechnungsdatensatz der manuellen Erzeugung
     * (`spec/product/27-e-invoicing.md`, Abschnitte 3.6 und 3.8). Ohne
     * Rechnungsnummer gilt die Bestellnummer als Rechnungsnummer.
     *
     * @throws EInvoicingGenerationException
     * @throws InvoiceValidationException
     */
    public function buildInvoiceRecordForOrderNumber(
        string $orderNumber,
        ?string $invoiceNumber,
        DateTimeImmutable $invoiceDate,
    ): SemanticInvoice {
        $normalizedOrderNumber = trim($orderNumber);

        return $this->buildInvoiceRecordForOrderId(
            $this->resolveOrderIdForOrderNumber($normalizedOrderNumber),
            $invoiceNumber ?? $normalizedOrderNumber,
            $invoiceDate
        );
    }

    /**
     * Erzeugt die E-Rechnung. Fehlen bei SEPA-Lastschrift Mandatsreferenz
     * oder Käufer-IBAN im Snapshot, wird das Paar des Mitglieds verwendet
     * und erst nach erfolgreicher Erzeugung in den Snapshot zurückgeschrieben.
     *
     * @param EInvoicingEntryPoint $entryPoint Einstiegspunkt für das Protokoll beim Zurückschreiben der Mandatsdaten;
     *                                         der Default deckt den Nachrichtenversand ab, weil das
     *                                         Dynamic-Attachment-Script keinen Einstiegspunkt übergibt
     *
     * @throws EInvoicingGenerationException
     * @throws InvoiceValidationException
     */
    public function generateForOrderId(
        int $orderId,
        string $invoiceNumber,
        ?DateTimeImmutable $invoiceDate = null,
        ?string $visibleHtml = null,
        EInvoicingEntryPoint $entryPoint = EInvoicingEntryPoint::MESSAGE_DISPATCH,
    ): GeneratedZugferdDocument {
        return $this->generateFromInvoiceRecord(
            $this->buildInvoiceRecordForOrderId($orderId, $invoiceNumber, $invoiceDate ?? new DateTimeImmutable('now')),
            $visibleHtml,
            $entryPoint
        );
    }

    /**
     * Rechnungsdatensatz für die Bereitstellung an Dynamic-Attachment-Scripts
     * (`spec/product/27-e-invoicing.md`, Abschnitt 3.8). Greift der Rückgriff
     * auf die Mandatsdaten des Mitglieds, wird er zum Datensatz vorgemerkt und
     * erst zurückgeschrieben, wenn aus diesem Datensatz eine E-Rechnung
     * erzeugt wird (Abschnitt 6.9). Die Vormerkung endet mit dem Datensatz;
     * gespeichert wird nichts.
     *
     * @throws EInvoicingGenerationException
     * @throws InvoiceValidationException
     */
    public function buildInvoiceRecordForOrderId(
        int $orderId,
        string $invoiceNumber,
        DateTimeImmutable $invoiceDate,
    ): SemanticInvoice {
        $normalizedInvoiceNumber = $this->normalizeInvoiceNumber($invoiceNumber);
        $orderData = $this->loadOrderData($orderId);
        $sepaMandateFallback = $this->sepaMandateFallbackResolver->resolve($orderData);

        $semanticInvoice = $this->buildSemanticInvoice(
            $sepaMandateFallback?->applyToOrderData($orderData) ?? $orderData,
            $normalizedInvoiceNumber,
            $invoiceDate
        );

        if ($sepaMandateFallback !== null) {
            $this->pendingSepaMandateFallbacks()[$semanticInvoice] = $sepaMandateFallback;
        }

        return $semanticInvoice;
    }

    /**
     * Hybrid-Datei aus einem Rechnungsdatensatz; schreibt einen vorgemerkten
     * Rückgriff auf die Mandatsdaten nach erfolgreicher Erzeugung zurück.
     *
     * @param EInvoicingEntryPoint $entryPoint Einstiegspunkt für das Protokoll beim Zurückschreiben der Mandatsdaten
     */
    public function generateFromInvoiceRecord(
        SemanticInvoice $invoiceRecord,
        ?string $visibleHtml = null,
        EInvoicingEntryPoint $entryPoint = EInvoicingEntryPoint::MESSAGE_DISPATCH,
    ): GeneratedZugferdDocument {
        $generatedDocument = $this->documentGenerator->generate($invoiceRecord, $visibleHtml);
        $this->writeBackPendingSepaMandateFallback($invoiceRecord, $entryPoint);

        return $generatedDocument;
    }

    /**
     * Reines CII-XML aus einem Rechnungsdatensatz; schreibt einen vorgemerkten
     * Rückgriff auf die Mandatsdaten nach erfolgreicher Erzeugung zurück.
     *
     * @param EInvoicingEntryPoint $entryPoint Einstiegspunkt für das Protokoll beim Zurückschreiben der Mandatsdaten
     */
    public function generateXmlFromInvoiceRecord(
        SemanticInvoice $invoiceRecord,
        EInvoicingEntryPoint $entryPoint = EInvoicingEntryPoint::MESSAGE_DISPATCH,
    ): GeneratedXmlDocument {
        $generatedDocument = $this->documentGenerator->generateXml($invoiceRecord);
        $this->writeBackPendingSepaMandateFallback($invoiceRecord, $entryPoint);

        return $generatedDocument;
    }

    /**
     * Baut die fachliche Rechnungssicht mit demselben Rückgriff auf die
     * Mandatsdaten des Mitglieds wie `generateForOrderId()`, schreibt aber
     * nichts in den Snapshot zurück, weil keine E-Rechnung erzeugt wird.
     *
     * @throws EInvoicingGenerationException
     * @throws InvoiceValidationException
     */
    public function buildSemanticInvoiceForOrderId(
        int $orderId,
        string $invoiceNumber,
        ?DateTimeImmutable $invoiceDate = null,
    ): SemanticInvoice {
        $normalizedInvoiceNumber = $this->normalizeInvoiceNumber($invoiceNumber);
        $orderData = $this->loadOrderData($orderId);
        $sepaMandateFallback = $this->sepaMandateFallbackResolver->resolve($orderData);

        return $this->buildSemanticInvoice(
            $sepaMandateFallback?->applyToOrderData($orderData) ?? $orderData,
            $normalizedInvoiceNumber,
            $invoiceDate
        );
    }

    /**
     * Lädt die Bestellung inklusive Positionen; eigene Methode, damit Tests
     * die Bestellung ohne Contao-Datenbankschicht bereitstellen können.
     *
     * @return array<string, mixed>
     *
     * @throws EInvoicingGenerationException
     */
    protected function loadOrderData(int $orderId): array
    {
        $this->framework->initialize();

        $orderData = ls_shop_generalHelper::getOrder($orderId, 'id', true);

        if (!is_array($orderData) || $orderData === []) {
            throw EInvoicingGenerationException::forReason(
                EInvoicingErrorCode::ORDER_ID_NOT_FOUND,
                ['orderId' => (string) $orderId]
            );
        }

        return $orderData;
    }

    /**
     * @return WeakMap<SemanticInvoice, SepaMandateFallback>
     */
    private function pendingSepaMandateFallbacks(): WeakMap
    {
        return $this->pendingSepaMandateFallbacks ??= new WeakMap();
    }

    private function writeBackPendingSepaMandateFallback(SemanticInvoice $invoiceRecord, EInvoicingEntryPoint $entryPoint): void
    {
        $pendingSepaMandateFallbacks = $this->pendingSepaMandateFallbacks();

        if (!isset($pendingSepaMandateFallbacks[$invoiceRecord])) {
            return;
        }

        $sepaMandateFallback = $pendingSepaMandateFallbacks[$invoiceRecord];
        unset($pendingSepaMandateFallbacks[$invoiceRecord]);

        $this->sepaMandateFallbackResolver->writeBackToOrderSnapshot($sepaMandateFallback, $entryPoint);
    }

    /**
     * @throws EInvoicingGenerationException
     */
    private function normalizeInvoiceNumber(string $invoiceNumber): string
    {
        $normalizedInvoiceNumber = trim($invoiceNumber);

        if ($normalizedInvoiceNumber === '') {
            throw EInvoicingGenerationException::forReason(EInvoicingErrorCode::INVOICE_NUMBER_MISSING);
        }

        return $normalizedInvoiceNumber;
    }

    /**
     * Lädt die Mapping-Datei der Käuferdaten einmal pro Erzeugung.
     *
     * @param array<string, mixed> $orderData
     *
     * @throws EInvoicingGenerationException
     * @throws InvoiceValidationException
     */
    private function buildSemanticInvoice(
        array $orderData,
        string $normalizedInvoiceNumber,
        ?DateTimeImmutable $invoiceDate,
    ): SemanticInvoice {
        $fieldMapping = $this->fieldMappingResolver->resolve();
        $paymentMethodId = (int) ($orderData['paymentMethod_id'] ?? 0);
        $shippingMethodId = (int) ($orderData['shippingMethod_id'] ?? 0);
        $taxRateIds = $this->collectTaxRateIds($orderData);

        return $this->semanticInvoiceBuilder->build(
            $orderData,
            $this->loadShopSettings(),
            $this->loadRecordById('tl_ls_shop_payment_methods', $paymentMethodId),
            $this->loadRecordById('tl_ls_shop_shipping_methods', $shippingMethodId),
            $this->loadTaxRatesByIds($taxRateIds),
            $normalizedInvoiceNumber,
            $invoiceDate ?? new DateTimeImmutable('now'),
            $fieldMapping
        );
    }

    /**
     * @throws EInvoicingGenerationException
     */
    private function resolveOrderIdForOrderNumber(string $normalizedOrderNumber): int
    {
        if ($normalizedOrderNumber === '') {
            throw EInvoicingGenerationException::forReason(EInvoicingErrorCode::ORDER_NUMBER_MISSING);
        }

        $orderId = $this->findOrderIdByOrderNumber($normalizedOrderNumber);

        if ($orderId === null) {
            throw EInvoicingGenerationException::forReason(
                EInvoicingErrorCode::ORDER_NOT_FOUND,
                ['orderNumber' => $normalizedOrderNumber]
            );
        }

        return $orderId;
    }

    private function findOrderIdByOrderNumber(string $orderNumber): ?int
    {
        $orderId = $this->connection->fetchOne(
            'SELECT id FROM tl_ls_shop_orders WHERE orderNr = ?',
            [$orderNumber]
        );

        if ($orderId === false || $orderId === null) {
            return null;
        }

        return (int) $orderId;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadShopSettings(): array
    {
        $config = $this->framework->getAdapter(Config::class);

        return [
            'ls_shop_currencyCode' => $config->get('ls_shop_currencyCode'),
            'ls_shop_country' => $config->get('ls_shop_country'),
            'ls_shop_ownVATID' => $config->get('ls_shop_ownVATID'),
            'ls_shop_ownEmailAddress' => $config->get('ls_shop_ownEmailAddress'),
            'ls_shop_einvoicingSellerName' => $config->get('ls_shop_einvoicingSellerName'),
            'ls_shop_einvoicingSellerStreet' => $config->get('ls_shop_einvoicingSellerStreet'),
            'ls_shop_einvoicingSellerPostalCode' => $config->get('ls_shop_einvoicingSellerPostalCode'),
            'ls_shop_einvoicingSellerCity' => $config->get('ls_shop_einvoicingSellerCity'),
            'ls_shop_einvoicingSellerTaxNumber' => $config->get('ls_shop_einvoicingSellerTaxNumber'),
            'ls_shop_einvoicingSellerElectronicAddress' => $config->get('ls_shop_einvoicingSellerElectronicAddress'),
            'ls_shop_einvoicingSellerElectronicAddressScheme' => $config->get('ls_shop_einvoicingSellerElectronicAddressScheme'),
            'ls_shop_einvoicingSellerCreditorId' => $config->get('ls_shop_einvoicingSellerCreditorId'),
            EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD => $config->get(EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD),
            EInvoicingShopSettingsCallbacks::SELLER_IDENTIFIER_FIELD => $config->get(EInvoicingShopSettingsCallbacks::SELLER_IDENTIFIER_FIELD),
            EInvoicingShopSettingsCallbacks::REMITTANCE_TEMPLATE_FIELD => $config->get(EInvoicingShopSettingsCallbacks::REMITTANCE_TEMPLATE_FIELD),
            EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD => $config->get(EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD),
            EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD => $config->get(EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function loadRecordById(string $table, int $id): array
    {
        if ($id <= 0) {
            return [];
        }

        $record = $this->connection->fetchAssociative(
            sprintf('SELECT * FROM %s WHERE id = ?', $table),
            [$id]
        );

        return is_array($record) ? $record : [];
    }

    /**
     * @param list<int> $taxRateIds
     *
     * @return array<int|string, array<string, mixed>>
     */
    private function loadTaxRatesByIds(array $taxRateIds): array
    {
        if ($taxRateIds === []) {
            return [];
        }

        $rows = $this->connection->executeQuery(
            'SELECT * FROM tl_ls_shop_steuersaetze WHERE id IN (?)',
            [$taxRateIds],
            [ArrayParameterType::INTEGER]
        )->fetchAllAssociative();

        $taxRatesById = [];

        foreach ($rows as $row) {
            $taxRatesById[(string) $row['id']] = $row;
        }

        return $taxRatesById;
    }

    /**
     * @param array<string, mixed> $orderData
     *
     * @return list<int>
     */
    private function collectTaxRateIds(array $orderData): array
    {
        $taxRateIds = [];
        $items = is_array($orderData['items'] ?? null) ? $orderData['items'] : [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $taxClassId = (int) ($item['taxClass'] ?? 0);

            if ($taxClassId > 0) {
                $taxRateIds[$taxClassId] = $taxClassId;
            }
        }

        foreach ([$orderData['paymentMethod_amountTaxedWith'] ?? null, $orderData['shippingMethod_amountTaxedWith'] ?? null] as $taxedWith) {
            if (!is_array($taxedWith)) {
                continue;
            }

            foreach (array_keys($taxedWith) as $taxClassId) {
                $normalizedTaxClassId = (int) $taxClassId;

                if ($normalizedTaxClassId > 0) {
                    $taxRateIds[$normalizedTaxClassId] = $normalizedTaxClassId;
                }
            }
        }

        return array_values($taxRateIds);
    }
}
