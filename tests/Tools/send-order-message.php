<?php

declare(strict_types=1);

/*
 * Versendet einen Nachrichtentyp für eine Bestellung über denselben Core-Versand wie der
 * Versand-Button der Backend-Bestellansicht (`ls_shop_orderMessages::sendMessages()`).
 * Hook, Zähler, Dynamic-Attachment-Script, PDF-Erzeugung und E-Mail-Versand laufen
 * unverändert. Werkzeug für den Produktionspfad-Nachweis des Nachrichtenversands; das
 * Script enthält keine eigene E-Rechnungs- oder Versandlogik. Es gibt das Ergebnis des
 * Versandvorgangs je Nachrichtentyp aus (`ls_shop_orderMessages::getDispatchResults()`).
 *
 * Aufruf im DDEV-Projektverzeichnis der Host-Anwendung:
 *
 *   ddev exec php vendor/leadingsystems/contao-merconis/tests/Tools/send-order-message.php <orderId> <messageTypeId>
 *
 * Voraussetzungen:
 *
 * - Bootstrapping mit dem Projektverzeichnis der Host-Anwendung (aus der Lage des
 *   Bundles unter `vendor/leadingsystems/contao-merconis/` abgeleitet) und deren
 *   `.env.local` (`APP_SECRET`, `DATABASE_URL`, `MAILER_DSN`).
 * - Request-Kontext für `Controller::convertRelativeUrls()` aus `DDEV_PRIMARY_URL`; das
 *   Script läuft daher nur unter DDEV.
 * - Die E-Mails werden asynchron über den Transport `contao_prio_high` zugestellt. Vor
 *   der Prüfung in Mailpit die wartenden Einträge in `tl_message_queue` prüfen und
 *   zustellen:
 *
 *     ddev exec php vendor/bin/contao-console messenger:consume contao_prio_high --time-limit=60
 *
 *   Ein laufender CLI-Worker pausiert den `WebWorker`.
 */

use Contao\ManagerBundle\HttpKernel\ContaoKernel;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\MessageDispatchResult;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use Merconis\Core\ls_shop_orderMessages;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\HttpFoundation\Request;

$projectDir = dirname(__DIR__, 5);
$autoloadPath = $projectDir . '/vendor/autoload.php';

if (!is_file($autoloadPath)) {
    fwrite(STDERR, "Project autoload file not found.\n");
    exit(1);
}

require_once $autoloadPath;

try {
    $orderId = requirePositiveIntegerArgument($argv, 1, 'order ID');
    $messageTypeId = requirePositiveIntegerArgument($argv, 2, 'message type ID');
    $projectBaseUrl = requireProjectBaseUrl();

    $dispatchResults = sendOrderMessage($projectDir, $projectBaseUrl, $orderId, $messageTypeId);

    fwrite(STDOUT, sprintf("Message type %d processed for order %d.\n", $messageTypeId, $orderId));
    fwrite(STDOUT, 'Dispatch results: ' . json_encode($dispatchResults, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    exit(0);
} catch (Throwable $throwable) {
    fwrite(STDERR, sprintf("%s: %s\n", $throwable::class, $throwable->getMessage()));
    exit(1);
}

function requirePositiveIntegerArgument(array $argv, int $argumentPosition, string $argumentLabel): int
{
    $argumentValue = (string) ($argv[$argumentPosition] ?? '');

    if (!ctype_digit($argumentValue) || (int) $argumentValue <= 0) {
        throw new InvalidArgumentException(sprintf(
            'Usage: send-order-message.php <orderId> <messageTypeId>. Invalid or missing %s.',
            $argumentLabel
        ));
    }

    return (int) $argumentValue;
}

function requireProjectBaseUrl(): string
{
    $projectBaseUrl = rtrim((string) getenv('DDEV_PRIMARY_URL'), '/');

    if ('' === $projectBaseUrl) {
        throw new RuntimeException("Missing DDEV_PRIMARY_URL. Run the script via 'ddev exec'.");
    }

    return $projectBaseUrl;
}

/**
 * @return list<array<string, mixed>> Ergebnis je Nachrichtentyp (`ls_shop_orderMessages::getDispatchResults()`)
 */
function sendOrderMessage(string $projectDir, string $projectBaseUrl, int $orderId, int $messageTypeId): array
{
    $kernel = ContaoKernel::fromInput($projectDir, new ArgvInput([]));
    $kernel->boot();

    try {
        $container = $kernel->getContainer();
        $container->get('contao.framework')->initialize();

        // `Controller::convertRelativeUrls()` liest die Basis-URL aus dem `request_stack`;
        // der Request entspricht dem Kontext des Versand-Buttons der Backend-Bestellansicht.
        $backendRequest = Request::create($projectBaseUrl . '/contao');
        $backendRequest->attributes->set('_scope', 'backend');
        $container->get('request_stack')->push($backendRequest);

        $orderMessages = new ls_shop_orderMessages($orderId, $messageTypeId, 'id');
        $orderMessages->sendMessages();

        return array_map(
            static fn (MessageDispatchResult $dispatchResult): array => [
                'messageTypeId' => $dispatchResult->messageTypeId,
                'invoiceMessage' => $dispatchResult->invoiceMessage,
                'mandatoryTrigger' => $dispatchResult->mandatoryTrigger,
                'outcome' => $dispatchResult->outcome->value,
                'invoiceNumber' => $dispatchResult->invoiceNumber,
                'invoiceNumberUnused' => $dispatchResult->isInvoiceNumberUnused(),
                'failureCodes' => array_map(
                    static fn (EInvoicingFailureReason $failureReason): string => $failureReason->code->value,
                    $dispatchResult->failureReasons
                ),
                'deliveryFailures' => $dispatchResult->deliveryFailures,
            ],
            $orderMessages->getDispatchResults()
        );
    } finally {
        $kernel->shutdown();
    }
}
