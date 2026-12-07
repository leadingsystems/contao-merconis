<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Support;

require_once __DIR__ . '/EInvoicingFailureTestSupport.php';
require_once __DIR__ . '/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/EInvoicingTestServices.php';
require_once __DIR__ . '/../../src/Resources/contao/installerResources/merconisfiles/dynamicAttachmentFiles/dynamicAttachment_invoice_01.php';
require_once __DIR__ . '/../../pcf-migrations/002-deploy-dynamic-attachment-einvoice-script/dynamicAttachment_einvoice_01.php';

use Contao\BackendUser;
use Contao\Config;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\System;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\InvoiceMessageDispatchContext;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\InvoiceMessageDispatcher;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceRecordService;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingBackendFeedback;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingDocumentWriter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFailureReporter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFieldMappingResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingMessageTypeContext;
use LeadingSystems\MerconisBundle\EInvoicing\Service\IssuedEInvoiceFinder;
use LeadingSystems\MerconisBundle\EInvoicing\Service\OrderEInvoicingDocumentGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SepaMandateFallbackResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\VisibleInvoiceHtmlRenderer;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdDocumentGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdHybridPdfGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use Merconis\Core\dynamicAttachment_einvoice_01;
use Merconis\Core\dynamicAttachment_invoice_01;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use TCPDF;

/**
 * Aufgezeichnete Texte einer PDF-Erzeugung mit Position. Liegt außerhalb der
 * TCPDF-Instanz, weil TCPDF nach `Output()` seine Eigenschaften entfernt.
 */
final class PdfTextRecorder
{
    /**
     * @var list<array{method: string, x: float, y: float, text: string}>
     */
    public array $recordedTexts = [];

    /**
     * @return list<string>
     */
    public function texts(): array
    {
        return array_map(static fn (array $recordedText): string => $recordedText['text'], $this->recordedTexts);
    }

    /**
     * Wert in derselben Zeile wie die Beschriftung, an der angegebenen
     * x-Position; `null`, wenn es die Beschriftung nicht gibt.
     */
    public function valueInRowOf(string $label, float $valueX): ?string
    {
        foreach ($this->recordedTexts as $labelText) {
            if ($labelText['text'] !== $label) {
                continue;
            }

            foreach ($this->recordedTexts as $valueText) {
                if (abs($valueText['y'] - $labelText['y']) < 0.01 && abs($valueText['x'] - $valueX) < 0.01) {
                    return $valueText['text'];
                }
            }
        }

        return null;
    }
}

/**
 * TCPDF-Instanz, die jeden ausgegebenen Text mit Position aufzeichnet und
 * das Hintergrundbild auslässt. Aufgezeichnet werden nur die Aufrufe des
 * Scripts, nicht die internen Aufrufe von TCPDF.
 */
final class RecordingTcpdf extends TCPDF
{
    private PdfTextRecorder $recorder;

    private int $recordingDepth = 0;

    public function __construct(PdfTextRecorder $recorder)
    {
        parent::__construct(PDF_PAGE_ORIENTATION, PDF_UNIT, PDF_PAGE_FORMAT, true);

        $this->recorder = $recorder;
    }

