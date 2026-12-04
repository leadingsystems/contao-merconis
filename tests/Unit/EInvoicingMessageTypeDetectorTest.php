<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/InvoiceNumberResolutionTestDatabase.php';

use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingMessageTypeDetector;
use LeadingSystems\MerconisBundle\Tests\Support\InvoiceNumberResolutionTestDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Erkennung des E-Rechnungs-Nachrichtentyps über die Markierung im Inhalt
 * des zugeordneten Scripts (`spec/product/27-e-invoicing.md`, Abschnitt 3.8;
 * Impl 0036).
 */
final class EInvoicingMessageTypeDetectorTest extends TestCase
{
    private const EINVOICING_SCRIPT_UUID = '451655a0e4dd11f1b21c2a2dd77c5aee';

    private const STANDARD_INVOICE_SCRIPT_UUID = '08452722393011efbb30ab459c5a3345';

    private string $projectDir;

    private InvoiceNumberResolutionTestDatabase $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = sys_get_temp_dir() . '/merconis-einvoicing-detector-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir . '/files/scripts', 0775, true);

        $this->database = new InvoiceNumberResolutionTestDatabase();
        $this->database->filePathsByBinaryUuid[hex2bin(self::EINVOICING_SCRIPT_UUID)] = 'files/scripts/dynamicAttachment_einvoice_01.php';
        $this->database->filePathsByBinaryUuid[hex2bin(self::STANDARD_INVOICE_SCRIPT_UUID)] = 'files/scripts/dynamicAttachment_invoice_01.php';

