<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFailureTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use LeadingSystems\MerconisBundle\EInvoicing\Exception\InvoiceValidationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFailureTestSupport;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingLanguageFileLoaderStub;
use PHPUnit\Framework\TestCase;

final class EInvoicingFailureReasonFormatterTest extends TestCase
{
    private bool $languageStringsExisted = false;

    private mixed $originalLanguageStrings = null;

    private mixed $originalLanguage = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $this->originalLanguageStrings = $GLOBALS['TL_LANG'] ?? null;
        $this->originalLanguage = $GLOBALS['TL_LANGUAGE'] ?? null;
        $GLOBALS['TL_LANGUAGE'] = 'en';
        EInvoicingLanguageFileLoaderStub::reset();
    }

    protected function tearDown(): void
    {
        if ($this->languageStringsExisted) {
            $GLOBALS['TL_LANG'] = $this->originalLanguageStrings;
        } else {
            unset($GLOBALS['TL_LANG']);
        }

        if ($this->originalLanguage === null) {
            unset($GLOBALS['TL_LANGUAGE']);
        } else {
            $GLOBALS['TL_LANGUAGE'] = $this->originalLanguage;
        }

        EInvoicingLanguageFileLoaderStub::reset();

        parent::tearDown();
    }

    public function testFormatsReasonWithParameterInEnglish(): void
    {
        $formattedFailureReason = $this->createFormatter()->format(
            new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_152, ['lineId' => '3']),
            'en'
        );

        self::assertSame(
            '[EINVOICING_MISSING_BT_152] The VAT rate (BT-152) of line item 3 is missing.',
            $formattedFailureReason
        );
    }

    public function testFormatsReasonWithParameterInGerman(): void
    {
        $formattedFailureReason = $this->createFormatter()->format(
            new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_89, ['paymentMeansCode' => '59']),
            'de'
        );

        self::assertSame(
            '[EINVOICING_MISSING_BT_89] Für den Zahlungsart-Code 59 ist die Mandatsreferenz (BT-89) erforderlich.',
            $formattedFailureReason
        );
    }

    public function testFormatsReasonWithoutParametersInBothLanguages(): void
    {
        $formatter = $this->createFormatter();
        $failureReason = new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27);

        self::assertSame('[EINVOICING_MISSING_BT_27] The seller name (BT-27) is missing.', $formatter->format($failureReason, 'en'));
        self::assertSame('[EINVOICING_MISSING_BT_27] Der Verkäufername (BT-27) fehlt.', $formatter->format($failureReason, 'de'));
    }

    /**
     * Impl 0049: zuerst der normale Aufruf in der aktuellen Sprache (ohne
     * Sprache, ohne `$noCache`), danach die Sprache der Auflösung.
     */
    public function testLoadsTheCurrentLanguageNormallyBeforeTheRequestedLanguageWithoutCache(): void
    {
        $this->createFormatter()->format(new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27), 'de');

        self::assertSame([['einvoicing', null, false], ['einvoicing', 'de', true]], EInvoicingLanguageFileLoaderStub::$calls);
    }

    public function testRestoresPreviouslyLoadedLanguageStringsAfterResolution(): void
    {
        $GLOBALS['TL_LANG'] = ['MSC' => ['previousKey' => 'previous value']];
        EInvoicingLanguageFileLoaderStub::loadLanguageFile('einvoicing');
        $languageStringsBeforeResolution = $GLOBALS['TL_LANG'];

        $this->createFormatter()->format(new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27), 'de');

        self::assertSame($languageStringsBeforeResolution, $GLOBALS['TL_LANG']);
    }

    /**
     * Impl 0049: Ist die Datei im Request noch nicht geladen, enthält
     * `$GLOBALS['TL_LANG']` danach die Texte der aktuellen Sprache, nicht die
     * der Auflösung; ein weiterer normaler Aufruf ist dann nicht nötig.
     */
    public function testLeavesTheTextsOfTheCurrentLanguageWhenNoneWereLoadedBefore(): void
    {
        unset($GLOBALS['TL_LANG']);

        $this->createFormatter()->format(new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27), 'de');

        self::assertSame(
            'The seller name (BT-27) is missing.',
            $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['ls_contao-merconis']['einvoicingFailureReasons']['EINVOICING_MISSING_BT_27']
        );
        self::assertSame('loaded-by-stub-en', $GLOBALS['TL_LANG']['MSC']['textDirection']);
    }

    public function testRestoresLanguageStringsWhenLoadingFails(): void
    {
        $GLOBALS['TL_LANG'] = ['MSC' => ['previousKey' => 'previous value']];
        EInvoicingLanguageFileLoaderStub::loadLanguageFile('einvoicing');
        $languageStringsBeforeResolution = $GLOBALS['TL_LANG'];
        EInvoicingLanguageFileLoaderStub::$throwOnLoad = true;

        try {
            $this->createFormatter()->format(new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27), 'de');
            self::fail('Expected the language file loading to fail.');
        } catch (\RuntimeException $runtimeException) {
            self::assertSame('Language file loading failed.', $runtimeException->getMessage());
        }

        self::assertSame($languageStringsBeforeResolution, $GLOBALS['TL_LANG']);
    }

    public function testFormatsSimultaneousReasonsIndividuallyInOrder(): void
    {
        $formattedFailureReasons = $this->createFormatter()->formatThrowable(
            new InvoiceValidationException([
                new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_89, ['paymentMeansCode' => '59']),
                new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_91, ['paymentMeansCode' => '59']),
            ]),
            'en'
        );

        self::assertSame(
            [
                '[EINVOICING_MISSING_BT_89] Payment means code 59 requires the mandate reference (BT-89).',
                '[EINVOICING_MISSING_BT_91] Payment means code 59 requires the buyer IBAN (BT-91).',
            ],
            $formattedFailureReasons
        );
    }

    public function testRuntimeErrorWithoutMessageUsesDescriptionWithoutEmptyParameter(): void
    {
        $formatter = $this->createFormatter();

        self::assertSame(
            ['[EINVOICING_RUNTIME_ERROR] An unexpected error occurred during e-invoice generation.'],
            $formatter->formatThrowable(new \RuntimeException(''), 'en')
        );
        self::assertSame(
            ['[EINVOICING_RUNTIME_ERROR] Bei der Erzeugung der E-Rechnung ist ein unerwarteter Fehler aufgetreten.'],
            $formatter->formatThrowable(new \RuntimeException('   '), 'de')
        );
    }

    public function testRuntimeErrorKeepsTheOriginalMessageUntranslated(): void
    {
        $formatter = $this->createFormatter();
        $foreignException = new \LogicException('Library failure: invalid XML node.');

        self::assertSame(
            ['[EINVOICING_RUNTIME_ERROR] An unexpected error occurred during e-invoice generation: Library failure: invalid XML node.'],
            $formatter->formatThrowable($foreignException, 'en')
        );
        self::assertSame(
            ['[EINVOICING_RUNTIME_ERROR] Bei der Erzeugung der E-Rechnung ist ein unerwarteter Fehler aufgetreten: Library failure: invalid XML node.'],
            $formatter->formatThrowable($foreignException, 'de')
        );
    }

    private function createFormatter(): EInvoicingFailureReasonFormatter
    {
        return new EInvoicingFailureReasonFormatter(
            EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class))
        );
    }
}
