<?php

declare(strict_types=1);

namespace Spipu\ProcessBundle\Tests\Unit\Step\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MySQLPlatform;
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

    public function testExecuteLooksForTheIndexInTheGivenMySqlDatabase(): void
    {
        $indexName = md5('other.client_code');
        $nbIndexes = 0;

        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('quoteSingleIdentifier')->willReturnCallback(
            fn(string $identifier): string => '`' . $identifier . '`'
        );
        $connection->expects($this->never())->method('createSchemaManager');
        $connection
            ->expects($this->exactly(2))
            ->method('fetchOne')
            ->with($this->stringContains('information_schema.STATISTICS'), ['other', 'client', $indexName])
            ->willReturnCallback(
                function () use (&$nbIndexes): int {
                    return $nbIndexes;
                }
            );
        $connection
            ->expects($this->once())
            ->method('executeQuery')
            ->with('CREATE INDEX `' . $indexName . '` ON `other`.`client` (`code`)');

        $connectionManager = $this->createMock(ConnectionManagerInterface::class);
        $connectionManager->method('getConnection')->willReturn($connection);

        $step = new AddIndexToTable($connectionManager, new ConnectionQuoterFactory());
        $logger = $this->createMock(LoggerInterface::class);
        $parameters = new Parameters(['tablename' => 'other.client', 'fields' => ['code']]);

        $this->assertTrue($step->execute($parameters, $logger));
        $nbIndexes = 1;
        $this->assertFalse($step->execute($parameters, $logger));
    }
}
