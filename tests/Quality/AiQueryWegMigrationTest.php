<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20261016_B03AiQueryWeg;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once \dirname(__DIR__, 2) . '/migrations/Version20261016_B03AiQueryWeg.php';

final class AiQueryWegMigrationTest extends TestCase
{
    public function testMigrationAddsTenantLinkTableWithoutBackfillingLegacyResponses(): void
    {
        $sql = Version20261016_B03AiQueryWeg::plannedSql(new Schema());

        self::assertSame([
            'CREATE TABLE ai_query_response_weg (ai_query_response_id INT NOT NULL, weg_id INT NOT NULL, INDEX IDX_AI_QUERY_RESPONSE_WEG_WEG (weg_id), PRIMARY KEY(ai_query_response_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE ai_query_response_weg ADD CONSTRAINT FK_AI_QUERY_RESPONSE_WEG_RESPONSE FOREIGN KEY (ai_query_response_id) REFERENCES ai_query_response (id) ON DELETE CASCADE',
            'ALTER TABLE ai_query_response_weg ADD CONSTRAINT FK_AI_QUERY_RESPONSE_WEG_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE CASCADE',
        ], $sql);
        self::assertStringNotContainsString('UPDATE ai_query_response', implode(';', $sql));
    }

    public function testRollbackRefusesToDiscardTenantOwnership(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new Version20261016_B03AiQueryWeg($connection, new NullLogger()))->down(new Schema());
    }
}
