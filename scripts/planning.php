<?php

declare(strict_types=1);

use Fight\Tooling\PlanningCommand;
use Fight\Tooling\Provider;
use LaravelTooling\PlanningArchive;
use LaravelTooling\PlanningPortfolio;

$provider = getenv('FIGHT_PHP_TOOLING');
if ($provider === false || getenv('FIGHT_TOOLING_PAIR') === false) {
    fwrite(STDERR, "Run planning through the managed fight-tooling launcher.\n");
    exit(1);
}
require $provider.'/bootstrap.php';
require __DIR__.'/PlanningPortfolio.php';

$portfolio = new PlanningPortfolio(dirname(__DIR__));
$arguments = array_slice($argv, 2);
if ($argv[1] === 'planning-check') {
    Provider::require(1, ['planning']);
    exit(PlanningCommand::validate($arguments, $portfolio->run(...), 'Usage: ./bin/planning-check [--write]'));
}
if ($argv[1] === 'archive-planning') {
    Provider::require(1, ['planning', 'archive']);
    require __DIR__.'/PlanningArchive.php';
    exit(PlanningCommand::archive(
        $arguments,
        new PlanningArchive(dirname(__DIR__), $portfolio)->run(...),
        'Usage: ./bin/archive-planning {tasks,tickets,specs,epics,wayfinder} IDENTIFIER [IDENTIFIER ...] [--apply]'
    ));
}
exit(2);
