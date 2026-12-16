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

use DateTime;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Spipu\CoreBundle\Exception\AsynchronousCommandException;
use Spipu\CoreBundle\Service\AsynchronousCommand;
use Spipu\CoreBundle\Service\EntityDirectUpdater;
use Spipu\ProcessBundle\Entity\Task;
use Spipu\ProcessBundle\Entity\Process;
use Spipu\ProcessBundle\Exception\InputException;
use Spipu\ProcessBundle\Exception\StepException;
use Spipu\ProcessBundle\Exception\ProcessException;
use Spipu\ProcessBundle\Exception\StopExecutionException;
use Throwable;

/**
 * Class Manager
 * @SuppressWarnings(PMD.ExcessiveParameterList)
 * @SuppressWarnings(PMD.CouplingBetweenObjects)
 * @SuppressWarnings(PMD.ExcessiveClassComplexity)
 */
class ProcessManager
{
    private ConfigReader $configReader;
    private LoggerProcessInterface $logger;
    private EntityManagerInterface $entityManager;
    private AsynchronousCommand $asynchronousCommand;
    private ReportManager $reportManager;
    private ModuleConfiguration $moduleConfiguration;
    private FileManagerInterface $fileManager;
    private ProcessBuilder $processBuilder;
    private TaskManager $taskManager;
    private EntityDirectUpdater $entityDirectUpdater;
    private ?LoggerOutputInterface $loggerOutput = null;

    public function __construct(
        ConfigReader $configReader,
        LoggerProcessInterface $logger,
        EntityManagerInterface $entityManager,
        AsynchronousCommand $asynchronousCommand,
        ReportManager $reportManager,
        ModuleConfiguration $moduleConfiguration,
        FileManagerInterface $fileManager,
        ProcessBuilder $processBuilder,
        TaskManager $taskManager,
        EntityDirectUpdater $entityDirectUpdater
    ) {
        $this->configReader = $configReader;
        $this->logger = $logger;
        $this->entityManager = $entityManager;
        $this->asynchronousCommand = $asynchronousCommand;
        $this->reportManager = $reportManager;
        $this->moduleConfiguration = $moduleConfiguration;
        $this->fileManager = $fileManager;
        $this->processBuilder = $processBuilder;
        $this->taskManager = $taskManager;
        $this->entityDirectUpdater = $entityDirectUpdater;
    }

    public function getConfigReader(): ConfigReader
    {
        return $this->configReader;
    }

    public function setLoggerOutput(?LoggerOutputInterface $loggerOutput): void
    {
        $this->loggerOutput = $loggerOutput;
    }

    public function load(string $code): Process\Process
    {
        return $this->processBuilder->buildProcess($code);
    }

    public function loadFromTask(Task $task): Process\Process
    {
        try {
            $process = $this->processBuilder->buildProcess($task->getCode());
            $process->setTask($task);

            $inputsData = json_decode($task->getInputs(), true);
            if (!is_array($inputsData)) {
                throw new InputException('Invalid Inputs Data from Task #' . $task->getId());
            }
            foreach ($inputsData as $key => $value) {
                $process->getInputs()->set($key, $value);
            }
        } catch (Exception $e) {
            $task->incrementTry($e->getMessage(), false);
            $task->setStatus(Status::FAILED);
            $this->entityManager->persist($task);
            $this->entityManager->flush();
            throw $e;
        }

        return $process;
    }

    public function execute(Process\Process $process, ?callable $initCallback = null): mixed
    {
        if (!$this->entityManager->isOpen()) {
            throw new ProcessException('This process can not be executed, because the entity manager is closed');
        }

        if ($this->entityManager->getConnection()->isTransactionActive()) {
            throw new ProcessException(
                'This process can not be executed, because a database transaction is in progress'
            );
        }

        $blockingTaskId = $this->getBlockingTaskId($process);
        if ($blockingTaskId !== null) {
            throw new ProcessException(
                'This process can not be executed, because it is locked by another one - Task #' . $blockingTaskId
            );
        }

        if ($process->getTask()) {
            $process->getTask()->setExecutedAt(new DateTime());
            $this->updateTaskPid($process->getTask());
        }

        $this->executeUpdateTask($process, Status::RUNNING);

        $logger = $this->initProcessLogger($process);

        if ($initCallback) {
            call_user_func($initCallback, $process);
        }

        try {
            return $this->manageExecute($process, $logger);
        } catch (StepException $e) {
            $this->manageExecuteError(
                $process,
                $logger,
                $e,
                ($e->canBeRerunAutomatically() && $process->getOptions()->canBeRerunAutomatically())
            );

            throw $e;
        } catch (Throwable $e) {
            $this->manageExecuteError(
                $process,
                $logger,
                $e,
                false
            );

            throw $e;
        }
    }