        $this->writeProjectFile(
            'files/scripts/dynamicAttachment_einvoice_01.php',
            "<?php\nclass dynamicAttachment_einvoice_01\n{\n    public const MERCONIS_EINVOICING_SCRIPT = true;\n}\n"
        );
        $this->writeProjectFile(
            'files/scripts/dynamicAttachment_invoice_01.php',
            "<?php\nclass dynamicAttachment_invoice_01\n{\n}\n"
        );
    }

    protected function tearDown(): void
    {
        foreach (glob($this->projectDir . '/files/scripts/*') ?: [] as $filePath) {
            unlink($filePath);
        }

        rmdir($this->projectDir . '/files/scripts');
        rmdir($this->projectDir . '/files');
        rmdir($this->projectDir);

        unset($GLOBALS['merconisEInvoicingDetectorTestIncluded']);

        parent::tearDown();
    }

    public function testScriptWithMarkerMakesTheMessageTypeAnEInvoicingMessageType(): void
    {
        $this->database->addMessageModel(4, [
            'dynamicAttachments_de' => [hex2bin(self::EINVOICING_SCRIPT_UUID)],
            'dynamicAttachments_en' => [hex2bin(self::EINVOICING_SCRIPT_UUID)],
        ]);

        self::assertTrue($this->createDetector()->isEInvoicingMessageType(4));
    }

    public function testScriptWithoutMarkerDoesNotMakeTheMessageTypeAnEInvoicingMessageType(): void
    {
        $this->database->addMessageModel(9, [
            'dynamicAttachments_de' => [hex2bin(self::STANDARD_INVOICE_SCRIPT_UUID)],
        ]);

        self::assertFalse($this->createDetector()->isEInvoicingMessageType(9));
    }

    public function testMessageTypeWithoutMessageModelsOrDynamicAttachmentsIsNoEInvoicingMessageType(): void
    {
        $this->database->addMessageModel(1, []);

        $detector = $this->createDetector();

        self::assertFalse($detector->isEInvoicingMessageType(1));
        self::assertFalse($detector->isEInvoicingMessageType(99));
    }

    public function testOneOfSeveralMessageModelsWithMarkedScriptIsSufficient(): void
    {
        $this->database->addMessageModel(4, [
            'dynamicAttachments_de' => [hex2bin(self::STANDARD_INVOICE_SCRIPT_UUID)],
        ]);
        $this->database->addMessageModel(4, [
            'dynamicAttachments_de' => [hex2bin(self::EINVOICING_SCRIPT_UUID)],
        ]);
        $this->database->addMessageModel(5, [
            'dynamicAttachments_de' => [hex2bin(self::STANDARD_INVOICE_SCRIPT_UUID)],
        ]);

        $detector = $this->createDetector();

        self::assertTrue($detector->isEInvoicingMessageType(4));
        self::assertFalse($detector->isEInvoicingMessageType(5));
    }

    public function testMarkedScriptInOnlyOneLanguageColumnIsSufficient(): void
    {
        $this->database->addMessageModel(4, [
            'dynamicAttachments_de' => null,
            'dynamicAttachments_en' => [hex2bin(self::STANDARD_INVOICE_SCRIPT_UUID), hex2bin(self::EINVOICING_SCRIPT_UUID)],
        ]);

        self::assertTrue($this->createDetector()->isEInvoicingMessageType(4));
    }

    public function testColumnWithoutLanguageSuffixIsNotEvaluated(): void
    {
        $this->database->addMessageModel(4, [
            'dynamicAttachments' => [hex2bin(self::EINVOICING_SCRIPT_UUID)],
        ]);

        self::assertFalse($this->createDetector()->isEInvoicingMessageType(4));
    }

    public function testRenamedCopyWithMarkerIsDetectedRegardlessOfItsFileName(): void
    {
        $this->writeProjectFile(
            'files/scripts/my_merchant_invoice.php',
            "<?php\nclass my_merchant_invoice\n{\n    public const MERCONIS_EINVOICING_SCRIPT = true;\n}\n"
        );
        $this->database->filePathsById[17] = 'files/scripts/my_merchant_invoice.php';
        $this->database->addMessageModel(4, ['dynamicAttachments_de' => ['17']]);

        self::assertTrue($this->createDetector()->isEInvoicingMessageType(4));
    }

    public function testFileNameOfTheEInvoicingScriptWithoutMarkerIsNotDetected(): void
    {
        $this->writeProjectFile(
            'files/scripts/dynamicAttachment_einvoice_01.php',
            "<?php\nclass dynamicAttachment_einvoice_01\n{\n}\n"
        );
        $this->database->addMessageModel(4, ['dynamicAttachments_de' => [hex2bin(self::EINVOICING_SCRIPT_UUID)]]);

        self::assertFalse($this->createDetector()->isEInvoicingMessageType(4));
    }

    public function testMarkedFileIsReadButNeitherIncludedNorInstantiated(): void
    {
        $this->writeProjectFile(
            'files/scripts/side_effect_script.php',
            "<?php\n\$GLOBALS['merconisEInvoicingDetectorTestIncluded'] = true;\n"
            . "class merconis_einvoicing_detector_side_effect_script\n{\n    public const MERCONIS_EINVOICING_SCRIPT = true;\n}\n"
            . "throw new \\RuntimeException('The script must not be included.');\n"
        );
        $this->database->addMessageModel(4, ['dynamicAttachments_de' => ['files/scripts/side_effect_script.php']]);

        self::assertTrue($this->createDetector()->isEInvoicingMessageType(4));
        self::assertArrayNotHasKey('merconisEInvoicingDetectorTestIncluded', $GLOBALS);
        self::assertFalse(class_exists('merconis_einvoicing_detector_side_effect_script', false));
    }

    /**
     * @return iterable<string, array{0: mixed, 1: bool}>
     */
    public static function fileReferenceProvider(): iterable
    {
        yield 'binary UUID' => [hex2bin(self::EINVOICING_SCRIPT_UUID), true];
        yield 'string UUID' => ['451655a0-e4dd-11f1-b21c-2a2dd77c5aee', true];
        yield 'numeric ID' => ['23', true];
        yield 'plain path' => ['files/scripts/dynamicAttachment_einvoice_01.php', true];
        yield 'unknown UUID' => [hex2bin('451655a0e4dd11f1b21c2a2dd77c5aef'), false];
        yield 'unknown ID' => ['24', false];
        yield 'path of a missing file' => ['files/scripts/missing.php', false];
        yield 'empty value' => ['', false];
        yield 'non-scalar value' => [['files/scripts/dynamicAttachment_einvoice_01.php'], false];
    }

    #[DataProvider('fileReferenceProvider')]
    public function testFileReferenceIsResolvedLikeTheMessageDispatch(mixed $fileReference, bool $expectedDetection): void
    {
        $this->database->filePathsById[23] = 'files/scripts/dynamicAttachment_einvoice_01.php';
        $this->database->addMessageModel(4, ['dynamicAttachments_de' => [$fileReference]]);

        self::assertSame($expectedDetection, $this->createDetector()->isEInvoicingMessageType(4));
    }

    private function createDetector(): EInvoicingMessageTypeDetector
    {
        return new EInvoicingMessageTypeDetector(
            $this->database->configureConnection($this->createMock(Connection::class)),
            $this->projectDir
        );
    }

    private function writeProjectFile(string $relativePath, string $content): void
    {
        file_put_contents($this->projectDir . '/' . $relativePath, $content);
    }
}
