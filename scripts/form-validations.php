<?php

declare(strict_types=1);

use App\Adapter\Http\Responder\Api\V1\Validations\AccountFormResponder;
use Fight\Common\Adapter\Validation\ValidationExporter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Routing\Router;

require dirname(__DIR__).'/vendor/autoload.php';

$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$actions = [];
foreach ($app->make(Router::class)->getRoutes() as $route) {
    $class = $route->getControllerClass();
    if ($class !== null && str_starts_with($class, 'App\\Adapter\\Http\\Action\\')) {
        $actions[$class] = $class;
    }
}

$directory = $app->basePath(AccountFormResponder::DIRECTORY);
match ($argv[1] ?? null) {
    'export' => ValidationExporter::export($actions, $directory),
    'check'  => ValidationExporter::check($actions, $directory),
    default  => throw new InvalidArgumentException('Usage: php scripts/form-validations.php export|check'),
};
