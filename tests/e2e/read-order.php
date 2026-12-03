<?php

declare(strict_types=1);

use Contao\ManagerBundle\HttpKernel\ContaoKernel;
use Symfony\Component\Console\Input\ArgvInput;

require dirname(__DIR__, 4) . '/autoload.php';

$databaseUrl = 'mysql://db:db@db:3306/db?serverVersion=mariadb-11.8';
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
