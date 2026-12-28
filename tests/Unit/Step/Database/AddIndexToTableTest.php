<?php

declare(strict_types=1);

namespace Spipu\ProcessBundle\Tests\Unit\Step\Database;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Spipu\CoreBundle\Service\ConnectionQuoterFactory;
use Spipu\ProcessBundle\Entity\Process\Parameters;
use Spipu\ProcessBundle\Service\ConnectionManagerInterface;
use Spipu\ProcessBundle\Service\LoggerInterface;
use Spipu\ProcessBundle\Step\Database\AddIndexToTable;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(AddIndexToTable::class)]
class AddIndexToTableTest extends TestCase
{
    public function testExecuteCreatesTheIndexOnlyOnce(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE "Order" ("id" INTEGER PRIMARY KEY, "group" VARCHAR(255))');

        $connectionManager = $this->createMock(ConnectionManagerInterface::class);
        $connectionManager->method('getConnection')->willReturn($connection);

        $step = new AddIndexToTable($connectionManager, new ConnectionQuoterFactory());
        $logger = $this->createMock(LoggerInterface::class);

        $byGroup = new Parameters(['tablename' => 'Order', 'fields' => ['group']]);
        $this->assertTrue($step->execute($byGroup, $logger));
        $this->assertFalse($step->execute($byGroup, $logger));

        $byBoth = new Parameters(['tablename' => 'Order', 'fields' => ['group', 'id']]);
        $this->assertTrue($step->execute($byBoth, $logger));

        $this->assertEqualsCanonicalizing(
            [md5('Order_group'), md5('Order_group_id')],
            $connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'index'")
        );
    }
}
