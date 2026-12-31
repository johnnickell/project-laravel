<?php

declare(strict_types=1);

namespace App\Adapter\Console;

use Illuminate\Console\Command;
use Override;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Keeps bootstrap input parsing and failures private before handle() can run.
 */
abstract class BootstrapCommand extends Command
{
    /**
     * Restricts bootstrap execution to the trusted local console
     */
    #[Override]
    public function run(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::run($input, $output);
        } catch (ExceptionInterface) {
            $output->writeln('Invalid bootstrap arguments. Check the command help.', OutputInterface::VERBOSITY_QUIET);

            return self::INVALID;
        } catch (Throwable) {
            $output->writeln(
                'Bootstrap did not return a confirmed result. Inspect the original User ID if shown.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::FAILURE;
        }
    }
}
