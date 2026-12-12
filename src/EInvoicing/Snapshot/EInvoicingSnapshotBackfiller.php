<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Snapshot;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Monolog\ContaoContext;
use Contao\System;
use Doctrine\DBAL\Exception as DbalException;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingCodeLists;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use Merconis\Core\ls_shop_generalHelper;
use Psr\Log\LoggerInterface;
use UnexpectedValueException;

/**
 * Snapshot-Nachtrag für Bestellungen ohne oder mit unvollständigem
 * E-Rechnungs-Snapshot. Abgeleitet wird mit `EInvoicingSnapshotDeriver` wie
 * beim Bestellabschluss; ergänzt werden nur fehlende Werte.
 *
 * Den Mengeneinheitencode belegt der Nachtrag mit dem Produktfeld vor und
 * übergibt ihn danach jedem Callback des Merconis-Hooks
 * `einvoicingBackfillItemUnitCode` (`UNIT_CODE_HOOK`). Signatur:
 * `(EInvoicingUnitCodeDerivation $derivation, array $orderItem, array $order): EInvoicingUnitCodeDerivation`.
 */
final class EInvoicingSnapshotBackfiller
{
    public const UNIT_CODE_HOOK = 'einvoicingBackfillItemUnitCode';

    private const LOG_CONTEXT_SOURCE = 'MERCONIS E-INVOICING';

    private const ORDER_SCOPE = 'order';

    public function __construct(
        private readonly EInvoicingSnapshotBackfillOrderRepository $orderRepository,
        private readonly EInvoicingSnapshotDeriver $snapshotDeriver,
        private readonly ContaoFramework $framework,
        private readonly LoggerInterface $contaoLogger,
    ) {
    }

    /**
     * Leitet alle Snapshot-Werte der Bestellung ab und bestimmt je Wert die
     * Aktion. Schreibt nichts.
     *
     * @param array<string, mixed> $shopSettings Shop-Einstellungen (`$GLOBALS['TL_CONFIG']`)
     *
     * @throws UnexpectedValueException Bestellung nicht gefunden oder `extendedInfo` einer Position nicht lesbar
     * @throws DbalException
     */
    public function plan(int $orderId, array $shopSettings): EInvoicingSnapshotBackfillPlan
    {
        $order = $this->orderRepository->loadOrder($orderId);

        if ($order === null) {
            throw new UnexpectedValueException(sprintf('No order with the ID %d was found.', $orderId));
        }

        $taxContext = $this->snapshotDeriver->resolveOrderTaxContext($order, $shopSettings);
        $entries = [];
        $orderColumnsToAdd = [];
        $itemExtendedInfos = [];

        $this->planOrderValues($order, $taxContext, $shopSettings, $entries, $orderColumnsToAdd);

        foreach ($order['items'] as $itemPosition => $item) {
            $extendedInfo = $this->planItemValues((int) $itemPosition, $item, $order, $taxContext, $entries);

            if ($extendedInfo !== null) {
                $itemExtendedInfos[(int) $item['id']] = $extendedInfo;
            }
        }

        return new EInvoicingSnapshotBackfillPlan(
            $orderId,
            (string) ($order['orderNr'] ?? ''),
            $entries,
            $orderColumnsToAdd,
            $itemExtendedInfos
        );
    }

    /**
     * Ohne registrierten Callback des Hooks `UNIT_CODE_HOOK` stammt der
     * Einheitencode ausschließlich aus dem Produktfeld. Das ist für einen Shop
     * ohne Bundle, das den Hook bedient, regulär; ein nicht neu aufgebauter
     * Contao-Cache führt aber zum selben Zustand.
     */
    public function hasUnitCodeHookListener(): bool
    {
        return $this->unitCodeHookCallbacks() !== [];
    }

