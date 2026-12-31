<?php

declare(strict_types=1);

namespace JMS\JobQueueBundle\Tests\Functional;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use JMS\JobQueueBundle\Entity\Job;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class CleanUpCommandTest extends BaseTestCase
{
    private EntityManager $em;

    private Application $app;

    /** @var list<int> Number of jobs deleted by each flush that deleted any */
    private array $deletionsPerFlush = [];

    private bool $flushedInOuterTransaction = false;

    #[Test]
    public function cleanUp_WithoutBatchSize_DeletesAtMostFiftyJobsPerTransaction(): void
    {
        $this->createClosedJobs(120, '-2 hours');

        $this->runCleanUp();

        $this->assertSame([50, 50, 20], $this->deletionsPerFlush);
        $this->assertFalse($this->flushedInOuterTransaction, 'Each flush must commit its own transaction.');
        $this->assertSame(0, $this->countJobs());
    }

    #[Test]
    public function cleanUp_WithBatchSize_DeletesAtMostThatManyJobsPerTransaction(): void
    {
        $this->createClosedJobs(120, '-2 hours');

        $this->runCleanUp(['--batch-size' => '20']);

        $this->assertSame([20, 20, 20, 20, 20, 20], $this->deletionsPerFlush);
        $this->assertSame(0, $this->countJobs());
    }

