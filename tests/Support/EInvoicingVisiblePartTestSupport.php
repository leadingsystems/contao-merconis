<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Support;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Intl\Countries;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingVisibleCommentResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\VisibleInvoicePartRenderer;

/**
 * Ersetzt die Contao-Länderliste in Unit-Tests durch feste Ländernamen je
 * Sprache; die Aufrufe werden für Prüfungen der Sprache protokolliert.
 */
final class EInvoicingCountriesStub extends Countries
{
    private const COUNTRY_NAMES_BY_LANGUAGE = [
        'de' => ['CH' => 'Schweiz', 'DE' => 'Deutschland', 'FR' => 'Frankreich'],
        'en' => ['CH' => 'Switzerland', 'DE' => 'Germany', 'FR' => 'France'],
    ];

    /**
     * @var list<string|null>
     */
    public array $requestedLanguages = [];

    public function __construct()
    {
    }

    public function getCountries(string|null $displayLocale = null): array
    {
        $this->requestedLanguages[] = $displayLocale;

        return self::COUNTRY_NAMES_BY_LANGUAGE[$displayLocale] ?? [];
    }
}

final class EInvoicingVisiblePartTestSupport
{
    /**
     * Renderer mit Framework-Mock (siehe
     * `EInvoicingFailureTestSupport::configureFrameworkAdapters()`) und der
     * festen Länderliste. Ohne Hintergrundbild unter `$projectDir` entsteht
     * der Verkäufer-Textblock. Hintergrundbild und Kommentar-Datei werden nur
     * unter `$projectDir` gesucht, nie im Testsystem.
     */
    public static function createRenderer(ContaoFramework $framework, string $projectDir, ?EInvoicingCountriesStub $countries = null): VisibleInvoicePartRenderer
    {
        return new VisibleInvoicePartRenderer(
            $framework,
            $countries ?? new EInvoicingCountriesStub(),
            $projectDir,
            new EInvoicingVisibleCommentResolver($projectDir)
        );
    }
}
