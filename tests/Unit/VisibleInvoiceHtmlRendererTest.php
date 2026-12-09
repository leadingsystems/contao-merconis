<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingTestServices.php';

use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingShopSettingsCallbacks;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Service\VisibleInvoiceHtmlRenderer;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingTestServices;
use PHPUnit\Framework\TestCase;

/**
 * Sichtteil der Hybrid-Datei (Spec 27, Abschnitte 3.4 und 6.12): Bei
 * "bezahlt" bereits bezahlter Betrag, Zahlbetrag 0,00, fester Text, kein
 * Fälligkeitsdatum; die Angaben widersprechen dem Rechnungsmodell nicht.
 */
final class VisibleInvoiceHtmlRendererTest extends TestCase
{
    use EInvoicingTestServices;

    public function testPaidInvoiceShowsPrepaidAmountZeroPayableAmountAndTheFixedTextWithoutDueDate(): void
    {
        $invoice = $this->buildInvoice(true);

        $html = (new VisibleInvoiceHtmlRenderer())->render($invoice);

        self::assertStringContainsString('<tr><th>Bereits gezahlt</th><td class="numeric">28,91</td></tr>', $html);
        self::assertStringContainsString('<tr><th>Zahlbetrag</th><td class="numeric">0,00</td></tr>', $html);
        self::assertStringContainsString('<tr><th>Gesamtbetrag</th><td class="numeric">28,91</td></tr>', $html);
        self::assertStringContainsString('Der Rechnungsbetrag ist bereits beglichen.', $html);
        self::assertStringNotContainsString('Fällig am', $html);
    }

    public function testOpenInvoiceShowsTheDueDateAndNoPrepaidAmount(): void
    {
        $invoice = $this->buildInvoice(false);

        $html = (new VisibleInvoiceHtmlRenderer())->render($invoice);

        self::assertStringNotContainsString('Bereits gezahlt', $html);
        self::assertStringContainsString('<tr><th>Zahlbetrag</th><td class="numeric">28,91</td></tr>', $html);
        self::assertStringContainsString(
            '<p><strong>Fällig am:</strong> ' . $invoice->payment['dueDate']?->format('d.m.Y') . '</p>',
            $html
        );
        self::assertStringNotContainsString('Der Rechnungsbetrag ist bereits beglichen.', $html);
    }

    private function buildInvoice(bool $isPaid): SemanticInvoice
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S2-EINV-010');

        if ($isPaid) {
            $orderData['status02'] = 'payed';
            $shopSettings[EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD] = '2';
            $shopSettings[EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD] = serialize(['payed']);
        }

        return $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-0815',
            new DateTimeImmutable('2026-12-02'),
            $fieldMapping
        );
    }
}
