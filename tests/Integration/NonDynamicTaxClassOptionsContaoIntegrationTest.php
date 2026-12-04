<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

use Contao\Database;
use Contao\ManagerBundle\HttpKernel\ContaoKernel;
use Contao\System;
use Merconis\Core\ls_shop_generalHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Prüft die Auswahl der Steuerklasse am Produkt (`lsShopProductSteuersatz`)
 * und die Steuersatzermittlung für Steuerklassen mit leerem Zeitraum gegen die
 * Datenbank des Testsystems (`spec/product/02-basic-configuration.md`,
 * Abschnitt 3.2, "Leerer Zeitraum").
 *
 * Die Steuerklassen liegen in einer temporären Tabelle, die
 * `tl_ls_shop_steuersaetze` für die Datenbankverbindung von `Database`
 * überdeckt. Die echte Tabelle wird weder gelesen noch beschrieben; die
 * temporäre Tabelle verschwindet spätestens mit der Verbindung.
 */
final class NonDynamicTaxClassOptionsContaoIntegrationTest extends TestCase
{
    private const TAX_CLASSES_TABLE = 'tl_ls_shop_steuersaetze';

    private const WILDCARD_TAX_RATES = '[["##customCalculation##",""]]';

    private const FULL_TAX_RATES_PERIOD_1 = '[["19","de"],["0",""]]';

    private const FULL_TAX_RATES_PERIOD_2 = '[["16","de"],["0",""]]';

