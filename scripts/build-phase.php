<?php

declare(strict_types=1);

use Fight\Runtime\Native;
use Fight\Tooling\BuildPhases;

function buildPhase(string $name, string $logPath, array $command, $lock, int $timeout = 0): int
{
    $phase = BuildPhases::run($name, $command, $logPath, static function (callable $write) use ($command, $timeout, $lock): int|array {
        // The direct child keeps the lock if the coordinator is interrupted.
        $process = proc_open($command, [STDIN, ['pipe', 'w'], ['redirect', 1], $lock], $pipes);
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
                        // Stop and reap the direct preparation command, not unrelated Docker effects.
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

    return $phase['exit'];
}
