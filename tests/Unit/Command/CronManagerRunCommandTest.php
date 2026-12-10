<?php

declare(strict_types=1);

namespace Norvutec\CronManagerBundle\Tests\Unit\Command;

use Norvutec\CronManagerBundle\Attribute\Cronjob;
use Norvutec\CronManagerBundle\Command\CronManagerRunCommand;
use Norvutec\CronManagerBundle\Entity\CronJobHistory;
use Norvutec\CronManagerBundle\Model\CronJobStatus;
use Norvutec\CronManagerBundle\Repository\CronJobHistoryRepository;
use Norvutec\CronManagerBundle\Service\CronManagerService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class CronManagerRunCommandTest extends TestCase
{
    private string $tempProjectDir;

    protected function setUp(): void
    {
        $this->tempProjectDir = sys_get_temp_dir().'/cron-manager-run-test-'.bin2hex(random_bytes(6));
        mkdir($this->tempProjectDir.'/bin', 0777, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->tempProjectDir.'/bin/console');
        @rmdir($this->tempProjectDir.'/bin');
        @rmdir($this->tempProjectDir);
    }

    public function testStreamsAreBoundedDuringExecutionAndLockIsReleased(): void
    {
        // Fake bin/console that emits 200 bytes to stdout and 100 bytes of multi-byte UTF-8 to stderr.
        file_put_contents(
            $this->tempProjectDir.'/bin/console',
            <<<'PHP'
<?php
fwrite(STDOUT, str_repeat('A', 200));
fwrite(STDERR, str_repeat('ä', 50));
exit(0);
PHP,
        );

        $savedHistories = [];
        $historyRepo = $this->createMock(CronJobHistoryRepository::class);
        $historyRepo->method('getLastCompleted')->willReturn(null);
        $historyRepo->method('getCurrentRunning')->willReturn(null);
        $historyRepo->expects(self::exactly(2))
            ->method('save')
            ->willReturnCallback(static function (CronJobHistory $entity) use (&$savedHistories): void {
                $savedHistories[] = [
                    'status' => $entity->getStatus(),
                    'exitAt' => $entity->getExitAt(),
                    'output' => $entity->getOutput(),
                    'error' => $entity->getError(),
                ];
            });

        $store = new InMemoryStore();
        $service = new CronManagerService(new LockFactory($store), $historyRepo);
        $service->addCronjobService(new NoisyTestCronCommand());

        $command = new CronManagerRunCommand($this->tempProjectDir, $service, $historyRepo, maxOutputBytes: 64);
        $output = new BufferedOutput();
        $exitCode = $command->run(new ArrayInput(['job' => 'noisy_job']), $output);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertCount(2, $savedHistories);

        $final = $savedHistories[1];
        self::assertSame(CronJobStatus::SUCCESS, $final['status']);
        self::assertNotNull($final['exitAt']);

        $outputContentBytes = array_sum(array_map('strlen', array_slice($final['output'], 0, -1)));
        self::assertSame(64, $outputContentBytes);
        self::assertSame('[truncated: 136 bytes omitted (limit: 64 bytes)]', $final['output'][array_key_last($final['output'])]);

        // 50 * 'ä' = 100 bytes; limit 64 keeps 64 bytes (32 'ä') and omits 36 bytes.
        $errorContentBytes = array_sum(array_map('strlen', array_slice($final['error'], 0, -1)));
        self::assertSame(64, $errorContentBytes);
        self::assertSame('[truncated: 36 bytes omitted (limit: 64 bytes)]', $final['error'][array_key_last($final['error'])]);
        self::assertNotFalse(json_encode($final['error'], JSON_THROW_ON_ERROR));

        // Lock must have been released in finally.
        self::assertTrue((new LockFactory($store))->createLock('cronmanager:job:noisy_job', 300.0, false)->acquire());
    }

    public function testReturnsFailureAndReleasesLockWhenFinalSaveThrows(): void
    {
        file_put_contents($this->tempProjectDir.'/bin/console', "<?php exit(0);\n");

        $saveCall = 0;
        $historyRepo = $this->createMock(CronJobHistoryRepository::class);
        $historyRepo->method('getLastCompleted')->willReturn(null);
        $historyRepo->method('getCurrentRunning')->willReturn(null);
        $historyRepo->expects(self::exactly(2))
            ->method('save')
            ->willReturnCallback(static function () use (&$saveCall): void {
                ++$saveCall;
                if ($saveCall === 2) {
                    throw new \RuntimeException('MySQL server has gone away');
                }
            });

        $store = new InMemoryStore();
        $service = new CronManagerService(new LockFactory($store), $historyRepo);
        $service->addCronjobService(new NoisyTestCronCommand());

        $command = new CronManagerRunCommand($this->tempProjectDir, $service, $historyRepo, maxOutputBytes: 64);
        $output = new BufferedOutput();
        $exitCode = $command->run(new ArrayInput(['job' => 'noisy_job']), $output);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Failed to persist cronjob history', $output->fetch());
        self::assertTrue((new LockFactory($store))->createLock('cronmanager:job:noisy_job', 300.0, false)->acquire());
    }
}

#[AsCommand(name: 'test:noisy-job')]
#[Cronjob('noisy_job', 'Noisy job', '* * * * *')]
class NoisyTestCronCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return Command::SUCCESS;
    }
}
