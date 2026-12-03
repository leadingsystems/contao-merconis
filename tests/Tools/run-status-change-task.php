<?php

declare(strict_types=1);

/*
 * Führt die Scheduled Task für statusbasierte Nachrichtentypen einmal aus, wie sie der
 * Scheduler stündlich bzw. täglich startet: `run()` der öffentlichen Services
 * `OnStatusChangeHourly` (Auslöser `onStatusChangeCronHourly`) bzw. `OnStatusChangeDaily`
 * (Auslöser `onStatusChangeCronDaily`). Prefilter, Statuskorrelation, Hook, Zähler,
 * Dynamic-Attachment-Scripts, Händlerbenachrichtigung und E-Mail-Versand laufen unverändert.
 * Werkzeug für den Produktionspfad-Nachweis ohne Warten auf den Cron (`contao:cron` beachtet
 * die Cron-Ausdrücke); das Script enthält keine eigene Versandlogik.
 *
 * Aufruf im DDEV-Projektverzeichnis der Host-Anwendung:
 *
 *   ddev exec php vendor/leadingsystems/contao-merconis/tests/Tools/run-status-change-task.php <hourly|daily>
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
use LeadingSystems\MerconisBundle\Messenger\OnStatusChangeDaily;
use LeadingSystems\MerconisBundle\Messenger\OnStatusChangeHourly;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\HttpFoundation\Request;

$projectDir = dirname(__DIR__, 5);
$autoloadPath = $projectDir . '/vendor/autoload.php';

if (!is_file($autoloadPath)) {
    fwrite(STDERR, "Project autoload file not found.\n");
    exit(1);
}

require_once $autoloadPath;

const STATUS_CHANGE_TASK_SERVICES = [
    'hourly' => OnStatusChangeHourly::class,
    'daily' => OnStatusChangeDaily::class,
];

try {
    $taskInterval = requireTaskIntervalArgument($argv);
    $projectBaseUrl = requireProjectBaseUrl();

    runStatusChangeTask($projectDir, $projectBaseUrl, STATUS_CHANGE_TASK_SERVICES[$taskInterval]);

    fwrite(STDOUT, sprintf("Status change task '%s' executed.\n", $taskInterval));
    exit(0);
} catch (Throwable $throwable) {
    fwrite(STDERR, sprintf("%s: %s\n", $throwable::class, $throwable->getMessage()));
    exit(1);
}

function requireTaskIntervalArgument(array $argv): string
{
    $taskInterval = (string) ($argv[1] ?? '');

    if (!array_key_exists($taskInterval, STATUS_CHANGE_TASK_SERVICES)) {
        throw new InvalidArgumentException('Usage: run-status-change-task.php <hourly|daily>. Invalid or missing task interval.');
    }

    return $taskInterval;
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
 * @param class-string<OnStatusChangeHourly|OnStatusChangeDaily> $statusChangeTaskServiceId
 */
function runStatusChangeTask(string $projectDir, string $projectBaseUrl, string $statusChangeTaskServiceId): void
{
    $kernel = ContaoKernel::fromInput($projectDir, new ArgvInput([]));
    $kernel->boot();

    try {
        $container = $kernel->getContainer();
        $container->get('contao.framework')->initialize();

        // `Controller::convertRelativeUrls()` liest die Basis-URL aus dem `request_stack`.
        $container->get('request_stack')->push(Request::create($projectBaseUrl . '/'));

        $container->get($statusChangeTaskServiceId)->run();
    } finally {
        $kernel->shutdown();
    }
}
