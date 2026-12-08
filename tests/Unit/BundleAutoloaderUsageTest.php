<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Produktiver Code darf das bundle-eigene `vendor/autoload.php` nicht laden.
 * Das bundle-eigene `vendor/` existiert nur für PHPUnit; zur Laufzeit stellt
 * der Composer-Autoloader der Host-Anwendung alle Abhängigkeiten bereit.
 */
final class BundleAutoloaderUsageTest extends TestCase
{
    private const AUTOLOADER_REFERENCE_PATTERN = '/autoload\.php/i';

    private const EINVOICE_SCRIPT_RELATIVE_PATH = 'pcf-migrations/002-deploy-dynamic-attachment-einvoice-script/dynamicAttachment_einvoice_01.php';

    private const EINVOICE_FIELD_MAPPING_EXAMPLE_RELATIVE_PATH = 'pcf-migrations/002-deploy-dynamic-attachment-einvoice-script/einvoicing-field-mapping.example.php';

    private const EINVOICE_VISIBLE_COMMENT_EXAMPLE_RELATIVE_PATH = 'pcf-migrations/002-deploy-dynamic-attachment-einvoice-script/einvoicing-visible-comment.example.php';

    public function testSourceCodeDoesNotReferenceAutoloader(): void
    {
        $sourceFilePaths = $this->collectPhpFilePathsRecursively($this->getBundleRootPath() . '/src');

        self::assertNotSame([], $sourceFilePaths);
        self::assertSame([], $this->findFilePathsReferencingAutoloader($sourceFilePaths));
    }

    public function testManualMigrationScriptsDoNotReferenceAutoloader(): void
    {
        $bundleRootPath = $this->getBundleRootPath();
        $migrationScriptPaths = $this->collectPhpFilePathsRecursively($bundleRootPath . '/pcf-migrations');

        // Die Scripts liegen in Unterordnern der jeweiligen Migration; ohne rekursive Suche
        // bliebe das E-Rechnungs-Script ungeprüft.
        self::assertContains($bundleRootPath . '/' . self::EINVOICE_SCRIPT_RELATIVE_PATH, $migrationScriptPaths);
        self::assertContains($bundleRootPath . '/' . self::EINVOICE_FIELD_MAPPING_EXAMPLE_RELATIVE_PATH, $migrationScriptPaths);
        self::assertContains($bundleRootPath . '/' . self::EINVOICE_VISIBLE_COMMENT_EXAMPLE_RELATIVE_PATH, $migrationScriptPaths);
        self::assertSame([], $this->findFilePathsReferencingAutoloader($migrationScriptPaths));
    }

    public function testReferencePatternDetectsBundleAutoloaderInclusion(): void
    {
        $bundleAutoloaderInclusion = "require_once dirname(__DIR__, 3) . '/vendor/autoload.php';";

        self::assertMatchesRegularExpression(self::AUTOLOADER_REFERENCE_PATTERN, $bundleAutoloaderInclusion);
    }

    private function getBundleRootPath(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @return list<string>
     */
    private function collectPhpFilePathsRecursively(string $directoryPath): array
    {
        $phpFilePaths = [];
        $fileIterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directoryPath, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        /** @var SplFileInfo $fileInfo */
        foreach ($fileIterator as $fileInfo) {
            if ($fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
                $phpFilePaths[] = $fileInfo->getPathname();
            }
        }

        sort($phpFilePaths);

        return $phpFilePaths;
    }

    /**
     * @param list<string> $phpFilePaths
     *
     * @return list<string>
     */
    private function findFilePathsReferencingAutoloader(array $phpFilePaths): array
    {
        $bundleRootPath = $this->getBundleRootPath();
        $referencingFilePaths = [];

        foreach ($phpFilePaths as $phpFilePath) {
            $fileContent = file_get_contents($phpFilePath);

            self::assertIsString($fileContent);

            if (preg_match(self::AUTOLOADER_REFERENCE_PATTERN, $fileContent) === 1) {
                $referencingFilePaths[] = substr($phpFilePath, strlen($bundleRootPath) + 1);
            }
        }

        return $referencingFilePaths;
    }
}
