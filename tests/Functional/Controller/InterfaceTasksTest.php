<?php

declare(strict_types=1);

namespace Spipu\ProcessBundle\Tests\Functional\Controller;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use Spipu\ProcessBundle\Controller\TaskController;
use Spipu\ProcessBundle\Entity\Task;
use Spipu\ProcessBundle\Service\Status;
use Spipu\ProcessBundle\Tests\Functional\AbstractFunctionalTestCase;
use Spipu\UiBundle\Tests\UiWebTestCaseTrait;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(TaskController::class)]
class InterfaceTasksTest extends AbstractFunctionalTestCase
{
    use UiWebTestCaseTrait;

    public function testAdmin(): void
    {
        $client = static::createClient();

        $this->adminLogin($client, 'Process Tasks');

        // Tasks List
        $crawler = $client->clickLink('Process Tasks');
        $this->assertEquals(200, $client->getResponse()->getStatusCode());
        $gridProperties = $this->getGridProperties($crawler, 'process_task');
        $this->assertSame(0, $gridProperties['count']['nb']);

        $expectedColumns = [
            'id',
            'code',
            'status',
            'progress',
            'try_last_at',
            'try_number',
            'can_be_run_automatically',
            'scheduled_at',
            'executed_at',
            'updated_at',
        ];
        $this->assertSame($expectedColumns, array_keys($gridProperties['columns']));
    }

    public function testTaskOfRemovedProcess(): void
    {
        $client = static::createClient();
        $this->adminLogin($client, 'Process Tasks');

        $task = (new Task())->setCode('removed_process')->setStatus(Status::FAILED)->setInputs('[]');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($task);
        $entityManager->flush();
        $taskId = $task->getId();

        $message = 'The process of this task does not exist anymore';

        $crawler = $client->request('GET', '/process/task/show/' . $taskId);
        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString($message, $crawler->filter('div.alert-warning')->text());
        $this->assertCount(0, $crawler->filter('a[href="/process/task/rerun/' . $taskId . '"]'));

        $client->request('GET', '/process/task/rerun/' . $taskId);
        $this->assertTrue($client->getResponse()->isRedirect('/process/task/show/' . $taskId));
        $crawler = $client->followRedirect();
        $this->assertStringContainsString($message, $crawler->filter('div.alert-danger')->text());

        $client->submit($crawler->filter('form[action="/process/task/delete/' . $taskId . '"]')->form());
        $this->assertTrue($client->getResponse()->isRedirect('/process/task/'));
        $client->request('GET', '/process/task/show/' . $taskId);
        $this->assertSame(404, $client->getResponse()->getStatusCode());
    }
}
