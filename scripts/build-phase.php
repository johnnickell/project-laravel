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
    [$script, $name, $logPath, $seconds] = $argv;
    $command = array_slice($argv, 4);
    $timeout = (int) $seconds;
    $phase = BuildPhases::run($name, $command, $logPath, static function (callable $write) use ($command, $timeout): int|array {
        // Keep the original combined stream and retain it as bytes in the phase log.
        $process = proc_open($command, [STDIN, ['pipe', 'w'], ['redirect', 1]], $pipes);
        Native::require(is_resource($process), 'Cannot start build phase');
        $outputPipe = $pipes[1];
        try {
            $deadline = hrtime(true) + $timeout * 1_000_000_000;
            if ($timeout > 0) {
                Native::require(stream_set_blocking($outputPipe, false), 'Cannot bound build preparation output');
            }
            while (true) {
                $closed = feof($outputPipe);
                if ($closed) {
                    $status = proc_get_status($process);
                    if (! $status['running']) {
                        break;
                    }
                }
                if ($timeout > 0) {
                    $remaining = $deadline - hrtime(true);
                    if ($remaining <= 0) {
                        // As in the default build, stop the direct preparation command and reap it.
                        proc_terminate($process, 9);
                        $write(true, "Build preparation timed out after $timeout seconds.\n");

                        return 124;
                    }
                    $wait = min(100_000, (int) ceil($remaining / 1000));
                } else {
                    $wait = 100_000;
                }
                if ($closed) {
                    // EOF can precede child exit. Wait for the status that distinguishes signals from exit codes.
                    usleep($wait);

                    continue;
                }
                if ($timeout > 0) {
                    $read = [$outputPipe];
                    $unusedWrite = $unusedExcept = null;
                    $ready = stream_select($read, $unusedWrite, $unusedExcept, 0, $wait);
                    Native::require($ready !== false, 'Cannot wait for build preparation output');
                    if ($ready === 0) {
                        continue;
                    }
                }
                $output = fread($outputPipe, 65536);
                Native::require(is_string($output), 'Cannot read build phase output');
                if ($output !== '') {
                    $write(false, $output);
                }
            }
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
