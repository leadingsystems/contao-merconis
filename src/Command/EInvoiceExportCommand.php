<?php

declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Command;

use LeadingSystems\MerconisBundle\EInvoicing\Model\InvoiceNumberResolution;
use LeadingSystems\MerconisBundle\EInvoicing\Model\InvoiceNumberResolutionOutcome;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SentInvoiceMessage;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingDocumentWriter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFailureReporter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\InvoiceNumberResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\OrderEInvoicingDocumentGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingEntryPoint;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Manuelle Erzeugung einer E-Rechnung (`spec/product/27-e-invoicing.md`,
 * Abschnitte 3.6 und 3.8). Abbrüche bei der Ermittlung der Rechnungsnummer
 * sind Bedienhinweise: nur Console-Ausgabe, kein Systemprotokoll, keine
 * Händlerbenachrichtigung.
 */
final class EInvoiceExportCommand extends Command
{
    private const DEFAULT_OUTPUT_DIRECTORY = 'files/einvoice-export';

    private const SENT_AT_FORMAT = 'Y-m-d H:i:s';

    protected static $defaultName = 'merconis:einvoice:export';

    public function __construct(
        private readonly InvoiceNumberResolver $invoiceNumberResolver,
        private readonly OrderEInvoicingDocumentGenerator $documentGenerator,
        private readonly EInvoicingDocumentWriter $documentWriter,
        private readonly EInvoicingFailureReporter $failureReporter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Exports a ZUGFeRD e-invoice for a Merconis order.')
            ->setHelp(<<<'HELP'
                Generates the e-invoice (XML and ZUGFeRD hybrid PDF) of an order, e.g. after the generation
                failed when the invoice message was sent. The command does not assign an invoice number and
                does not continue the counter of the message type.

                Call variants:

                  <info>%command.name% <order-number></info>
                    Regeneration. The invoice number is the one assigned when the invoice message
                    was sent (message type whose message models assign the e-invoicing script as
                    dynamic attachment).

                  <info>%command.name% <order-number> --invoice-number=<number></info>
                    Explicitly passed invoice number. Required if the invoice message was sent
                    without an invoice number (counter disabled); you are then responsible for a
                    correct and unique invoice number. Allowed with the assigned number to
                    deliberately regenerate an e-invoice that was already attached to the message.
                    A number that differs from the assigned one is rejected.

                  <info>%command.name% <order-number> --message-type=<ID></info>
                    Selects the e-invoicing message type if invoice messages of several such
                    message types were sent for the order.

                  <info>%command.name% <order-number> --evaluation</info>
                    Setup mode for evaluating the e-invoice without a valid invoice number. The
                    order number is used as invoice number; sent messages are not evaluated.
                    Cannot be combined with --invoice-number or --message-type.

                If no invoice number can be determined (e.g. no invoice message sent yet), the command
                aborts with a hint and a non-zero exit code. Such hints are not written to the system
                log and do not notify the merchant. Generation errors are logged as before.
                HELP)
            ->addArgument(
                'order-number',
                InputArgument::REQUIRED,
                'Backend-visible order number.'
            )
            ->addOption(
                'invoice-number',
                null,
                InputOption::VALUE_REQUIRED,
                'Invoice number to embed into the document. Required if the invoice message was sent without an invoice number; otherwise it must match the assigned invoice number.'
            )
            ->addOption(
                'message-type',
                null,
                InputOption::VALUE_REQUIRED,
                'ID of the e-invoicing message type, if invoice messages of several such message types were sent for the order.'
            )
            ->addOption(
                'evaluation',
                null,
                InputOption::VALUE_NONE,
                'Setup mode without a valid invoice number: uses the order number as invoice number.'
            )
            ->addOption(
                'output-dir',
                null,
                InputOption::VALUE_REQUIRED,
                'Target directory for the generated XML and PDF files.',
                self::DEFAULT_OUTPUT_DIRECTORY
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $orderNumber = trim((string) $input->getArgument('order-number'));
        $passedInvoiceNumber = $this->normalizeOptionValue($input->getOption('invoice-number'));
        $messageTypeOption = $this->normalizeOptionValue($input->getOption('message-type'));
        $outputDirectory = trim((string) $input->getOption('output-dir'));

        if ($messageTypeOption !== null && !$this->isPositiveInteger($messageTypeOption)) {
            $this->writeAbortLines($output, [sprintf(
                'The option --message-type expects the ID of a message type (positive integer), "%s" given.',
                $messageTypeOption
            )]);

            return Command::FAILURE;
        }

        try {
            $invoiceNumberResolution = $this->invoiceNumberResolver->resolve(
                $orderNumber,
                (bool) $input->getOption('evaluation'),
                $passedInvoiceNumber,
                $messageTypeOption !== null ? (int) $messageTypeOption : null
            );

            if ($invoiceNumberResolution->isAbort()) {
                $this->writeAbortLines($output, $this->buildAbortLines($invoiceNumberResolution));

                return Command::FAILURE;
            }

            $output->writeln('Order number: ' . $orderNumber);

            foreach ($this->buildResolutionLines($invoiceNumberResolution) as $resolutionLine) {
                $output->writeln($resolutionLine);
            }

            $generatedDocument = $this->documentGenerator->generateForOrderNumber(
                $orderNumber,
                (string) $invoiceNumberResolution->invoiceNumber,
                entryPoint: EInvoicingEntryPoint::MANUAL_GENERATION
            );

            $xmlPath = $this->documentWriter->writeXml($generatedDocument, $outputDirectory);
            $pdfPath = $this->documentWriter->writePdf($generatedDocument, $outputDirectory);
        } catch (Throwable $throwable) {
            $this->failureReporter->reportManualGenerationFailure($orderNumber, $throwable);

            $output->writeln(sprintf(
                '<error>Export failed for order "%s".</error>',
                OutputFormatter::escape($orderNumber)
            ));

            foreach ($this->failureReporter->formatFailureReasons($throwable) as $formattedFailureReason) {
                $output->writeln('<error>' . OutputFormatter::escape($formattedFailureReason) . '</error>');
            }

            return Command::FAILURE;
        }

        $output->writeln('Export completed successfully.');
        $output->writeln('XML: ' . $xmlPath);
        $output->writeln('PDF: ' . $pdfPath);

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function buildResolutionLines(InvoiceNumberResolution $invoiceNumberResolution): array
    {
        $invoiceNumber = (string) $invoiceNumberResolution->invoiceNumber;
        $sentInvoiceMessage = $invoiceNumberResolution->sentInvoiceMessage;

        return match ($invoiceNumberResolution->outcome) {
            InvoiceNumberResolutionOutcome::EVALUATION => [
                'Invoice number: ' . OutputFormatter::escape($invoiceNumber),
                '<comment>Evaluation mode: the order number is used as invoice number. This is NOT a valid invoice number.</comment>',
            ],
            InvoiceNumberResolutionOutcome::ASSIGNED_NUMBER => [
                'Invoice number: ' . OutputFormatter::escape($invoiceNumber) . ' (assigned when the invoice message was sent)',
                ...$this->buildSentInvoiceMessageLines($sentInvoiceMessage),
            ],
            InvoiceNumberResolutionOutcome::REGENERATION_OF_ATTACHED_EINVOICE => [
                'Invoice number: ' . OutputFormatter::escape($invoiceNumber) . ' (assigned when the invoice message was sent)',
                ...$this->buildSentInvoiceMessageLines($sentInvoiceMessage),
                '<comment>The e-invoice attached to the invoice message is generated again deliberately. Existing file: '
                . OutputFormatter::escape((string) $sentInvoiceMessage?->attachedEInvoicePath) . '</comment>',
            ],
            InvoiceNumberResolutionOutcome::PASSED_NUMBER_WITHOUT_COUNTER => [
                'Invoice number: ' . OutputFormatter::escape($invoiceNumber) . ' (passed with --invoice-number)',
                ...$this->buildSentInvoiceMessageLines($sentInvoiceMessage),
                '<comment>WARNING: The invoice message was sent without an invoice number. The invoice counter of the message type is not continued. '
                . 'The merchant is responsible for a correct and unique invoice number.</comment>',
            ],
            default => [],
        };
    }

    /**
     * @return list<string>
     */
    private function buildAbortLines(InvoiceNumberResolution $invoiceNumberResolution): array
    {
        $orderNumber = $invoiceNumberResolution->orderNumber;
        $sentInvoiceMessage = $invoiceNumberResolution->sentInvoiceMessage;

        return match ($invoiceNumberResolution->outcome) {
            InvoiceNumberResolutionOutcome::ABORT_EVALUATION_COMBINED_WITH_OPTIONS => [
                sprintf(
                    'The option --evaluation cannot be combined with %s.',
                    implode(' or ', $invoiceNumberResolution->conflictingOptions)
                ),
            ],
            InvoiceNumberResolutionOutcome::ABORT_NO_INVOICE_MESSAGE_SENT => [
                $invoiceNumberResolution->selectedMessageTypeId !== null
                    ? sprintf(
                        'No invoice message of the e-invoicing message type with ID %d has been sent for order "%s".',
                        $invoiceNumberResolution->selectedMessageTypeId,
                        $orderNumber
                    )
                    : sprintf('No invoice message has been sent for order "%s".', $orderNumber),
                'Send the invoice message regularly in the back end (orders); the invoice number is assigned there. '
                . 'An invoice number cannot be passed in this case. Use --evaluation to evaluate the e-invoice without a valid invoice number.',
            ],
            InvoiceNumberResolutionOutcome::ABORT_MULTIPLE_INVOICE_MESSAGE_TYPES => [
                sprintf(
                    'Invoice messages of several e-invoicing message types have been sent for order "%s". Select one with --message-type=<ID>:',
                    $orderNumber
                ),
                ...array_map(
                    fn (SentInvoiceMessage $candidate): string => sprintf(
                        '- %s: invoice number %s, sent on %s',
                        $this->formatMessageType($candidate),
                        $candidate->invoiceNumber ?? 'none',
                        $this->formatSentAt($candidate)
                    ),
                    $invoiceNumberResolution->candidates
                ),
            ],
            InvoiceNumberResolutionOutcome::ABORT_EINVOICE_ALREADY_ATTACHED => [
                sprintf(
                    'The invoice message %s for order "%s" was sent on %s with the e-invoice attached: %s',
                    $this->formatMessageType($sentInvoiceMessage),
                    $orderNumber,
                    $this->formatSentAt($sentInvoiceMessage),
                    (string) $sentInvoiceMessage?->attachedEInvoicePath
                ),
                sprintf(
                    'To generate it again deliberately, pass the assigned invoice number: --invoice-number=%s',
                    (string) $sentInvoiceMessage?->invoiceNumber
                ),
            ],
            InvoiceNumberResolutionOutcome::ABORT_NO_INVOICE_NUMBER_ASSIGNED => [
                sprintf(
                    'The invoice message %s for order "%s" was sent on %s without an invoice number (counter disabled).',
                    $this->formatMessageType($sentInvoiceMessage),
                    $orderNumber,
                    $this->formatSentAt($sentInvoiceMessage)
                ),
                'Pass the invoice number with --invoice-number=<number>. The invoice counter is not continued; '
                . 'the merchant is responsible for a correct and unique invoice number.',
            ],
            InvoiceNumberResolutionOutcome::ABORT_INVOICE_NUMBER_MISMATCH => [
                sprintf(
                    'The invoice number passed with --invoice-number ("%s") differs from the invoice number assigned when the invoice message %s for order "%s" was sent: %s',
                    (string) $invoiceNumberResolution->passedInvoiceNumber,
                    $this->formatMessageType($sentInvoiceMessage),
                    $orderNumber,
                    (string) $sentInvoiceMessage?->invoiceNumber
                ),
            ],
            default => [],
        };
    }

    /**
     * @return list<string>
     */
    private function buildSentInvoiceMessageLines(?SentInvoiceMessage $sentInvoiceMessage): array
    {
        return [
            'Message type: ' . OutputFormatter::escape($this->formatMessageType($sentInvoiceMessage)),
            'Sent on: ' . $this->formatSentAt($sentInvoiceMessage),
        ];
    }

    /**
     * Format wie in der Händlerbenachrichtigung: `<Bezeichnung> (<ID>)`
     * (`spec/product/27-e-invoicing.md`, Abschnitt 3.6, Regel 3).
     */
    private function formatMessageType(?SentInvoiceMessage $sentInvoiceMessage): string
    {
        if ($sentInvoiceMessage === null) {
            return 'n/a';
        }

        return sprintf(
            '%s (%d)',
            $sentInvoiceMessage->messageTypeTitle ?? 'title not available',
            $sentInvoiceMessage->messageTypeId
        );
    }

    private function formatSentAt(?SentInvoiceMessage $sentInvoiceMessage): string
    {
        return $sentInvoiceMessage !== null ? date(self::SENT_AT_FORMAT, $sentInvoiceMessage->sentAt) : 'n/a';
    }

    /**
     * @param list<string> $abortLines
     */
    private function writeAbortLines(OutputInterface $output, array $abortLines): void
    {
        foreach ($abortLines as $abortLine) {
            $output->writeln('<error>' . OutputFormatter::escape($abortLine) . '</error>');
        }
    }

    private function normalizeOptionValue(mixed $optionValue): ?string
    {
        if (!is_string($optionValue) || trim($optionValue) === '') {
            return null;
        }

        return trim($optionValue);
    }

    private function isPositiveInteger(string $value): bool
    {
        return ctype_digit($value) && (int) $value > 0;
    }
}
