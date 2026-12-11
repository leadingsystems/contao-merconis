<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

use Contao\ManagerBundle\HttpKernel\ContaoKernel;
use Contao\System;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Prüft die Bezeichnungen der Codelisten über den echten Contao-Sprachdatei-
 * Lader: `de` und `en` aus den Merconis-Dateien, eine Sprache ohne eigene
 * Datei über den Rückfall auf `en` (Spec 27, Abschnitt 6.11).
 *
 * Voraussetzung: Der Contao-Cache des Testsystems enthält den aktuellen Stand
 * der Sprachdateien.
 */
final class EInvoicingCodeListLanguageContaoIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->bootHostProjectContainer();
    }

    /**
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function languageProvider(): iterable
    {
        yield 'de' => ['de', 'Stück', 'H87 - Stück', '58 - SEPA-Überweisung', 'EM - E-Mail (SMTP)'];
        yield 'en' => ['en', 'piece', 'H87 - piece', '58 - SEPA credit transfer', 'EM - Electronic mail (SMPT)'];
        yield 'fr ohne eigene Datei' => ['fr', 'piece', 'H87 - piece', '58 - SEPA credit transfer', 'EM - Electronic mail (SMPT)'];
    }

    #[DataProvider('languageProvider')]
    public function testContaoLoaderProvidesTheCodeListLabelsOfTheLanguage(
        string $language,
        string $expectedUnitName,
        string $expectedUnitReference,
        string $expectedPaymentMeansReference,
        string $expectedEasReference,
    ): void {
        $languageStringsBeforeLoading = $GLOBALS['TL_LANG'] ?? [];

        try {
            System::loadLanguageFile('einvoicing', $language, true);
            $translations = $GLOBALS['TL_LANG']['lsShopEinvoicing'];
        } finally {
            $GLOBALS['TL_LANG'] = $languageStringsBeforeLoading;
        }

        self::assertSame($expectedUnitName, $translations['MSC']['einvoicingUnitName']['H87']);
        self::assertSame($expectedUnitReference, $translations['tl_ls_shop_product']['einvoicingUnitCodeRef']['H87']);
        self::assertSame($expectedPaymentMeansReference, $translations['tl_ls_shop_payment_methods']['einvoicingPaymentMeansCodeRef']['58']);
        self::assertSame($expectedEasReference, $translations['tl_lsShopSettings']['ls_shop_einvoicingSellerElectronicAddressSchemeRef']['EM']);
        self::assertSame(
            '9960 - Taiwan Unified Business Number (UBN)',
            $translations['tl_lsShopSettings']['ls_shop_einvoicingSellerElectronicAddressSchemeRef']['9960']
        );
    }

    private function bootHostProjectContainer(): void
    {
        $hostProjectPath = dirname(__DIR__, 5);
        $cacheKernel = ContaoKernel::fromRequest($hostProjectPath, Request::create('/'));
        $kernelProperty = new \ReflectionProperty($cacheKernel, 'kernel');
        $kernel = $kernelProperty->getValue($cacheKernel);

        if (!is_object($kernel) || !method_exists($kernel, 'boot') || !method_exists($kernel, 'getContainer')) {
            throw new \RuntimeException('Contao-Kernel der Host-Anwendung konnte nicht initialisiert werden.');
        }

        $kernel->boot();
        $kernel->getContainer()->get('contao.framework')->initialize();
    }
}
