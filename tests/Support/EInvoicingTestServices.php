<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Support;

require_once __DIR__ . '/EInvoicingFailureTestSupport.php';

use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFieldMappingResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\PaymentAndHeaderDataResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SemanticInvoiceBuilder;

/**
 * Erzeugt Services der E-Rechnungs-Schicht für Tests, die keinen
 * Service Container haben. Ohne Angabe liest der Service weder Datenbank
 * noch Mapping-Datei des Testsystems; Grundeinstellungen kommen aus
 * `EInvoicingConfigStub`, Sprachdateien aus dem Bundle
 * (`EInvoicingLanguageFileLoaderStub`).
 */
trait EInvoicingTestServices
{
    protected function createSemanticInvoiceBuilder(): SemanticInvoiceBuilder
    {
        return new SemanticInvoiceBuilder($this->createPaymentAndHeaderDataResolver());
    }

    protected function createPaymentAndHeaderDataResolver(
        ?Connection $connection = null,
        ?EInvoicingFieldMappingResolver $fieldMappingResolver = null,
    ): PaymentAndHeaderDataResolver {
        $framework = EInvoicingFailureTestSupport::configureFrameworkAdapters($this->createMock(ContaoFramework::class));

        return new PaymentAndHeaderDataResolver(
            $connection ?? $this->createStub(Connection::class),
            $fieldMappingResolver ?? new EInvoicingFieldMappingResolver(
                sys_get_temp_dir() . '/merconis-einvoice-no-project-' . bin2hex(random_bytes(4))
            ),
            $framework,
            new EInvoicingFailureReasonFormatter($framework)
        );
    }
}
