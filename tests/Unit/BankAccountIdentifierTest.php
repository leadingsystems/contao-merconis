<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use LeadingSystems\MerconisBundle\EInvoicing\Support\BankAccountIdentifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BankAccountIdentifierTest extends TestCase
{
    public function testNormalizeRemovesSpacesAndUppercasesSpecExample(): void
    {
        self::assertSame('DE48660400180220870000', BankAccountIdentifier::normalize('de48 6604 0018 0220 8700 00'));
    }

    public function testNormalizeRemovesProtectedSpacesTabsAndLineBreaks(): void
    {
        $ibanWithProtectedSpaces = "de48\u{00A0}6604\u{202F}0018\u{2007}0220\t8700\n00 ";

        self::assertSame('DE48660400180220870000', BankAccountIdentifier::normalize($ibanWithProtectedSpaces));
        self::assertSame('BYLADEM1001', BankAccountIdentifier::normalize("byla\u{00A0}dem1 001"));
    }

    public function testNormalizeKeepsEmptyValueEmpty(): void
    {
        self::assertSame('', BankAccountIdentifier::normalize(" \u{00A0} "));
    }

    public function testNormalizeRejectsInvalidUtf8(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        BankAccountIdentifier::normalize("DE48\xFF6604");
    }

    /**
     * @dataProvider validIbanProvider
     */
    #[DataProvider('validIbanProvider')]
    public function testIsValidIbanAcceptsValidIbans(string $normalizedIban): void
    {
        self::assertTrue(BankAccountIdentifier::isValidIban($normalizedIban));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validIbanProvider(): iterable
    {
        yield 'spec example' => ['DE48660400180220870000'];
        yield 'test system account' => ['DE02120300000000202051'];
        yield 'GB with letters in BBAN' => ['GB82WEST12345698765432'];
        yield 'NO shortest length' => ['NO9386011117947'];
    }

    /**
     * @dataProvider invalidIbanProvider
     */
    #[DataProvider('invalidIbanProvider')]
    public function testIsValidIbanRejectsInvalidIbans(string $normalizedIban): void
    {
        self::assertFalse(BankAccountIdentifier::isValidIban($normalizedIban));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidIbanProvider(): iterable
    {
        yield 'wrong check digits' => ['DE49660400180220870000'];
        yield 'wrong account digit' => ['DE48660400180220870001'];
        yield 'not normalized' => ['de48660400180220870000'];
        yield 'too short' => ['DE4866040018'];
        yield 'too long' => ['DE486604001802208700001234567890123'];
        yield 'letters as check digits' => ['DEAB660400180220870000'];
        yield 'digit as country code' => ['1E48660400180220870000'];
        yield 'special character' => ['DE4866040018022087000-'];
        yield 'empty' => [''];
    }

    /**
     * @dataProvider bicLengthProvider
     */
    #[DataProvider('bicLengthProvider')]
    public function testIsValidBicChecksLengthOfEightOrElevenCharacters(string $normalizedBic, bool $expectedValid): void
    {
        self::assertSame($expectedValid, BankAccountIdentifier::isValidBic($normalizedBic));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function bicLengthProvider(): iterable
    {
        yield '8 characters' => ['BYLADEM1', true];
        yield '11 characters' => ['BYLADEM1001', true];
        yield '7 characters' => ['BYLADEM', false];
        yield '9 characters' => ['BYLADEM10', false];
        yield '12 characters' => ['BYLADEM10011', false];
        yield 'empty' => ['', false];
    }
}
