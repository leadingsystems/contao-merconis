<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use LeadingSystems\MerconisBundle\EInvoicing\Exception\EInvoicingGenerationException;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Model\EInvoicingFieldMapping;
use Throwable;

/**
 * Liefert das wirksame Feldmapping der Käuferdaten
 * (`spec/product/27-e-invoicing.md`, Abschnitt 6.10): Standardmapping plus
 * die Einträge der Mapping-Datei des Händlers. Eine nicht auswertbare Datei
 * führt zu `EINVOICING_FIELD_MAPPING_INVALID`, nie zum Standardmapping.
 */
final class EInvoicingFieldMappingResolver
{
    public const MAPPING_FILE_PATH = 'files/merconisfiles/theme/dynamicAttachmentFiles/einvoicing-field-mapping.php';

    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    /**
     * Lädt die Mapping-Datei relativ zu `kernel.project_dir`; ohne Datei gilt
     * das Standardmapping.
     *
     * @throws EInvoicingGenerationException
     */
    public function resolve(): EInvoicingFieldMapping
    {
        $mappingFilePath = rtrim($this->projectDir, '/') . '/' . self::MAPPING_FILE_PATH;

        if (!is_file($mappingFilePath)) {
            return EInvoicingFieldMapping::standard();
        }

        try {
            $mappingContent = (static fn (string $file): mixed => include $file)($mappingFilePath);
        } catch (Throwable) {
            throw EInvoicingGenerationException::forReason(EInvoicingErrorCode::FIELD_MAPPING_INVALID);
        }

        return self::fromMappingContent($mappingContent);
    }

    /**
     * Validiert den Inhalt einer Mapping-Datei und liefert das wirksame
     * Mapping. Tests übergeben das Mapping hier direkt, ohne die Datei im
     * Testsystem zu lesen.
     *
     * @throws EInvoicingGenerationException
     */
    public static function fromMappingContent(mixed $mappingContent): EInvoicingFieldMapping
    {
        if (!is_array($mappingContent)) {
            throw EInvoicingGenerationException::forReason(EInvoicingErrorCode::FIELD_MAPPING_INVALID);
        }

        $entries = [];
        $failureReasons = [];

        foreach ($mappingContent as $key => $value) {
            $key = (string) $key;
            $formFields = self::normalizeFormFields($value);

            $isValid = EInvoicingFieldMapping::isKnownKey($key)
                && ($formFields !== null || ($value === null && EInvoicingFieldMapping::isOptionalKey($key)));

            if (!$isValid) {
                $failureReasons[] = new EInvoicingFailureReason(EInvoicingErrorCode::FIELD_MAPPING_INVALID, ['key' => $key]);

                continue;
            }

            $entries[$key] = $formFields;
        }

        if ($failureReasons !== []) {
            throw new EInvoicingGenerationException($failureReasons);
        }

        return EInvoicingFieldMapping::withEntries($entries);
    }

    /**
     * Ein Formularfeldname oder eine nicht leere Liste von Formularfeldnamen;
     * jeder andere Wert (auch `null`) ergibt `null`.
     *
     * @return list<string>|null
     */
    private static function normalizeFormFields(mixed $value): ?array
    {
        $formFields = is_array($value) ? $value : [$value];

        if ($formFields === [] || !array_is_list($formFields)) {
            return null;
        }

        foreach ($formFields as $formField) {
            if (!is_string($formField) || trim($formField) === '') {
                return null;
            }
        }

        return $formFields;
    }
}
