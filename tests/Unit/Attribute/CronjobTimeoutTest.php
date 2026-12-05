<?php

declare(strict_types=1);

namespace Norvutec\CronManagerBundle\Tests\Unit\Attribute;

use InvalidArgumentException;
use Norvutec\CronManagerBundle\Attribute\Cronjob;
use Norvutec\CronManagerBundle\Model\CronjobDefinition;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class CronjobTimeoutTest extends TestCase
{
    public function testDefaultTimeoutIsNullOnAttribute(): void
    {
        $cronjob = new Cronjob('tag_default', 'Default', '* * * * *');

        self::assertNull($cronjob->getTimeout());
        self::assertSame(60, Cronjob::DEFAULT_TIMEOUT);
    }

    public function testExplicitTimeoutIsExposed(): void
    {
        $cronjob = new Cronjob('tag_custom', 'Custom', '* * * * *', null, 120);

        self::assertSame(120, $cronjob->getTimeout());
    }

    public function testZeroTimeoutMeansDisabled(): void
    {
        $cronjob = new Cronjob('tag_none', 'No timeout', '* * * * *', timeout: 0);

        self::assertSame(0, $cronjob->getTimeout());
    }

    public function testNegativeTimeoutIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Cronjob('tag_neg', 'Negative', '* * * * *', timeout: -1);
    }

    public function testDefinitionForwardsTimeoutAndRunnerDefault(): void
    {
        $withDefault = new CronjobDefinition(
            new Cronjob('def_a', 'A', '* * * * *'),
            new TimeoutProbeCommand(),
        );
        $withCustom = new CronjobDefinition(
            new Cronjob('def_b', 'B', '* * * * *', timeout: 90),
            new TimeoutProbeCommand(),
        );
        $withoutTimeout = new CronjobDefinition(
            new Cronjob('def_c', 'C', '* * * * *', timeout: 0),
            new TimeoutProbeCommand(),
        );

        self::assertNull($withDefault->getTimeout());
        self::assertSame(Cronjob::DEFAULT_TIMEOUT, $withDefault->getTimeout() ?? Cronjob::DEFAULT_TIMEOUT);
        self::assertSame(90, $withCustom->getTimeout());
        self::assertSame(0, $withoutTimeout->getTimeout());
    }

    public function testAttributeReflectionKeepsNamedTimeout(): void
    {
        $attributes = (new \ReflectionClass(TimeoutNamedCronCommand::class))
            ->getAttributes(Cronjob::class);

        self::assertCount(1, $attributes);
        /** @var Cronjob $cronjob */
        $cronjob = $attributes[0]->newInstance();
        self::assertSame(180, $cronjob->getTimeout());
        self::assertSame(['--dry-run'], $cronjob->getCommandArgs());
    }
}

#[AsCommand(name: 'test:timeout-probe')]
class TimeoutProbeCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return Command::SUCCESS;
    }
}

#[AsCommand(name: 'test:timeout-named')]
#[Cronjob(
    tag: 'timeout_named',
    name: 'Timeout named',
    cronExpression: '*/10 * * * *',
    commandArgs: ['--dry-run'],
    timeout: 180,
)]
class TimeoutNamedCronCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return Command::SUCCESS;
    }
}