    /**
     * Schreibt die ergänzten Werte und die Kennzeichnung in einer Transaktion.
     * Den Eintrag im Systemprotokoll schreibt `logBackfill()` getrennt, damit
     * ein Protokollfehler nicht als Schreibfehler erscheint.
     *
     * @throws \Throwable Schreibfehler; für diese Bestellung ist nichts geschrieben
     */
    public function write(EInvoicingSnapshotBackfillPlan $plan, int $backfilledAt): void
    {
        $this->orderRepository->writeBackfill(
            $plan->orderId,
            $plan->orderColumnsToAdd,
            $plan->itemExtendedInfos,
            $backfilledAt
        );
    }

    /**
     * Protokolliert eine mit `write()` geschriebene Bestellung im Systemprotokoll.
     */
    public function logBackfill(EInvoicingSnapshotBackfillPlan $plan): void
    {
        $this->contaoLogger->info(
            sprintf(
                'MERCONIS E-INVOICING: The e-invoicing snapshot of order "%s" (ID %d) was backfilled by the console command. Added values: %s. Values not determinable: %s.',
                $plan->orderNumber,
                $plan->orderId,
                $this->formatEntriesForLog($plan->entriesWithAction(EInvoicingSnapshotBackfillAction::ADD), true),
                $this->formatEntriesForLog($plan->entriesWithAction(EInvoicingSnapshotBackfillAction::UNDETERMINABLE), false)
            ),
            ['contao' => new ContaoContext(self::LOG_CONTEXT_SOURCE, ContaoContext::GENERAL)]
        );
    }

    /**
     * Fehlereintrag, wenn die Werte einer Bestellung bei einem Lauf mit
     * `--execute` nicht abgeleitet werden konnten.
     *
     * @param string|null $orderNumber `null`, wenn die Bestellnummer nicht bekannt ist
     */
    public function logDerivationFailure(int $orderId, ?string $orderNumber, \Throwable $throwable): void
    {
        $this->logFailure($orderId, $orderNumber, 'deriving the snapshot values', $throwable);
    }

    public function logWriteFailure(int $orderId, string $orderNumber, \Throwable $throwable): void
    {
        $this->logFailure($orderId, $orderNumber, 'writing', $throwable);
    }

    /**
     * Hinweis für einen Lauf mit `--execute` ohne Callback des Hooks
     * `UNIT_CODE_HOOK`.
     */
    public function logMissingUnitCodeHookListener(): void
    {
        $this->contaoLogger->warning(
            sprintf(
                'MERCONIS E-INVOICING: The e-invoicing snapshot backfill runs with --execute, but no listener is registered for the Merconis hook "%s". Unit codes are derived from the product field only; vendor unit data is not used. Unit codes added now are never overwritten by a later run.',
                self::UNIT_CODE_HOOK
            ),
            ['contao' => new ContaoContext(self::LOG_CONTEXT_SOURCE, ContaoContext::GENERAL)]
        );
    }

    private function logFailure(int $orderId, ?string $orderNumber, string $failedStep, \Throwable $throwable): void
    {
        $this->contaoLogger->error(
            sprintf(
                'MERCONIS E-INVOICING: Backfilling the e-invoicing snapshot of %s failed while %s. No value was written for this order. Reason: %s',
                $orderNumber !== null && $orderNumber !== ''
                    ? sprintf('order "%s" (ID %d)', $orderNumber, $orderId)
                    : sprintf('the order with the ID %d', $orderId),
                $failedStep,
                $throwable->getMessage()
            ),
            ['contao' => new ContaoContext(self::LOG_CONTEXT_SOURCE, ContaoContext::ERROR)]
        );
    }

