<?php

namespace Norvutec\CronManagerBundle\Command;

use Norvutec\CronManagerBundle\Attribute\Cronjob;
use Norvutec\CronManagerBundle\DependencyInjection\Configuration;
use Norvutec\CronManagerBundle\Entity\CronJobHistory;
use Norvutec\CronManagerBundle\Model\CronJobStatus;
use Norvutec\CronManagerBundle\Model\Exception\CronjobNotFoundException;
use Norvutec\CronManagerBundle\Model\Exception\UnableToForceLockJobException;
use Norvutec\CronManagerBundle\Repository\CronJobHistoryRepository;
use Norvutec\CronManagerBundle\Service\CronManagerService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

#[AsCommand(
    name: "cron-manager:run",
    description: 'Runs all currently scheduled cronjobs'
)]
class CronManagerRunCommand extends Command
{
    public function __construct(
        private readonly string                 $projectDir,
        private readonly CronManagerService     $service,
        private readonly CronJobHistoryRepository $historyRepository,
        private readonly int                    $maxOutputBytes = Configuration::DEFAULT_MAX_OUTPUT_BYTES,
    )
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('job', InputArgument::OPTIONAL, 'Run only the single job by job tag.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Force run the job.');
    }


    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $job = null;
        $jobHistory = null;
        $maxOutputBytes = max(0, $this->maxOutputBytes);
        $keptOutputBytes = 0;
        $omittedOutputBytes = 0;
        $keptErrorBytes = 0;
        $omittedErrorBytes = 0;

        try {
            $forceJob = (bool) $input->getOption('force');
            if ($input->getArgument('job')) {
                $job = $this->service->findCronjobForExecution(
                    $input->getArgument('job'), $forceJob
                );
            } else {
                $job = $this->service->findNextCronjobForExecution();
            }
            if ($job === null) {
                $output->writeln("<info>[OK] No cronjob to run</info>");
                return Command::SUCCESS;
            }

            $finder = new PhpExecutableFinder();
            $phpExecutable = $finder->find();
            if ($phpExecutable === false) {
                $output->writeln('<error>[ERROR] Could not locate PHP executable.</error>');
                return Command::FAILURE;
            }

            // Build process as argument array to avoid shell escaping issues across Symfony versions.
            $command = [
                $phpExecutable,
                '--define',
                'max_execution_time=' . ini_get('max_execution_time'),
                '--define',
                'memory_limit=' . ini_get('memory_limit'),
                $this->projectDir . '/bin/console',
                $job->getCommand(),
                ...$job->getExecutionArgs(),
            ];
            // null attribute => default 60s; 0 => no timeout (Process treats 0 as null).
            $process = new Process($command, timeout: $job->getTimeout() ?? Cronjob::DEFAULT_TIMEOUT);
            $jobHistory = new CronJobHistory();
            $jobHistory->setTag($job->getTag());
            $jobHistory->setName($job->getName());
            $jobHistory->setRunAt(new \DateTime());
            $jobHistory->setHost(gethostname());
            $jobHistory->setStatus(CronJobStatus::RUNNING);
            $this->historyRepository->save($jobHistory, true);
            $process->start(function (string $type, string $buffer) use (
                $jobHistory,
                $output,
                $maxOutputBytes,
                &$keptOutputBytes,
                &$omittedOutputBytes,
                &$keptErrorBytes,
                &$omittedErrorBytes,
            ): void {
                if (Process::ERR === $type) {
                    $this->appendBoundedChunk($buffer, $maxOutputBytes, $keptErrorBytes, $omittedErrorBytes, $jobHistory->addError(...));
                    $output->writeln('<error>'.$buffer.'</error>');
                } else {
                    $this->appendBoundedChunk($buffer, $maxOutputBytes, $keptOutputBytes, $omittedOutputBytes, $jobHistory->addOutput(...));
                    $output->writeln('<info>'.$buffer.'</info>');
                }
            });
            while ($process->isRunning()) {
                time_nanosleep(0, 100000000);
            }
            $this->finalizeBoundedStreams($jobHistory, $maxOutputBytes, $omittedOutputBytes, $omittedErrorBytes);
            $jobHistory->setExitCode($process->getExitCode());
            $jobHistory->setExitAt(new \DateTime());
            if (!$this->saveHistorySafely($jobHistory, $output)) {
                return Command::FAILURE;
            }
        } catch (CronjobNotFoundException $e) {
            $output->writeln("<error>[ERROR] {$e->getMessage()}</error>");
            return Command::INVALID;
        } catch (UnableToForceLockJobException $e) {
            $output->writeln("<error>[ERROR] {$e->getMessage()}</error>");
            return Command::FAILURE;
        } catch (ProcessTimedOutException $e) {
            $output->writeln("<error>[ERROR] Cronjob process timed out</error>");
            if ($jobHistory !== null) {
                $this->appendBoundedChunk($e->getMessage(), $maxOutputBytes, $keptErrorBytes, $omittedErrorBytes, $jobHistory->addError(...));
                $this->finalizeBoundedStreams($jobHistory, $maxOutputBytes, $omittedOutputBytes, $omittedErrorBytes);
                $exitCode = $e->getProcess()->getExitCode();
                if ($exitCode === null) {
                    $jobHistory->setStatus(CronJobStatus::FAILED);
                }
                $jobHistory->setExitCode($exitCode);
                $jobHistory->setExitAt(new \DateTime());
                $this->saveHistorySafely($jobHistory, $output);
            }
            return Command::FAILURE;
        } catch (\Throwable $e) {
            $output->writeln("<error>[ERROR] {$e->getMessage()}</error>");
            if ($jobHistory !== null && $jobHistory->getExitAt() === null) {
                $this->appendBoundedChunk($e->getMessage(), $maxOutputBytes, $keptErrorBytes, $omittedErrorBytes, $jobHistory->addError(...));
                $this->finalizeBoundedStreams($jobHistory, $maxOutputBytes, $omittedOutputBytes, $omittedErrorBytes);
                $jobHistory->setStatus(CronJobStatus::FAILED);
                $jobHistory->setExitAt(new \DateTime());
                $this->saveHistorySafely($jobHistory, $output);
            }
            return Command::FAILURE;
        } finally {
            // Always free the held job lock (success, error, timeout, missing PHP binary).
            if ($job !== null) {
                $this->service->releaseRunLock($job);
            }
        }

        return Command::SUCCESS;
    }

    /**
     * @param callable(string): mixed $append
     */
    private function appendBoundedChunk(
        string $chunk,
        int $maxBytes,
        int &$keptBytes,
        int &$omittedBytes,
        callable $append,
    ): void {
        $len = \strlen($chunk);
        if ($len === 0) {
            return;
        }

        if ($omittedBytes > 0 || $keptBytes >= $maxBytes) {
            $omittedBytes += $len;
            return;
        }

        if ($keptBytes + $len <= $maxBytes) {
            $append($chunk);
            $keptBytes += $len;
            return;
        }

        $remaining = $maxBytes - $keptBytes;
        $slice = mb_strcut($chunk, 0, $remaining, 'UTF-8');
        if ($slice !== '') {
            $append($slice);
            $keptBytes += \strlen($slice);
        }
        $omittedBytes += $len - \strlen($slice);
    }

    private function finalizeBoundedStreams(
        CronJobHistory $jobHistory,
        int $maxBytes,
        int $omittedOutputBytes,
        int $omittedErrorBytes,
    ): void {
        if ($omittedOutputBytes > 0) {
            $jobHistory->addOutput(CronJobHistoryRepository::formatTruncationNotice($omittedOutputBytes, $maxBytes));
        }
        if ($omittedErrorBytes > 0) {
            $jobHistory->addError(CronJobHistoryRepository::formatTruncationNotice($omittedErrorBytes, $maxBytes));
        }
    }

    private function saveHistorySafely(CronJobHistory $jobHistory, OutputInterface $output): bool
    {
        try {
            $this->historyRepository->save($jobHistory, true);
            return true;
        } catch (\Throwable $e) {
            $output->writeln("<error>[ERROR] Failed to persist cronjob history: {$e->getMessage()}</error>");
            return false;
        }
    }
}