    #[Test]
    #[DataProvider('invalidBatchSize_DataProvider')]
    public function cleanUp_InvalidBatchSize_FailsWithoutDeletingJobs(string $batchSize): void
    {
        $this->createClosedJobs(3, '-2 hours');

        $output = new BufferedOutput();
        $exitCode = $this->app->run(new ArrayInput(['jms-job-queue:clean-up', '--batch-size' => $batchSize]), $output);

        $this->assertNotSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('The batch size must be a whole number of at least 1.', $output->fetch());
        $this->assertSame(3, $this->countJobs());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidBatchSize_DataProvider(): array
    {
        return [
            'zero' => ['0'],
            'negative number' => ['-5'],
            'fraction' => ['1.5'],
            'text' => ['abc'],
            'number with text' => ['20abc'],
            'empty string' => [''],
        ];
    }

    #[Test]
    public function cleanUp_MoreExpiredJobsThanPerCall_DeletesOnlyPerCallJobs(): void
    {
        $this->createClosedJobs(120, '-2 hours');

        $this->runCleanUp(['--per-call' => '60']);

        $this->assertSame([50, 10], $this->deletionsPerFlush);
        $this->assertSame(60, $this->countJobs());
    }

    #[Test]
    public function cleanUp_MoreExpiredJobsWithDependentsThanPerCall_DeletesOnlyPerCallJobs(): void
    {
        $previousJob = null;
        for ($i = 0; $i < 5; $i++) {
            $job = $this->createClosedJob('chain', Job::STATE_FINISHED);
            if ($previousJob !== null) {
                $job->addDependency($previousJob);
            }
            $this->em->persist($job);
            $previousJob = $job;
        }
        $this->em->flush();
        $this->setClosedAt('-2 hours', 'chain');
        $this->em->clear();

        $this->runCleanUp(['--per-call' => '2']);

        $this->assertSame(3, $this->countJobs());
    }

    #[Test]
    public function cleanUp_JobsWithinRetentionTime_KeepsThem(): void
    {
        $this->createClosedJobs(1, '-2 hours', Job::STATE_FINISHED, 'expired-succeeded');
        $this->createClosedJobs(1, '-8 days', Job::STATE_FAILED, 'expired-failed');
        $this->createClosedJobs(1, '-30 minutes', Job::STATE_FINISHED, 'recent-succeeded');
        $this->createClosedJobs(1, '-6 days', Job::STATE_FAILED, 'recent-failed');
        $this->em->persist(new Job('pending'));
        $this->em->flush();
        $this->em->clear();

        $this->runCleanUp();

        $remaining = $this->em->createQuery('SELECT j.command FROM '.Job::class.' j ORDER BY j.command')->getSingleColumnResult();
        $this->assertSame(['pending', 'recent-failed', 'recent-succeeded'], $remaining);
    }

    #[Test]
    public function cleanUp_ExpiredJobsWithRetries_DeletesRetriesAndCountsThemInBatch(): void
    {
        $this->createClosedJobs(6, '-8 days', Job::STATE_FAILED, 'with-retries', 4);
        $this->assertSame(30, $this->countJobs());

        $this->runCleanUp(['--batch-size' => '10']);

        $this->assertSame([10, 10, 10], $this->deletionsPerFlush);
        $this->assertSame(0, $this->countJobs());
    }

    #[Test]
    public function cleanUp_ExpiredJobsWithDependencies_DeletesAllAcrossBatches(): void
    {
        $dependency = $this->createClosedJob('dependency', Job::STATE_FINISHED);
        $dependent = $this->createClosedJob('dependent', Job::STATE_FINISHED);
        $dependent->addDependency($dependency);
        $this->em->persist($dependency);
        $this->em->persist($dependent);
        $this->em->flush();
        $this->setClosedAt('-2 hours', 'dependency');
        $this->setClosedAt('-2 hours', 'dependent');
        $this->createClosedJobs(3, '-2 hours');

        $this->runCleanUp(['--batch-size' => '2']);

        $this->assertLessThanOrEqual(2, max($this->deletionsPerFlush));
        $this->assertSame(0, $this->countJobs());
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->importDatabaseSchema();

        $em = self::$kernel->getContainer()->get('doctrine')->getManagerForClass(Job::class);
        $this->assertInstanceOf(EntityManager::class, $em);
        $this->em = $em;

        $this->app = new Application(self::$kernel);
        $this->app->setAutoExit(false);
    }

    /**
     * @param array<string, string> $options
     */
    private function runCleanUp(array $options = []): void
    {
        $this->em->getEventManager()->addEventListener(Events::onFlush, $this);

        $output = new BufferedOutput();
        $exitCode = $this->app->run(new ArrayInput(['jms-job-queue:clean-up'] + $options), $output);

        $this->em->getEventManager()->removeEventListener(Events::onFlush, $this);
        $this->assertSame(Command::SUCCESS, $exitCode, $output->fetch());
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        $deletions = count($event->getObjectManager()->getUnitOfWork()->getScheduledEntityDeletions());
        if ($deletions > 0) {
            $this->deletionsPerFlush[] = $deletions;
            $this->flushedInOuterTransaction = $this->flushedInOuterTransaction || $event->getObjectManager()->getConnection()->isTransactionActive();
        }
    }

    private function createClosedJobs(int $count, string $closedAt, string $state = Job::STATE_FINISHED, string $command = 'expired', int $retries = 0): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->em->persist($this->createClosedJob($command, $state, $retries));
        }
        $this->em->flush();
        $this->setClosedAt($closedAt, $command);
        $this->em->clear();
    }

    private function createClosedJob(string $command, string $state, int $retries = 0): Job
    {
        $job = new Job($command);
        $job->setState(Job::STATE_RUNNING);
        for ($i = 0; $i < $retries; $i++) {
            $retryJob = new Job($command);
            $job->addRetryJob($retryJob);
            $retryJob->setState(Job::STATE_RUNNING);
            $retryJob->setState($state);
        }
        $job->setState($state);

        return $job;
    }

    private function setClosedAt(string $closedAt, string $command): void
    {
        $this->em->createQuery('UPDATE '.Job::class.' j SET j.closedAt = :closedAt WHERE j.command = :command')
            ->setParameter('closedAt', new \DateTime($closedAt))
            ->setParameter('command', $command)
            ->execute();
    }

    private function countJobs(): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(j) FROM '.Job::class.' j')->getSingleScalarResult();
    }
}
