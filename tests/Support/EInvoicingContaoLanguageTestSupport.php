<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Support;

use Contao\ManagerBundle\HttpKernel\ContaoKernel;
use Contao\System;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingUnitNameProvider;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Integrationstests mit dem echten Contao-Sprachdatei-Lader: Container des
 * Testsystems booten und den Sprachzustand eines Requests herstellen bzw.
 * nach dem Test wiederherstellen (`$GLOBALS['TL_LANG']`,
 * `$GLOBALS['TL_LANGUAGE']`, statischer Merker von
 * `System::loadLanguageFile()`, Cache des `EInvoicingUnitNameProvider`).
 *
 * Voraussetzung: Der Contao-Cache des Testsystems enthält den aktuellen Stand
 * der Sprachdateien.
 */
final class EInvoicingContaoLanguageTestSupport
{
    public static function bootHostProjectContainer(): ContainerInterface
    {
        $hostProjectPath = dirname(__DIR__, 5);
        $cacheKernel = ContaoKernel::fromRequest($hostProjectPath, Request::create('/'));
        $kernelProperty = new \ReflectionProperty($cacheKernel, 'kernel');
        $kernel = $kernelProperty->getValue($cacheKernel);

        if (!is_object($kernel) || !method_exists($kernel, 'boot') || !method_exists($kernel, 'getContainer')) {
            throw new \RuntimeException('Contao-Kernel der Host-Anwendung konnte nicht initialisiert werden.');
        }

        $kernel->boot();
        $container = $kernel->getContainer();
        $container->get('contao.framework')->initialize();

        return $container;
    }

    /**
     * @return array{languageStrings: mixed, languageStringsExisted: bool, language: mixed, loadedLanguageFiles: mixed, unitNames: mixed}
     */
    public static function captureLanguageState(): array
    {
        return [
            'languageStrings' => $GLOBALS['TL_LANG'] ?? null,
            'languageStringsExisted' => array_key_exists('TL_LANG', $GLOBALS),
            'language' => $GLOBALS['TL_LANGUAGE'] ?? null,
            'loadedLanguageFiles' => self::loadedLanguageFilesProperty()->getValue(),
            'unitNames' => self::unitNameCacheProperty()->getValue(),
        ];
    }

    /**
     * @param array{languageStrings: mixed, languageStringsExisted: bool, language: mixed, loadedLanguageFiles: mixed, unitNames: mixed} $languageState
     */
    public static function restoreLanguageState(array $languageState): void
    {
        if ($languageState['languageStringsExisted']) {
            $GLOBALS['TL_LANG'] = $languageState['languageStrings'];
        } else {
            unset($GLOBALS['TL_LANG']);
        }

        if ($languageState['language'] === null) {
            unset($GLOBALS['TL_LANGUAGE']);
        } else {
            $GLOBALS['TL_LANGUAGE'] = $languageState['language'];
        }

        self::loadedLanguageFilesProperty()->setValue(null, $languageState['loadedLanguageFiles']);
        self::unitNameCacheProperty()->setValue(null, $languageState['unitNames']);
    }

    /**
     * Zustand zu Beginn eines Requests: keine Sprachdatei geladen, aktuelle
     * Sprache wie angegeben.
     */
    public static function startRequestInLanguage(string $language): void
    {
        $GLOBALS['TL_LANG'] = [];
        $GLOBALS['TL_LANGUAGE'] = $language;
        self::loadedLanguageFilesProperty()->setValue(null, []);
        self::unitNameCacheProperty()->setValue(null, []);
    }

    private static function loadedLanguageFilesProperty(): \ReflectionProperty
    {
        return new \ReflectionProperty(System::class, 'arrLanguageFiles');
    }

    private static function unitNameCacheProperty(): \ReflectionProperty
    {
        return new \ReflectionProperty(EInvoicingUnitNameProvider::class, 'unitNamesByLanguage');
    }
}