    /**
     * @param array<string, mixed> $order
     * @param array{
     *   taxCountry: string,
     *   isVatExempt: bool,
     *   isEuCountry: bool,
     *   vatExemptionStatus: string
     * } $taxContext
     * @param array<string, mixed>                  $shopSettings
     * @param list<EInvoicingSnapshotBackfillEntry> $entries
     * @param array<string, string>                 $orderColumnsToAdd
     */
    private function planOrderValues(array $order, array $taxContext, array $shopSettings, array &$entries, array &$orderColumnsToAdd): void
    {
        $derivedValues = $this->snapshotDeriver->deriveOrderValues(
            $order,
            (int) ($order['paymentMethod_id'] ?? 0),
            (int) ($order['customerNr'] ?? 0),
            $taxContext,
            $shopSettings
        );

        foreach ([
            EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_COLUMN => 'the payment method has no payment means code',
            EInvoicingSnapshotFields::ORDER_TAX_COUNTRY_COLUMN => 'no tax country could be derived',
            EInvoicingSnapshotFields::ORDER_VAT_EXEMPTION_STATUS_COLUMN => 'no VAT exemption status could be derived',
        ] as $column => $undeterminableNote) {
            $this->planOrderValue($order, $column, $derivedValues[$column] ?? null, $undeterminableNote, $entries, $orderColumnsToAdd);
        }

        foreach ([
            EInvoicingSnapshotFields::ORDER_SHIPPING_TAX_CATEGORY_COLUMN => 'shippingMethod_amount',
            EInvoicingSnapshotFields::ORDER_PAYMENT_TAX_CATEGORY_COLUMN => 'paymentMethod_amount',
        ] as $column => $amountColumn) {
            if (
                $this->optionalString($order[$column] ?? null) === null
                && ($derivedValues[$column] ?? null) === null
                && !$this->isPositiveAmount($order[$amountColumn] ?? null)
            ) {
                $entries[] = new EInvoicingSnapshotBackfillEntry(
                    self::ORDER_SCOPE,
                    $column,
                    null,
                    null,
                    EInvoicingSnapshotBackfillAction::NOT_REQUIRED,
                    'no charge amount'
                );
                continue;
            }

            $this->planOrderValue(
                $order,
                $column,
                $derivedValues[$column] ?? null,
                'tax category not determinable (rule 6) or no tax entry for the charge',
                $entries,
                $orderColumnsToAdd
            );
        }

        $effectiveMeansCode = EInvoicingCodeLists::normalizeCode(
            $order[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_COLUMN] ?? null
        ) ?? $derivedValues[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_COLUMN] ?? null;

        if ($effectiveMeansCode === EInvoicingCodeLists::SEPA_DIRECT_DEBIT_CODE) {
            $this->planSepaValues($order, $derivedValues, $entries, $orderColumnsToAdd);
        }
    }

    /**
     * Paarregel (`spec/product/08-e-invoicing.md`, Abschnitt "SEPA-Lastschrift"):
     * Mandatsreferenz und Käufer-IBAN werden nur gemeinsam und nur als
     * vollständiges Paar ergänzt. Ein unvollständiges Paar bleibt unverändert;
     * die Erzeugung liest dann beide Werte vom Mitglied.
     *
     * @param array<string, mixed>                  $order
     * @param array<string, string|null>            $derivedValues
     * @param list<EInvoicingSnapshotBackfillEntry> $entries
     * @param array<string, string>                 $orderColumnsToAdd
     */
    private function planSepaValues(array $order, array $derivedValues, array &$entries, array &$orderColumnsToAdd): void
    {
        $pairColumns = [
            EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_COLUMN,
            EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_COLUMN,
        ];
        $existingPair = [];
        $derivedPair = [];

        foreach ($pairColumns as $pairColumn) {
            $existingPair[$pairColumn] = $this->optionalString($order[$pairColumn] ?? null);
            $derivedPair[$pairColumn] = $derivedValues[$pairColumn] ?? null;
        }

        $existingPairCount = count(array_filter($existingPair, static fn (?string $value): bool => $value !== null));
        $derivedPairIsComplete = !in_array(null, $derivedPair, true);

        foreach ($pairColumns as $pairColumn) {
            if ($existingPair[$pairColumn] !== null) {
                $action = EInvoicingSnapshotBackfillAction::KEEP;
                $note = '';
            } elseif ($existingPairCount > 0) {
                $action = EInvoicingSnapshotBackfillAction::UNDETERMINABLE;
                $note = 'incomplete pair in the snapshot is left unchanged; the generation takes both values from the member (pair rule)';
            } elseif ($derivedPairIsComplete) {
                $action = EInvoicingSnapshotBackfillAction::ADD;
                $note = '';
                $orderColumnsToAdd[$pairColumn] = (string) $derivedPair[$pairColumn];
            } else {
                $action = EInvoicingSnapshotBackfillAction::UNDETERMINABLE;
                $note = 'the member has no complete pair of mandate reference and IBAN (pair rule)';
            }

            $entries[] = new EInvoicingSnapshotBackfillEntry(
                self::ORDER_SCOPE,
                $pairColumn,
                $existingPair[$pairColumn],
                $derivedPair[$pairColumn],
                $action,
                $note
            );
        }

        $this->planOrderValue(
            $order,
            EInvoicingSnapshotFields::ORDER_CREDITOR_ID_COLUMN,
            $derivedValues[EInvoicingSnapshotFields::ORDER_CREDITOR_ID_COLUMN] ?? null,
            'no creditor ID in the shop settings',
            $entries,
            $orderColumnsToAdd
        );
    }

