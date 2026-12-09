<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Model\EInvoicingFieldMapping;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFieldMappingResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EInvoicingFieldMappingResolverTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = sys_get_temp_dir() . '/merconis-einvoice-field-mapping-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);

        parent::tearDown();
    }

    public function testMissingFileResultsInTheStandardMapping(): void
    {
        $fieldMapping = (new EInvoicingFieldMappingResolver($this->projectDir))->resolve();

        self::assertEquals(EInvoicingFieldMapping::standard(), $fieldMapping);
        self::assertSame(['street'], $fieldMapping->formFields(EInvoicingFieldMapping::STREET));
        self::assertSame(['street_alternative'], $fieldMapping->formFields(EInvoicingFieldMapping::STREET_ALTERNATIVE));
        self::assertNull($fieldMapping->formFields(EInvoicingFieldMapping::ADDRESS_LINE_2));
        self::assertNull($fieldMapping->formFields(EInvoicingFieldMapping::ADDRESS_LINE_2_ALTERNATIVE));
        self::assertNull($fieldMapping->formFields(EInvoicingFieldMapping::BUYER_REFERENCE));
        self::assertTrue($fieldMapping->usesOrderCustomerNumber());
    }

    public function testMappingFileEntriesOverrideOnlyTheirKeys(): void
    {
        $this->writeMappingFile("<?php\n\nreturn [\n    'street' => ['strasse', 'hausnummer'],\n    'buyerReference' => 'kommission',\n];\n");

        $fieldMapping = (new EInvoicingFieldMappingResolver($this->projectDir))->resolve();

        self::assertSame(['strasse', 'hausnummer'], $fieldMapping->formFields(EInvoicingFieldMapping::STREET));
        self::assertSame(['kommission'], $fieldMapping->formFields(EInvoicingFieldMapping::BUYER_REFERENCE));
        self::assertSame(['postal'], $fieldMapping->formFields(EInvoicingFieldMapping::POSTAL));
        self::assertSame(['street_alternative'], $fieldMapping->formFields(EInvoicingFieldMapping::STREET_ALTERNATIVE));
        self::assertTrue($fieldMapping->usesOrderCustomerNumber());
    }

    public function testNullForAnOptionalKeyMeansNotTransferred(): void
    {
        $fieldMapping = EInvoicingFieldMappingResolver::fromMappingContent([
            'email' => null,
            'customerNumber' => null,
            'addressLine2_alternative' => null,
        ]);

        self::assertNull($fieldMapping->formFields(EInvoicingFieldMapping::EMAIL));
        self::assertNull($fieldMapping->formFields(EInvoicingFieldMapping::CUSTOMER_NUMBER));
        self::assertNull($fieldMapping->formFields(EInvoicingFieldMapping::ADDRESS_LINE_2_ALTERNATIVE));
        self::assertFalse($fieldMapping->usesOrderCustomerNumber());
    }

    public function testCustomerNumberEntryReplacesTheOrderCustomerNumber(): void
    {
        $fieldMapping = EInvoicingFieldMappingResolver::fromMappingContent(['customerNumber' => 'kundennummer']);

        self::assertSame(['kundennummer'], $fieldMapping->formFields(EInvoicingFieldMapping::CUSTOMER_NUMBER));
        self::assertFalse($fieldMapping->usesOrderCustomerNumber());
    }

    public function testEveryKeyOfTheSpecificationIsKnown(): void
    {
        self::assertSame(
            [
                'company', 'firstname', 'lastname', 'street', 'addressLine2', 'postal', 'city', 'email', 'phone',
                'buyerReference', 'customerNumber', 'company_alternative', 'firstname_alternative',
                'lastname_alternative', 'street_alternative', 'addressLine2_alternative', 'postal_alternative',
                'city_alternative',
            ],
            EInvoicingFieldMapping::keys()
        );
    }

    /**
     * @dataProvider invalidMappingContentProvider
     *
     * @param list<array{0: EInvoicingErrorCode, 1: array<string, string>}> $expectedReasons
     */
    #[DataProvider('invalidMappingContentProvider')]
    public function testInvalidMappingContentIsRejectedWithoutFallback(mixed $mappingContent, array $expectedReasons): void
    {
        $generationException = $this->captureGenerationException(
            static fn () => EInvoicingFieldMappingResolver::fromMappingContent($mappingContent)
        );

        self::assertSame($expectedReasons, $this->describeFailureReasons($generationException));
    }

    /**
     * @return iterable<string, array{0: mixed, 1: list<array{0: EInvoicingErrorCode, 1: array<string, string>}>}>
     */
    public static function invalidMappingContentProvider(): iterable
    {
        yield 'kein Array' => ['street', [[EInvoicingErrorCode::FIELD_MAPPING_INVALID, []]]];
        yield 'unbekannter Schlüssel' => [['strasse' => 'street'], [[EInvoicingErrorCode::FIELD_MAPPING_INVALID, ['key' => 'strasse']]]];
        yield 'nicht übers Mapping änderbarer Schlüssel' => [['country' => 'land'], [[EInvoicingErrorCode::FIELD_MAPPING_INVALID, ['key' => 'country']]]];
        yield 'Liste statt Zuordnung' => [['street'], [[EInvoicingErrorCode::FIELD_MAPPING_INVALID, ['key' => '0']]]];
        yield 'ungültiger Werttyp' => [['street' => 5], [[EInvoicingErrorCode::FIELD_MAPPING_INVALID, ['key' => 'street']]]];
        yield 'leerer Formularfeldname' => [['street' => '  '], [[EInvoicingErrorCode::FIELD_MAPPING_INVALID, ['key' => 'street']]]];
        yield 'leere Liste' => [['street' => []], [[EInvoicingErrorCode::FIELD_MAPPING_INVALID, ['key' => 'street']]]];
        yield 'Liste mit Nicht-String' => [['street' => ['strasse', 7]], [[EInvoicingErrorCode::FIELD_MAPPING_INVALID, ['key' => 'street']]]];
        yield 'Liste mit Schlüsseln' => [['street' => ['a' => 'strasse']], [[EInvoicingErrorCode::FIELD_MAPPING_INVALID, ['key' => 'street']]]];
        yield 'null bei Pflichtschlüssel' => [['street' => null], [[EInvoicingErrorCode::FIELD_MAPPING_INVALID, ['key' => 'street']]]];
        yield 'null bei Firma' => [['company' => null], [[EInvoicingErrorCode::FIELD_MAPPING_INVALID, ['key' => 'company']]]];
        yield 'mehrere Fehler' => [
            ['street' => null, 'phone' => 'telefon', 'unbekannt' => 'x'],
            [
                [EInvoicingErrorCode::FIELD_MAPPING_INVALID, ['key' => 'street']],
                [EInvoicingErrorCode::FIELD_MAPPING_INVALID, ['key' => 'unbekannt']],
            ],
        ];
    }

    public function testFileWithoutReturnedArrayIsRejected(): void
    {
        $this->writeMappingFile("<?php\n\n\$mapping = ['street' => 'strasse'];\n");

        $generationException = $this->captureGenerationException(
            fn () => (new EInvoicingFieldMappingResolver($this->projectDir))->resolve()
        );

        self::assertSame([[EInvoicingErrorCode::FIELD_MAPPING_INVALID, []]], $this->describeFailureReasons($generationException));
    }

    public function testFileWithInvalidEntryIsRejectedWithTheKey(): void
    {
        $this->writeMappingFile("<?php\n\nreturn ['phone' => ['telefon', ''], 'street' => 'strasse'];\n");

        $generationException = $this->captureGenerationException(
            fn () => (new EInvoicingFieldMappingResolver($this->projectDir))->resolve()
        );

        self::assertSame(
            [[EInvoicingErrorCode::FIELD_MAPPING_INVALID, ['key' => 'phone']]],
            $this->describeFailureReasons($generationException)
        );
    }

    public function testFileThrowingAnExceptionOnIncludeIsRejected(): void
    {
        $this->writeMappingFile("<?php\n\nthrow new \\RuntimeException('Mapping kaputt');\n");

        $generationException = $this->captureGenerationException(
            fn () => (new EInvoicingFieldMappingResolver($this->projectDir))->resolve()
        );

        self::assertSame([[EInvoicingErrorCode::FIELD_MAPPING_INVALID, []]], $this->describeFailureReasons($generationException));
    }

    public function testFileWithSyntaxErrorIsRejected(): void
    {
        $this->writeMappingFile("<?php\n\nreturn ['street' => 'strasse'\n");

        $generationException = $this->captureGenerationException(
            fn () => (new EInvoicingFieldMappingResolver($this->projectDir))->resolve()
        );

        self::assertSame([[EInvoicingErrorCode::FIELD_MAPPING_INVALID, []]], $this->describeFailureReasons($generationException));
    }

    private function writeMappingFile(string $content): void
    {
        $mappingFilePath = $this->projectDir . '/' . EInvoicingFieldMappingResolver::MAPPING_FILE_PATH;

        mkdir(dirname($mappingFilePath), 0775, true);
        file_put_contents($mappingFilePath, $content);
    }

    private function captureGenerationException(callable $operation): EInvoicingGenerationException
    {
        try {
            $operation();
        } catch (EInvoicingGenerationException $generationException) {
            return $generationException;
        }

        self::fail('Expected an EInvoicingGenerationException.');
    }

    /**
     * @return list<array{0: EInvoicingErrorCode, 1: array<string, string>}>
     */
    private function describeFailureReasons(EInvoicingGenerationException $generationException): array
    {
        return array_map(
            static fn (EInvoicingFailureReason $failureReason): array => [$failureReason->code, $failureReason->parameters],
            $generationException->failureReasons
        );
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
