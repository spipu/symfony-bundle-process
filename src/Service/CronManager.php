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

namespace Spipu\ProcessBundle\Service;

use DateInterval;
use DateTime;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Spipu\ProcessBundle\Entity\Task;
use Spipu\ProcessBundle\Event\WaitingTasksEvent;
use Spipu\ProcessBundle\Repository\LogRepository;
use Spipu\ProcessBundle\Repository\TaskRepository;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * @SuppressWarnings(PMD.CouplingBetweenObjects)
 */
class CronManager
{
    private TaskRepository $processTaskRepository;
    private LogRepository $processLogRepository;
    private ProcessManager $processManager;
    private Status $processStatus;
    private ModuleConfiguration $processConfiguration;
    private EntityManagerInterface $entityManager;
    private Logger $logger;
    private TaskManager $taskManager;
    private EventDispatcherInterface $eventDispatcher;

    public function __construct(
        TaskRepository $processTaskRepository,
        LogRepository $processLogRepository,
        ProcessManager $processManager,
        Status $processStatus,
        ModuleConfiguration $processConfiguration,
        EntityManagerInterface $entityManager,
        Logger $logger,
        TaskManager $taskManager,
        EventDispatcherInterface $eventDispatcher
    ) {
        $this->processTaskRepository = $processTaskRepository;
        $this->processLogRepository = $processLogRepository;
        $this->processManager = $processManager;
        $this->processStatus = $processStatus;
        $this->processConfiguration = $processConfiguration;
        $this->entityManager = $entityManager;
        $this->logger = $logger;
        $this->taskManager = $taskManager;
        $this->eventDispatcher = $eventDispatcher;
    }

    public function rerunWaitingTasks(OutputInterface $output): bool
    {
        $output->writeln('Search tasks to execute automatically');

        if (!$this->processConfiguration->hasTaskAutomaticRerun()) {
            $output->writeln('  => disabled in app configuration');
            return false;
        }

        $startTime = time();

        $waitingDate = $this->getLimitWaitingTaskDate();

        $scheduledTaskIds = $this->processTaskRepository->getScheduledIdsToRun();
        $waitingTaskIds = $this->processTaskRepository->getWaitingIdsToRun($waitingDate);

        $rerunTaskIds = $this->processTaskRepository->getIdsToRerunAutomatically(
            $this->processConfiguration->getFailedMaxRetry()
        );

        $taskIds = array_unique(array_merge($scheduledTaskIds, $waitingTaskIds, $rerunTaskIds));
        if (count($taskIds) == 0) {
            $output->writeln('  => No task found');
            return false;
        }

        $output->writeln(sprintf('  => %d task(s) found', count($taskIds)));

        sort($taskIds);
        $limitPerRun = $this->processConfiguration->getTaskLimitPerRerun();
        if (count($taskIds) > $limitPerRun) {
            $output->writeln(sprintf('  => Limit to %d tasks', $limitPerRun));
            $taskIds = array_splice($taskIds, 0, $limitPerRun);
        }

        $securityTime = 5;
        $maxDelta = $this->processConfiguration->getTaskLimitRerunEvery() * 60 - $securityTime;

        // We are using ids because a task can take some time to execute, we must reload it just before the execution.
        foreach ($taskIds as $taskKey => $taskId) {
            if ((time() - $startTime) > $maxDelta) {
                $output->writeln(sprintf('  => Stop execution, less than %d seconds available', $securityTime));
                break;
            }
            if (!$this->entityManager->isOpen()) {
                $output->writeln('  => Stop execution, the entity manager has been closed by the previous error');
                break;
            }
            $this->rerunWaitingTask($output, $taskKey + 1, $taskId);
        }

        return true;
    }

    private function getLimitWaitingTaskDate(): DateTime
    {
        $date = new DateTime();
        $date->sub(new DateInterval('PT15M'));

        return $date;
    }

