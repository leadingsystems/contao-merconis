<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingOutputFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ausgabeform nach dem flexiblen Parameter `einvoicingOutputFormat` des
 * Nachrichtenmodells (`spec/product/27-e-invoicing.md`, Abschnitt 3.1).
 */
final class EInvoicingOutputFormatTest extends TestCase
{
    public function testWithoutEntryTheHybridDocumentIsGenerated(): void
    {
        self::assertSame(EInvoicingOutputFormat::HYBRID, EInvoicingOutputFormat::tryFromMessageModelParameters([]));
        self::assertSame(
            EInvoicingOutputFormat::HYBRID,
            EInvoicingOutputFormat::tryFromMessageModelParameters(['otherParameter' => 'xml'])
        );
    }

    public function testHybridAndXmlSelectTheirOutputForm(): void
    {
        self::assertSame(
            EInvoicingOutputFormat::HYBRID,
            EInvoicingOutputFormat::tryFromMessageModelParameters(['einvoicingOutputFormat' => 'hybrid'])
        );
        self::assertSame(
            EInvoicingOutputFormat::XML,
            EInvoicingOutputFormat::tryFromMessageModelParameters(['einvoicingOutputFormat' => 'xml'])
        );
    }

    /**
     * @return iterable<string, array{0: mixed, 1: string}>
     */
    public static function invalidParameterValueProvider(): iterable
    {
        yield 'console value both' => ['both', 'both'];
        yield 'upper case' => ['XML', 'XML'];
        yield 'surrounding blank' => [' xml', ' xml'];
        yield 'other value' => ['pdf', 'pdf'];
        yield 'empty value' => ['', ''];
        yield 'keyword entered twice' => [['xml', 'hybrid'], 'xml, hybrid'];
    }

    /**
     * @dataProvider invalidParameterValueProvider
     */
    #[DataProvider('invalidParameterValueProvider')]
    public function testEveryOtherValueIsInvalidAndNamedInTheFailureReason(mixed $parameterValue, string $expectedReasonParameter): void
    {
        $flexParameters = ['einvoicingOutputFormat' => $parameterValue];

        self::assertNull(EInvoicingOutputFormat::tryFromMessageModelParameters($flexParameters));

        $failureReason = EInvoicingOutputFormat::invalidMessageModelParameterReason($flexParameters);

        self::assertSame(EInvoicingErrorCode::INVALID_OUTPUT_FORMAT, $failureReason->code);
        self::assertSame(['outputFormat' => $expectedReasonParameter], $failureReason->parameters);
    }
}
