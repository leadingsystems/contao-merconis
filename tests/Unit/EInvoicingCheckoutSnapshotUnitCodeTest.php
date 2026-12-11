<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingCheckoutSnapshotHook;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Effektiver Mengeneinheitencode im Positions-Snapshot (Spec 03,
 * Abschnitt 2.6; Spec 27, Abschnitt 8.1): Variante vor Produkt, ohne
 * Ersatzwert und ohne Prüfung gegen die Codeliste.
 */
final class EInvoicingCheckoutSnapshotUnitCodeTest extends TestCase
{
    /**
     * @return iterable<string, array{0: mixed, 1: mixed, 2: string}>
     */
    public static function unitCodeProvider(): iterable
    {
        yield 'variant with own code' => ['MTR', 'H87', 'MTR'];
        yield 'variant inherits from product (empty)' => ['', 'H87', 'H87'];
        yield 'variant inherits from product (whitespace)' => ['  ', 'KGM', 'KGM'];
        yield 'no variant selected' => [null, 'KGM', 'KGM'];
        yield 'neither variant nor product has a code' => ['', '', ''];
        yield 'no variant and product without code' => [null, '', ''];
        yield 'product record without the field' => [null, null, ''];
        yield 'codes are normalized' => [' mtr ', 'h87', 'MTR'];
        yield 'product code normalized' => ['', ' kgm', 'KGM'];
        yield 'code outside the code list is kept' => ['', 'XYZ1', 'XYZ1'];
        yield 'variant code outside the code list wins' => ['ABC', 'H87', 'ABC'];
    }

    #[DataProvider('unitCodeProvider')]
    public function testResolvesTheEffectiveUnitCode(mixed $variantUnitCode, mixed $productUnitCode, string $expectedUnitCode): void
    {
        self::assertSame(
            $expectedUnitCode,
            EInvoicingCheckoutSnapshotHook::resolveEffectiveUnitCode($variantUnitCode, $productUnitCode)
        );
    }

    public function testHasNoFallbackToPiece(): void
    {
        self::assertSame('', EInvoicingCheckoutSnapshotHook::resolveEffectiveUnitCode(null, null));
        self::assertSame('', EInvoicingCheckoutSnapshotHook::resolveEffectiveUnitCode('', ''));
        self::assertStringNotContainsString(
            'H87',
            (string) file_get_contents(__DIR__ . '/../../src/EInvoicing/Contao/EInvoicingCheckoutSnapshotHook.php')
        );
    }
}