    /**
     * @param array<string, mixed>                  $order
     * @param list<EInvoicingSnapshotBackfillEntry> $entries
     * @param array<string, string>                 $orderColumnsToAdd
     */
    private function planOrderValue(
        array $order,
        string $column,
        ?string $derivedValue,
        string $undeterminableNote,
        array &$entries,
        array &$orderColumnsToAdd,
    ): void {
        $entry = $this->planValue(
            self::ORDER_SCOPE,
            $column,
            $this->optionalString($order[$column] ?? null),
            $this->optionalString($derivedValue),
            $undeterminableNote
        );

        if ($entry->action === EInvoicingSnapshotBackfillAction::ADD) {
            $orderColumnsToAdd[$column] = (string) $entry->derivedValue;
        }

        $entries[] = $entry;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $order
     * @param array{
     *   taxCountry: string,
     *   isVatExempt: bool,
     *   isEuCountry: bool,
     *   vatExemptionStatus: string
     * } $taxContext
     * @param list<EInvoicingSnapshotBackfillEntry> $entries
     *
     * @return array<string, mixed>|null Vollständiges `extendedInfo` mit den ergänzten Werten; `null`, wenn nichts zu ergänzen ist
     */
    private function planItemValues(int $itemPosition, array $item, array $order, array $taxContext, array &$entries): ?array
    {
        $scope = sprintf('item %d (%s)', $itemPosition, (string) ($item['artNr'] ?? ''));
        $extendedInfo = is_array($item['extendedInfo'] ?? null) ? $item['extendedInfo'] : [];
        $extendedInfoToWrite = $extendedInfo;
        $hasValuesToAdd = false;
        $itemTaxValues = $this->snapshotDeriver->deriveItemTaxValues(
            (int) ($item['taxClass'] ?? 0),
            $item['taxPercentage'] ?? null,
            $taxContext
        );

        foreach ($itemTaxValues as $extendedInfoKey => $derivedValue) {
            $existingValue = $this->optionalString($extendedInfo[$extendedInfoKey] ?? null);

            if (
                $extendedInfoKey !== EInvoicingSnapshotFields::ITEM_TAX_CATEGORY_CODE
                && $existingValue === null
                && $derivedValue === null
            ) {
                continue;
            }

            $entry = $this->planValue(
                $scope,
                $extendedInfoKey,
                $existingValue,
                $derivedValue,
                'tax category not determinable (rule 6); the e-invoice of this order keeps failing'
            );
            $entries[] = $entry;

            if ($entry->action === EInvoicingSnapshotBackfillAction::ADD) {
                $extendedInfoToWrite[$extendedInfoKey] = $entry->derivedValue;
                $hasValuesToAdd = true;
            }
        }

        $unitCodeDerivation = $this->deriveItemUnitCode($item, $order);
        $unitCodeEntry = $this->planValue(
            $scope,
            EInvoicingSnapshotFields::ITEM_UNIT_CODE,
            $this->optionalString($extendedInfo[EInvoicingSnapshotFields::ITEM_UNIT_CODE] ?? null),
            $unitCodeDerivation->unitCode,
            '',
            $this->formatUnitCodeNote($unitCodeDerivation)
        );
        $entries[] = $unitCodeEntry;

        if ($unitCodeEntry->action === EInvoicingSnapshotBackfillAction::ADD) {
            $extendedInfoToWrite[EInvoicingSnapshotFields::ITEM_UNIT_CODE] = $unitCodeEntry->derivedValue;
            $hasValuesToAdd = true;
        }

        return $hasValuesToAdd ? $extendedInfoToWrite : null;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $order
     */
    private function deriveItemUnitCode(array $item, array $order): EInvoicingUnitCodeDerivation
    {
        $productId = ls_shop_generalHelper::splitProductVariantID((string) ($item['productVariantID'] ?? ''))['productID'];
        $unitCodeDerivation = $this->snapshotDeriver->deriveProductUnitCode(is_numeric($productId) ? (int) $productId : 0);
        $hookCallbacks = $this->unitCodeHookCallbacks();

        if ($hookCallbacks === []) {
            return $unitCodeDerivation;
        }

        $systemAdapter = $this->framework->getAdapter(System::class);

        foreach ($hookCallbacks as $hookCallback) {
            $hookObject = $systemAdapter->importStatic($hookCallback[0]);
            $unitCodeDerivation = $hookObject->{$hookCallback[1]}($unitCodeDerivation, $item, $order);
        }

        return $unitCodeDerivation;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function unitCodeHookCallbacks(): array
    {
        $hookCallbacks = $GLOBALS['MERCONIS_HOOKS'][self::UNIT_CODE_HOOK] ?? [];

        return is_array($hookCallbacks) ? $hookCallbacks : [];
    }

    private function planValue(
        string $scope,
        string $field,
        ?string $existingValue,
        ?string $derivedValue,
        string $undeterminableNote,
        string $note = '',
    ): EInvoicingSnapshotBackfillEntry {
        if ($existingValue !== null) {
            return new EInvoicingSnapshotBackfillEntry($scope, $field, $existingValue, $derivedValue, EInvoicingSnapshotBackfillAction::KEEP, $note);
        }

        if ($derivedValue !== null && $derivedValue !== '') {
            return new EInvoicingSnapshotBackfillEntry($scope, $field, null, $derivedValue, EInvoicingSnapshotBackfillAction::ADD, $note);
        }

        return new EInvoicingSnapshotBackfillEntry(
            $scope,
            $field,
            null,
            null,
            EInvoicingSnapshotBackfillAction::UNDETERMINABLE,
            $undeterminableNote
        );
    }

    private function formatUnitCodeNote(EInvoicingUnitCodeDerivation $unitCodeDerivation): string
    {
        $note = ($unitCodeDerivation->reflectsCurrentData ? '[CURRENT DATA, NOT ORDER TIME] ' : '')
            . 'origin: ' . $unitCodeDerivation->origin;

        if ($unitCodeDerivation->sourceUnit !== '') {
            $note .= '; source unit: ' . $unitCodeDerivation->sourceUnit;
        }

        return $note;
    }

    /**
     * @param list<EInvoicingSnapshotBackfillEntry> $entries
     */
    private function formatEntriesForLog(array $entries, bool $withValues): string
    {
        if ($entries === []) {
            return '(none)';
        }

        return implode(', ', array_map(
            static function (EInvoicingSnapshotBackfillEntry $entry) use ($withValues): string {
                $formattedEntry = $entry->scope . ' ' . $entry->field;

                if ($withValues) {
                    $formattedEntry .= ' = "' . $entry->derivedValue . '"';
                }

                return $entry->note !== '' ? $formattedEntry . ' (' . $entry->note . ')' : $formattedEntry;
            },
            $entries
        ));
    }

    private function optionalString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $normalizedValue = trim((string) $value);

        return $normalizedValue === '' ? null : $normalizedValue;
    }

    private function isPositiveAmount(mixed $value): bool
    {
        if (!is_scalar($value)) {
            return false;
        }

        $normalizedValue = str_replace(',', '.', trim((string) $value));

        return is_numeric($normalizedValue) && (float) $normalizedValue > 0.0;
    }
}