    public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '', $stretch = 0, $ignore_min_height = false, $calign = 'T', $valign = 'M')
    {
        return $this->record(
            'Cell',
            (string) $txt,
            null,
            null,
            fn () => parent::Cell($w, $h, $txt, $border, $ln, $align, $fill, $link, $stretch, $ignore_min_height, $calign, $valign)
        );
    }

    public function MultiCell($w, $h, $txt, $border = 0, $align = 'J', $fill = false, $ln = 1, $x = null, $y = null, $reseth = true, $stretch = 0, $ishtml = false, $autopadding = true, $maxh = 0, $valign = 'T', $fitcell = false)
    {
        return $this->record(
            'MultiCell',
            (string) $txt,
            $x,
            $y,
            fn () => parent::MultiCell($w, $h, $txt, $border, $align, $fill, $ln, $x, $y, $reseth, $stretch, $ishtml, $autopadding, $maxh, $valign, $fitcell)
        );
    }

    public function writeHTMLCell($w, $h, $x, $y, $html = '', $border = 0, $ln = 0, $fill = false, $reseth = true, $align = '', $autopadding = true)
    {
        return $this->record(
            'writeHTMLCell',
            trim(strip_tags((string) $html)),
            $x,
            $y,
            fn () => parent::writeHTMLCell($w, $h, $x, $y, $html, $border, $ln, $fill, $reseth, $align, $autopadding)
        );
    }

    public function Image($file, $x = null, $y = null, $w = 0, $h = 0, $type = '', $link = '', $align = '', $resize = false, $dpi = 300, $palign = '', $ismask = false, $imgmask = false, $border = 0, $fitbox = false, $hidden = false, $fitonpage = false, $alt = false, $altimgs = [])
    {
        return false;
    }

    private function record(string $method, string $text, mixed $x, mixed $y, callable $draw): mixed
    {
        if ($this->recordingDepth === 0) {
            $this->recorder->recordedTexts[] = [
                'method' => $method,
                'x' => round(is_numeric($x) ? (float) $x : $this->GetX(), 2),
                'y' => round(is_numeric($y) ? (float) $y : $this->GetY(), 2),
                'text' => $text,
            ];
        }

        ++$this->recordingDepth;

        try {
            return $draw();
        } finally {
            --$this->recordingDepth;
        }
    }
}

/**
 * Standard-PDF-Rechnung des Pakets, die statt der TCPDF-Instanz des Scripts
 * eine aufzeichnende Instanz verwendet.
 */
final class RecordingStandardInvoiceScript extends dynamicAttachment_invoice_01
{
    public ?PdfTextRecorder $pdfTexts = null;

    protected function createPdf()
    {
        $this->pdfTexts = new PdfTextRecorder();

        return new RecordingTcpdf($this->pdfTexts);
    }

    public function usedInvoiceRecord(): ?SemanticInvoice
    {
        return (new \ReflectionProperty(dynamicAttachment_invoice_01::class, 'invoiceRecord'))->getValue($this);
    }
}

/**
 * Übersetzer für die Domain `contao_einvoicing`, der die
 * E-Rechnungs-Sprachdateien des Bundles liest und die angefragten Sprachen
 * aufzeichnet.
 */
final class EInvoicingTranslatorStub implements TranslatorInterface
{
    /**
     * @var list<string|null>
     */
    public array $requestedLocales = [];

    public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        $this->requestedLocales[] = $locale;

        if ($domain !== 'contao_einvoicing') {
            return $id;
        }

        $translationNode = ['lsShopEinvoicing' => $this->loadTranslations($locale ?? 'en')];

        foreach (explode('.', $id) as $key) {
            if (!is_array($translationNode) || !array_key_exists($key, $translationNode)) {
                return $id;
            }

            $translationNode = $translationNode[$key];
        }

        return is_string($translationNode) ? $translationNode : $id;
    }

    public function getLocale(): string
    {
        return 'en';
    }

    /**
     * @return array<string, mixed>
     */
    private function loadTranslations(string $language): array
    {
        $languageBackup = $GLOBALS['TL_LANG']['lsShopEinvoicing'] ?? null;

        require __DIR__ . '/../../src/Resources/contao/languages/' . $language . '/einvoicing.php';
        $translations = $GLOBALS['TL_LANG']['lsShopEinvoicing'];

        if ($languageBackup === null) {
            unset($GLOBALS['TL_LANG']['lsShopEinvoicing']);
        } else {
            $GLOBALS['TL_LANG']['lsShopEinvoicing'] = $languageBackup;
        }

        return $translations;
    }
}

final class RecordingLogger extends AbstractLogger
{
    /**
     * @var list<array{level: mixed, message: string}>
     */
    public array $records = [];

    public function log($level, $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message];
    }
}

/**
 * Umgebung für die Rechnungsscripts (Standard-PDF-Rechnung und
 * E-Rechnungs-Script) und den Console-Befehl ohne Contao-Datenbank: Die
 * Bestellung, Zahlungs- und Versandart und Steuersätze stammen aus einem
 * Fixture und können vor dem Lauf verändert werden; die
 * Grundeinstellungen liest die Schicht über `EInvoicingConfigStub`.
 * Ausgaben und Beschriftungen des Merconis-Core werden wie beim
 * Nachrichtenversand über `$GLOBALS` bereitgestellt.
 */
trait StandardInvoiceScriptTestEnvironment
{
    use EInvoicingTestServices;

