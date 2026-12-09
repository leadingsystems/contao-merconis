<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

use Contao\ManagerBundle\HttpKernel\ContaoKernel;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonFormatter;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SepaMandateFallback;
use LeadingSystems\MerconisBundle\EInvoicing\Service\OrderEInvoicingDocumentGenerator;
use LeadingSystems\MerconisBundle\EInvoicing\Service\SepaMandateFallbackResolver;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingEntryPoint;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Prüft die SQL-Zugriffe des Mandatsdaten-Rückgriffs gegen das Schema der
 * Datenbank des Testsystems. Es werden ausschließlich nicht vorhandene IDs
 * verwendet, damit keine Bestell- oder Mitgliederdaten verändert werden.
 */
final class SepaMandateFallbackContaoIntegrationTest extends TestCase
{
    private const NON_EXISTING_ID = 2147483647;

    private ContainerInterface $container;

    /**
     * @var list<array{level: string, message: string}>
     */
    private array $logEntries = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->container = $this->bootHostProjectContainer();
    }

    public function testGeneratorServiceIsWiredWithTheFallbackResolver(): void
    {
        self::assertInstanceOf(
            OrderEInvoicingDocumentGenerator::class,
            $this->container->get(OrderEInvoicingDocumentGenerator::class)
        );
    }

    public function testMemberLookupForAMissingMemberMeansNoFallback(): void
    {
        $sepaMandateFallback = $this->createResolver()->resolve([
            'id' => (string) self::NON_EXISTING_ID,
            'orderNr' => 'OA-13-INTEGRATION',
            'customerNr' => (string) self::NON_EXISTING_ID,
            EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY => '59',
            EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY => '',
            EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY => '',
        ]);

        self::assertNull($sepaMandateFallback);
    }

    public function testWriteBackForAMissingOrderIsLoggedAsFailureWithoutChangingData(): void
    {
        $this->createResolver()->writeBackToOrderSnapshot(
            new SepaMandateFallback(
                self::NON_EXISTING_ID,
                'OA-13-INTEGRATION',
                null,
                self::NON_EXISTING_ID,
                'MANDATE-INTEGRATION',
                'DE44500105175407324931',
                null,
                null
            ),
            EInvoicingEntryPoint::MANUAL_GENERATION
        );

        self::assertCount(1, $this->logEntries);
        self::assertSame('error', $this->logEntries[0]['level']);
        self::assertStringEndsWith(
            'Failure reasons: [EINVOICING_ORDER_ID_NOT_FOUND] No order with the ID ' . self::NON_EXISTING_ID . ' was found.',
            $this->logEntries[0]['message']
        );
    }

    private function createResolver(): SepaMandateFallbackResolver
    {
        $connection = $this->container->get('database_connection');
        self::assertInstanceOf(Connection::class, $connection);

        $logEntries = &$this->logEntries;
        $logger = new class($logEntries) extends AbstractLogger {
            /**
             * @param list<array{level: string, message: string}> $logEntries
             */
            public function __construct(private array &$logEntries)
            {
            }

            public function log($level, $message, array $context = []): void
            {
                $this->logEntries[] = ['level' => (string) $level, 'message' => (string) $message];
            }
        };

        return new SepaMandateFallbackResolver(
            $connection,
            $logger,
            new EInvoicingFailureReasonFormatter($this->container->get('contao.framework'))
        );
    }

    private function bootHostProjectContainer(): ContainerInterface
    {
        $hostProjectPath = dirname(__DIR__, 5);
        $cacheKernel = ContaoKernel::fromRequest($hostProjectPath, Request::create('/'));
        $kernelProperty = new \ReflectionProperty($cacheKernel, 'kernel');
        $kernel = $kernelProperty->getValue($cacheKernel);

        if (!is_object($kernel) || !method_exists($kernel, 'boot') || !method_exists($kernel, 'getContainer')) {
            throw new \RuntimeException('Contao-Kernel der Host-Anwendung konnte nicht initialisiert werden.');
        }

        $kernel->boot();
        $container = $kernel->getContainer();
        $container->get('contao.framework')->initialize();

        return $container;
    }
}