    private Database $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootHostProjectContainer();
        $this->database = Database::getInstance();
        $this->createShadowingTaxClassesTable();
        $this->resetCurrentTaxCache();
    }

    protected function tearDown(): void
    {
        $this->resetCurrentTaxCache();

        if (isset($this->database)) {
            // `TEMPORARY` stellt sicher, dass nie die echte Tabelle entfernt wird.
            $this->database->query('DROP TEMPORARY TABLE IF EXISTS `' . self::TAX_CLASSES_TABLE . '`');
        }

        parent::tearDown();
    }

    public function testTaxClassesWithEmptyPeriodAreSelectableAndWildcardsAreExcluded(): void
    {
        $periodOneStart = (string) strtotime('2026-01-01');
        $periodOneStop = (string) strtotime('2026-06-30');
        $periodTwoStart = (string) strtotime('2026-07-01');
        $periodTwoStop = (string) strtotime('2026-12-31');

        $fullTaxClassId = $this->insertTaxClass('Vollständig', self::FULL_TAX_RATES_PERIOD_1, $periodOneStart, $periodOneStop, self::FULL_TAX_RATES_PERIOD_2, $periodTwoStart, $periodTwoStop);
        $periodTwoNullTaxClassId = $this->insertTaxClass('Periode 2 NULL', self::FULL_TAX_RATES_PERIOD_1, $periodOneStart, $periodOneStop, null, '', '');
        $periodTwoEmptyStringTaxClassId = $this->insertTaxClass('Periode 2 leerer Wert', self::FULL_TAX_RATES_PERIOD_1, $periodOneStart, $periodOneStop, '', '', '');
        $periodTwoEmptyListTaxClassId = $this->insertTaxClass('Periode 2 leere Liste', self::FULL_TAX_RATES_PERIOD_1, $periodOneStart, $periodOneStop, '[["",""]]', '', '');
        $periodOneNullTaxClassId = $this->insertTaxClass('Periode 1 NULL', null, '', '', self::FULL_TAX_RATES_PERIOD_2, $periodTwoStart, $periodTwoStop);
        $this->insertTaxClass('Wildcard Periode 1', self::WILDCARD_TAX_RATES, $periodOneStart, $periodOneStop, self::FULL_TAX_RATES_PERIOD_2, $periodTwoStart, $periodTwoStop);
        $this->insertTaxClass('Wildcard Periode 2', self::FULL_TAX_RATES_PERIOD_1, $periodOneStart, $periodOneStop, self::WILDCARD_TAX_RATES, $periodTwoStart, $periodTwoStop);
        $this->insertTaxClass('Wildcard Periode 1, Periode 2 NULL', self::WILDCARD_TAX_RATES, $periodOneStart, $periodOneStop, null, '', '');
        $this->insertTaxClass('Periode 1 NULL, Wildcard Periode 2', null, '', '', self::WILDCARD_TAX_RATES, $periodTwoStart, $periodTwoStop);

        $taxClassOptions = ls_shop_generalHelper::getNonDynamicSteuersatzOptions();
        ksort($taxClassOptions);

        self::assertSame(
            [
                $fullTaxClassId => 'Vollständig',
                $periodTwoNullTaxClassId => 'Periode 2 NULL',
                $periodTwoEmptyStringTaxClassId => 'Periode 2 leerer Wert',
                $periodTwoEmptyListTaxClassId => 'Periode 2 leere Liste',
                $periodOneNullTaxClassId => 'Periode 1 NULL',
            ],
            $taxClassOptions
        );
    }

    public function testTaxClassWithOnlyPeriodOneDeliversTheRateOfPeriodOne(): void
    {
        $taxClassId = $this->insertTaxClass(
            'Nur Periode 1',
            '[["7",""]]',
            (string) strtotime('-1 day', $this->getTimestampToday()),
            (string) strtotime('+1 year', $this->getTimestampToday()),
            null,
            '',
            ''
        );

        self::assertSame('7', ls_shop_generalHelper::getCurrentTax($taxClassId, true, false, true));
    }

    public function testPeriodWithoutDatesNeverApplies(): void
    {
        $taxClassId = $this->insertTaxClass(
            'Periode 1 leer, Periode 2 aktiv',
            null,
            '',
            '',
            '[["5",""]]',
            (string) strtotime('-1 day', $this->getTimestampToday()),
            (string) strtotime('+1 year', $this->getTimestampToday())
        );

        self::assertSame('5', ls_shop_generalHelper::getCurrentTax($taxClassId, true, false, true));
    }

    private function createShadowingTaxClassesTable(): void
    {
        // `CREATE TEMPORARY TABLE ... LIKE` scheitert bei identischem Tabellennamen (Fehler 1066).
        $createTableStatement = (string) $this->database
            ->query('SHOW CREATE TABLE `' . self::TAX_CLASSES_TABLE . '`')
            ->fetchRow()[1];
        $createTemporaryTableStatement = preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $createTableStatement, 1, $numberOfReplacements);

        if ($numberOfReplacements !== 1) {
            throw new \RuntimeException('Tabellendefinition von `' . self::TAX_CLASSES_TABLE . '` nicht erkannt.');
        }

        $this->database->query($createTemporaryTableStatement);

        $numberOfTaxClasses = (int) $this->database
            ->query('SELECT COUNT(*) AS `numberOfTaxClasses` FROM `' . self::TAX_CLASSES_TABLE . '`')
            ->numberOfTaxClasses;

        if ($numberOfTaxClasses !== 0) {
            throw new \RuntimeException('Die temporäre Tabelle überdeckt `' . self::TAX_CLASSES_TABLE . '` nicht.');
        }
    }

    private function insertTaxClass(
        string $title,
        ?string $taxRatesPeriodOne,
        string $startPeriodOne,
        string $stopPeriodOne,
        ?string $taxRatesPeriodTwo,
        string $startPeriodTwo,
        string $stopPeriodTwo,
    ): int {
        $insertStatement = $this->database
            ->prepare('INSERT INTO `' . self::TAX_CLASSES_TABLE . '` %s')
            ->set([
                'tstamp' => time(),
                'title' => $title,
                'alias' => 'tax-class-' . md5($title),
                'steuerProzentPeriod1' => $taxRatesPeriodOne,
                'startPeriod1' => $startPeriodOne,
                'stopPeriod1' => $stopPeriodOne,
                'steuerProzentPeriod2' => $taxRatesPeriodTwo,
                'startPeriod2' => $startPeriodTwo,
                'stopPeriod2' => $stopPeriodTwo,
            ])
            ->execute();

        return (int) $insertStatement->insertId;
    }

    private function getTimestampToday(): int
    {
        return mktime(0, 0, 0, (int) date('m'), (int) date('d'), (int) date('Y'));
    }

    /**
     * `getCurrentTax()` speichert Ergebnisse prozessweit nach Steuerklassen-ID;
     * Ergebnisse aus der temporären Tabelle dürfen nicht für echte Steuerklassen
     * gleicher ID im Speicher bleiben und umgekehrt.
     */
    private function resetCurrentTaxCache(): void
    {
        unset($GLOBALS['merconis_globals']['getCurrentTax']);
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
        $container = $kernel->getContainer();
        $container->get('contao.framework')->initialize();
        System::setContainer($container);
    }
}
