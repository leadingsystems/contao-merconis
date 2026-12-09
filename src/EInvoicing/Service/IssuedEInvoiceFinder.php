<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use Contao\StringUtil;
use Doctrine\DBAL\Connection;

/**
 * Ermittelt die E-Rechnungs-Dateien, die zu einer Bestellung bereits mit
 * einer Nachricht versendet wurden (`spec/product/27-e-invoicing.md`,
 * Abschnitt 3.6, "Bereits ausgestellte Rechnung"; Impl 0035). Quelle sind
 * die abgelegten dynamischen Anhänge in `tl_ls_shop_messages_sent`
 * (`spec/product/11-messaging-system.md`, Abschnitt 3.1); eine eigene
 * Persistenz gibt es nicht (ADR 0006, Entscheidung 2).
 */
final class IssuedEInvoiceFinder
{
    /**
     * Dateinamen nach Abschnitt 3.5, optional mit dem Kollisionssuffix des
     * `EInvoicingDocumentWriter` (Bindestrich und acht Hexadezimalzeichen).
     */
    private const E_INVOICE_FILE_NAME_PATTERNS = [
        '/^invoice-.+-zugferd(-[0-9a-f]{8})?\.pdf$/',
        '/^invoice-.+(-[0-9a-f]{8})?\.xml$/',
    ];

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<string> Abgelegte Pfade der E-Rechnungs-Dateien in der Reihenfolge der gesendeten Nachrichten
     */
    public function findIssuedEInvoicePaths(string $orderNumber): array
    {
        $normalizedOrderNumber = trim($orderNumber);

        if ($normalizedOrderNumber === '') {
            return [];
        }

        $serializedAttachmentPathLists = $this->connection->fetchFirstColumn(
            'SELECT messagesSent.dynamicAttachmentPaths
            FROM tl_ls_shop_messages_sent messagesSent
            INNER JOIN tl_ls_shop_orders orders ON orders.id = messagesSent.orderID
            WHERE orders.orderNr = ?
            ORDER BY messagesSent.id',
            [$normalizedOrderNumber]
        );

        $issuedEInvoicePaths = [];

        foreach ($serializedAttachmentPathLists as $serializedAttachmentPaths) {
            foreach (StringUtil::deserialize($serializedAttachmentPaths, true) as $attachmentPath) {
                if (is_string($attachmentPath) && $this->isEInvoiceFileName(basename($attachmentPath))) {
                    $issuedEInvoicePaths[] = $attachmentPath;
                }
            }
        }

        return $issuedEInvoicePaths;
    }

    private function isEInvoiceFileName(string $fileName): bool
    {
        foreach (self::E_INVOICE_FILE_NAME_PATTERNS as $fileNamePattern) {
            if (preg_match($fileNamePattern, $fileName) === 1) {
                return true;
            }
        }

        return false;
    }
}