    private function rerunWaitingTask(OutputInterface $output, int $taskKey, int $taskId): bool
    {
        $output->writeln(sprintf(' %d. Run task at %s - #%d', $taskKey, date('Y-m-d H:i:s'), $taskId));

        $task = $this->processTaskRepository->find($taskId);
        $this->entityManager->refresh($task);

        $isScheduledTask = $this->isScheduledTask($task);

        if (!$isScheduledTask) {
            if (!$task->getCanBeRerunAutomatically()) {
                return false;
            }

            if ($task->getTryNumber() >= $this->processConfiguration->getFailedMaxRetry()) {
                return false;
            }

            if (!$this->processStatus->canRerun($task->getStatus())) {
                return false;
            }
        }

        if ($isScheduledTask) {
            if ($task->getScheduledAt() && $task->getScheduledAt() > (new DateTime())) {
                return false;
            }
        }

        try {
            $process = $this->processManager->loadFromTask($task);
            $this->processManager->execute($process);
        } catch (Throwable $e) {
            // We do not need to log anything, all is already done in the process manager.
            $output->writeln('  <error>Error</error> - Task #' . $task->getId() . ' - ' . $e->getMessage());
            return false;
        }

        return true;
    }

    public function cleanFinishedLogs(OutputInterface $output): bool
    {
        $output->writeln('Search finished logs to clean');

        if (!$this->processConfiguration->hasCleanupFinishedLogs()) {
            $output->writeln('  => disabled in app configuration');
            return false;
        }

        $limitDate = $this->prepareLimitDate($this->processConfiguration->getCleanupFinishedLogsAfter());
        $nbCleaned = $this->processLogRepository->deleteFinishedLogs($limitDate);

        $output->writeln('  => Deleted Logs: ' . $nbCleaned);

        return true;
    }

    public function cleanFinishedTasks(OutputInterface $output): bool
    {
        $output->writeln('Search finished tasks to clean');

        if (!$this->processConfiguration->hasCleanupFinishedTasks()) {
            $output->writeln('  => disabled in app configuration');
            return false;
        }

        $limitDate = $this->prepareLimitDate($this->processConfiguration->getCleanupFinishedTasksAfter());
        $nbCleaned = $this->processTaskRepository->deleteFinishedTasks($limitDate);

        $output->writeln('  => Deleted Tasks: ' . $nbCleaned);

        return true;
    }

    private function prepareLimitDate(int $nbDays): DateTimeInterface
    {
        $date = new DateTime();

        $interval = 'PT1H';
        if ($nbDays > 0) {
            $interval = 'P' . $nbDays . 'DT1H';
        }

        $date->sub(new DateInterval($interval));

        return $date;
    }

    /**
     * Check the PID of the running tasks of the current host
     */
    public function checkRunningTasksPid(OutputInterface $output): bool
    {
        $output->writeln('Search running tasks');

        $taskIds = $this->processTaskRepository->getRunningIdsToCheck(5, $this->taskManager->getCurrentHost());
        if (count($taskIds) == 0) {
            $output->writeln('  => No task found');
            return false;
        }

        $output->writeln(sprintf('  => %d task(s) found', count($taskIds)));

        // We are using ids because we must reload it just before the check, to be sure of its status.
        foreach ($taskIds as $taskId) {
            $this->checkRunningTaskPid($output, $taskId);
        }

        return true;
    }

    private function checkRunningTaskPid(OutputInterface $output, int $taskId): void
    {
        $task = $this->processTaskRepository->find($taskId);

        $output->writeln('   - Task #' . $task->getId());

        if ($task->getStatus() !== $this->processStatus->getRunningStatus()) {
            $output->writeln('     => <comment>Wrong Status</comment>');
            return;
        }

        if ($task->getPidValue() === null || $task->getPidValue() < 1) {
            $output->writeln('     => <comment>No PID</comment>');
            return;
        }

        if (!$this->taskManager->isPidOnCurrentHost($task)) {
            $output->writeln('     => <comment>Other Host</comment>');
            return;
        }

        if (!$this->taskManager->isPidRunning($task)) {
            $this->failRunningTask($output, $task, 'Process not found');
            return;
        }

        $output->writeln('     => <info>Process found</info>');
        $task->setPidLastSeen(new DateTime());
        $this->entityManager->flush();
    }

