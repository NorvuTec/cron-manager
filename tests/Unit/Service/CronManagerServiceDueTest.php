<?php

declare(strict_types=1);

namespace Norvutec\CronManagerBundle\Tests\Unit\Service;

use Norvutec\CronManagerBundle\Attribute\Cronjob;
use Norvutec\CronManagerBundle\Entity\CronJobHistory;
use Norvutec\CronManagerBundle\Model\CronjobDefinition;
use Norvutec\CronManagerBundle\Model\CronJobStatus;
use Norvutec\CronManagerBundle\Repository\CronJobHistoryRepository;
use Norvutec\CronManagerBundle\Service\CronManagerService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class CronManagerServiceDueTest extends TestCase
{
    public function testIsOnDueReturnsTrueWhenJobHasNeverRun(): void
    {
        $history = $this->createMock(CronJobHistoryRepository::class);
        $history->method('getLastCompleted')->willReturn(null);
        $history->method('getCurrentRunning')->willReturn(null);

        $service = $this->createService($history);
        $job = $this->createDefinition('daily_job', '0 4 * * *');

        self::assertTrue($service->isOnDue($job, new \DateTimeImmutable('2026-12-10 04:05:00')));
    }

    public function testIsOnDueReturnsFalseWhenSuccessRunExistsInCurrentWindow(): void
    {
        $completed = (new CronJobHistory())
            ->setTag('daily_job')
            ->setStatus(CronJobStatus::SUCCESS)
            ->setRunAt(new \DateTime('2026-12-10 04:00:02'))
            ->setExitAt(new \DateTime('2026-12-10 04:00:10'));

        $history = $this->createMock(CronJobHistoryRepository::class);
        $history->method('getLastCompleted')->willReturn($completed);
        $history->method('getCurrentRunning')->willReturn(null);

        $service = $this->createService($history);
        $job = $this->createDefinition('daily_job', '0 4 * * *');

        self::assertFalse($service->isOnDue($job, new \DateTimeImmutable('2026-12-10 04:05:00')));
    }

    public function testIsOnDueReturnsFalseWhenFailedRunExistsInCurrentWindow(): void
    {
        $failed = (new CronJobHistory())
            ->setTag('daily_job')
            ->setStatus(CronJobStatus::FAILED)
            ->setRunAt(new \DateTime('2026-12-10 04:00:01'))
            ->setExitAt(new \DateTime('2026-12-10 04:00:15'));

        $history = $this->createMock(CronJobHistoryRepository::class);
        $history->method('getLastCompleted')->willReturn($failed);
        $history->method('getCurrentRunning')->willReturn(null);

        $service = $this->createService($history);
        $job = $this->createDefinition('daily_job', '0 4 * * *');

        // Must stay not-due within the entire 04:00 daily window.
        self::assertFalse($service->isOnDue($job, new \DateTimeImmutable('2026-12-10 04:01:00')));
        self::assertFalse($service->isOnDue($job, new \DateTimeImmutable('2026-12-10 23:59:00')));
    }

    public function testIsOnDueReturnsTrueInNextWindowAfterFailedRun(): void
    {
        $failed = (new CronJobHistory())
            ->setTag('daily_job')
            ->setStatus(CronJobStatus::FAILED)
            ->setRunAt(new \DateTime('2026-12-10 04:00:01'))
            ->setExitAt(new \DateTime('2026-12-10 04:00:15'));

        $history = $this->createMock(CronJobHistoryRepository::class);
        $history->method('getLastCompleted')->willReturn($failed);
        $history->method('getCurrentRunning')->willReturn(null);

        $service = $this->createService($history);
        $job = $this->createDefinition('daily_job', '0 4 * * *');

        self::assertTrue($service->isOnDue($job, new \DateTimeImmutable('2026-12-11 04:00:00')));
    }

    public function testIsOnDueReturnsFalseWhenHangingRunningEntryIsInCurrentWindow(): void
    {
        $hanging = (new CronJobHistory())
            ->setTag('daily_job')
            ->setStatus(CronJobStatus::RUNNING)
            ->setRunAt(new \DateTime('2026-12-10 04:00:01'));

        $history = $this->createMock(CronJobHistoryRepository::class);
        $history->method('getLastCompleted')->willReturn(null);
        $history->method('getCurrentRunning')->willReturn($hanging);

        $service = $this->createService($history, runLockTtl: 300.0);
        $job = $this->createDefinition('daily_job', '0 4 * * *');

        // Even hours later (past run_lock_ttl), still inside the same daily due window -> no restart loop.
        self::assertFalse($service->isOnDue($job, new \DateTimeImmutable('2026-12-10 04:01:00')));
        self::assertFalse($service->isOnDue($job, new \DateTimeImmutable('2026-12-10 12:00:00')));
    }

    public function testIsOnDueReturnsFalseWhenPreviousWindowRunningEntryIsWithinStaleThreshold(): void
    {
        $running = (new CronJobHistory())
            ->setTag('minute_job')
            ->setStatus(CronJobStatus::RUNNING)
            ->setRunAt(new \DateTime('2026-12-10 04:00:01'));

        $history = $this->createMock(CronJobHistoryRepository::class);
        $history->method('getLastCompleted')->willReturn(null);
        $history->method('getCurrentRunning')->willReturn($running);

        $service = $this->createService($history, runLockTtl: 300.0);
        $job = $this->createDefinition('minute_job', '* * * * *');

        // 59s old (< 300s runLockTtl): must not restart every minute.
        self::assertFalse($service->isOnDue($job, new \DateTimeImmutable('2026-12-10 04:01:00')));
        // 299s old (< 300s): still within stale threshold.
        self::assertFalse($service->isOnDue($job, new \DateTimeImmutable('2026-12-10 04:05:00')));
        // 300s old (>= 300s) and from an earlier window: stale -> allowed to recover.
        self::assertTrue($service->isOnDue($job, new \DateTimeImmutable('2026-12-10 04:05:01')));
    }

    public function testIsOnDueRespectsLongerJobTimeoutForStaleRunningThreshold(): void
    {
        $running = (new CronJobHistory())
            ->setTag('long_job')
            ->setStatus(CronJobStatus::RUNNING)
            ->setRunAt(new \DateTime('2026-12-10 04:00:00'));

        $history = $this->createMock(CronJobHistoryRepository::class);
        $history->method('getLastCompleted')->willReturn(null);
        $history->method('getCurrentRunning')->willReturn($running);

        $service = $this->createService($history, runLockTtl: 300.0);
        $job = $this->createDefinition('long_job', '*/5 * * * *', timeout: 600);

        // 400s old: past runLockTtl (300s) but still within job timeout (600s).
        self::assertFalse($service->isOnDue($job, new \DateTimeImmutable('2026-12-10 04:06:40')));
        // 600s old: reaches timeout threshold in a newer window -> allowed to recover.
        self::assertTrue($service->isOnDue($job, new \DateTimeImmutable('2026-12-10 04:10:00')));
    }

    public function testIsOnDueRecoversNextDayAfterStaleRunningEntry(): void
    {
        $stale = (new CronJobHistory())
            ->setTag('daily_job')
            ->setStatus(CronJobStatus::RUNNING)
            ->setRunAt(new \DateTime('2026-12-09 04:00:01'));

        $history = $this->createMock(CronJobHistoryRepository::class);
        $history->method('getLastCompleted')->willReturn(null);
        $history->method('getCurrentRunning')->willReturn($stale);

        $service = $this->createService($history, runLockTtl: 300.0);
        $job = $this->createDefinition('daily_job', '0 4 * * *');

        self::assertTrue($service->isOnDue($job, new \DateTimeImmutable('2026-12-10 04:00:00')));
    }

    public function testFindNextCronjobDoesNotBypassIsOnDueWhenFirstRunIsStuckRunning(): void
    {
        $hanging = (new CronJobHistory())
            ->setTag('stuck_first_run')
            ->setStatus(CronJobStatus::RUNNING)
            ->setRunAt(new \DateTime());

        $history = $this->createMock(CronJobHistoryRepository::class);
        // No completed runs yet -> tag is absent from getMappedLatestRuns().
        $history->method('getMappedLatestRuns')->willReturn([]);
        $history->method('getLastCompleted')->willReturn(null);
        $history->method('getCurrentRunning')->willReturn($hanging);

        $service = $this->createService($history);
        $service->addCronjobService(new StuckFirstRunCommand());

        self::assertNull($service->findNextCronjobForExecution());
    }

    public function testFindCronjobWithForceOverridesFailedRunInCurrentWindow(): void
    {
        $failed = (new CronJobHistory())
            ->setTag('stuck_first_run')
            ->setStatus(CronJobStatus::FAILED)
            ->setRunAt(new \DateTime())
            ->setExitAt(new \DateTime());

        $history = $this->createMock(CronJobHistoryRepository::class);
        $history->method('getLastCompleted')->willReturn($failed);
        $history->method('getCurrentRunning')->willReturn(null);

        $service = $this->createService($history);
        $service->addCronjobService(new StuckFirstRunCommand());

        self::assertNull($service->findCronjobForExecution('stuck_first_run', force: false));

        $forced = $service->findCronjobForExecution('stuck_first_run', force: true);
        self::assertInstanceOf(CronjobDefinition::class, $forced);
        self::assertSame('stuck_first_run', $forced->getTag());
        $service->releaseRunLock($forced);
    }

    private function createService(CronJobHistoryRepository $history, float $runLockTtl = 300.0): CronManagerService
    {
        return new CronManagerService(new LockFactory(new InMemoryStore()), $history, $runLockTtl);
    }

    private function createDefinition(string $tag, string $expression, ?int $timeout = null): CronjobDefinition
    {
        return new CronjobDefinition(
            new Cronjob($tag, 'Test '.$tag, $expression, timeout: $timeout),
            new DueProbeCommand(),
        );
    }
}

#[AsCommand(name: 'test:due-probe')]
class DueProbeCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return Command::SUCCESS;
    }
}

#[AsCommand(name: 'test:stuck-first-run')]
#[Cronjob('stuck_first_run', 'Stuck first run', '0 * * * *')]
class StuckFirstRunCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return Command::SUCCESS;
    }
}