    /**
     * @var array<string, mixed>
     */
    protected array $orderData = [];

    /**
     * @var array<string, mixed>
     */
    protected array $paymentMethod = [];

    /**
     * @var array<string, mixed>
     */
    protected array $shippingMethod = [];

    /**
     * @var array<int|string, array<string, mixed>>
     */
    protected array $taxRates = [];

    protected string $projectDir = '';

    protected EInvoicingTranslatorStub $translator;

    protected RecordingLogger $errorLogger;

    protected InvoiceRecordService $invoiceRecordService;

    protected OrderEInvoicingDocumentGenerator $orderDocumentGenerator;

    protected IssuedEInvoiceFinder $issuedEInvoiceFinder;

    /**
     * Abgelegte dynamische Anhänge (`dynamicAttachmentPaths`) je gesendeter
     * Nachricht zur Bestellung des Fixtures.
     *
     * @var list<list<string>>
     */
    protected array $sentMessageAttachmentPaths = [];

    protected EInvoicingRecordingFailureReporter $failureReporter;

    protected InvoiceMessageDispatchContext $dispatchContext;

    protected EInvoicingMessageTypeContext $messageTypeContext;

    protected InvoiceMessageDispatcher $invoiceMessageDispatcher;

    /**
     * Sprache des angemeldeten Backend-Benutzers für die Rückmeldung im
     * Backend; `null` ohne angemeldeten Backend-Benutzer.
     */
    protected ?string $backendUserLanguage = null;

    /**
     * Protokoll des Reporters und der Versandschleife (`tl_log`).
     */
    protected RecordingLogger $contaoLogger;

    /**
     * Cache-Verzeichnis der PDF/A-3-Erzeugung; ohne Angabe unter dem
     * Projektverzeichnis.
     */
    protected ?string $hybridPdfCacheDir = null;

    private mixed $previousContainer = null;

    private mixed $previousGlobals = null;

    protected function setUpStandardInvoiceScriptEnvironment(): void
    {
        $this->previousGlobals = [
            'TL_LANG' => $GLOBALS['TL_LANG'] ?? null,
            'TL_CONFIG' => $GLOBALS['TL_CONFIG'] ?? null,
            'merconis_globals' => $GLOBALS['merconis_globals'] ?? null,
        ];
        $this->previousContainer = (new \ReflectionProperty(System::class, 'objContainer'))->getValue();
        $this->projectDir = sys_get_temp_dir() . '/merconis-standard-invoice-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);
        EInvoicingLanguageFileLoaderStub::reset();

        $GLOBALS['TL_CONFIG']['dateFormat'] = 'd.m.Y';
        $GLOBALS['TL_CONFIG']['ls_shop_numDecimals'] = 2;
        $GLOBALS['TL_CONFIG']['ls_shop_currency'] = '€';
        $GLOBALS['TL_CONFIG']['ls_shop_ownVATID'] = 'DE123456789';
        $GLOBALS['merconis_globals']['ls_shop_decimalsSeparator'] = ',';
        $GLOBALS['merconis_globals']['ls_shop_thousandsSeparator'] = '.';
        $this->loadCoreLabels('de');
    }

    protected function tearDownStandardInvoiceScriptEnvironment(): void
    {
        foreach ($this->previousGlobals as $globalName => $previousValue) {
            if ($previousValue === null) {
                unset($GLOBALS[$globalName]);
            } else {
                $GLOBALS[$globalName] = $previousValue;
            }
        }

        (new \ReflectionProperty(System::class, 'objContainer'))->setValue(null, $this->previousContainer);
        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingConfigStub::$values = [];
        $this->removeDirectory($this->projectDir);
    }

