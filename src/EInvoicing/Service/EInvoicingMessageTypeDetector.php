<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use Contao\StringUtil;
use Contao\Validator;
use Doctrine\DBAL\Connection;

/**
 * Erkennt E-Rechnungs-Nachrichtentypen (`spec/product/27-e-invoicing.md`,
 * Abschnitt 3.8): Mindestens ein Nachrichtenmodell des Nachrichtentyps ordnet
 * in einer Sprachspalte von `dynamicAttachments` eine Datei zu, deren Inhalt
 * die Markierung des E-Rechnungs-Scripts enthält.
 *
 * Die Datei wird nur gelesen, nie eingebunden oder instanziiert; der
 * Dateiname wird nicht ausgewertet.
 */
class EInvoicingMessageTypeDetector
{
    public const SCRIPT_MARKER = 'MERCONIS_EINVOICING_SCRIPT';

    private const LANGUAGE_COLUMN_PREFIX = 'dynamicAttachments_';

    public function __construct(
        private readonly Connection $connection,
        private readonly string $projectDir,
    ) {
    }

    public function isEInvoicingMessageType(int $messageTypeId): bool
    {
        $messageModels = $this->connection->fetchAllAssociative(
            'SELECT * FROM tl_ls_shop_message_model WHERE pid = ?',
            [$messageTypeId]
        );

        foreach ($messageModels as $messageModel) {
            foreach ($messageModel as $columnName => $columnValue) {
                if (!str_starts_with((string) $columnName, self::LANGUAGE_COLUMN_PREFIX)) {
                    continue;
                }

                foreach (StringUtil::deserialize($columnValue, true) as $fileReference) {
                    $filePath = $this->resolveFilePath($fileReference);

                    if ($filePath !== null && $this->fileContainsScriptMarker($filePath)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Löst den gespeicherten Wert des `fileTree`-Feldes wie der
     * Nachrichtenversand auf (`ls_getFilePathFromVariableSources()`):
     * UUID oder ID über die Dateiverwaltung, sonst als Pfad.
     */
    private function resolveFilePath(mixed $fileReference): ?string
    {
        if (!is_string($fileReference) && !is_int($fileReference)) {
            return null;
        }

        if (Validator::isUuid($fileReference)) {
            $binaryUuid = Validator::isStringUuid($fileReference)
                ? StringUtil::uuidToBin($fileReference)
                : $fileReference;
            $filePath = $this->connection->fetchOne('SELECT path FROM tl_files WHERE uuid = ?', [$binaryUuid]);
        } elseif (is_int($fileReference) || ctype_digit($fileReference)) {
            $filePath = $this->connection->fetchOne('SELECT path FROM tl_files WHERE id = ?', [(int) $fileReference]);
        } else {
            $filePath = $fileReference;
        }

        if (!is_string($filePath) || trim($filePath) === '') {
            return null;
        }

        return trim($filePath);
    }

    private function fileContainsScriptMarker(string $filePath): bool
    {
        $absoluteFilePath = rtrim($this->projectDir, '/') . '/' . ltrim($filePath, '/');

        if (!is_file($absoluteFilePath)) {
            return false;
        }

        $fileContent = file_get_contents($absoluteFilePath);

        return is_string($fileContent) && str_contains($fileContent, self::SCRIPT_MARKER);
    }
}
