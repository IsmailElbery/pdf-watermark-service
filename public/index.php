<?php

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('FPDF_FONTPATH', BASE_PATH . '/fonts/');

require BASE_PATH . '/vendor/autoload.php';

App\Config::loadEnvFile(BASE_PATH . '/.env');

$app = new App\App(BASE_PATH);
$app->sweepTmp();
$app->run();