    protected function loadFixture(string $fixtureId): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);

        $this->orderData = $orderData;
        $this->paymentMethod = $paymentMethod;
        $this->shippingMethod = $shippingMethod;
        $this->taxRates = $taxRates;
        EInvoicingConfigStub::$values = $shopSettings;
    }

    /**
     * Beschriftungen des Merconis-Core in der Sprache der Nachricht, wie sie
     * `ls_shop_orderMessages::sendMessages()` vor der Erzeugung der Anhänge lädt.
     */
    protected function loadCoreLabels(string $language): void
    {
        require __DIR__ . '/../../src/Resources/contao/languages/' . $language . '/default.php';
    }

    /**
     * Baut den Service der Schicht und den Container, aus dem das Script ihn
     * bezieht, mit dem aktuellen Stand von Bestellung und Grundeinstellungen.
     */
    protected function bootScriptContainer(string|ClockInterface $now = '2026-12-03 10:00:00'): void
    {
        $clock = $now instanceof ClockInterface ? $now : new MockClock(new DateTimeImmutable($now));
        $framework = EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class));
        $connection = $this->createOrderConnection();
        $this->orderDocumentGenerator = $this->createOrderDocumentGenerator($framework, $connection);
        $this->issuedEInvoiceFinder = new IssuedEInvoiceFinder($connection);
        $this->dispatchContext = new InvoiceMessageDispatchContext();
        $this->messageTypeContext = new EInvoicingMessageTypeContext();
        $this->invoiceRecordService = new InvoiceRecordService(
            $this->orderDocumentGenerator,
            $clock,
            $this->dispatchContext
        );
        $this->translator = new EInvoicingTranslatorStub();
        $this->errorLogger = new RecordingLogger();
        $this->contaoLogger = new RecordingLogger();
        $failureReasonFormatter = new EInvoicingFailureReasonFormatter($framework);
        $this->failureReporter = new EInvoicingRecordingFailureReporter(
            $framework,
            $this->contaoLogger,
            $failureReasonFormatter,
            $this->messageTypeContext,
            $connection,
            $this->dispatchContext,
            EInvoicingFailureTestSupport::createNotificationThrottle($clock)
        );
        $backendUserToken = $this->createMock(TokenInterface::class);
        $backendUserToken
            ->method('getUser')
            ->willReturnCallback(fn (): ?BackendUser => $this->backendUserLanguage === null
                ? null
                : EInvoicingFailureTestSupport::createBackendUser($this->backendUserLanguage));
        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage
            ->method('getToken')
            ->willReturnCallback(fn (): ?TokenInterface => $this->backendUserLanguage === null ? null : $backendUserToken);
        $this->invoiceMessageDispatcher = new InvoiceMessageDispatcher(
            $this->orderDocumentGenerator,
            $this->dispatchContext,
            $this->failureReporter,
            $this->messageTypeContext,
            $clock,
            new EInvoicingBackendFeedback($failureReasonFormatter, $tokenStorage, $connection)
        );

        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', $this->projectDir);
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.charset', 'UTF-8');
        $container->set(Config::class, (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor());
        $container->set(InvoiceRecordService::class, $this->invoiceRecordService);
        $container->set(OrderEInvoicingDocumentGenerator::class, $this->orderDocumentGenerator);
        $container->set(InvoiceMessageDispatcher::class, $this->invoiceMessageDispatcher);
        $container->set(EInvoicingDocumentWriter::class, new EInvoicingDocumentWriter($this->projectDir));
        $container->set(EInvoicingFailureReporter::class, $this->failureReporter);
        $container->set('translator', $this->translator);
        $container->set('monolog.logger.contao.error', $this->errorLogger);
        $container->set('monolog.logger.contao', $this->contaoLogger);

        System::setContainer($container);
    }

    protected function runStandardInvoiceScript(?string $invoiceNumber): RecordingStandardInvoiceScript
    {
        $script = new RecordingStandardInvoiceScript($this->orderData, $invoiceNumber, []);
        $savedFilePath = $script->parse();

        if ($savedFilePath !== null) {
            self::assertFileExists($this->projectDir . '/' . $savedFilePath);
            self::assertStringStartsWith('%PDF-', (string) file_get_contents($this->projectDir . '/' . $savedFilePath));
        }

        return $script;
    }

    /**
     * Mitgeliefertes E-Rechnungs-Script wie im Nachrichtenversand; liefert
     * den zurückgegebenen Dateipfad relativ zum Projektverzeichnis.
     *
     * @param array<int|string, mixed> $flexParameters
     */
    protected function runEInvoiceScript(?string $invoiceNumber, array $flexParameters = []): ?string
    {
        return (new dynamicAttachment_einvoice_01($this->orderData, $invoiceNumber, $flexParameters))->parse();
    }

    /**
     * Macht die PDF/A-3-Erzeugung unmöglich: Das Cache-Verzeichnis von mPDF
     * ist nicht anlegbar. Die XML-Erzeugung ist davon nicht betroffen.
     * Wirkt ab dem nächsten `bootScriptContainer()`.
     */
    protected function blockHybridPdfGeneration(): void
    {
        file_put_contents($this->projectDir . '/blocking-file', 'not a directory');
        $this->hybridPdfCacheDir = $this->projectDir . '/blocking-file';
    }

    protected function withSuppressedWarnings(callable $operation): mixed
    {
        set_error_handler(static fn (): bool => true, E_WARNING);

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return list<string> Dateinamen unterhalb des Verzeichnisses, sortiert
     */
    protected function fileNamesIn(string $relativeDirectory): array
    {
        $fileNames = array_map('basename', glob($this->projectDir . '/' . $relativeDirectory . '/*') ?: []);
        sort($fileNames);

        return $fileNames;
    }

    /**
     * Datenbankzugriffe der Schicht auf die Daten des Fixtures; die
     * Bestellnummer des Fixtures führt zu seiner Bestell-ID.
     */
    private function createOrderConnection(): Connection
    {
        $taxRateRows = [];

        foreach ($this->taxRates as $taxRateId => $taxRate) {
            $taxRateRows[] = ['id' => (string) $taxRateId] + $taxRate;
        }

        $taxRateResult = $this->createMock(Result::class);
        $taxRateResult->method('fetchAllAssociative')->willReturn($taxRateRows);

        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willReturn($taxRateResult);
        $connection
            ->method('fetchAssociative')
            ->willReturnCallback(fn (string $query): array|false => match (true) {
                str_contains($query, 'tl_ls_shop_payment_methods') => $this->paymentMethod,
                str_contains($query, 'tl_ls_shop_shipping_methods') => $this->shippingMethod,
                str_contains($query, 'tl_ls_shop_message_type') => ['id' => '4', 'title_de' => 'Rechnung', 'title_en' => 'Invoice'],
                default => false,
            });
        $connection
            ->method('fetchOne')
            ->willReturnCallback(fn (string $query, array $parameters = []): mixed => str_contains($query, 'orderNr')
                && ($parameters[0] ?? null) === (string) ($this->orderData['orderNr'] ?? '')
                    ? $this->orderData['id']
                    : false);
        $connection
            ->method('fetchFirstColumn')
            ->willReturnCallback(fn (string $query, array $parameters = []): array => str_contains($query, 'tl_ls_shop_messages_sent')
                && ($parameters[0] ?? null) === (string) ($this->orderData['orderNr'] ?? '')
                    ? array_map('serialize', $this->sentMessageAttachmentPaths)
                    : []);

        return $connection;
    }

    private function createOrderDocumentGenerator(ContaoFramework $framework, Connection $connection): OrderEInvoicingDocumentGenerator
    {
        return new class(
            $this->orderData,
            $framework,
            $connection,
            $this->createSemanticInvoiceBuilder(),
            new ZugferdDocumentGenerator(
                new ZugferdXmlGenerator(),
                new VisibleInvoiceHtmlRenderer(),
                new ZugferdHybridPdfGenerator($this->hybridPdfCacheDir ?? $this->projectDir . '/var/cache')
            ),
            new SepaMandateFallbackResolver($connection, new NullLogger(), new EInvoicingFailureReasonFormatter($framework)),
            new EInvoicingFieldMappingResolver($this->projectDir)
        ) extends OrderEInvoicingDocumentGenerator {
            /**
             * @param array<string, mixed> $orderData
             */
            public function __construct(
                private readonly array $orderData,
                ContaoFramework $framework,
                Connection $connection,
                SemanticInvoiceBuilder $semanticInvoiceBuilder,
                ZugferdDocumentGenerator $documentGenerator,
                SepaMandateFallbackResolver $sepaMandateFallbackResolver,
                EInvoicingFieldMappingResolver $fieldMappingResolver,
            ) {
                parent::__construct(
                    $framework,
                    $connection,
                    $semanticInvoiceBuilder,
                    $documentGenerator,
                    $sepaMandateFallbackResolver,
                    $fieldMappingResolver
                );
            }

            protected function loadOrderData(int $orderId): array
            {
                return $this->orderData;
            }
        };
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
                continue;
            }

            unlink($item->getPathname());
        }

        rmdir($path);
    }
}
