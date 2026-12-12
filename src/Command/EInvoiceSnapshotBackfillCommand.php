<?php

declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Command;

use Contao\CoreBundle\Framework\ContaoFramework;
use LeadingSystems\MerconisBundle\EInvoicing\Snapshot\EInvoicingSnapshotBackfillAction;
use LeadingSystems\MerconisBundle\EInvoicing\Snapshot\EInvoicingSnapshotBackfiller;
use LeadingSystems\MerconisBundle\EInvoicing\Snapshot\EInvoicingSnapshotBackfillOrderRepository;
use LeadingSystems\MerconisBundle\EInvoicing\Snapshot\EInvoicingSnapshotBackfillPlan;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\FormatterHelper;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Snapshot-Nachtrag für ausdrücklich ausgewählte Bestellungen (Patch Session
 * 022, Debugging 0046, Lösungsweg 7). Ohne `--execute` ist der Lauf ein
 * Trockenlauf und schreibt nichts. Jede Bestellung wird für sich in einer
 * Transaktion geschrieben; scheitert sie, laufen die übrigen weiter.
 *
 * Ohne Callback des Hooks `EInvoicingSnapshotBackfiller::UNIT_CODE_HOOK`
 * warnt der Befehl nur und verweigert das Schreiben nicht, weil ein Shop
 * ohne Bundle, das den Hook bedient, den Einheitencode regulär aus dem
 * Produktfeld bezieht.
 */
final class EInvoiceSnapshotBackfillCommand extends Command
{
    protected static $defaultName = 'merconis:einvoice:backfill-snapshot';

    private const ORDER_SUCCEEDED = 'succeeded';

    private const ORDER_FAILED = 'failed';

    private const ORDER_WRITTEN_WITHOUT_LOG_ENTRY = 'written without log entry';

