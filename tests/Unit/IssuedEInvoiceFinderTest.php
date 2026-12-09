<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Service\IssuedEInvoiceFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Erkennung versendeter E-Rechnungs-Dateien unter den abgelegten
 * dynamischen Anhängen (`spec/product/27-e-invoicing.md`, Abschnitte 3.5
 * und 3.6; Impl 0035).
 */
final class IssuedEInvoiceFinderTest extends TestCase
{
    private const GENERATED_FILES = 'files/merconisfiles/dynamicAttachmentFiles/generatedFiles/';

    public function testReadsAllSentMessagesOfTheOrderByItsOrderNumber(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects(self::once())
            ->method('fetchFirstColumn')
            ->with(
                self::callback(static fn (string $query): bool => str_contains($query, 'tl_ls_shop_messages_sent')
                    && str_contains($query, 'dynamicAttachmentPaths')
                    && str_contains($query, 'orders.id = messagesSent.orderID')
                    && str_contains($query, 'orders.orderNr = ?')),
                ['20261203114']
            )
            ->willReturn([]);

        self::assertSame([], (new IssuedEInvoiceFinder($connection))->findIssuedEInvoicePaths(' 20261203114 '));
    }

    public function testBlankOrderNumberReadsNothing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('fetchFirstColumn');

        self::assertSame([], (new IssuedEInvoiceFinder($connection))->findIssuedEInvoicePaths('  '));
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function fileNameProvider(): iterable
    {
        yield 'hybrid' => ['invoice-2026120331-zugferd.pdf', true];
        yield 'hybrid with collision suffix' => ['invoice-2026120331-zugferd-0a1b2c3d.pdf', true];
        yield 'hybrid with order number as invoice number' => ['invoice-20261203114-zugferd.pdf', true];
        yield 'xml' => ['invoice-2026120325.xml', true];
        yield 'xml with collision suffix' => ['invoice-2026120325-9f8e7d6c.xml', true];
        yield 'classic pdf invoice' => ['invoice_2026120331.pdf', false];
        yield 'pdf without zugferd' => ['invoice-2026120331.pdf', false];
        yield 'hybrid with invalid suffix' => ['invoice-2026120331-zugferd-XYZ.pdf', false];
        yield 'hybrid with too short suffix' => ['invoice-2026120331-zugferd-0a1b2c.pdf', false];
        yield 'xml without number' => ['invoice-.xml', false];
        yield 'upper case extension' => ['invoice-2026120331-zugferd.PDF', false];
        yield 'other xml' => ['order-2026120325.xml', false];
        yield 'other attachment' => ['delivery-note-2026120331.pdf', false];
    }

    /**
     * @dataProvider fileNameProvider
     */
    #[DataProvider('fileNameProvider')]
    public function testRecognizesTheFileNamesOfTheEInvoice(string $fileName, bool $isEInvoice): void
    {
        $foundPaths = $this->createFinder([serialize([self::GENERATED_FILES . $fileName])])->findIssuedEInvoicePaths('20261203114');

        self::assertSame($isEInvoice ? [self::GENERATED_FILES . $fileName] : [], $foundPaths);
    }

    public function testDecisionIsBasedOnTheBasenameOfTheStoredPath(): void
    {
        $foundPaths = $this->createFinder([
            serialize(['files/invoice-archive-zugferd.pdf/invoice_2026120331.pdf', 'invoice-2026120331-zugferd.pdf']),
        ])->findIssuedEInvoicePaths('20261203114');

        self::assertSame(['invoice-2026120331-zugferd.pdf'], $foundPaths);
    }

    public function testNamesAllEInvoiceFilesOfAllSentMessagesInTheirOrder(): void
    {
        $foundPaths = $this->createFinder([
            serialize([self::GENERATED_FILES . 'invoice-2026120331-zugferd.pdf', self::GENERATED_FILES . 'invoice_2026120331.pdf']),
            serialize([]),
            null,
            '',
            serialize([self::GENERATED_FILES . 'invoice-2026120332.xml', 17, self::GENERATED_FILES . 'invoice-2026120332-zugferd-0a1b2c3d.pdf']),
        ])->findIssuedEInvoicePaths('20261203114');

        self::assertSame(
            [
                self::GENERATED_FILES . 'invoice-2026120331-zugferd.pdf',
                self::GENERATED_FILES . 'invoice-2026120332.xml',
                self::GENERATED_FILES . 'invoice-2026120332-zugferd-0a1b2c3d.pdf',
            ],
            $foundPaths
        );
    }

    public function testMessagesWithoutEInvoiceFileLeaveTheGenerationPossible(): void
    {
        $foundPaths = $this->createFinder([
            serialize([]),
            serialize([self::GENERATED_FILES . 'invoice_2026120326.pdf']),
        ])->findIssuedEInvoicePaths('20261203112');

        self::assertSame([], $foundPaths);
    }

    /**
     * @param list<string|null> $serializedAttachmentPathLists
     */
    private function createFinder(array $serializedAttachmentPathLists): IssuedEInvoiceFinder
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn($serializedAttachmentPathLists);

        return new IssuedEInvoiceFinder($connection);
    }
}
