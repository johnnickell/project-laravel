<?php

declare(strict_types=1);

use App\Adapter\Http\ManagedPreviewHttps;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

// Keep the raw JSON body for the admitted route to decode, not Laravel's eager JSON bag.
Request::enableHttpMethodParameterOverride();
$request = Request::createFromGlobals();
// Unenrolled previews and production have no managed relay record.
$identity = @file_get_contents('/run/preview-identity/relay.json', length: 1024);
if ($identity !== false) {
    ManagedPreviewHttps::apply($request, $identity, gethostbynamel(...));
}
$app->handleRequest($request);
