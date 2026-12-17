<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingVisibleCommentResolver;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFailureTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Kommentar-Datei des sichtbaren Teils (`spec/product/27-e-invoicing.md`,
 * Abschnitt 3.9; Impl 0040). Die Datei liegt nur im temporären
 * Projektverzeichnis des Tests, nie im Testsystem.
 */
final class EInvoicingVisibleCommentResolverTest extends TestCase
{
    private const ORDER_DATA = ['orderNr' => '2026120293', 'customerData' => ['personalData' => ['firstname' => 'Erika']]];

    private string $projectDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = sys_get_temp_dir() . '/merconis-einvoice-visible-comment-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);
        EInvoicingLanguageFileLoaderStub::reset();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
        EInvoicingLanguageFileLoaderStub::reset();

        parent::tearDown();
    }

    public function testMissingFileResultsInNoComment(): void
    {
        self::assertSame('', $this->createResolver()->resolve(self::ORDER_DATA, 'de'));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function emptyTextProvider(): iterable
    {
        yield 'leerer Text' => [''];
        yield 'nur Leerraum' => ["  \n\t"];
        yield 'nur Leerzeichen' => ['   '];
        yield 'nur Zeilenumbrüche' => ["\n\r\n\r"];
    }

    #[DataProvider('emptyTextProvider')]
    public function testEmptyTextResultsInNoComment(string $returnedText): void
    {
        $this->writeCommentFile("<?php\n\nreturn static fn (array \$orderData, string \$language): string => " . var_export($returnedText, true) . ";\n");

        self::assertSame('', $this->createResolver()->resolve(self::ORDER_DATA, 'de'));
    }

    public function testValidHtmlIsReturnedUnchanged(): void
    {
        $this->writeCommentFile("<?php\n\nreturn static fn (array \$orderData, string \$language): string => ' <p>Lieferung <b>frei Haus</b></p>\n';\n");

        self::assertSame(" <p>Lieferung <b>frei Haus</b></p>\n", $this->createResolver()->resolve(self::ORDER_DATA, 'de'));
    }

    public function testFunctionReceivesTheOrderDataAndTheOrderLanguage(): void
    {
        $this->writeCommentFile(
            "<?php\n\nreturn static function (array \$orderData, string \$language): string {\n"
            . "    return \$orderData['orderNr'] . '|' . \$orderData['customerData']['personalData']['firstname'] . '|' . \$language;\n"
            . "};\n"
        );
        $resolver = $this->createResolver();

        self::assertSame('2026120293|Erika|de', $resolver->resolve(self::ORDER_DATA, 'de'));
        self::assertSame('2026120293|Erika|en', $resolver->resolve(self::ORDER_DATA, 'en'));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function invalidCommentFileProvider(): iterable
    {
        yield 'Syntaxfehler (ParseError)' => [
            "<?php\n\nreturn static function (array \$orderData, string \$language): string {\n    return '<p>offen</p>'\n",
            EInvoicingVisibleCommentResolver::FAILURE_TYPE_LOAD_FAILED,
        ];
        yield 'Ausnahme beim Einbinden' => [
            "<?php\n\nthrow new \\RuntimeException('Kommentar kaputt');\n",
            EInvoicingVisibleCommentResolver::FAILURE_TYPE_LOAD_FAILED,
        ];
        yield 'Error beim Einbinden' => [
            "<?php\n\nreturn merconis_undefined_comment_function();\n",
            EInvoicingVisibleCommentResolver::FAILURE_TYPE_LOAD_FAILED,
        ];
        yield 'Rückgabe ist ein Text statt einer Funktion' => [
            "<?php\n\nreturn '<p>Text statt Funktion</p>';\n",
            EInvoicingVisibleCommentResolver::FAILURE_TYPE_NOT_CALLABLE,
        ];
        yield 'keine Rückgabe' => [
            "<?php\n\n\$comment = static fn (array \$orderData, string \$language): string => '<p>nie</p>';\n",
            EInvoicingVisibleCommentResolver::FAILURE_TYPE_NOT_CALLABLE,
        ];
        yield 'Ausnahme in der Funktion' => [
            "<?php\n\nreturn static function (array \$orderData, string \$language): string {\n    throw new \\RuntimeException('Kommentar nicht verfügbar');\n};\n",
            EInvoicingVisibleCommentResolver::FAILURE_TYPE_CALL_FAILED,
        ];
        yield 'Error in der Funktion' => [
            "<?php\n\nreturn static function (array \$orderData, string \$language): string {\n    return merconis_undefined_comment_function();\n};\n",
            EInvoicingVisibleCommentResolver::FAILURE_TYPE_CALL_FAILED,
        ];
        yield 'TypeError durch unpassende Signatur' => [
            "<?php\n\nreturn static fn (int \$orderData): string => '<p>nie</p>';\n",
            EInvoicingVisibleCommentResolver::FAILURE_TYPE_CALL_FAILED,
        ];
        yield 'Rückgabe null' => [
            "<?php\n\nreturn static fn (array \$orderData, string \$language) => null;\n",
            EInvoicingVisibleCommentResolver::FAILURE_TYPE_RESULT_NOT_STRING,
        ];
        yield 'Rückgabe Array' => [
            "<?php\n\nreturn static fn (array \$orderData, string \$language) => ['<p>Liste</p>'];\n",
            EInvoicingVisibleCommentResolver::FAILURE_TYPE_RESULT_NOT_STRING,
        ];
    }

    #[DataProvider('invalidCommentFileProvider')]
    public function testInvalidCommentFileIsRejectedWithPathAndFailureType(string $commentFileContent, string $expectedFailureType): void
    {
        $this->writeCommentFile($commentFileContent);

        $generationException = $this->captureGenerationException(
            fn () => $this->createResolver()->resolve(self::ORDER_DATA, 'de')
        );

        self::assertSame(
            [[
                EInvoicingErrorCode::VISIBLE_COMMENT_INVALID,
                ['file' => EInvoicingVisibleCommentResolver::COMMENT_FILE_PATH, 'failureType' => $expectedFailureType],
            ]],
            $this->describeFailureReasons($generationException)
        );
    }

    /**
     * `tl_log` und Console erhalten die Beschreibung auf Englisch, die
     * Händlerbenachrichtigung in der Fallback-Sprache; beide nennen Pfad und
     * Fehlerart.
     */
    public function testFormattedReasonNamesPathAndFailureTypeInBothLanguages(): void
    {
        $this->writeCommentFile("<?php\n\nreturn '<p>Text statt Funktion</p>';\n");
        $generationException = $this->captureGenerationException(
            fn () => $this->createResolver()->resolve(self::ORDER_DATA, 'de')
        );
        $framework = EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class));
        $formatter = new EInvoicingFailureReasonFormatter($framework);

        foreach (['en', 'de'] as $language) {
            $formattedReasons = $formatter->formatThrowable($generationException, $language);

            self::assertCount(1, $formattedReasons);
            self::assertStringStartsWith('[EINVOICING_VISIBLE_COMMENT_INVALID] ', $formattedReasons[0]);
            self::assertStringContainsString('(' . EInvoicingVisibleCommentResolver::COMMENT_FILE_PATH . ')', $formattedReasons[0]);
            self::assertStringContainsString(': not_callable)', $formattedReasons[0]);
        }
    }

    /**
     * Die Datei wird bei jeder Erzeugung neu eingebunden; eine anonyme
     * Funktion lässt sich daher beliebig oft laden.
     */
    public function testCommentFileCanBeLoadedOncePerGenerationRepeatedly(): void
    {
        $this->writeCommentFile("<?php\n\nreturn static fn (array \$orderData, string \$language): string => '<p>' . \$language . '</p>';\n");
        $resolver = $this->createResolver();

        self::assertSame('<p>de</p>', $resolver->resolve(self::ORDER_DATA, 'de'));
        self::assertSame('<p>de</p>', $resolver->resolve(self::ORDER_DATA, 'de'));
        self::assertSame('<p>en</p>', (new EInvoicingVisibleCommentResolver($this->projectDir))->resolve(self::ORDER_DATA, 'en'));
    }

    private function createResolver(): EInvoicingVisibleCommentResolver
    {
        return new EInvoicingVisibleCommentResolver($this->projectDir);
    }

    private function writeCommentFile(string $content): void
    {
        $commentFilePath = $this->projectDir . '/' . EInvoicingVisibleCommentResolver::COMMENT_FILE_PATH;

        if (!is_dir(dirname($commentFilePath))) {
            mkdir(dirname($commentFilePath), 0775, true);
        }

        file_put_contents($commentFilePath, $content);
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
