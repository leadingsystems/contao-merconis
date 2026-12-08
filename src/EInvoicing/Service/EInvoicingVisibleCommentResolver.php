<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use Throwable;

/**
 * Liefert das HTML der Kommentar-Datei des Händlers für das Ende des
 * sichtbaren Teils (`spec/product/27-e-invoicing.md`, Abschnitt 3.9;
 * Impl 0040). Die Datei gibt eine Funktion zurück, die die Bestelldaten und
 * die Sprache der Bestellung erhält und HTML liefert. Eine vorhandene, aber
 * nicht auswertbare Datei führt zu `EINVOICING_VISIBLE_COMMENT_INVALID`.
 */
final class EInvoicingVisibleCommentResolver
{
    public const COMMENT_FILE_PATH = 'files/merconisfiles/theme/dynamicAttachmentFiles/einvoicing-visible-comment.php';

    public const FAILURE_TYPE_LOAD_FAILED = 'load_failed';
    public const FAILURE_TYPE_NOT_CALLABLE = 'not_callable';
    public const FAILURE_TYPE_CALL_FAILED = 'call_failed';
    public const FAILURE_TYPE_RESULT_NOT_STRING = 'result_not_string';

    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    /**
     * Lädt die Kommentar-Datei relativ zu `kernel.project_dir` und ruft die
     * zurückgegebene Funktion auf. Ohne Datei oder bei leerem Text (auch nur
     * Leerraum) entfällt der Block; sonst kommt das HTML unverändert zurück.
     *
     * @param array<string, mixed> $orderData Bestelldaten, die auch der Renderer erhält
     *
     * @throws EInvoicingGenerationException
     */
    public function resolve(array $orderData, string $language): string
    {
        $commentFilePath = rtrim($this->projectDir, '/') . '/' . self::COMMENT_FILE_PATH;

        if (!is_file($commentFilePath)) {
            return '';
        }

        // Händlercode: jeder Fehler beim Laden und Ausführen wird auf den Fehlercode abgebildet.
        try {
            $commentFunction = (static fn (string $file): mixed => include $file)($commentFilePath);
        } catch (Throwable) {
            throw self::invalidCommentFile(self::FAILURE_TYPE_LOAD_FAILED);
        }

        if (!is_callable($commentFunction)) {
            throw self::invalidCommentFile(self::FAILURE_TYPE_NOT_CALLABLE);
        }

        try {
            $commentHtml = $commentFunction($orderData, $language);
        } catch (Throwable) {
            throw self::invalidCommentFile(self::FAILURE_TYPE_CALL_FAILED);
        }

        if (!is_string($commentHtml)) {
            throw self::invalidCommentFile(self::FAILURE_TYPE_RESULT_NOT_STRING);
        }

        return trim($commentHtml) === '' ? '' : $commentHtml;
    }

    private static function invalidCommentFile(string $failureType): EInvoicingGenerationException
    {
        return EInvoicingGenerationException::forReason(
            EInvoicingErrorCode::VISIBLE_COMMENT_INVALID,
            ['file' => self::COMMENT_FILE_PATH, 'failureType' => $failureType]
        );
    }
}
