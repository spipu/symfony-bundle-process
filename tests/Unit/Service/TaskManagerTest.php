<?php

declare(strict_types=1);

namespace Spipu\ProcessBundle\Tests\Unit\Service;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Spipu\CoreBundle\Service\ConnectionQuoterFactory;
use Spipu\CoreBundle\Service\EntityDirectUpdater;
use Spipu\CoreBundle\Tests\SymfonyMock;
use Spipu\ProcessBundle\Entity\Task;
use Spipu\ProcessBundle\Exception\ProcessException;
use Spipu\ProcessBundle\Service\Status;
use Spipu\ProcessBundle\Service\TaskManager;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(TaskManager::class)]
class TaskManagerTest extends TestCase
{
    /**
     * @param TestCase $testCase
     * @return TaskManager
     */
    static public function getService(
        TestCase $testCase,
        ?EntityManagerInterface $entityManager = null
    ): TaskManager {
        $entityManager = $entityManager ?? SymfonyMock::getEntityManager($testCase);

        return new TaskManager(
            StatusTest::getService($testCase),
            $entityManager,
            ModuleConfigurationTest::getService($testCase),
            new EntityDirectUpdater($entityManager, new ConnectionQuoterFactory())
        );
    }

    public function testRunning(): void
    {
        $service = self::getService($this);

        $task = new Task();
        $task->setPidValue(null);
        $this->assertFalse($service->isPidRunning($task));

        $task = new Task();
        $task->setPidValue(0);
        $this->assertFalse($service->isPidRunning($task));

        $task = new Task();
        $task->setPidValue(12356789);
        $this->assertFalse($service->isPidRunning($task));

        $task = new Task();
        $task->setPidValue(getmypid());
        $this->assertTrue($service->isPidRunning($task));

        $task = new Task();
        $task->setPidValue(getmypid());
        $task->setPidHost(self::getService($this)->getCurrentHost());
        $this->assertTrue($service->isPidRunning($task));

        $task = new Task();
        $task->setPidValue(getmypid());
        $task->setPidHost('other-host-' . self::getService($this)->getCurrentHost());
        $this->assertFalse($service->isPidRunning($task));
    }

    public function testCurrentHost(): void
    {
        $service = self::getService($this);

        $host = $service->getCurrentHost();
        $this->assertNotNull($host);
        $this->assertLessThanOrEqual(TaskManager::HOST_MAX_LENGTH, strlen($host));
        $this->assertMatchesRegularExpression('/^[\x21-\x7E]+$/', $host);
    }

    public function testPidOnCurrentHost(): void
    {
        $service = self::getService($this);

        $task = new Task();
        $this->assertTrue($service->isPidOnCurrentHost($task));

        $task->setPidHost(self::getService($this)->getCurrentHost());
        $this->assertTrue($service->isPidOnCurrentHost($task));

        $task->setPidHost('other-host-' . self::getService($this)->getCurrentHost());
        $this->assertFalse($service->isPidOnCurrentHost($task));
    }

    public function testKillingKoOtherHost(): void
    {
        $command = 'sleep 5 > /dev/null 2>&1 & echo $!';
        exec($command, $output);
        $pid = (int) $output[0];

        $task = new Task();
        $task->setStatus(Status::RUNNING);
        $task->setPidValue($pid);
        $task->setPidHost('other-host-' . self::getService($this)->getCurrentHost());
        $task->setTryNumber(0);

        $service = self::getService($this);
        try {
            $service->kill($task, 'Foo Bar');
            $this->fail('An exception must be thrown');
        } catch (ProcessException $e) {
            $this->assertSame('spipu.process.error.kill_host', $e->getMessage());
        } finally {
            $isAlive = (posix_getsid($pid) !== false);
            posix_kill($pid, 9);
        }

        $this->assertTrue($isAlive);
        $this->assertSame(Status::RUNNING, $task->getStatus());
        $this->assertSame(0, $task->getTryNumber());
    }

