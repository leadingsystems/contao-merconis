<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use Contao\Config;
use Contao\CoreBundle\Framework\ContaoFramework;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Model\GeneratedZugferdDocument;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingEntryPoint;
use Merconis\Core\ls_shop_generalHelper;

class OrderEInvoicingDocumentGenerator
{
    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly Connection $connection,
        private readonly SemanticInvoiceBuilder $semanticInvoiceBuilder,
        private readonly ZugferdDocumentGenerator $documentGenerator,
        private readonly VisibleInvoicePartRenderer $visiblePartRenderer,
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
        EInvoicingEntryPoint $entryPoint = EInvoicingEntryPoint::MANUAL_GENERATION,
    ): GeneratedZugferdDocument {
        $normalizedOrderNumber = trim($orderNumber);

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

        return $this->generateForOrderId(
            $orderId,
            $invoiceNumber ?? $normalizedOrderNumber,
            $invoiceDate,
            $entryPoint
        );
    }

    /**
     * Erzeugt die E-Rechnung. Fehlen bei SEPA-Lastschrift Mandatsreferenz
     * oder Käufer-IBAN im Snapshot, wird das Paar des Mitglieds verwendet
     * und erst nach erfolgreicher Erzeugung in den Snapshot zurückgeschrieben.
     * Den sichtbaren Teil erzeugt die Schicht selbst, für beide
     * Einstiegspunkte gleich (ADR 0008).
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
        EInvoicingEntryPoint $entryPoint = EInvoicingEntryPoint::MESSAGE_DISPATCH,
    ): GeneratedZugferdDocument {
        $normalizedInvoiceNumber = $this->normalizeInvoiceNumber($invoiceNumber);
        $orderData = $this->loadOrderData($orderId);
        $sepaMandateFallback = $this->sepaMandateFallbackResolver->resolve($orderData);
        $effectiveOrderData = $sepaMandateFallback?->applyToOrderData($orderData) ?? $orderData;

        $semanticInvoice = $this->buildSemanticInvoice(
            $effectiveOrderData,
            $normalizedInvoiceNumber,
            $invoiceDate
        );
        $visibleHtml = $this->visiblePartRenderer->render(
            $effectiveOrderData,
            $semanticInvoice,
            $this->resolveOrderLanguage($effectiveOrderData)
        );
        $generatedDocument = $this->documentGenerator->generate($semanticInvoice, $visibleHtml);

        if ($sepaMandateFallback !== null) {
            $this->sepaMandateFallbackResolver->writeBackToOrderSnapshot($sepaMandateFallback, $entryPoint);
        }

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
     * Sprache der Bestellung (`customerLanguage`) mit derselben Auflösung wie
     * die Zahlungsbedingung im `SemanticInvoiceBuilder`, damit der sichtbare
     * Teil und BT-20 dieselbe Sprache verwenden.
     *
     * @param array<string, mixed> $orderData
     */
    private function resolveOrderLanguage(array $orderData): string
    {
        $customerLanguage = trim((string) ($orderData['customerLanguage'] ?? ''));

        return $customerLanguage !== '' ? $customerLanguage : 'en';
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
            'ls_shop_einvoicingSellerIban' => $config->get('ls_shop_einvoicingSellerIban'),
            'ls_shop_einvoicingSellerBic' => $config->get('ls_shop_einvoicingSellerBic'),
            'ls_shop_einvoicingSellerCreditorId' => $config->get('ls_shop_einvoicingSellerCreditorId'),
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
