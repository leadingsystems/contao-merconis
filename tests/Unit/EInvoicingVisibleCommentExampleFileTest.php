<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingVisibleCommentResolver;
use PHPUnit\Framework\TestCase;

/**
 * Die mitgelieferte Beispieldatei der Kommentar-Datei
 * (`spec/product/27-e-invoicing.md`, Abschnitt 3.9; Impl 0040) gibt eine
 * Funktion mit festem Text je Sprache zurück und wirkt an ihrem Ablageort
 * nicht.
 */
final class EInvoicingVisibleCommentExampleFileTest extends TestCase
{
    private const EXAMPLE_FILE_RELATIVE_PATH = 'pcf-migrations/002-deploy-dynamic-attachment-einvoice-script/einvoicing-visible-comment.example.php';

    private string $projectDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = sys_get_temp_dir() . '/merconis-einvoice-visible-comment-example-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);

        parent::tearDown();
    }

    public function testExampleFileReturnsAFunctionWithANonEmptyTextForGermanAndEnglish(): void
    {
        $commentFunction = (static fn (string $file): mixed => include $file)($this->getExampleFilePath());

        self::assertIsCallable($commentFunction);

        $germanComment = $commentFunction([], 'de');
        $englishComment = $commentFunction([], 'en');

        self::assertIsString($germanComment);
        self::assertIsString($englishComment);
        self::assertNotSame('', trim($germanComment));
        self::assertNotSame('', trim($englishComment));
        self::assertNotSame($germanComment, $englishComment);
        self::assertSame($englishComment, $commentFunction([], 'fr'));
    }

    public function testCopyOfTheExampleFileAtTheTargetPathYieldsTheCommentOfTheOrderLanguage(): void
    {
        $commentFilePath = $this->projectDir . '/' . EInvoicingVisibleCommentResolver::COMMENT_FILE_PATH;
        mkdir(dirname($commentFilePath), 0775, true);
        self::assertTrue(copy($this->getExampleFilePath(), $commentFilePath));

        $resolver = new EInvoicingVisibleCommentResolver($this->projectDir);

        self::assertStringContainsString('Vielen Dank für Ihre Bestellung.', $resolver->resolve(['orderNr' => '2026120293'], 'de'));
        self::assertStringContainsString('Thank you for your order.', $resolver->resolve(['orderNr' => '2026120293'], 'en'));
    }

    public function testExampleFileIsNotNamedLikeTheCommentFile(): void
    {
        self::assertFileExists($this->getExampleFilePath());
        self::assertNotSame(
            basename(EInvoicingVisibleCommentResolver::COMMENT_FILE_PATH),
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
