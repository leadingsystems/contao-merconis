<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use SplFileInfo;

/**
 * Die manuelle Migration 003 spiegelt den umgesetzten Stand (Impl 0037,
 * "Pflege"): Fehlercodes, Einstellungsfelder, Console-Optionen, Pfade und
 * die Liste der zugesagten Script-Schnittstelle (ADR 0008, Entscheidung 1)
 * stimmen mit dem Code überein.
 */
final class ManualMigration003DocumentationTest extends TestCase
{
    private const MIGRATION_FILE = 'pcf-migrations/003-einvoicing-invoice-messages-and-payment-data.md';

    private const EINVOICING_NAMESPACE = 'LeadingSystems\\MerconisBundle\\EInvoicing\\';

    /**
     * Fehlercodes, die Run 010 eingeführt oder in ihrer Bedeutung geändert hat.
     */
    private const INVOICE_MESSAGE_ERROR_CODES = [
        EInvoicingErrorCode::INVALID_OUTPUT_FORMAT,
        EInvoicingErrorCode::ALREADY_ISSUED,
        EInvoicingErrorCode::ATTACHMENT_NO_FILE,
        EInvoicingErrorCode::ATTACHMENT_RECORD_NOT_USED,
        EInvoicingErrorCode::ATTACHMENT_RECORD_MISMATCH,
        EInvoicingErrorCode::MESSAGE_DELIVERY_FAILED,
        EInvoicingErrorCode::MISSING_BT_84,
    ];

    /**
     * Felder, die die Migration als entfallen bzw. nicht mehr gelesen nennt.
     */
    private const REMOVED_FIELDS = [
        'ls_shop_einvoicingSellerIban',
        'ls_shop_einvoicingSellerBic',
        'ls_shop_einvoicingPaymentTermsDays',
        'ls_shop_einvoicingPaymentTermsNote',
        'lsShopEinvoicingPaymentTermsDays',
        'lsShopEinvoicingPaymentTermsNote',
        'lsShopEinvoicingPaymentTermsNote_de',
    ];

    public function testEveryErrorCodeOfTheMigrationExistsInTheCatalog(): void
    {
        preg_match_all('/EINVOICING_[A-Z0-9_]+/', $this->migration(), $errorCodes);

        $unknownErrorCodes = array_values(array_filter(
            array_unique($errorCodes[0]),
            static fn (string $errorCode): bool => EInvoicingErrorCode::tryFrom($errorCode) === null
        ));

        self::assertNotSame([], $errorCodes[0]);
        self::assertSame([], $unknownErrorCodes);
    }

    public function testTheErrorCodesOfTheInvoiceMessageAreDocumented(): void
    {
        foreach (self::INVOICE_MESSAGE_ERROR_CODES as $errorCode) {
            self::assertStringContainsString('`' . $errorCode->value . '`', $this->migration());
        }
    }

    public function testRemovedFieldsAreNoLongerUsedAndAllOtherFieldsExist(): void
    {
        preg_match_all('/`(ls_shop_einvoicing\w+|lsShopEinvoicing\w+|einvoicing[A-Z]\w+)`/', $this->migration(), $fieldNames);
        $sourceCode = $this->sourceCode('src');

        self::assertNotSame([], $fieldNames[1]);

        foreach (array_unique($fieldNames[1]) as $fieldName) {
            if (in_array($fieldName, self::REMOVED_FIELDS, true)) {
                self::assertStringNotContainsString("'" . $fieldName . "'", $sourceCode, $fieldName);
                continue;
            }

            self::assertStringContainsString("'" . $fieldName . "'", $sourceCode, $fieldName);
        }
    }

    public function testConsoleOptionsOfTheMigrationExist(): void
    {
        preg_match_all('/--([a-z][a-z-]*)/', $this->migration(), $optionNames);
        $commandSource = $this->sourceCode('src/Command/EInvoiceExportCommand.php');

        self::assertContains('format', $optionNames[1]);
        self::assertContains('invoice-number', $optionNames[1]);

        foreach (array_unique($optionNames[1]) as $optionName) {
            self::assertStringContainsString("'" . $optionName . "'", $commandSource, $optionName);
        }
    }

    public function testBundlePathsOfTheMigrationExist(): void
    {
        preg_match_all('~(?:vendor/leadingsystems/contao-merconis/)?((?:src|pcf-migrations)/[\w./-]+\.\w+)~', $this->migration(), $bundlePaths);

        self::assertNotSame([], $bundlePaths[1]);

        foreach (array_unique($bundlePaths[1]) as $bundlePath) {
            self::assertFileExists($this->bundleRootPath() . '/' . $bundlePath);
        }
    }

    public function testTheCommittedInterfaceListMatchesTheElementsMarkedAsApi(): void
    {
        preg_match_all('/^\s*- `((?:Script|Model|Service)\\\\\w+)(?:::(\w+)\(\))?`:/m', $this->migration(), $listedElements, PREG_SET_ORDER);

        self::assertNotSame([], $listedElements);

        $listedClasses = [];

        foreach ($listedElements as $listedElement) {
            $className = self::EINVOICING_NAMESPACE . $listedElement[1];

            self::assertTrue(class_exists($className) || interface_exists($className), $className);
            self::assertStringContainsString('@api', (string) (new ReflectionClass($className))->getDocComment(), $className);

            if (isset($listedElement[2])) {
                self::assertTrue((new ReflectionMethod($className, $listedElement[2]))->isPublic(), $className . '::' . $listedElement[2]);
            }

            $listedClasses[$className] = true;
        }

        $apiClasses = $this->apiMarkedClasses();

        self::assertNotSame([], $apiClasses);
        self::assertSame([], array_values(array_diff($apiClasses, array_keys($listedClasses))));
    }

    private function migration(): string
    {
        return $this->sourceCode(self::MIGRATION_FILE);
    }

    /**
     * @return list<string>
     */
    private function apiMarkedClasses(): array
    {
        $apiClasses = [];

        // Nur Dateien mit `@api` werden geladen; manche Klassen der Schicht erben von
        // Klassen des Merconis-Core, die ohne Contao nicht ladbar sind.
        foreach ($this->phpFilePaths($this->bundleRootPath() . '/src/EInvoicing') as $phpFilePath) {
            if (!str_contains((string) file_get_contents($phpFilePath), '@api')) {
                continue;
            }

            $relativeClassPath = substr($phpFilePath, strlen($this->bundleRootPath() . '/src/EInvoicing/'), -4);
            $className = self::EINVOICING_NAMESPACE . str_replace('/', '\\', $relativeClassPath);

            if (str_contains((string) (new ReflectionClass($className))->getDocComment(), '@api')) {
                $apiClasses[] = $className;
            }
        }

        sort($apiClasses);

        return $apiClasses;
    }

    private function sourceCode(string $relativePath): string
    {
        $path = $this->bundleRootPath() . '/' . $relativePath;

        if (is_file($path)) {
            return (string) file_get_contents($path);
        }

        return implode("\n", array_map(
            static fn (string $phpFilePath): string => (string) file_get_contents($phpFilePath),
            $this->phpFilePaths($path)
        ));
    }

    /**
     * @return list<string>
     */
    private function phpFilePaths(string $directoryPath): array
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

    private function bundleRootPath(): string
    {
        return dirname(__DIR__, 2);
    }
}
