<?php

declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Command;

use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingDocumentWriter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFailureReporter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\IssuedEInvoiceFinder;
use LeadingSystems\MerconisBundle\EInvoicing\Service\OrderEInvoicingDocumentGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingEntryPoint;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingOutputFormat;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Manuelle Erzeugung der E-Rechnung (`spec/product/27-e-invoicing.md`,
 * Abschnitt 3.6): ermittelt einen eigenen Rechnungsdatensatz mit dem
 * aktuellen Zeitpunkt als Rechnungsdatum und erzeugt daraus die Dateien
 * nach `--format`. Alle Dateien werden erst nach erfolgreicher Erzeugung
 * abgelegt. Wurde zur Bestellung bereits eine E-Rechnung versendet, erzeugt
 * der Befehl keine Datei.
 */
final class EInvoiceExportCommand extends Command
{
    private const DEFAULT_OUTPUT_DIRECTORY = 'files/einvoice-export';

    private const FORMAT_BOTH = 'both';

    protected static $defaultName = 'merconis:einvoice:export';

    public function __construct(
        private readonly OrderEInvoicingDocumentGenerator $documentGenerator,
        private readonly EInvoicingDocumentWriter $documentWriter,
        private readonly EInvoicingFailureReporter $failureReporter,
        private readonly ClockInterface $clock,
        private readonly IssuedEInvoiceFinder $issuedEInvoiceFinder,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Exports a ZUGFeRD e-invoice for a Merconis order.')
            ->addArgument(
                'order-number',
                InputArgument::REQUIRED,
                'Backend-visible order number.'
            )
            ->addOption(
                'invoice-number',
                null,
                InputOption::VALUE_REQUIRED,
                'Invoice number to embed into the document. To regenerate an e-invoice that failed during message dispatch, pass the invoice number assigned there. Defaults to the order number, which is intended for development and evaluation only.'
            )
            ->addOption(
                'format',
                null,
                InputOption::VALUE_REQUIRED,
                'Output format: "hybrid" (hybrid PDF only), "xml" (pure CII XML only) or "both" (both files).',
                self::FORMAT_BOTH
            )
            ->addOption(
                'output-dir',
                null,
                InputOption::VALUE_REQUIRED,
                'Target directory for the generated files.',
                self::DEFAULT_OUTPUT_DIRECTORY
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $orderNumber = trim((string) $input->getArgument('order-number'));
        $invoiceNumberOption = $input->getOption('invoice-number');
        $invoiceNumber = is_string($invoiceNumberOption) && trim($invoiceNumberOption) !== '' ? trim($invoiceNumberOption) : null;
        $outputDirectory = trim((string) $input->getOption('output-dir'));

        try {
            $outputFormats = $this->resolveOutputFormats($input->getOption('format'));
            $this->assertNoEInvoiceIssued($orderNumber);
            $invoiceRecord = $this->documentGenerator->buildInvoiceRecordForOrderNumber(
                $orderNumber,
                $invoiceNumber,
                $this->clock->now()
            );

            // Die Hybrid-Datei zuerst: Scheitert sie bei "both", ist noch nichts erzeugt
            // und kein Rückgriff auf die Mandatsdaten zurückgeschrieben.
            $hybridDocument = in_array(EInvoicingOutputFormat::HYBRID, $outputFormats, true)
                ? $this->documentGenerator->generateFromInvoiceRecord($invoiceRecord, null, EInvoicingEntryPoint::MANUAL_GENERATION)
                : null;
            $xmlDocument = in_array(EInvoicingOutputFormat::XML, $outputFormats, true)
                ? $this->documentGenerator->generateXmlFromInvoiceRecord($invoiceRecord, EInvoicingEntryPoint::MANUAL_GENERATION)
                : null;

            $xmlPath = $xmlDocument !== null ? $this->documentWriter->writeXml($xmlDocument, $outputDirectory) : null;
            $pdfPath = $hybridDocument !== null ? $this->documentWriter->writePdf($hybridDocument, $outputDirectory) : null;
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
        $output->writeln('Order number: ' . $orderNumber);
        $output->writeln('Invoice number: ' . $invoiceRecord->invoiceNumber);

        if ($xmlPath !== null) {
            $output->writeln('XML: ' . $xmlPath);
        }

        if ($pdfPath !== null) {
            $output->writeln('PDF: ' . $pdfPath);
        }

        return Command::SUCCESS;
    }

    /**
     * @return list<EInvoicingOutputFormat>
     *
     * @throws EInvoicingGenerationException Wert ist weder `hybrid`, `xml` noch `both`
     */
    private function resolveOutputFormats(mixed $formatOption): array
    {
        $format = is_string($formatOption) ? $formatOption : '';

        if ($format === self::FORMAT_BOTH) {
            return [EInvoicingOutputFormat::HYBRID, EInvoicingOutputFormat::XML];
        }

        $outputFormat = EInvoicingOutputFormat::tryFrom($format);

        if ($outputFormat === null) {
            throw new EInvoicingGenerationException([EInvoicingOutputFormat::invalidValueReason($format)]);
        }

        return [$outputFormat];
    }

    /**
     * Duplikatschutz (`spec/product/27-e-invoicing.md`, Abschnitt 3.6,
     * "Bereits ausgestellte Rechnung"): gilt unabhängig von
     * `--invoice-number` und `--format`.
     *
     * @throws EInvoicingGenerationException Zur Bestellung wurde bereits eine E-Rechnungs-Datei versendet
     */
    private function assertNoEInvoiceIssued(string $orderNumber): void
    {
        $issuedEInvoicePaths = $this->issuedEInvoiceFinder->findIssuedEInvoicePaths($orderNumber);

        if ($issuedEInvoicePaths !== []) {
            throw EInvoicingGenerationException::forReason(
                EInvoicingErrorCode::ALREADY_ISSUED,
                ['paths' => implode(', ', $issuedEInvoicePaths)]
            );
        }
    }
}