    /**
     * Fail the running tasks of the other hosts whose PID has not been seen for too long:
     * a host that no longer exists (ex: AWS spot instance, new container) can not check its own tasks anymore
     */
    public function checkLostTasksPid(OutputInterface $output): bool
    {
        $output->writeln('Search running tasks not seen on other hosts');

        $nbMinutes = $this->processConfiguration->getTaskPidNotSeenFailAfter();

        $taskIds = $this->processTaskRepository->getRunningIdsNotSeenOnOtherHosts(
            $nbMinutes,
            $this->taskManager->getCurrentHost()
        );
        if (count($taskIds) == 0) {
            $output->writeln('  => No task found');
            return false;
        }

        $output->writeln(sprintf('  => %d task(s) found', count($taskIds)));

        // We are using ids because we must reload it just before the check, to be sure of its status.
        foreach ($taskIds as $taskId) {
            $this->checkOtherHostRunningTask($output, $taskId, $nbMinutes);
        }

        return true;
    }

    private function checkOtherHostRunningTask(OutputInterface $output, int $taskId, int $nbMinutes): void
    {
        $task = $this->processTaskRepository->find($taskId);

        $output->writeln('   - Task #' . $task->getId());

        if ($task->getStatus() !== $this->processStatus->getRunningStatus()) {
            $output->writeln('     => <comment>Wrong Status</comment>');
            return;
        }

        if (!$this->taskManager->isPidLost($task)) {
            $output->writeln('     => <comment>Not lost</comment>');
            return;
        }

        $this->failRunningTask(
            $output,
            $task,
            sprintf('Process not seen for more than %d minute(s) on host [%s]', $nbMinutes, $task->getPidHost())
        );
    }

    private function failRunningTask(OutputInterface $output, Task $task, string $errorMessage): void
    {
        $output->writeln("     => <error>{$errorMessage}</error>");

        $log = $task->getLogs()->last();
        if ($log) {
            $logger = clone $this->logger;
            $logger->initFromExistingLog($log);
            $logger->critical($errorMessage);
            $logger->finish(Status::FAILED);
        }
        $task->incrementTry($errorMessage, false);
        $task->setStatus(Status::FAILED);
        $this->entityManager->flush();
    }

    public function checkWaitingTasks(OutputInterface $output): bool
    {
        $output->writeln('Search waiting tasks');

        $waitingDelay = $this->processConfiguration->getTaskWaitingAlertAfter();

        $limitDate = new DateTime();
        $limitDate->sub(new DateInterval('PT' . $waitingDelay . 'M'));

        $nbUnscheduledTasks = $this->processTaskRepository->countWaitingUnscheduledTasks($limitDate);
        $nbScheduledTasks = $this->processTaskRepository->countWaitingScheduledTasks($limitDate);

        if ($nbUnscheduledTasks + $nbScheduledTasks === 0) {
            $output->writeln('  => No task found');
            return false;
        }

        $output->writeln(sprintf(
            '  => <comment>%d task(s) waiting for more than %d minute(s): %d unscheduled, %d scheduled</comment>',
            $nbUnscheduledTasks + $nbScheduledTasks,
            $waitingDelay,
            $nbUnscheduledTasks,
            $nbScheduledTasks
        ));

        $event = new WaitingTasksEvent(
            $nbUnscheduledTasks,
            $nbScheduledTasks,
            $waitingDelay,
            $this->processConfiguration->hasTaskCanExecute()
        );
        $this->eventDispatcher->dispatch($event, $event->getEventCode());

        return true;
    }

    private function isScheduledTask(Task $task): bool
    {
        $waitingDate = $this->getLimitWaitingTaskDate();

        return (
            ($task->getStatus() === $this->processStatus->getCreatedStatus())
            && ($task->getScheduledAt() || ($task->getCreatedAt() < $waitingDate))
        );
    }
}