    public function testPidLost(): void
    {
        $service = self::getService($this);
        $otherHost = 'other-host-' . $service->getCurrentHost();

        // No PID or current host: never lost
        $task = new Task();
        $task->setPidHost($otherHost)->setPidLastSeen(new DateTime('-2 hours'));
        $this->assertFalse($service->isPidLost($task));

        $task = new Task();
        $task
            ->setPidValue(12356789)
            ->setPidHost($service->getCurrentHost())
            ->setPidLastSeen(new DateTime('-2 hours'));
        $this->assertFalse($service->isPidLost($task));

        $task = new Task();
        $task->setPidValue(12356789)->setPidHost(null)->setPidLastSeen(new DateTime('-2 hours'));
        $this->assertFalse($service->isPidLost($task));

        // Other host: lost only if not seen for more than the configured delay
        $task = new Task();
        $task->setPidValue(12356789)->setPidHost($otherHost)->setPidLastSeen(null);
        $this->assertFalse($service->isPidLost($task));

        $task = new Task();
        $task->setPidValue(12356789)->setPidHost($otherHost)->setPidLastSeen(new DateTime('-20 minutes'));
        $this->assertFalse($service->isPidLost($task));

        $task = new Task();
        $task->setPidValue(12356789)->setPidHost($otherHost)->setPidLastSeen(new DateTime('-2 hours'));
        $this->assertTrue($service->isPidLost($task));
    }

    public function testKillingOkOtherHostLost(): void
    {
        $task = new Task();
        $task->setStatus(Status::RUNNING);
        $task->setPidValue(12356789);
        $task->setPidHost('other-host-' . self::getService($this)->getCurrentHost());
        $task->setPidLastSeen(new DateTime('-2 hours'));
        $task->setTryNumber(0);

        $service = self::getService($this);
        $service->kill($task, 'Foo Bar');

        $this->assertSame(Status::FAILED, $task->getStatus());
        $this->assertSame(1, $task->getTryNumber());
        $this->assertSame('Foo Bar', $task->getTryLastMessage());
    }

    public function testKillingKo(): void
    {
        $task = new Task();
        $task->setStatus(Status::CREATED);
        $task->setPidValue(null);

        $this->expectException(ProcessException::class);
        $this->expectExceptionMessage('spipu.process.error.kill');

        $service = self::getService($this);
        $service->kill($task, 'Foo Bar');
    }

    public function testKillingOkNoPid(): void
    {
        $task = new Task();
        $task->setStatus(Status::RUNNING);
        $task->setPidValue(null);
        $task->setTryNumber(0);

        $service = self::getService($this);
        $service->kill($task, 'Foo Bar');

        $this->assertSame(Status::FAILED, $task->getStatus());
        $this->assertSame('Foo Bar', $task->getTryLastMessage());
        $this->assertNotNull($task->getTryLastAt());
        $this->assertSame(1, $task->getTryNumber());
        $this->assertFalse($task->getCanBeRerunAutomatically());
    }

    public function testKillingOkPid(): void
    {
        $command = 'sleep 2 > /dev/null 2>&1 & echo $!';
        exec($command, $output);

        $task = new Task();
        $task->setStatus(Status::RUNNING);
        $task->setPidValue((int) $output[0]);
        $task->setPidHost(self::getService($this)->getCurrentHost());
        $task->setTryNumber(0);

        $service = self::getService($this);
        $service->kill($task, 'Foo Bar');

        $this->assertSame(Status::FAILED, $task->getStatus());
        $this->assertSame('Foo Bar', $task->getTryLastMessage());
        $this->assertNotNull($task->getTryLastAt());
        $this->assertSame(1, $task->getTryNumber());
        $this->assertFalse($task->getCanBeRerunAutomatically());
    }

    public function testKillingKoPid(): void
    {
        $this->assertNotSame('root', strtolower(get_current_user()));

        $task = new Task();
        $task->setStatus(Status::RUNNING);
        $task->setPidValue(1);
        $task->setTryNumber(0);

        $this->expectException(ProcessException::class);
        $this->expectExceptionMessage('Error during kill - Error #1 - Operation not permitted');

        $service = self::getService($this);
        $service->kill($task, 'Foo Bar');
    }
}
