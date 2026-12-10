<?php

declare(strict_types=1);

namespace Norvutec\CronManagerBundle\Tests\Unit\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Norvutec\CronManagerBundle\DependencyInjection\Configuration;
use Norvutec\CronManagerBundle\Entity\CronJobHistory;
use Norvutec\CronManagerBundle\Model\CronJobStatus;
use Norvutec\CronManagerBundle\Repository\CronJobHistoryRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class CronJobHistoryRepositoryTest extends TestCase
{
    public function testDefaultMaxOutputBytesIs64KiB(): void
    {
        $repo = $this->createRepository($this->createEntityManager());

        self::assertSame(65536, Configuration::DEFAULT_MAX_OUTPUT_BYTES);
        self::assertSame(65536, $repo->getMaxOutputBytes());
    }

    public function testTruncatesOversizedOutputAndErrorBeforeSaving(): void
    {
        $em = $this->createEntityManager();
        $em->expects(self::once())->method('persist');
        $em->expects(self::once())->method('flush');

        $repo = $this->createRepository($em, maxOutputBytes: 64);

        $history = (new CronJobHistory())
            ->setTag('postcode_import_catchup')
            ->setName('Postcode import')
            ->setRunAt(new \DateTime())
            ->setStatus(CronJobStatus::RUNNING)
            ->addOutput(str_repeat('A', 200))
            ->addError(str_repeat('E', 100));

        $repo->save($history, true);

        $output = $history->getOutput();
        $error = $history->getError();

        self::assertCount(2, $output);
        self::assertSame(64, \strlen($output[0]));
        self::assertSame('[truncated: 136 bytes omitted (limit: 64 bytes)]', $output[1]);

        self::assertCount(2, $error);
        self::assertSame(64, \strlen($error[0]));
        self::assertSame('[truncated: 36 bytes omitted (limit: 64 bytes)]', $error[1]);
    }

    public function testLeavesSmallStreamsUntouched(): void
    {
        $em = $this->createEntityManager();
        $em->expects(self::once())->method('persist');
        $em->expects(self::once())->method('flush');

        $repo = $this->createRepository($em, maxOutputBytes: 65536);

        $history = (new CronJobHistory())
            ->setTag('demo')
            ->setName('Demo')
            ->setRunAt(new \DateTime())
            ->setStatus(CronJobStatus::RUNNING)
            ->addOutput('ok line 1')
            ->addError('minor warning');

        $repo->save($history, true);

        self::assertSame(['ok line 1'], $history->getOutput());
        self::assertSame(['minor warning'], $history->getError());
    }

    public function testTruncateStreamPreservesValidUtf8(): void
    {
        // Each 'ä' is 2 bytes in UTF-8; cutting at 5 bytes must keep 4 bytes ('ää').
        $truncated = CronJobHistoryRepository::truncateStream(['äääää'], 5);

        self::assertCount(2, $truncated);
        self::assertSame('ää', $truncated[0]);
        self::assertSame('[truncated: 6 bytes omitted (limit: 5 bytes)]', $truncated[1]);
        self::assertNotFalse(json_encode($truncated, JSON_THROW_ON_ERROR));

        // Each '😀' is 4 bytes in UTF-8; cutting at 3 bytes must keep 0 bytes and still emit valid UTF-8.
        $emojiTruncated = CronJobHistoryRepository::truncateStream(['😀😀'], 3);
        self::assertSame(['[truncated: 8 bytes omitted (limit: 3 bytes)]'], $emojiTruncated);
    }

    public function testTruncateStreamWithZeroLimit(): void
    {
        self::assertSame([], CronJobHistoryRepository::truncateStream([], 0));
        self::assertSame(
            ['[truncated: 5 bytes omitted (limit: 0 bytes)]'],
            CronJobHistoryRepository::truncateStream(['hello'], 0),
        );
    }

    public function testTruncateStreamIsIdempotentForSameLimit(): void
    {
        $once = CronJobHistoryRepository::truncateStream([str_repeat('A', 200)], 64);
        $twice = CronJobHistoryRepository::truncateStream($once, 64);

        self::assertSame($once, $twice);

        // Re-truncating with a tighter limit must still enforce the smaller limit.
        $tighter = CronJobHistoryRepository::truncateStream($once, 32);
        self::assertSame(32, \strlen($tighter[0]));
        self::assertStringContainsString('(limit: 32 bytes)', $tighter[1]);
    }

    public function testSaveFailureSetsFailedStatusAndExitAtAndPersistsFallbackViaDbal(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('close');
        $connection->expects(self::once())
            ->method('update')
            ->with(
                'cronjob_history',
                self::callback(static function (array $data): bool {
                    return $data['status'] === CronJobStatus::FAILED->value
                        && is_string($data['exit_at']) && $data['exit_at'] !== ''
                        && array_key_exists('execution_time', $data)
                        && array_key_exists('exit_code', $data)
                        && is_string($data['error']) && str_contains($data['error'], '2006 MySQL server has gone away')
                        && is_string($data['output']) && str_contains($data['output'], 'omitted');
                }),
                ['id' => 42],
            );

        $metadata = new ClassMetadata(CronJobHistory::class);
        $metadata->setPrimaryTable(['name' => 'cronjob_history']);
        $metadata->mapField(['fieldName' => 'id', 'columnName' => 'id', 'id' => true]);
        $metadata->mapField(['fieldName' => 'status', 'columnName' => 'status']);
        $metadata->mapField(['fieldName' => 'exitAt', 'columnName' => 'exit_at']);
        $metadata->mapField(['fieldName' => 'executionTime', 'columnName' => 'execution_time']);
        $metadata->mapField(['fieldName' => 'exitCode', 'columnName' => 'exit_code']);
        $metadata->mapField(['fieldName' => 'output', 'columnName' => 'output']);
        $metadata->mapField(['fieldName' => 'error', 'columnName' => 'error']);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getClassMetadata')->with(CronJobHistory::class)->willReturn($metadata);
        $em->method('getConnection')->willReturn($connection);
        $em->method('isOpen')->willReturn(false);
        $em->expects(self::once())->method('persist');
        $em->expects(self::once())
            ->method('flush')
            ->willThrowException(new \RuntimeException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'));

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->with(CronJobHistory::class)->willReturn($em);
        $registry->method('getManagerNames')->willReturn([]);
        $registry->expects(self::once())->method('resetManager')->with();

        $repo = new CronJobHistoryRepository($registry, logger: new NullLogger());

        $history = (new CronJobHistory())
            ->setTag('postcode_import_catchup')
            ->setName('Postcode import')
            ->setRunAt(new \DateTime('-5 seconds'))
            ->setStatus(CronJobStatus::RUNNING);
        $this->setEntityId($history, 42);

        $caught = null;
        try {
            $repo->save($history, true);
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        self::assertInstanceOf(\RuntimeException::class, $caught);
        self::assertSame(CronJobStatus::FAILED, $history->getStatus());
        self::assertNotNull($history->getExitAt());
    }

    public function testSaveFailureResetsNamedEntityManagerWhenClosed(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('close');
        $connection->expects(self::once())->method('update');

        $metadata = new ClassMetadata(CronJobHistory::class);
        $metadata->setPrimaryTable(['name' => 'cronjob_history']);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getClassMetadata')->with(CronJobHistory::class)->willReturn($metadata);
        $em->method('getConnection')->willReturn($connection);
        $em->method('isOpen')->willReturn(false);
        $em->method('flush')->willThrowException(new \RuntimeException('1153 Got a packet bigger than max_allowed_packet'));

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->with(CronJobHistory::class)->willReturn($em);
        $registry->method('getManagerNames')->willReturn(['management' => 'doctrine.orm.management_entity_manager']);
        $registry->method('getManager')->with('management')->willReturn($em);
        $registry->expects(self::once())->method('resetManager')->with('management');

        $repo = new CronJobHistoryRepository($registry, logger: new NullLogger());

        $history = (new CronJobHistory())
            ->setTag('demo')
            ->setName('Demo')
            ->setRunAt(new \DateTime('-2 seconds'))
            ->setStatus(CronJobStatus::RUNNING);
        $this->setEntityId($history, 7);

        $this->expectException(\RuntimeException::class);
        $repo->save($history, true);
    }

    public function testSaveFailureWithoutIdSkipsDbalFallbackUpdate(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('update');

        $em = $this->createEntityManager($connection, isOpen: false);
        $em->method('flush')->willThrowException(new \RuntimeException('DB unavailable'));

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->with(CronJobHistory::class)->willReturn($em);
        $registry->method('getManagerNames')->willReturn([]);
        $registry->expects(self::once())->method('resetManager');

        $repo = new CronJobHistoryRepository($registry, logger: new NullLogger());

        $history = (new CronJobHistory())
            ->setTag('postcode_import_catchup')
            ->setName('Postcode import')
            ->setRunAt(new \DateTime())
            ->setStatus(CronJobStatus::RUNNING);

        $this->expectException(\RuntimeException::class);
        try {
            $repo->save($history, true);
        } finally {
            self::assertSame(CronJobStatus::FAILED, $history->getStatus());
            self::assertNotNull($history->getExitAt());
        }
    }

    public function testSaveFailureLogsCriticalAndRethrowsOriginalWhenFallbackAlsoFails(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('close');
        $connection->expects(self::once())
            ->method('update')
            ->willThrowException(new \LogicException('Fallback DB down'));

        $em = $this->createEntityManager($connection, isOpen: true);
        $em->method('flush')->willThrowException(new \RuntimeException('Primary flush failed'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $logger->expects(self::once())->method('critical');

        $repo = $this->createRepository($em, logger: $logger);

        $history = (new CronJobHistory())
            ->setTag('demo')
            ->setName('Demo')
            ->setRunAt(new \DateTime('-1 second'))
            ->setStatus(CronJobStatus::RUNNING);
        $this->setEntityId($history, 99);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Primary flush failed');
        $repo->save($history, true);
    }

    private function createEntityManager(?Connection $connection = null, bool $isOpen = true): EntityManagerInterface
    {
        $metadata = new ClassMetadata(CronJobHistory::class);
        $metadata->setPrimaryTable(['name' => 'cronjob_history']);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getClassMetadata')->with(CronJobHistory::class)->willReturn($metadata);
        $em->method('getConnection')->willReturn($connection ?? $this->createMock(Connection::class));
        $em->method('isOpen')->willReturn($isOpen);

        return $em;
    }

    private function createRepository(
        EntityManagerInterface $em,
        int $maxOutputBytes = Configuration::DEFAULT_MAX_OUTPUT_BYTES,
        ?LoggerInterface $logger = null,
    ): CronJobHistoryRepository {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->with(CronJobHistory::class)->willReturn($em);

        return new CronJobHistoryRepository($registry, $maxOutputBytes, $logger ?? new NullLogger());
    }

    private function setEntityId(object $entity, int $id): void
    {
        $ref = new \ReflectionProperty($entity, 'id');
        $ref->setValue($entity, $id);
    }
}
