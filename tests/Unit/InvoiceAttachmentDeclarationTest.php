<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../../pcf-migrations/002-deploy-dynamic-attachment-einvoice-script/dynamicAttachment_einvoice_01.php';

use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceAttachmentDeclaration;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceAttachmentInterface;
use Merconis\Core\dynamicAttachment_einvoice_01;
use PHPUnit\Framework\TestCase;

/**
 * Die Erklärung als Rechnungsanhang ist nach dem Laden der Script-Klasse und
 * vor ihrer Instanziierung prüfbar (ADR 0008, Entscheidung 3).
 */
final class InvoiceAttachmentDeclarationTest extends TestCase
{
    public function testDeclarationIsDetectedWithoutInstantiatingTheScript(): void
    {
        DeclaredInvoiceAttachmentScript::$instantiations = 0;

        self::assertTrue(InvoiceAttachmentDeclaration::isDeclaredBy(DeclaredInvoiceAttachmentScript::class));
        self::assertSame(0, DeclaredInvoiceAttachmentScript::$instantiations);
    }

    public function testScriptWithoutDeclarationIsNotDeclared(): void
    {
        self::assertFalse(InvoiceAttachmentDeclaration::isDeclaredBy(UndeclaredAttachmentScript::class));
    }

    public function testUnknownClassIsNotDeclaredAndNotAutoloaded(): void
    {
        $autoloadedClasses = [];
        $autoloader = static function (string $className) use (&$autoloadedClasses): void {
            $autoloadedClasses[] = $className;
        };
        spl_autoload_register($autoloader);

        try {
            self::assertFalse(InvoiceAttachmentDeclaration::isDeclaredBy('Merconis\Core\dynamicAttachment_notLoaded_01'));
        } finally {
            spl_autoload_unregister($autoloader);
        }

        self::assertSame([], $autoloadedClasses);
    }

    public function testTheInterfaceItselfIsNotADeclaredScript(): void
    {
        self::assertFalse(InvoiceAttachmentDeclaration::isDeclaredBy(InvoiceAttachmentInterface::class));
    }

    public function testTheEInvoiceScriptDeclaresItselfAsInvoiceAttachment(): void
    {
        self::assertTrue(InvoiceAttachmentDeclaration::isDeclaredBy(dynamicAttachment_einvoice_01::class));
    }
}

final class DeclaredInvoiceAttachmentScript implements InvoiceAttachmentInterface
{
    public static int $instantiations = 0;

    /**
     * @param array<string, mixed>     $arrOrder
     * @param array<int|string, mixed> $flex_parameters
     */
    public function __construct(array $arrOrder = [], mixed $counterNr = null, array $flex_parameters = [])
    {
        ++self::$instantiations;

        throw new \LogicException('The declaration must be checked without instantiating the script.');
    }
}

final class UndeclaredAttachmentScript
{
}
