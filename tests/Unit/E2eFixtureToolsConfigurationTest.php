<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Dotenv\Dotenv;

/**
 * Die versionierten Fixture-Werkzeuge unter `tests/e2e/` enthalten keine Werte des lokalen
 * Systems; fehlt eine Quelle oder ein Wert, brechen sie mit einer Meldung ab, die Datei bzw.
 * Schlüssel nennt (Impl 0034).
 *
 * Die PHP-Werkzeuge laufen dafür als Kopie in einer temporären Verzeichnisstruktur, die die
 * Lage des Bundles unter `vendor/leadingsystems/contao-merconis/` nachbildet. Die
 * `.env.local` der Host-Anwendung bleibt dadurch unberührt.
 */
final class E2eFixtureToolsConfigurationTest extends TestCase
{
    private const VERSIONED_TOOL_FILE_NAMES = [
        'apply-fixture-config.php',
        'run-fixtures.mjs',
        'read-order.php',
        'package.json',
        'package-lock.json',
        'e2e.dist.json',
    ];

    private const LOCAL_SYSTEM_VALUE_PATTERNS = [
        '/ddev\.site/i',
        '/mysql:\/\//i',
        '/\/var\/www\//',
        '/\/home\//',
    ];

    private const SANDBOX_TOOLS_RELATIVE_PATH = 'vendor/leadingsystems/contao-merconis/tests/e2e';

    private string $sandboxRootPath = '';

    protected function tearDown(): void
    {
        if ($this->sandboxRootPath !== '' && is_dir($this->sandboxRootPath)) {
            $this->removeDirectoryRecursively($this->sandboxRootPath);
        }
    }

    public function testVersionedToolFilesContainNoValuesOfTheLocalSystem(): void
    {
        foreach (self::VERSIONED_TOOL_FILE_NAMES as $toolFileName) {
            $toolFileContent = (string) file_get_contents($this->getToolsDirectoryPath() . '/' . $toolFileName);

            self::assertNotSame('', $toolFileContent, $toolFileName);

            foreach (self::LOCAL_SYSTEM_VALUE_PATTERNS as $localSystemValuePattern) {
                self::assertDoesNotMatchRegularExpression($localSystemValuePattern, $toolFileContent, $toolFileName);
            }
        }
    }

