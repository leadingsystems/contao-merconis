<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Contao;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\System;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingCodeLists;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingUnitNameProvider;
use Merconis\Core\ls_shop_languageHelper;

/**
 * Setzt beim Laden von Produkt und Variante (Hook
 * `manipulateProductOrVariantData`) die Bezeichnung des Mengeneinheitencodes
 * in den leeren Freitext "Mengeneinheit" ein, in jeder Sprache mit der
 * Bezeichnung dieser Sprache (`spec/product/03-product-data-model.md`,
 * Abschnitt 1.8.1; ADR 0009; Impl 0045). Die Getter `_quantityUnit` und
 * `_hasQuantityUnit` und der Checkout bleiben unverändert; Rangfolge,
 * Vererbung zwischen Variante und Produkt und Sprache ergeben sich aus ihnen.
 *
 * Je Datensatz gilt: Ist der Freitext in der Fallback-Sprache gepflegt, bleibt
 * das Datenarray unverändert, weil dieser Freitext in allen Sprachen gilt.
 * Sonst wird in jeder Sprache ohne eigenen Freitext die Bezeichnung des
 * eigenen Codes eingesetzt, sofern der Code in der Codeliste steht. Der
 * Listener vererbt nicht; eine Variante ohne eigenen Code bleibt unverändert.
 * Fehlt der Eintrag der Fallback-Sprache im Datenarray (z. B. weil die
 * Fallback-Sprache keine Sprache der Startseiten der Domain ist) oder ist er
 * kein Array, gilt der Freitext der Fallback-Sprache als nicht gepflegt.
 * Einträge, die kein Array sind, bleiben unverändert.
 *
 * Markierung: Wo eine Bezeichnung eingesetzt wurde, steht im Datenarray
 * derselben Sprache der Schlüssel `einvoicingUnitNameApplied` mit dem
 * eingesetzten Code; sonst fehlt er. Der Schlüssel wird nicht gespeichert und
 * von keinem Getter gelesen. Listener anderer Erweiterungen am selben Hook und
 * eigene Templates, die einen gepflegten Freitext von einer eingesetzten
 * Bezeichnung unterscheiden müssen, prüfen diesen Schlüssel (Produkt- bzw.
 * Variantenobjekt, `mainData`, `currentLanguageData`).
 *
 * Hinweis für eigene Export-Templates: Wer den Freitext über das Produkt- oder
 * Variantenobjekt ausgibt, erhält die eingesetzte Bezeichnung. Wird eine
 * solche Exportdatei wieder importiert, wird die Bezeichnung als Freitext
 * gespeichert; solche Templates lesen die Rohdaten oder prüfen die Markierung.
 */
final class EInvoicingUnitNameDataHook
{
    public const APPLIED_MARKER_KEY = 'einvoicingUnitNameApplied';

    private const UNIT_CODE_FIELD = 'einvoicingUnitCode';

    private const FREE_TEXT_FIELDS = [
        'product' => 'lsShopProductQuantityUnit',
        'variant' => 'lsShopVariantQuantityUnit',
    ];

    private readonly ContaoFramework $framework;

    private readonly EInvoicingUnitNameProvider $unitNameProvider;

    /**
     * Ohne Argument (Aufruf über `System::importStatic()`) wird das
     * Contao-Framework aus dem Container verwendet.
     */
    public function __construct(?ContaoFramework $framework = null)
    {
        $this->framework = $framework ?? System::getContainer()->get('contao.framework');
        $this->unitNameProvider = new EInvoicingUnitNameProvider($this->framework);
    }

    /**
     * @param array<string, mixed>|null $data Datenarrays je Sprache; `null` für einen nicht vorhandenen Datensatz
     * @param string $type `product` oder `variant`
     *
     * @return array<string, mixed>|null
     */
    public function manipulateProductOrVariantData(?array $data, string $type): ?array
    {
        if ($data === null || !isset(self::FREE_TEXT_FIELDS[$type])) {
            return $data;
        }

        $freeTextField = self::FREE_TEXT_FIELDS[$type];
        $fallbackLanguage = (string) $this->framework->getAdapter(ls_shop_languageHelper::class)->getFallbackLanguage();
        $fallbackLanguageData = $data[$fallbackLanguage] ?? null;

        if (is_array($fallbackLanguageData) && $this->hasFreeText($fallbackLanguageData, $freeTextField)) {
            return $data;
        }

        foreach ($data as $language => $languageData) {
            if (!is_array($languageData) || $this->hasFreeText($languageData, $freeTextField)) {
                continue;
            }

            $unitCode = EInvoicingCodeLists::normalizeCode($languageData[self::UNIT_CODE_FIELD]);

            if ($unitCode === null || !EInvoicingCodeLists::hasUnitCode($unitCode)) {
                continue;
            }

            $data[$language][$freeTextField] = $this->unitNameProvider->getUnitNames((string) $language)[$unitCode];
            $data[$language][self::APPLIED_MARKER_KEY] = $unitCode;
        }

        return $data;
    }

    /**
     * Gleiche Auswertung wie die Getter (`_quantityUnitSelf`, `_quantityUnit`).
     *
     * @param array<string, mixed> $languageData
     */
    private function hasFreeText(array $languageData, string $freeTextField): bool
    {
        return (bool) $languageData[$freeTextField];
    }
}
