<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Support;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tabelleninhalte für die Ermittlung der Rechnungsnummer bei manueller
 * Erzeugung. Beantwortet die Leseabfragen von `InvoiceNumberResolver` und
 * `EInvoicingMessageTypeDetector` über einen `Connection`-Mock; schreibende
 * Methoden dürfen nie aufgerufen werden.
 */
final class InvoiceNumberResolutionTestDatabase
{
    /**
     * @var array<string, int> Bestellnummer => Bestell-ID
     */
    public array $orderIdsByOrderNumber = [];

    /**
     * @var list<array<string, mixed>> Zeilen von `tl_ls_shop_messages_sent`
     */
    public array $sentMessages = [];

    /**
     * @var list<array<string, mixed>> Zeilen von `tl_ls_shop_message_model`
     */
    public array $messageModels = [];

    /**
     * @var array<int, array<string, mixed>> Zeilen von `tl_ls_shop_message_type` nach ID
     */
    public array $messageTypesById = [];

    /**
     * @var array<string, string> binäre UUID => Pfad (`tl_files`)
     */
    public array $filePathsByBinaryUuid = [];

    /**
     * @var array<int, string> ID => Pfad (`tl_files`)
     */
    public array $filePathsById = [];

    public function addSentMessage(
        int $orderId,
        int $messageTypeId,
        ?string $counterNr,
        int $sentAt,
        array $dynamicAttachmentPaths = [],
    ): void {
        $this->sentMessages[] = [
            'id' => count($this->sentMessages) + 1,
            'orderID' => $orderId,
            'messageTypeID' => $messageTypeId,
            'counterNr' => $counterNr,
            'dynamicAttachmentPaths' => serialize($dynamicAttachmentPaths),
            'tstamp' => $sentAt,
        ];
    }

    /**
     * @param array<string, list<string>|null> $dynamicAttachmentsByColumn Spaltenname => zugeordnete Dateien
     */
    public function addMessageModel(int $messageTypeId, array $dynamicAttachmentsByColumn): void
    {
        $messageModel = [
            'id' => count($this->messageModels) + 1,
            'pid' => $messageTypeId,
            'member_group' => serialize(['1', '2']),
            'published' => '1',
            'dynamicAttachments' => null,
            'dynamicAttachments_de' => null,
            'dynamicAttachments_en' => null,
        ];

        foreach ($dynamicAttachmentsByColumn as $columnName => $dynamicAttachments) {
            $messageModel[$columnName] = $dynamicAttachments !== null ? serialize($dynamicAttachments) : null;
        }

        $this->messageModels[] = $messageModel;
    }

    /**
     * @param MockObject&Connection $connection Mock aus `TestCase::createMock()`
     */
    public function configureConnection(MockObject&Connection $connection): Connection
    {

        foreach (['executeStatement', 'insert', 'update', 'delete', 'beginTransaction'] as $writingMethod) {
            $connection->expects(TestCase::never())->method($writingMethod);
        }

        $connection
            ->method('fetchOne')
            ->willReturnCallback(fn (string $query, array $parameters = []): mixed => match (true) {
                str_contains($query, 'FROM tl_ls_shop_orders') => $this->orderIdsByOrderNumber[$parameters[0]] ?? false,
                str_contains($query, 'FROM tl_files WHERE uuid') => $this->filePathsByBinaryUuid[$parameters[0]] ?? false,
                str_contains($query, 'FROM tl_files WHERE id') => $this->filePathsById[$parameters[0]] ?? false,
            });

        $connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(fn (string $query, array $parameters = []): array => match (true) {
                str_contains($query, 'FROM tl_ls_shop_messages_sent') => $this->selectSentMessages((int) $parameters[0]),
                str_contains($query, 'FROM tl_ls_shop_message_model') => array_values(array_filter(
                    $this->messageModels,
                    static fn (array $messageModel): bool => $messageModel['pid'] === (int) $parameters[0]
                )),
            });

        $connection
            ->method('fetchAssociative')
            ->willReturnCallback(fn (string $query, array $parameters = []): array|false => match (true) {
                str_contains($query, 'FROM tl_ls_shop_message_type') => $this->messageTypesById[(int) $parameters[0]] ?? false,
            });

        return $connection;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function selectSentMessages(int $orderId): array
    {
        $sentMessagesOfOrder = array_values(array_filter(
            $this->sentMessages,
            static fn (array $sentMessage): bool => $sentMessage['orderID'] === $orderId
        ));

        usort(
            $sentMessagesOfOrder,
            static fn (array $left, array $right): int => [$left['tstamp'], $left['id']] <=> [$right['tstamp'], $right['id']]
        );

        return array_map(
            static fn (array $sentMessage): array => [
                'messageTypeID' => (string) $sentMessage['messageTypeID'],
                'counterNr' => $sentMessage['counterNr'],
                'dynamicAttachmentPaths' => $sentMessage['dynamicAttachmentPaths'],
                'tstamp' => (string) $sentMessage['tstamp'],
            ],
            $sentMessagesOfOrder
        );
    }
}
