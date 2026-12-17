<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Support;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Util\LocaleUtil;
use Contao\System;

/**
 * Liefert die Bezeichnungen der Einheitencodes für die Produktausgabe
 * (`$GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['einvoicingUnitName']`)
 * in einer angegebenen Sprache (Impl 0044, Impl 0045).
 *
 * Die Bezeichnungen kommen ausschließlich über den Contao-Sprachdatei-Lader:
 * Einträge der Theme-Erweiterung überschreiben die mitgelieferten Texte, eine
 * Sprache ohne eigene Datei erhält über den Contao-Rückfall die englischen
 * Texte. Ergebnis je Sprache im statischen Cache des Requests.
 */
final class EInvoicingUnitNameProvider
{
    private const LANGUAGE_FILE = 'einvoicing';

    /**
     * @var array<string, array<string, string>>
     */
    private static array $unitNamesByLanguage = [];

    public function __construct(
        private readonly ContaoFramework $framework,
    ) {
    }

    /**
     * @return array<string, string> Bezeichnung je Einheitencode
     */
    public function getUnitNames(string $language): array
    {
        if (!array_key_exists($language, self::$unitNamesByLanguage)) {
            self::$unitNamesByLanguage[$language] = $this->loadUnitNames($language);
        }

        return self::$unitNamesByLanguage[$language];
    }

    /**
     * Lädt die Sprachdatei zuerst normal in der aktuellen Sprache, damit der
     * statische Merker von Contao nach dem Wiederherstellen von
     * `$GLOBALS['TL_LANG']` zum Inhalt passt (Impl 0049). Eine andere Sprache
     * wird danach mit `$blnNoCache` geladen; `$GLOBALS['TL_LANG']` steht
     * danach wieder auf dem Stand vor diesem Laden.
     *
     * @return array<string, string>
     */
    private function loadUnitNames(string $language): array
    {
        $this->framework->initialize();

        $systemAdapter = $this->framework->getAdapter(System::class);
        $systemAdapter->loadLanguageFile(self::LANGUAGE_FILE);

        if ($this->isCurrentLanguage($language)) {
            return $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['einvoicingUnitName'];
        }

        $previousLanguageStrings = $GLOBALS['TL_LANG'];

        try {
            $systemAdapter->loadLanguageFile(self::LANGUAGE_FILE, $language, true);

            return $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['einvoicingUnitName'];
        } finally {
            $GLOBALS['TL_LANG'] = $previousLanguageStrings;
        }
    }

    private function isCurrentLanguage(string $language): bool
    {
        return LocaleUtil::formatAsLocale($language) === LocaleUtil::formatAsLocale($GLOBALS['TL_LANGUAGE'] ?? 'en');
    }
}
