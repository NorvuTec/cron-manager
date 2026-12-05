<?php

namespace Norvutec\CronManagerBundle\Attribute;

use Attribute;
use Cron\CronExpression;
use InvalidArgumentException;
use Norvutec\CronManagerBundle\Model\Exception\InvalidCronExpressionException;
use Norvutec\CronManagerBundle\Model\Exception\InvalidCronjobTagException;

#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
class Cronjob {

    public const DEFAULT_TIMEOUT = 60;

    private CronExpression $cronSchedule;

    /**
     * @param string $tag Unique identifier
     * @param array|null $commandArgs Extra console args for the job command
     * @param int|null $timeout Process timeout in seconds for cron-manager:run;
     *                          null = {@see self::DEFAULT_TIMEOUT}; 0 = no timeout
     *
     * @throws InvalidCronjobTagException
     * @throws InvalidCronExpressionException
     */
    public function __construct(
        private readonly string $tag,
        private readonly string $name,
        string                  $cronExpression,
        private readonly ?array $commandArgs = null,
        private readonly ?int $timeout = null,
    ) {
        if(strlen($this->tag) > 50) {
            throw new InvalidCronjobTagException($this->tag);
        }
        if ($this->timeout !== null && $this->timeout < 0) {
            throw new InvalidArgumentException('Cronjob timeout must be null, 0 (disabled), or a positive number of seconds.');
        }
        try {
            $this->cronSchedule = new CronExpression($cronExpression);
        } catch (InvalidArgumentException $e) {
            throw new InvalidCronExpressionException($cronExpression);
        }
    }

    public function getTag(): string
    {
        return $this->tag;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return CronExpression
     */
    public function getCronSchedule(): CronExpression
    {
        return $this->cronSchedule;
    }

    public function getCommandArgs(): ?array
    {
        return $this->commandArgs;
    }

    /**
     * Configured process timeout in seconds, or null for the bundle default.
     * 0 means no timeout.
     */
    public function getTimeout(): ?int
    {
        return $this->timeout;
    }

}