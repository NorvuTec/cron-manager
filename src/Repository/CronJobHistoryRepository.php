<?php

namespace Norvutec\CronManagerBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Norvutec\CronManagerBundle\DependencyInjection\Configuration;
use Norvutec\CronManagerBundle\Entity\CronJobHistory;
use Norvutec\CronManagerBundle\Model\CronJobStatus;
use Psr\Log\LoggerInterface;

/**
 * @extends ServiceEntityRepository<CronJobHistory>
 *
 * @method CronJobHistory|null find($id, $lockMode = null, $lockVersion = null)
 * @method CronJobHistory|null findOneBy(array $criteria, array $orderBy = null)
 * @method CronJobHistory[]    findAll()
 * @method CronJobHistory[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class CronJobHistoryRepository extends ServiceEntityRepository
{
    private const TRUNCATION_NOTICE_PATTERN = '/^\[truncated: (\d+) bytes omitted \(limit: (\d+) bytes\)\]$/';

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly int $maxOutputBytes = Configuration::DEFAULT_MAX_OUTPUT_BYTES,
        private readonly ?LoggerInterface $logger = null,
    ) {
        parent::__construct($registry, CronJobHistory::class);
    }

    public function getMaxOutputBytes(): int
    {
        return max(0, $this->maxOutputBytes);
    }

    public function save(CronJobHistory $entity, bool $flush = false): void
    {
        $maxBytes = $this->getMaxOutputBytes();
        $entity->setOutput(self::truncateStream($entity->getOutput(), $maxBytes));
        $entity->setError(self::truncateStream($entity->getError(), $maxBytes));

        try {
            $em = $this->getEntityManager();
            $em->persist($entity);

            if ($flush) {
                $em->flush();
            }
        } catch (\Throwable $e) {
            $this->logger?->error('Failed to save CronJobHistory; applying FAILED fallback.', [
                'tag' => $entity->getTag(),
                'historyId' => $entity->getId(),
                'exception' => $e,
            ]);

            $entity->setStatus(CronJobStatus::FAILED);
            if ($entity->getExitAt() === null) {
                $entity->setExitAt(new \DateTime());
            }

            $reason = mb_strcut($e->getMessage(), 0, 500, 'UTF-8');
            $entity->setOutput(['[output omitted after CronJobHistory save failure]']);
            $entity->setError([sprintf('[CronJobHistory save failed (%s): %s]', $e::class, $reason)]);

            if ($flush && $entity->getId() !== null) {
                $this->persistFailedFallback($entity);
            } else {
                $this->resetManagerIfClosed();
            }

            throw $e;
        }
    }

    /**
     * Truncates a list of stdout/stderr chunks to at most $maxBytes bytes of content
     * (UTF-8 safe) and appends a truncation notice when bytes were omitted.
     *
     * Idempotent when the stream already ends with a matching truncation notice
     * and the preceding content does not exceed $maxBytes.
     *
     * @param array<int|string, mixed> $chunks
     *
     * @return list<string>
     */
    public static function truncateStream(array $chunks, int $maxBytes = Configuration::DEFAULT_MAX_OUTPUT_BYTES): array
    {
        $maxBytes = max(0, $maxBytes);
        $normalized = [];
        $totalBytes = 0;
        foreach ($chunks as $chunk) {
            $text = \is_string($chunk) ? $chunk : (string) $chunk;
            $normalized[] = $text;
            $totalBytes += \strlen($text);
        }

        if ($normalized !== []) {
            $lastIndex = \count($normalized) - 1;
            $lastChunk = $normalized[$lastIndex];
            if (
                preg_match(self::TRUNCATION_NOTICE_PATTERN, $lastChunk, $matches) === 1
                && (int) $matches[2] === $maxBytes
                && ($totalBytes - \strlen($lastChunk)) <= $maxBytes
            ) {
                return $normalized;
            }
        }

        if ($totalBytes <= $maxBytes) {
            return $normalized;
        }

        $kept = [];
        $keptBytes = 0;
        foreach ($normalized as $text) {
            $len = \strlen($text);
            if ($keptBytes + $len <= $maxBytes) {
                $kept[] = $text;
                $keptBytes += $len;
                continue;
            }

            $remaining = $maxBytes - $keptBytes;
            if ($remaining > 0) {
                $slice = mb_strcut($text, 0, $remaining, 'UTF-8');
                if ($slice !== '') {
                    $kept[] = $slice;
                    $keptBytes += \strlen($slice);
                }
            }
            break;
        }

        $omittedBytes = max(0, $totalBytes - $keptBytes);
        $kept[] = self::formatTruncationNotice($omittedBytes, $maxBytes);

        return $kept;
    }

    public static function formatTruncationNotice(int $omittedBytes, int $maxBytes): string
    {
        return sprintf('[truncated: %d bytes omitted (limit: %d bytes)]', max(0, $omittedBytes), max(0, $maxBytes));
    }

    private function persistFailedFallback(CronJobHistory $entity): void
    {
        try {
            $manager = $this->registry->getManagerForClass(CronJobHistory::class);
            $tableName = 'cronjob_history';
            $columns = [
                'id' => 'id',
                'status' => 'status',
                'exitAt' => 'exitAt',
                'executionTime' => 'executionTime',
                'exitCode' => 'exitCode',
                'output' => 'output',
                'error' => 'error',
            ];

            $connection = null;
            if ($manager instanceof EntityManagerInterface) {
                $metadata = $manager->getClassMetadata(CronJobHistory::class);
                if ($metadata instanceof ClassMetadata) {
                    $tableName = $metadata->getTableName();
                    foreach (array_keys($columns) as $field) {
                        if ($metadata->hasField($field)) {
                            $columns[$field] = $metadata->getColumnName($field);
                        }
                    }
                }
                $connection = $manager->getConnection();
            } else {
                $defaultConnection = $this->registry->getConnection();
                if ($defaultConnection instanceof Connection) {
                    $connection = $defaultConnection;
                }
            }

            if ($connection === null) {
                return;
            }

            // Force a fresh DBAL connection in case MySQL dropped it (errors 1153 / 2006).
            $connection->close();

            $exitAt = $entity->getExitAt() ?? new \DateTime();
            $connection->update(
                $tableName,
                [
                    $columns['status'] => CronJobStatus::FAILED->value,
                    $columns['exitAt'] => $exitAt->format('Y-m-d H:i:s'),
                    $columns['executionTime'] => $entity->getExecutionTime(),
                    $columns['exitCode'] => $entity->getExitCode(),
                    $columns['output'] => json_encode($entity->getOutput(), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                    $columns['error'] => json_encode($entity->getError(), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                ],
                [
                    $columns['id'] => $entity->getId(),
                ],
            );

            if ($manager instanceof EntityManagerInterface) {
                $this->resetClosedManager($manager);
            }
        } catch (\Throwable $fallbackException) {
            $this->logger?->critical('CronJobHistory FAILED fallback persistence also failed.', [
                'tag' => $entity->getTag(),
                'historyId' => $entity->getId(),
                'exception' => $fallbackException,
            ]);
        }
    }

    private function resetManagerIfClosed(): void
    {
        $manager = $this->registry->getManagerForClass(CronJobHistory::class);
        if ($manager instanceof EntityManagerInterface) {
            $this->resetClosedManager($manager);
        }
    }

    private function resetClosedManager(EntityManagerInterface $manager): void
    {
        if ($manager->isOpen()) {
            return;
        }

        foreach ($this->registry->getManagerNames() as $name => $serviceId) {
            if ($this->registry->getManager($name) === $manager) {
                $this->registry->resetManager($name);
                return;
            }
        }

        $this->registry->resetManager();
    }

    public function remove(CronJobHistory $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Gets the last completed history of the cron job
     * @param string $tag Tag of the Cronjob
     * @return CronJobHistory|null Last completed history of the cron job
     */
    public function getLastCompleted(string $tag): ?CronJobHistory {
        $qb = $this->createQueryBuilder('c');
        $qb->where('c.tag = :tag')
            ->andWhere($qb->expr()->isNotNull('c.exitAt'))
            ->orderBy('c.exitAt', 'DESC')
            ->setParameter('tag', $tag)
            ->setMaxResults(1);
        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Gets the current running history of the cron job
     * Returns null if its not running
     * @param string $tag Tag of the cron job
     * @return CronJobHistory|null The current running history
     */
    public function getCurrentRunning(string $tag): ?CronJobHistory {
        $qb = $this->createQueryBuilder('c');
        $qb->where('c.tag = :tag')
            ->andWhere($qb->expr()->isNull('c.exitAt'))
            ->orderBy('c.runAt', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setParameter('tag', $tag)
            ->setMaxResults(1);
        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Gets the last failed cronjob execution of this job
     * @param string $tag Tag of the cron job
     * @return CronJobHistory|null last failed execution
     */
    public function getLastFailed(string $tag): ?CronJobHistory {
        $qb = $this->createQueryBuilder('c');
        $qb->where('c.tag = :tag')
            ->andWhere($qb->expr()->eq('c.status', ':status'))
            ->orderBy('c.exitAt', 'DESC')
            ->setParameter('tag', $tag)
            ->setParameter('status', CronJobStatus::FAILED)
            ->setMaxResults(1);
        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Gets the last successful cronjob execution of this job
     * @param string $tag Tag of the cron job
     * @return CronJobHistory|null last successful execution
     */
    public function getLastSuccessful(string $tag): ?CronJobHistory {
        $qb = $this->createQueryBuilder('c');
        $qb->where('c.tag = :tag')
            ->andWhere($qb->expr()->eq('c.status', ':status'))
            ->orderBy('c.exitAt', 'DESC')
            ->setParameter('tag', $tag)
            ->setParameter('status', CronJobStatus::SUCCESS)
            ->setMaxResults(1);
        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Gets the last cronjob execution of all jobs
     * [Tag] = LastRun
     * @return array
     */
    public function getMappedLatestRuns(): array {
        $qb = $this->createQueryBuilder('c');
        $qb->select('c.tag as job, MAX(c.exitAt) as lastRun')
            ->where($qb->expr()->neq('c.status', ":status"))
            ->setParameter('status', CronJobStatus::RUNNING)
            ->groupBy('c.tag')
            ->orderBy('c.exitAt', 'DESC');
        $data = [];
        foreach($qb->getQuery()->getResult() as $result) {
            $data[$result['job']] = $result['lastRun'];
        }
        return $data;
    }

}