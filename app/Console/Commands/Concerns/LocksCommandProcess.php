<?php

namespace App\Console\Commands\Concerns;

use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The scheduler's cache mutex has an expiry. On the scheduler host, also hold
 * a lock for the lifetime of the process, including across release switches.
 */
trait LocksCommandProcess
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = str_replace(':', '-', $this->getName());
        $handle = fopen(storage_path("framework/schedule-{$name}.lock"), 'c');
        if ($handle === false) {
            throw new RuntimeException("Cannot open the process lock for {$name}.");
        }

        try {
            if (! flock($handle, LOCK_EX | LOCK_NB, $busy)) {
                if (! $busy) {
                    throw new RuntimeException("Cannot acquire the process lock for {$name}.");
                }
                $output->writeln('Skipped because this command is already running on this host.');

                return self::SUCCESS;
            }

            return parent::execute($input, $output);
        } finally {
            // Closing also releases the OS lock on errors. Never unlink a lock
            // file because another process could already hold the same inode.
            fclose($handle);
        }
    }
}