    /**
     * The PID is only saved in CLI context: in web context, it is the PID of a web worker, that can not be checked
     */
    private function updateTaskPid(Task $task): void
    {
        $isCli = $this->isCliContext();

        $task
            ->setPidValue($isCli ? getmypid() : null)
            ->setPidHost($isCli ? $this->taskManager->getCurrentHost() : null)
            ->setPidLastSeen($isCli ? new DateTime() : null);
    }

    protected function isCliContext(): bool
    {
        return PHP_SAPI === 'cli';
    }

    private function countMatterSteps(Process\Process $process): int
    {
        $nbSteps = 0;

        foreach ($process->getSteps() as $step) {
            if (!$step->isIgnoreInProgress()) {
                $nbSteps++;
            }
        }

        return ($nbSteps > 0) ? $nbSteps : 1;
    }

    public function scheduleExecution(Process\Process $process, DateTimeInterface $scheduleDate): int
    {
        if (!$process->getOptions()->canBePutInQueue()) {
            throw new ProcessException(
                'This process can not be scheduled, because it can not be put in queue'
            );
        }

        $this->prepareInputs($process);
        $process->getTask()->setScheduledAt($scheduleDate);
        $this->executeUpdateTask($process, Status::CREATED);

        return $process->getTask()->getId();
    }

    public function executeAsynchronously(Process\Process $process): int
    {
        if (!$process->getOptions()->canBePutInQueue()) {
            throw new ProcessException(
                'This process can not be executed asynchronously, because it can not be put in queue'
            );
        }

        if ($this->moduleConfiguration->hasTaskForceScheduleForAsync()) {
            return $this->scheduleExecution($process, new DateTime());
        }

        if ($this->getBlockingTaskId($process) !== null) {
            return $this->scheduleExecution($process, new DateTime());
        }

        $this->prepareInputs($process);
        $this->executeUpdateTask($process, Status::CREATED);

        try {
            $this->asynchronousCommand->execute('spipu:process:rerun', [$process->getTask()->getId()]);
        } catch (AsynchronousCommandException $exception) {
            $logger = $this->initProcessLogger($process);
            $this->manageExecuteError($process, $logger, $exception, true);
        }

        return $process->getTask()->getId();
    }

