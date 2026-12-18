<?php

declare(strict_types=1);

use Fight\Runtime\Native;
use Fight\Tooling\BuildPhases;
use Fight\Tooling\Provider;

$provider = getenv('FIGHT_PHP_TOOLING');
if ($provider === false || getenv('FIGHT_TOOLING_PAIR') === false) {
    fwrite(STDERR, "Run managed build phases through ./bin/build.\n");
    exit(1);
}
require $provider.'/bootstrap.php';

try {
    Provider::require(1, ['build', 'build-workflow']);
    [$script, $name, $logPath] = $argv;
    $command = array_slice($argv, 3);
    $phase = BuildPhases::run($name, $command, $logPath, static function (callable $write) use ($command): int|array {
        // Keep the original combined stream and retain it as bytes in the phase log.
        $process = proc_open($command, [STDIN, ['pipe', 'w'], ['redirect', 1]], $pipes);
        Native::require(is_resource($process), 'Cannot start build phase');
        try {
            while (! feof($pipes[1])) {
                $output = fread($pipes[1], 65536);
                Native::require(is_string($output), 'Cannot read build phase output');
                if ($output !== '') {
                    $write(false, $output);
                }
            }
            $status = proc_get_status($process);
        } finally {
            fclose($pipes[1]);
            $exit = proc_close($process);
        }

        return $status['signaled'] ? ['signal' => $status['termsig']] : (
            $status['exitcode'] >= 0 ? $status['exitcode'] : $exit
        );
    });
    exit($phase['exit']);
} catch (Throwable $error) {
    fwrite(STDERR, 'Build phase incomplete: '.$error->getMessage()."\n");
    // Distinguish an unverified phase outcome from a child that returned a failure status.
    exit(125);
}
