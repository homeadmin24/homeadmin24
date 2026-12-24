<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

final class Version20261016_B03AiQueryWeg extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add optional WEG ownership to AI query responses; legacy responses remain unassigned';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        foreach (self::plannedSql($schema) as $statement) {
            $this->addSql($statement);
        }
    }

    /** @return list<string> */
    public static function plannedSql(Schema $schema): array
    {
        return [
            'CREATE TABLE ai_query_response_weg (ai_query_response_id INT NOT NULL, weg_id INT NOT NULL, INDEX IDX_AI_QUERY_RESPONSE_WEG_WEG (weg_id), PRIMARY KEY(ai_query_response_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE ai_query_response_weg ADD CONSTRAINT FK_AI_QUERY_RESPONSE_WEG_RESPONSE FOREIGN KEY (ai_query_response_id) REFERENCES ai_query_response (id) ON DELETE CASCADE',
            'ALTER TABLE ai_query_response_weg ADD CONSTRAINT FK_AI_QUERY_RESPONSE_WEG_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE CASCADE',
        ];
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('AI response WEG ownership must not be silently removed');
    }
}
