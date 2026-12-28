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

namespace Spipu\ProcessBundle\Step\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Exception;
use Spipu\ProcessBundle\Entity\Process\ParametersInterface;
use Spipu\ProcessBundle\Service\LoggerInterface;

class AddIndexToTable extends AbstractDatabase
{
    public function execute(ParametersInterface $parameters, LoggerInterface $logger): bool
    {
        $connection = $this->getConnection($parameters, $logger);
        $quoter = $this->getQuoter($connection);

        $tablename = $parameters->get('tablename');
        $logger->debug(sprintf('Table: [%s]', $tablename));

        $fields = $parameters->get('fields');
        $logger->debug(sprintf('Fields: [%s]', implode(', ', $fields)));

        // Build the Index name.
        $indexName = md5($tablename . '_' . implode('_', $fields));

        // Look at if the index already exists.
        if ($this->hasIndex($connection, $tablename, $indexName)) {
            $logger->warning(' => The index already exists');
            return false;
        }

        // Protect fields.
        foreach ($fields as &$field) {
            $field = $quoter->quoteIdentifier($field);
        }

        // Create Index.
        $query = sprintf(
            'CREATE INDEX %1$s ON %2$s (%3$s)',
            $quoter->quoteIdentifier($indexName),
            $quoter->quoteIdentifier($tablename),
            implode(', ', $fields)
        );
        try {
            $connection->executeQuery($query);
        } catch (Exception $e) {
            $logger->error(' => Error with the following query');
            $logger->error($query);
            throw $e;
        }
        $logger->debug(' => The index has been created');

        return true;
    }

    private function hasIndex(Connection $connection, string $tablename, string $indexName): bool
    {
        $platform = $connection->getDatabasePlatform();
        $isQualified = str_contains($tablename, '.');

        if ($isQualified && ($platform instanceof AbstractMySQLPlatform)) {
            return $this->hasMySqlIndex($connection, $tablename, $indexName);
        }

        $schemaName = null;
        if ($isQualified && $platform->supportsSchemas()) {
            [$schemaName, $tablename] = explode('.', $tablename, 2);
        }

        $indexes = $connection->createSchemaManager()->introspectTableIndexesByQuotedName($tablename, $schemaName);
        foreach ($indexes as $index) {
            if ($index->getObjectName()->getIdentifier()->getValue() === $indexName) {
                return true;
            }
        }

        return false;
    }

    /**
     * On MySQL, the DBAL schema manager only reads the current database.
     */
    private function hasMySqlIndex(Connection $connection, string $tablename, string $indexName): bool
    {
        [$databaseName, $tablename] = explode('.', $tablename, 2);

        $query = '
            SELECT COUNT(*)
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = ?
            AND TABLE_NAME = ?
            AND INDEX_NAME = ?
        ';

        return (int) $connection->fetchOne($query, [$databaseName, $tablename, $indexName]) > 0;
    }
}