    public function testDistributionConfigurationProvidesExampleAndExplanationForEveryKey(): void
    {
        $distributionConfiguration = json_decode(
            (string) file_get_contents($this->getToolsDirectoryPath() . '/e2e.dist.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $explanationsByKey = $distributionConfiguration['_explanation'];
        unset($distributionConfiguration['_explanation']);

        self::assertSame(['baseUrl', 'fixturesDir'], array_keys($distributionConfiguration));

        foreach ($distributionConfiguration as $configurationKey => $exampleValue) {
            self::assertIsString($exampleValue, $configurationKey);
            self::assertNotSame('', trim($exampleValue), $configurationKey);
            self::assertIsString($explanationsByKey[$configurationKey] ?? null, $configurationKey);
            self::assertNotSame('', trim($explanationsByKey[$configurationKey]), $configurationKey);
        }
    }

    /**
     * @dataProvider phpToolProvider
     *
     * @param list<string> $toolArguments
     */
    public function testPhpToolAbortsNamingTheFileWhenHostEnvironmentFileIsMissing(string $toolFileName, array $toolArguments): void
    {
        $sandboxToolPath = $this->createSandboxWithTool($toolFileName);

        [$exitCode, $errorOutput] = $this->runPhpTool($sandboxToolPath, $toolArguments);

        self::assertSame(1, $exitCode, $errorOutput);
        self::assertStringContainsString('Missing file ' . $this->sandboxRootPath . '/.env.local', $errorOutput);
    }

    /**
     * @dataProvider phpToolProvider
     *
     * @param list<string> $toolArguments
     */
    public function testPhpToolAbortsNamingTheKeyWhenDatabaseUrlIsMissing(string $toolFileName, array $toolArguments): void
    {
        $sandboxToolPath = $this->createSandboxWithTool($toolFileName);
        file_put_contents($this->sandboxRootPath . '/.env.local', "APP_SECRET=sandbox\nDATABASE_URL=\n");

        [$exitCode, $errorOutput] = $this->runPhpTool($sandboxToolPath, $toolArguments);

        self::assertSame(1, $exitCode, $errorOutput);
        self::assertStringContainsString('Missing key DATABASE_URL in ' . $this->sandboxRootPath . '/.env.local', $errorOutput);
    }

    public function testApplyFixtureConfigAbortsNamingTheFileWhenLocalConfigurationIsMissing(): void
    {
        $sandboxToolPath = $this->createSandboxWithTool('apply-fixture-config.php');
        $this->writeSandboxEnvironmentFileWithDatabaseUrl();

        [$exitCode, $errorOutput] = $this->runPhpTool($sandboxToolPath, ['S1-EINV-001', '--dry-run']);

        self::assertSame(1, $exitCode, $errorOutput);
        self::assertStringContainsString('Missing file ' . dirname($sandboxToolPath) . '/e2e.local.json', $errorOutput);
    }

    public function testApplyFixtureConfigAbortsNamingTheKeyWhenFixturesDirectoryIsMissing(): void
    {
        $sandboxToolPath = $this->createSandboxWithTool('apply-fixture-config.php');
        $this->writeSandboxEnvironmentFileWithDatabaseUrl();
        file_put_contents(dirname($sandboxToolPath) . '/e2e.local.json', '{"baseUrl": "https://shop.example.test"}');

        [$exitCode, $errorOutput] = $this->runPhpTool($sandboxToolPath, ['S1-EINV-001', '--dry-run']);

        self::assertSame(1, $exitCode, $errorOutput);
        self::assertStringContainsString('Missing key fixturesDir in ' . dirname($sandboxToolPath) . '/e2e.local.json', $errorOutput);
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function phpToolProvider(): array
    {
        return [
            'apply-fixture-config.php' => ['apply-fixture-config.php', ['S1-EINV-001', '--dry-run']],
            'read-order.php' => ['read-order.php', ['sandbox-order-identification-hash']],
        ];
    }

    private function getToolsDirectoryPath(): string
    {
        return dirname(__DIR__) . '/e2e';
    }

    /**
     * Die Werkzeuge laden `vendor/autoload.php` relativ zu ihrer Lage; die Sandbox leitet
     * diesen Aufruf an den Autoloader weiter, der `symfony/dotenv` bereitstellt. Das
     * bundle-eigene `vendor/` von PHPUnit enthält das Paket nicht zwingend.
     */
    private function createSandboxWithTool(string $toolFileName): string
    {
        $this->sandboxRootPath = sys_get_temp_dir() . '/merconis-e2e-tools-' . bin2hex(random_bytes(6));
        $sandboxToolsDirectoryPath = $this->sandboxRootPath . '/' . self::SANDBOX_TOOLS_RELATIVE_PATH;

        if (!mkdir($sandboxToolsDirectoryPath, 0777, true) && !is_dir($sandboxToolsDirectoryPath)) {
            throw new RuntimeException(sprintf('Sandbox directory could not be created: %s', $sandboxToolsDirectoryPath));
        }

        $dotenvClassFilePath = (string) (new ReflectionClass(Dotenv::class))->getFileName();
        $autoloadFilePath = dirname($dotenvClassFilePath, 3) . '/autoload.php';
        file_put_contents(
            $this->sandboxRootPath . '/vendor/autoload.php',
            sprintf("<?php\n\nreturn require %s;\n", var_export($autoloadFilePath, true))
        );

        $sandboxToolPath = $sandboxToolsDirectoryPath . '/' . $toolFileName;
        copy($this->getToolsDirectoryPath() . '/' . $toolFileName, $sandboxToolPath);

        return $sandboxToolPath;
    }

    private function writeSandboxEnvironmentFileWithDatabaseUrl(): void
    {
        file_put_contents($this->sandboxRootPath . '/.env.local', "DATABASE_URL=\"sqlite:///sandbox-unused.db\"\n");
    }

    /**
     * @param list<string> $toolArguments
     *
     * @return array{int, string}
     */
    private function runPhpTool(string $toolPath, array $toolArguments): array
    {
        $toolProcess = proc_open(
            [PHP_BINARY, $toolPath, ...$toolArguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $toolPipes
        );

        if (!is_resource($toolProcess)) {
            throw new RuntimeException(sprintf('Tool could not be started: %s', $toolPath));
        }

        stream_get_contents($toolPipes[1]);
        $errorOutput = (string) stream_get_contents($toolPipes[2]);
        fclose($toolPipes[1]);
        fclose($toolPipes[2]);

        return [proc_close($toolProcess), $errorOutput];
    }

    private function removeDirectoryRecursively(string $directoryPath): void
    {
        $directoryIterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directoryPath, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        /** @var SplFileInfo $directoryEntry */
        foreach ($directoryIterator as $directoryEntry) {
            if ($directoryEntry->isDir()) {
                rmdir($directoryEntry->getPathname());
            } else {
                unlink($directoryEntry->getPathname());
            }
        }

        rmdir($directoryPath);
    }
}
