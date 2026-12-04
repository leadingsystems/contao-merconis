<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Support\PaymentTermsResolver;
use PHPUnit\Framework\TestCase;

/**
 * Zahlungsziel und Zahlungsbedingungen ausschließlich von der Zahlungsmethode
 * (Spec 27, Abschnitt 6.2); leeres Zahlungsziel wirkt wie 0 (Impl 0031).
 */
final class PaymentTermsResolverTest extends TestCase
{
    /**
     * @dataProvider termsDaysProvider
     */
    public function testResolvesTermsDaysFromThePaymentMethod(mixed $termsDays, int $expectedTermsDays): void
    {
        self::assertSame(
            $expectedTermsDays,
            PaymentTermsResolver::resolveTermsDays(['einvoicingPaymentTermsDays' => $termsDays])
        );
    }

    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function termsDaysProvider(): iterable
    {
        yield 'maintained value' => ['14', 14];
        yield 'zero is a valid value' => ['0', 0];
        yield 'empty value acts like zero' => ['', 0];
        yield 'whitespace acts like zero' => ['  ', 0];
        yield 'null acts like zero' => [null, 0];
    }

    public function testMissingTermsDaysFieldActsLikeZero(): void
    {
        self::assertSame(0, PaymentTermsResolver::resolveTermsDays([]));
    }

    public function testIgnoresMemberGroupFieldsInThePassedRecord(): void
    {
        $paymentMethod = [
            'einvoicingPaymentTermsDays' => '14',
            'einvoicingPaymentTermsNote_de' => 'Zahlbar innerhalb von 14 Tagen netto.',
            'lsShopEinvoicingPaymentTermsDays' => '0',
            'lsShopEinvoicingPaymentTermsNote_de' => 'Sofort fällig.',
        ];

        self::assertSame(14, PaymentTermsResolver::resolveTermsDays($paymentMethod));
        self::assertSame('Zahlbar innerhalb von 14 Tagen netto.', PaymentTermsResolver::resolveTermsNote($paymentMethod, 'de'));
    }

    /**
     * @dataProvider termsNoteProvider
     *
     * @param array<string, mixed> $paymentMethod
     */
    public function testResolvesTermsNoteOfThePaymentMethodInTheRequestedLanguage(
        array $paymentMethod,
        string $language,
        ?string $expectedTermsNote,
    ): void {
        self::assertSame($expectedTermsNote, PaymentTermsResolver::resolveTermsNote($paymentMethod, $language));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, ?string}>
     */
    public static function termsNoteProvider(): iterable
    {
        $multilingualPaymentMethod = [
            'einvoicingPaymentTermsNote' => 'Zahlbar innerhalb von 14 Tagen netto.',
            'einvoicingPaymentTermsNote_de' => 'Zahlbar innerhalb von 14 Tagen netto.',
            'einvoicingPaymentTermsNote_en' => 'Payable within 14 days net.',
        ];

        yield 'german' => [$multilingualPaymentMethod, 'de', 'Zahlbar innerhalb von 14 Tagen netto.'];
        yield 'english' => [$multilingualPaymentMethod, 'en', 'Payable within 14 days net.'];
        yield 'language without own text uses the base column' => [$multilingualPaymentMethod, 'fr', 'Zahlbar innerhalb von 14 Tagen netto.'];
        yield 'no text maintained' => [['einvoicingPaymentTermsNote' => '', 'einvoicingPaymentTermsNote_de' => ''], 'de', null];
        yield 'field missing' => [[], 'de', null];
    }

    public function testDueDateIsInvoiceDatePlusTermsDays(): void
    {
        $invoiceDate = new DateTimeImmutable('2026-12-03');

        self::assertSame('2026-12-17', PaymentTermsResolver::resolveDueDate($invoiceDate, 14)->format('Y-m-d'));
        self::assertSame('2026-12-03', PaymentTermsResolver::resolveDueDate($invoiceDate, 0)->format('Y-m-d'));
    }
}
