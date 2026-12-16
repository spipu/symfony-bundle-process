<?php

/**
 * This file is part of a Spipu Bundle
 *
 * (c) Laurent Minguet
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Spipu\ProcessBundle\Tests\Functional\Service;

use Closure;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMInvalidArgumentException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spipu\ProcessBundle\Entity\Log;
use Spipu\ProcessBundle\Entity\Process\Parameters;
use Spipu\ProcessBundle\Entity\Process\ParametersInterface;
use Spipu\ProcessBundle\Entity\Process\Process;
use Spipu\ProcessBundle\Entity\Process\Step;
use Spipu\ProcessBundle\Entity\Task;
use Spipu\ProcessBundle\Exception\ProcessException;
use Spipu\ProcessBundle\Service\LoggerInterface;
use Spipu\ProcessBundle\Service\ProcessManager;
use Spipu\ProcessBundle\Service\Status;
use Spipu\ProcessBundle\Step\StepInterface;
use Spipu\ProcessBundle\Tests\Functional\AbstractFunctionalTestCase;
use Throwable;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(ProcessManager::class)]
class ProcessManagerTest extends AbstractFunctionalTestCase
{
    public static function failedFlushProvider(): array
    {
        return [
            'flush in the step' => [
                static function (EntityManagerInterface $entityManager): void {
                    $entityManager->persist(self::getInvalidTask());
                    $entityManager->flush();
                },
                NotNullConstraintViolationException::class,
                'NOT NULL constraint failed',
            ],
            'flush by the logger' => [
                static function (EntityManagerInterface $entityManager, LoggerInterface $logger): void {
                    $entityManager->persist(self::getInvalidTask());
                    $logger->info('This message flushes the invalid entity');
                },
                NotNullConstraintViolationException::class,
                'NOT NULL constraint failed',
            ],
            'flush in an unfinished transaction' => [
                static function (EntityManagerInterface $entityManager): void {
                    $entityManager->getConnection()->beginTransaction();
                    $entityManager->persist(self::getInvalidTask());
                    $entityManager->flush();
                },
                NotNullConstraintViolationException::class,
                'NOT NULL constraint failed',
            ],
            'failure that does not close the entity manager' => [
                static function (EntityManagerInterface $entityManager): void {
                    $log = (new Log())->setCode('invalid')->setStatus(Status::FINISHED)->setTask(self::getInvalidTask());
                    $entityManager->persist($log);
                    $entityManager->flush();
                },
                ORMInvalidArgumentException::class,
                'A new entity was found through the relationship',
            ],
            'flush error ignored by the step' => [
                static function (EntityManagerInterface $entityManager): void {
                    try {
                        $entityManager->persist(self::getInvalidTask());
                        $entityManager->flush();
                    } catch (Throwable) {
                        return;
                    }
                },
                ProcessException::class,
                'The entity manager has been closed by an error ignored by the step [fail]',
            ],
            'other exception in an unfinished transaction' => [
                static function (EntityManagerInterface $entityManager): void {
                    $entityManager->getConnection()->beginTransaction();
                    throw new RuntimeException('The other exception');
                },
                RuntimeException::class,
                'The other exception',
            ],
            'other exception with invalid pending changes' => [
                static function (EntityManagerInterface $entityManager): void {
                    $entityManager->persist(self::getInvalidTask());
                    throw new RuntimeException('The other exception');
                },
                RuntimeException::class,
                'The other exception',
                'The pending changes of the step can not be saved',
            ],
        ];
    }

    #[DataProvider('failedFlushProvider')]
    public function testLogAndTaskAreSavedAfterFailedFlush(
        Closure $callback,
        string $exceptionClass,
        string $message,
        ?string $additionalLog = null
    ): void {
        $process = $this->getProcess($callback);

        $foundException = null;
        try {
            self::getContainer()->get(ProcessManager::class)->execute($process);
        } catch (Throwable $e) {
            $foundException = $e;
        }

        $this->assertInstanceOf($exceptionClass, $foundException);
        $this->assertStringContainsString($message, $foundException->getMessage());

        $connection = $this->getEntityManager()->getConnection();
        $this->assertFalse($connection->isTransactionActive());

        $task = $connection->fetchAssociative(
            'SELECT * FROM spipu_process_task WHERE id = ?',
            [$process->getTask()->getId()]
        );
        $this->assertSame(Status::FAILED, $task['status']);
        $this->assertSame(1, (int) $task['try_number']);
        $this->assertNotNull($task['try_last_at']);
        $this->assertStringContainsString($message, $task['try_last_message']);

        $log = $connection->fetchAssociative(
            'SELECT * FROM spipu_process_log WHERE id = ?',
            [$process->getLogId()]
        );
        $this->assertSame(Status::FAILED, $log['status']);
        $logMessages = implode("\n", array_column(json_decode($log['content'], true), 'message'));
        $this->assertStringContainsString('Before the failure', $logMessages);
        $this->assertStringContainsString($message, $logMessages);
        $this->assertStringNotContainsString('EntityManager is closed', $logMessages);
        if ($additionalLog !== null) {
            $this->assertStringContainsString($additionalLog, $logMessages);
        }
    }

    private static function getInvalidTask(): Task
    {
        return (new Task())->setStatus(Status::FINISHED)->setInputs('[]');
    }

    private function getProcess(Closure $callback): Process
    {
        $step = new class ($this->getEntityManager(), $callback) implements StepInterface {
            private EntityManagerInterface $entityManager;
            private Closure $callback;

            public function __construct(EntityManagerInterface $entityManager, Closure $callback)
            {
                $this->entityManager = $entityManager;
                $this->callback = $callback;
            }

            public function execute(ParametersInterface $parameters, LoggerInterface $logger): bool
            {
                $logger->info('Before the failure');
                ($this->callback)($this->entityManager, $logger);

                return true;
            }
        };

        $loaded = self::getContainer()->get(ProcessManager::class)->load('test_temporary_table');

        $process = new Process(
            $loaded->getCode(),
            $loaded->getName(),
            $loaded->getOptions(),
            $loaded->getInputs(),
            $loaded->getParameters(),
            [new Step('fail', $step, new Parameters(), false)]
        );
        $process->setTask($loaded->getTask());

        return $process;
    }
}