    public function getBlockingTaskId(Process\Process $process): ?int
    {
        $processLocks = $process->getOptions()->getProcessLocks();
        if (count($processLocks) === 0) {
            return null;
        }

        $query = $this->buildLockQuery(
            $processLocks,
            $process->getOptions()->canProcessLockOnFailed(),
            ($process->getTask() ? $process->getTask()->getId() : null)
        );

        try {
            $result = $this->entityManager->getConnection()->executeQuery($query)->fetchOne();
            return empty($result) ? null : (int) $result;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * @param array $processLocks
     * @param bool $lockOnFailed
     * @param int|null $taskId
     * @return string
     * @SuppressWarnings(PMD.BooleanArgumentFlag)
     */
    private function buildLockQuery(array $processLocks, bool $lockOnFailed, ?int $taskId): string
    {
        foreach ($processLocks as &$processLock) {
            $processLock = $this->entityManager->getConnection()->quote((string) $processLock);
        }

        $taskLowest  = '';
        $taskNotSame = '';
        if ($taskId !== null) {
            $taskLowest  = ' AND id < ' . $taskId;
            $taskNotSame = ' AND id <> ' . $taskId;
        }

        $where = [];
        $where[] = '(`status` = \'' . Status::CREATED . '\' AND `scheduled_at` IS NULL' . $taskLowest . ')';
        $where[] = '(`status` = \'' . Status::RUNNING . '\')';
        if ($lockOnFailed) {
            $where[] = '(`status` = \'' . Status::FAILED . '\'' . $taskNotSame . ')';
        }

        $query = 'SELECT `id` FROM `spipu_process_task` WHERE `code` IN (' . implode(',', $processLocks) . ')';
        $query .= ' AND (' . implode(' OR ', $where) . ')';
        $query .= ' ORDER BY `id` ASC LIMIT 1';

        return $query;
    }

    private function executePrepareOptions(Process\Process $process, LoggerProcessInterface $logger): void
    {
        foreach ($process->getOptions()->getOptions() as $key => $value) {
            $logger->debug(
                sprintf(
                    'Option [%s]: %s',
                    $key,
                    ($value ? 'Yes' : 'No')
                )
            );
        }
    }

    private function executePrepareInputs(Process\Process $process, LoggerProcessInterface $logger): void
    {
        $this->prepareInputs($process);

        foreach ($process->getInputs()->getInputs() as $input) {
            $name  = $input->getName();
            $type  = $input->getType();
            $value = $input->getValue();

            $logger->debug(
                sprintf(
                    'Input [%s] (%s): %s',
                    $name,
                    $type,
                    (is_array($value) ? json_encode($value) : $value)
                )
            );

            if ($input->getType() === 'file' && $value !== null) {
                $value = $this->fileManager->getInputFilePath($process, $input, $value);
            }

            $process->getParameters()->set('input.' . $name, $value);
        }
    }

    private function prepareInputs(Process\Process $process): void
    {
        if ($process->getTask()) {
            $process->getTask()->setInputs(json_encode($process->getInputs()->getAll()));
        }

        $process->getInputs()->validate();
    }

    private function executeSteps(Process\Process $process, LoggerProcessInterface $logger): mixed
    {
        $kSteps = -1;
        $result = null;
        foreach ($process->getSteps() as $step) {
            if (!$step->isIgnoreInProgress()) {
                $kSteps++;
            }
            $logger->setCurrentStep(max($kSteps, 0), $step->isIgnoreInProgress());
            $logger->info(sprintf('Step [%s]', $step->getCode()));

            $result = $this->executeStep($process, $logger, $step);
        }

        $kSteps++;
        $logger->setCurrentStep($kSteps, false);

        return $result;
    }

    private function executeStep(Process\Process $process, LoggerProcessInterface $logger, Process\Step $step): mixed
    {
        $stepProcessor = $step->getProcessor();

        $message = 'Step [' . $step->getCode() . ']';
        $this->reportManager->addProcessReportWarning($process, $message);
        $this->reportManager->addReportToStep($stepProcessor, $process->getReport());

        $startTime = microtime(true);
        $result = $stepProcessor->execute($step->getParameters(), $logger);
        $deltaTime = microtime(true) - $startTime;

        if (!$this->entityManager->isOpen()) {
            throw new ProcessException(
                sprintf('The entity manager has been closed by an error ignored by the step [%s]', $step->getCode())
            );
        }

        $message = 'Step executed in ' . number_format($deltaTime, 3, '.', '') . ' s';
        $this->reportManager->addProcessReportMessage($process, $message);
        $this->reportManager->addReportToStep($stepProcessor, null);

        $process->getParameters()->set('time.' . $step->getCode(), $deltaTime);
        $process->getParameters()->set('result.' . $step->getCode(), $result);

        return $result;
    }

    /**
     * @param Process\Process $process
     * @param string $status
     * @param string|null $message
     * @param bool $canBeRerunAutomatically
     * @return void
     * @SuppressWarnings(PMD.BooleanArgumentFlag)
     */
    private function executeUpdateTask(
        Process\Process $process,
        string $status,
        ?string $message = null,
        bool $canBeRerunAutomatically = false
    ): void {
        $task = $process->getTask();

        if ($task) {
            if ($status === Status::FAILED) {
                $task->incrementTry($message, $canBeRerunAutomatically);
            }

            $task->setStatus($status);
            $this->taskManager->save($task);
        }
    }

    private function manageExecute(Process\Process $process, LoggerProcessInterface $logger): mixed
    {
        $this->executePrepareOptions($process, $logger);
        $this->executePrepareInputs($process, $logger);
        $this->executeUpdateTask($process, Status::RUNNING);

        $this->reportManager->prepareReport($process, $logger);

        try {
            $result = $this->executeSteps($process, $logger);
        } catch (StopExecutionException $exception) {
            $logger->critical((string) $exception);
            $logger->warning('A "Stop Execution" exception was thrown, the process will be stopped without failure');
            $result = false;
        }

        $message = sprintf('Process Finished [%s]', $process->getCode());

        $logger->info($message);
        $logger->finish(Status::FINISHED);

        $this->executeUpdateTask($process, Status::FINISHED);

        $this->reportManager->addProcessReportWarning($process, $message);
        $this->reportManager->sendReport($process);

        return $result;
    }

    private function manageExecuteError(
        Process\Process $process,
        LoggerProcessInterface $logger,
        Throwable $exception,
        bool $rerun
    ): void {
        $pendingException = $this->entityDirectUpdater->flushOrClose();

        $logger->critical((string) $exception);

        if ($pendingException !== null && $pendingException->getMessage() !== $exception->getMessage()) {
            $logger->critical('The pending changes of the step can not be saved: ' . $pendingException->getMessage());
        }

        $logger->warning(
            sprintf(
                'Can we rerun the process automatically after this error: [%s]',
                ($rerun ? 'Yes' : 'No')
            )
        );
        $logger->setLastException($exception);
        $logger->finish(Status::FAILED);

        $this->executeUpdateTask($process, Status::FAILED, $exception->getMessage(), $rerun);

        $this->reportManager->addProcessReportError($process, 'ERROR DURING TASK EXECUTION');
        $this->reportManager->addProcessReportError($process, $exception->getMessage());
        $this->reportManager->sendReport($process);
    }

    private function initProcessLogger(Process\Process $process): LoggerProcessInterface
    {
        $logger = clone $this->logger;
        $logger->setLastException(null);

        if ($this->loggerOutput) {
            $logger->setLoggerOutput($this->loggerOutput);
        }

        $nbSteps = $this->countMatterSteps($process);
        $logId = $logger->init($process->getCode(), $nbSteps, $process->getTask());
        $process->setLogId($logId);

        return $logger;
    }
}