    public function __construct(
        private readonly EInvoicingSnapshotBackfiller $snapshotBackfiller,
        private readonly EInvoicingSnapshotBackfillOrderRepository $orderRepository,
        private readonly ContaoFramework $framework,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Backfills missing e-invoicing snapshot values of selected Merconis orders (dry run unless --execute is given).')
            ->addOption(
                'order-number',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Backend-visible order number of an order to process. Can be repeated.'
            )
            ->addOption(
                'order-id',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Database ID of an order to process. Can be repeated.'
            )
            ->addOption(
                'execute',
                null,
                InputOption::VALUE_NONE,
                'Write the missing values. Without this option the command only shows what it would write.'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $orderSelections = $this->collectOrderSelections($input);

        if ($orderSelections === []) {
            $output->writeln('<error>No order selected. Pass at least one --order-number or --order-id.</error>');

            return Command::FAILURE;
        }

        $this->framework->initialize();

        $isExecution = (bool) $input->getOption('execute');
        $shopSettings = is_array($GLOBALS['TL_CONFIG'] ?? null) ? $GLOBALS['TL_CONFIG'] : [];
        $hasUnitCodeHookListener = $this->snapshotBackfiller->hasUnitCodeHookListener();
        $failedOrderCount = 0;
        $ordersWrittenWithoutLogEntryCount = 0;
        $handledSelectionKeys = [];

        $output->writeln($isExecution
            ? 'Mode: execution. Missing values are written.'
            : 'Mode: dry run. Nothing is written; pass --execute to write the missing values.');

        if (!$hasUnitCodeHookListener) {
            $this->writeMissingUnitCodeHookListenerWarning($output);

            if ($isExecution) {
                $this->snapshotBackfiller->logMissingUnitCodeHookListener();
            }
        }

        foreach ($orderSelections as $orderSelection) {
            $output->writeln('');

            $selectionKey = $orderSelection['orderId'] !== null
                ? 'id:' . $orderSelection['orderId']
                : 'not found:' . $orderSelection['label'];

            if (isset($handledSelectionKeys[$selectionKey])) {
                $output->writeln(sprintf('Order %s: selected more than once, processed only once.', OutputFormatter::escape($orderSelection['label'])));
                continue;
            }

            $handledSelectionKeys[$selectionKey] = true;

            if ($orderSelection['orderId'] === null) {
                $output->writeln(sprintf('<error>Order %s: not found.</error>', OutputFormatter::escape($orderSelection['label'])));
                ++$failedOrderCount;
                continue;
            }

            $orderOutcome = $this->processOrder($orderSelection['orderId'], $orderSelection, $shopSettings, $isExecution, $output);

            if ($orderOutcome === self::ORDER_FAILED) {
                ++$failedOrderCount;
            } elseif ($orderOutcome === self::ORDER_WRITTEN_WITHOUT_LOG_ENTRY) {
                ++$ordersWrittenWithoutLogEntryCount;
            }
        }

        $output->writeln('');

        if (!$hasUnitCodeHookListener) {
            $this->writeMissingUnitCodeHookListenerWarning($output);
        }

        if ($ordersWrittenWithoutLogEntryCount > 0) {
            $output->writeln(sprintf(
                '<error>%d order(s) were written and marked as backfilled, but their system log entry is missing. Keep the console output above as the record of the added values.</error>',
                $ordersWrittenWithoutLogEntryCount
            ));
        }

        if ($failedOrderCount > 0) {
            $output->writeln(sprintf('<error>%d of %d selected order(s) failed.</error>', $failedOrderCount, count($handledSelectionKeys)));
        }

        if ($failedOrderCount > 0 || $ordersWrittenWithoutLogEntryCount > 0) {
            return Command::FAILURE;
        }

        $output->writeln($isExecution ? 'Backfill finished.' : 'Dry run finished. Nothing was written.');

        return Command::SUCCESS;
    }

    /**
     * @param array{label: string, orderId: int|null, orderNumber: string|null} $orderSelection
     * @param array<string, mixed>                                              $shopSettings
     *
     * @return string Eine der Konstanten `ORDER_*`
     */
    private function processOrder(int $orderId, array $orderSelection, array $shopSettings, bool $isExecution, OutputInterface $output): string
    {
        try {
            $plan = $this->snapshotBackfiller->plan($orderId, $shopSettings);
        } catch (Throwable $throwable) {
            $output->writeln(sprintf(
                '<error>Order %s (ID %d): the snapshot values could not be derived, no value was written for this order: %s</error>',
                OutputFormatter::escape($orderSelection['label']),
                $orderId,
                OutputFormatter::escape($throwable->getMessage())
            ));

            if ($isExecution) {
                $this->logOrderFailure(
                    function () use ($orderId, $orderSelection, $throwable): void {
                        $this->snapshotBackfiller->logDerivationFailure($orderId, $orderSelection['orderNumber'], $throwable);
                    },
                    $orderSelection['label'],
                    $orderId,
                    $output
                );
            }

            return self::ORDER_FAILED;
        }

        $output->writeln(sprintf('Order %s (ID %d)', OutputFormatter::escape($plan->orderNumber), $plan->orderId));
        $this->renderPlan($plan, $output);

        if (!$isExecution) {
            $output->writeln($plan->hasValuesToAdd()
                ? sprintf('Would add %d value(s).', count($plan->entriesWithAction(EInvoicingSnapshotBackfillAction::ADD)))
                : 'Nothing to add.');

            return self::ORDER_SUCCEEDED;
        }

        if (!$plan->hasValuesToAdd()) {
            $output->writeln('Nothing to add; the order is unchanged.');

            return self::ORDER_SUCCEEDED;
        }

        try {
            $this->snapshotBackfiller->write($plan, $this->clock->now()->getTimestamp());
        } catch (Throwable $throwable) {
            $output->writeln(sprintf(
                '<error>Order %s (ID %d): writing failed, no value was written for this order: %s</error>',
                OutputFormatter::escape($plan->orderNumber),
                $plan->orderId,
                OutputFormatter::escape($throwable->getMessage())
            ));
            $this->logOrderFailure(
                function () use ($plan, $throwable): void {
                    $this->snapshotBackfiller->logWriteFailure($plan->orderId, $plan->orderNumber, $throwable);
                },
                $plan->orderNumber,
                $plan->orderId,
                $output
            );

            return self::ORDER_FAILED;
        }

        $output->writeln(sprintf(
            'Added %d value(s) and marked the order as backfilled.',
            count($plan->entriesWithAction(EInvoicingSnapshotBackfillAction::ADD))
        ));

        try {
            $this->snapshotBackfiller->logBackfill($plan);
        } catch (Throwable $throwable) {
            $output->writeln(sprintf(
                '<error>Order %s (ID %d): the values were written, but the system log entry could not be written: %s</error>',
                OutputFormatter::escape($plan->orderNumber),
                $plan->orderId,
                OutputFormatter::escape($throwable->getMessage())
            ));

            return self::ORDER_WRITTEN_WITHOUT_LOG_ENTRY;
        }

        return self::ORDER_SUCCEEDED;
    }

    /**
     * Schreibt den Fehlereintrag einer gescheiterten Bestellung ins
     * Systemprotokoll. Wirft dabei ein Log-Handler, meldet die Konsole das, und
     * die übrigen Bestellungen werden weiter verarbeitet; die Bestellung bleibt
     * gescheitert.
     *
     * @param \Closure(): void $writeFailureLogEntry
     */
    private function logOrderFailure(\Closure $writeFailureLogEntry, string $orderLabel, int $orderId, OutputInterface $output): void
    {
        try {
            $writeFailureLogEntry();
        } catch (Throwable $logThrowable) {
            $output->writeln(sprintf(
                '<error>Order %s (ID %d): the failure could not be written to the system log: %s</error>',
                OutputFormatter::escape($orderLabel),
                $orderId,
                OutputFormatter::escape($logThrowable->getMessage())
            ));
        }
    }

    private function writeMissingUnitCodeHookListenerWarning(OutputInterface $output): void
    {
        $output->writeln((new FormatterHelper())->formatBlock(
            [
                sprintf('WARNING: No listener is registered for the Merconis hook "%s".', EInvoicingSnapshotBackfiller::UNIT_CODE_HOOK),
                'Unit codes are derived from the product field only; vendor offers and Horn unit data are not used.',
                'Unit codes added with --execute are never overwritten by a later run.',
                'If a bundle provides this hook (e.g. merconis-custom-shk-sep), rebuild the Contao cache first.',
            ],
            'fg=black;bg=yellow',
            true
        ));
    }

    private function renderPlan(EInvoicingSnapshotBackfillPlan $plan, OutputInterface $output): void
    {
        $table = new Table($output);
        $table->setHeaders(['Scope', 'Field', 'Existing', 'Derived', 'Action', 'Note']);

        foreach ($plan->entries as $entry) {
            $table->addRow([
                OutputFormatter::escape($entry->scope),
                $entry->field,
                OutputFormatter::escape($entry->existingValue ?? ''),
                OutputFormatter::escape($entry->derivedValue ?? ''),
                $entry->action->value,
                OutputFormatter::escape($entry->note),
            ]);
        }

        $table->render();
    }

    /**
     * Bestellnummern und IDs in der Reihenfolge der Eingabe, je mit der
     * gefundenen ID oder `null` und der Bestellnummer, sofern nach ihr
     * ausgewählt wurde.
     *
     * @return list<array{label: string, orderId: int|null, orderNumber: string|null}>
     */
    private function collectOrderSelections(InputInterface $input): array
    {
        $orderSelections = [];

        foreach ((array) $input->getOption('order-number') as $orderNumber) {
            $orderNumber = trim((string) $orderNumber);

            if ($orderNumber !== '') {
                $orderSelections[] = [
                    'label' => $orderNumber,
                    'orderId' => $this->orderRepository->findOrderIdByOrderNumber($orderNumber),
                    'orderNumber' => $orderNumber,
                ];
            }
        }

        foreach ((array) $input->getOption('order-id') as $orderIdOption) {
            $orderIdOption = trim((string) $orderIdOption);

            if ($orderIdOption === '') {
                continue;
            }

            $orderSelections[] = [
                'label' => 'ID ' . $orderIdOption,
                'orderId' => ctype_digit($orderIdOption) ? $this->orderRepository->findOrderIdById((int) $orderIdOption) : null,
                'orderNumber' => null,
            ];
        }

        return $orderSelections;
    }
}
