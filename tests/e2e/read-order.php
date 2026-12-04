<?php

declare(strict_types=1);

/*
 * Gibt eine Bestellung als JSON aus (`ls_shop_generalHelper::getOrder()`), wie sie die
 * E-Rechnungs-Schicht als Ebene 2 erhält.
 *
 * Aufruf im Bundle-Verzeichnis innerhalb des DDEV-Containers:
 *
 *   php tests/e2e/read-order.php <orderIdentificationHash>
 *
 * Voraussetzung: `.env.local` im Projektverzeichnis der Host-Anwendung mit `DATABASE_URL`.
 */

use Contao\ManagerBundle\HttpKernel\ContaoKernel;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 4) . '/autoload.php';

$databaseUrl = requireHostDatabaseUrl(dirname(__DIR__, 5));
putenv('DATABASE_URL=' . $databaseUrl);
$_ENV['DATABASE_URL'] = $databaseUrl;
$_SERVER['DATABASE_URL'] = $databaseUrl;

$orderIdentificationHash = $argv[1] ?? '';

if ($orderIdentificationHash === '') {
    fwrite(STDERR, "Missing order identification hash.\n");
    exit(1);
}

$kernel = ContaoKernel::fromInput(dirname(__DIR__, 4), new ArgvInput([]));
$kernel->boot();
$kernel->getContainer()->get('contao.framework')->initialize();

$order = Merconis\Core\ls_shop_generalHelper::getOrder(
    $orderIdentificationHash,
    'orderIdentificationHash',
    true
);

echo json_encode($order, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;

/**
 * Der Kernel dieses Scripts bootet mit `vendor/` als Projektverzeichnis und lädt die
 * `.env.local` der Host-Anwendung nicht; die Datenbank-URL wird daher direkt daraus gelesen.
 * Ohne Datei oder Wert bricht das Script ab; es gibt keinen Rückfall auf feste Werte.
 */
function requireHostDatabaseUrl(string $hostProjectDir): string
{
    $environmentFilePath = $hostProjectDir . '/.env.local';

    if (!is_file($environmentFilePath)) {
        abortWithError("Missing file {$environmentFilePath} (source of DATABASE_URL).");
    }

    $environmentValues = (new Dotenv())->parse((string) file_get_contents($environmentFilePath), $environmentFilePath);
    $databaseUrl = trim((string) ($environmentValues['DATABASE_URL'] ?? ''));

    if ($databaseUrl === '') {
        abortWithError("Missing key DATABASE_URL in {$environmentFilePath}.");
    }

    return $databaseUrl;
}

function abortWithError(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}
