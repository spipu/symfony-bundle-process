<?php

declare(strict_types=1);

namespace Spipu\ProcessBundle\Tests\Unit\Service;

use DateTime;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Spipu\CoreBundle\Tests\SymfonyMock;
use Spipu\ProcessBundle\Entity\Process\Process;
use Spipu\ProcessBundle\Entity\Task;
use Spipu\ProcessBundle\Repository\LogRepository;
use Spipu\ProcessBundle\Repository\TaskRepository;
use Spipu\ProcessBundle\Service\CronManager;
use Spipu\ProcessBundle\Service\ModuleConfiguration;
use Spipu\ProcessBundle\Service\ProcessManager;
use Spipu\ProcessBundle\Service\Status;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use TypeError;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(CronManager::class)]
class CronManagerTest extends TestCase
{
    public function testRerunWaitingTasksContinuesAfterPhpError(): void
    {
        $output = $this->rerunTwoTasksWithErrorOnFirst(false, 2);

        $this->assertStringContainsString('The PHP Error !', $output);
        $this->assertStringNotContainsString('Stop execution', $output);
    }

    public function testRerunWaitingTasksStopsIfEntityManagerIsClosed(): void
    {
        $output = $this->rerunTwoTasksWithErrorOnFirst(true, 1);

        $this->assertStringContainsString('The PHP Error !', $output);
        $this->assertStringContainsString('Stop execution, the entity manager has been closed', $output);
    }

    private function rerunTwoTasksWithErrorOnFirst(bool $closeEntityManager, int $expectedExecutions): string
    {
        $isOpen = true;
        $entityManager = SymfonyMock::getEntityManager($this);
        $entityManager
            ->method('isOpen')
            ->willReturnCallback(
                function () use (&$isOpen): bool {
                    return $isOpen;
                }
            );

        $taskRepository = $this->createMock(TaskRepository::class);
        $taskRepository->method('getScheduledIdsToRun')->willReturn([1, 2]);
        $taskRepository->method('getWaitingIdsToRun')->willReturn([]);
        $taskRepository->method('getIdsToRerunAutomatically')->willReturn([]);
        $taskRepository->method('find')->willReturnCallback(
            fn (): Task => (new Task())
                ->setCode('test')
                ->setStatus(Status::CREATED)
                ->setScheduledAt(new DateTime('-1 hour'))
        );

        $configuration = $this->createMock(ModuleConfiguration::class);
        $configuration->method('hasTaskAutomaticRerun')->willReturn(true);
        $configuration->method('getFailedMaxRetry')->willReturn(5);
        $configuration->method('getTaskLimitPerRerun')->willReturn(10);
        $configuration->method('getTaskLimitRerunEvery')->willReturn(5);

        $nbExecutions = 0;
        $processManager = $this->createMock(ProcessManager::class);
        $processManager->method('loadFromTask')->willReturn($this->createMock(Process::class));
        $processManager
            ->method('execute')
            ->willReturnCallback(
                function () use (&$nbExecutions, &$isOpen, $closeEntityManager): bool {
                    $nbExecutions++;
                    if ($nbExecutions === 1) {
                        $isOpen = !$closeEntityManager;
                        throw new TypeError('The PHP Error !');
                    }
                    return true;
                }
            );

        $cronManager = new CronManager(
            $taskRepository,
            $this->createMock(LogRepository::class),
            $processManager,
            StatusTest::getService($this),
            $configuration,
            $entityManager,
            LoggerTest::getService($this),
            TaskManagerTest::getService($this),
            $this->createMock(EventDispatcherInterface::class)
        );

        $output = new BufferedOutput();
        $this->assertTrue($cronManager->rerunWaitingTasks($output));
        $this->assertSame($expectedExecutions, $nbExecutions);

        return $output->fetch();
    }
}
