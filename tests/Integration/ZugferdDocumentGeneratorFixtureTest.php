<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';
require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingVisiblePartTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use DateTimeImmutable;
use horstoeko\zugferd\ZugferdDocumentPdfReader;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdDocumentGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdHybridPdfGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFailureTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingVisiblePartTestSupport;
use PHPUnit\Framework\TestCase;

final class ZugferdDocumentGeneratorFixtureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        EInvoicingLanguageFileLoaderStub::reset();
    }

    protected function tearDown(): void
    {
        EInvoicingLanguageFileLoaderStub::reset();
        EInvoicingConfigStub::$values = [];

        parent::tearDown();
    }

    /**
     * @dataProvider fixtureProvider
     *
     * @param list<string> $expectedLineItemNames
     */
    public function testGeneratesHybridPdfForStageFixture(
        string $fixtureId,
        string $invoiceNumber,
        array $expectedLineItemNames,
    ): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);
        EInvoicingConfigStub::$values = ['dateFormat' => 'd.m.Y'];

        $invoice = (new SemanticInvoiceBuilder())->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            $invoiceNumber,
            new DateTimeImmutable('2026-10-08'),
            $fieldMapping
        );

        $framework = EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class));
        $projectDirWithoutBackgroundImage = sys_get_temp_dir() . '/merconis-zugferd-tests';
        $visibleHtml = EInvoicingVisiblePartTestSupport::createRenderer($framework, $projectDirWithoutBackgroundImage)
            ->render($orderData, $invoice, (string) $orderData['customerLanguage']);

        self::assertStringContainsString($invoiceNumber, $visibleHtml);
        self::assertStringContainsString('Merconis GmbH', $visibleHtml);
        self::assertStringContainsString('LS-Vorname LS-Nachname', $visibleHtml);
        self::assertStringContainsString('08.10.2026', $visibleHtml);

        foreach ($expectedLineItemNames as $expectedLineItemName) {
            self::assertStringContainsString($expectedLineItemName, $visibleHtml);
        }

        $generatedDocument = (new ZugferdDocumentGenerator(
            new ZugferdXmlGenerator(),
            new ZugferdHybridPdfGenerator($projectDirWithoutBackgroundImage),
        ))->generate($invoice, $visibleHtml);

        self::assertSame('invoice-' . $invoiceNumber . '-zugferd.pdf', $generatedDocument->fileName);
        self::assertStringStartsWith('%PDF-', $generatedDocument->pdfContent);
        self::assertSame(
            trim($generatedDocument->xmlContent),
            trim(ZugferdDocumentPdfReader::getXmlFromContent($generatedDocument->pdfContent))
        );
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function fixtureProvider(): iterable
    {
        yield 'fixture-001' => ['S1-EINV-001', 'RE-2026-0001', ['S1-EINV-001: Produkt 1: 19%']];
        yield 'fixture-002' => [
            'S1-EINV-002',
            'RE-2026-0002',
            [
                'S1-EINV-002: Produkt 1: 19%',
                'S1-EINV-002: Produkt 2: 19%',
                'S1-EINV-002: Produkt 3: 19%',
            ],
        ];
        yield 'fixture-003' => [
            'S1-EINV-003',
            'RE-2026-0003',
            [
                'S1-EINV-003: Produkt 1: 19%',
                'S1-EINV-003: Produkt 2: 7%',
            ],
        ];
        yield 'fixture-004' => ['S2-EINV-006', 'RE-2026-0206', ['S1-EINV-001: Produkt 1: 19%']];
        yield 'fixture-005' => [
            'S2-EINV-010',
            'RE-2026-0210',
            [
                'S1-EINV-003: Produkt 1: 19%',
                'S1-EINV-003: Produkt 2: 7%',
            ],
        ];
        yield 'fixture-006' => ['S3-EINV-001', '2026102677', ['S1-EINV-001: Produkt 1: 19%']];
        yield 'fixture-007' => ['S3-EINV-002', '2026102678', ['S1-EINV-001: Produkt 1: 19%']];
        yield 'fixture-008' => ['S4-EINV-001', 'RE-2026-0401', ['S4-EINV-001: Produkt 1: 19%']];
        yield 'fixture-009' => ['S4-EINV-002', 'RE-2026-0402', ['S4-EINV-001: Produkt 1: 19%']];
        yield 'fixture-010' => ['S4-EINV-003', 'RE-2026-0403', ['S4-EINV-001: Produkt 1: 19%']];
        yield 'fixture-011' => ['S4-EINV-004', 'RE-2026-0404', ['S4-EINV-004: Produkt 1: 0% (Z)']];
        yield 'fixture-012' => ['S4-EINV-006', 'RE-2026-0406', ['S4-EINV-001: Produkt 1: 19%']];
    }
}
