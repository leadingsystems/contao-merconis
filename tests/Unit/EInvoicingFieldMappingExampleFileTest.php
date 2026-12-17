<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use LeadingSystems\MerconisBundle\EInvoicing\Model\EInvoicingFieldMapping;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFieldMappingResolver;
use PHPUnit\Framework\TestCase;

/**
 * Die mitgelieferte Beispieldatei der Mapping-Datei
 * (`spec/product/27-e-invoicing.md`, Abschnitt 6.10) muss für den
 * Mapping-Service gültig sein und im Kommentar alle Schlüssel des
 * Standardmappings nennen.
 */
final class EInvoicingFieldMappingExampleFileTest extends TestCase
{
    private const EXAMPLE_FILE_RELATIVE_PATH = 'pcf-migrations/002-deploy-dynamic-attachment-einvoice-script/einvoicing-field-mapping.example.php';

    private string $projectDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = sys_get_temp_dir() . '/merconis-einvoice-field-mapping-example-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);

        parent::tearDown();
    }

    public function testCopyOfTheExampleFileIsValidAndYieldsTheMappingOfCase22(): void
    {
        $mappingFilePath = $this->projectDir . '/' . EInvoicingFieldMappingResolver::MAPPING_FILE_PATH;
        mkdir(dirname($mappingFilePath), 0775, true);
        self::assertTrue(copy($this->getExampleFilePath(), $mappingFilePath));

        $fieldMapping = (new EInvoicingFieldMappingResolver($this->projectDir))->resolve();

        self::assertEquals(
            EInvoicingFieldMappingResolver::fromMappingContent([
                'street' => ['strasse', 'hausnummer'],
                'buyerReference' => 'kommission',
            ]),
            $fieldMapping
        );
        self::assertSame(['strasse', 'hausnummer'], $fieldMapping->formFields(EInvoicingFieldMapping::STREET));
        self::assertSame(['kommission'], $fieldMapping->formFields(EInvoicingFieldMapping::BUYER_REFERENCE));
        self::assertSame(['street_alternative'], $fieldMapping->formFields(EInvoicingFieldMapping::STREET_ALTERNATIVE));
        self::assertTrue($fieldMapping->usesOrderCustomerNumber());
    }

    public function testCommentNamesEveryKeyOfTheStandardMapping(): void
    {
        $exampleFileContent = file_get_contents($this->getExampleFilePath());
        self::assertIsString($exampleFileContent);

        $commentText = '';

        foreach (token_get_all($exampleFileContent) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $commentText .= $token[1] . "\n";
            }
        }

        $keysMissingInComment = array_values(array_filter(
            EInvoicingFieldMapping::keys(),
            static fn (string $mappingKey): bool => !str_contains($commentText, "'" . $mappingKey . "'")
        ));

        self::assertSame([], $keysMissingInComment);
    }

    public function testExampleFileIsNotNamedLikeTheMappingFile(): void
    {
        self::assertFileExists($this->getExampleFilePath());
        self::assertNotSame(
            basename(EInvoicingFieldMappingResolver::MAPPING_FILE_PATH),
            basename($this->getExampleFilePath())
        );
    }

    private function getExampleFilePath(): string
    {
        return dirname(__DIR__, 2) . '/' . self::EXAMPLE_FILE_RELATIVE_PATH;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
                continue;
            }

            unlink($item->getPathname());
        }

        rmdir($path);
    }
}
