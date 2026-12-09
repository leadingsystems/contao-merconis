<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingTestServices.php';

use DateTimeImmutable;
use horstoeko\zugferd\ZugferdDocumentPdfReader;
use LeadingSystems\MerconisBundle\EInvoicing\Service\VisibleInvoiceHtmlRenderer;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdDocumentGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdHybridPdfGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\ZugferdXmlGenerator;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingTestServices;
use PHPUnit\Framework\TestCase;

final class ZugferdDocumentGeneratorFixtureTest extends TestCase
{
    use EInvoicingTestServices;

    /**
     * @dataProvider fixtureProvider
     *
     * @param list<string> $expectedLineItemNames
     */
    public function testGeneratesHybridPdfForStageFixture(
        string $fixtureId,
        string $invoiceNumber,
        array $expectedLineItemNames,
        string $expectedBuyerName = 'LS-Vorname LS-Nachname',
    ): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput($fixtureId);

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            $invoiceNumber,
            new DateTimeImmutable('2026-10-08'),
            $fieldMapping
        );

        $htmlRenderer = new VisibleInvoiceHtmlRenderer();
        $visibleHtml = $htmlRenderer->render($invoice);

        self::assertStringContainsString($invoiceNumber, $visibleHtml);
        self::assertStringContainsString('Merconis GmbH', $visibleHtml);
        // Der Sichtteil maskiert den eingegebenen Text genau einmal (Spec 27, Abschnitt 3.8).
        self::assertStringContainsString(htmlspecialchars($expectedBuyerName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $visibleHtml);
        self::assertStringNotContainsString('&amp;#', $visibleHtml);

        foreach ($expectedLineItemNames as $expectedLineItemName) {
            self::assertStringContainsString(htmlspecialchars($expectedLineItemName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $visibleHtml);
        }

        $generatedDocument = (new ZugferdDocumentGenerator(
            new ZugferdXmlGenerator(),
            $htmlRenderer,
            new ZugferdHybridPdfGenerator(sys_get_temp_dir() . '/merconis-zugferd-tests'),
        ))->generate($invoice, $visibleHtml);

        self::assertSame('invoice-' . $invoiceNumber . '-zugferd.pdf', $generatedDocument->fileName);
        self::assertStringStartsWith('%PDF-', $generatedDocument->pdfContent);
        self::assertSame(
            trim($generatedDocument->xmlContent),
            trim(ZugferdDocumentPdfReader::getXmlFromContent($generatedDocument->pdfContent))
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: list<string>, 3?: string}>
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
        yield 'fixture-017' => ['S7-EINV-001', 'RE-2026-0701', ['S1-EINV-001: Produkt 1: 19%']];
        yield 'fixture-018' => [
            'S7-EINV-002',
            'RE-2026-0702',
            [
                'S6-EINV-001: Produkt 1: 19% (brutto 9,99)',
                'S6-EINV-001: Produkt 2: 19% (brutto 4,99)',
                'S6-EINV-001: Produkt 3: 7% (brutto 4,99)',
            ],
        ];
        yield 'fixture-019' => ['S7-EINV-003', 'RE-2026-0703', ['S1-EINV-001: Produkt 1: 19%']];
        yield 'fixture-020' => ['S7-EINV-005', 'RE-2026-0705', ['S1-EINV-001: Produkt 1: 19%']];
        yield 'fixture-021' => ['S8-EINV-001', 'RE-2026-0801', ['Fitting <DN 50> & Dichtung'], "Müller 'Bad' GmbH (Nord) & Co."];
    }
}
