<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\SchemaValidator;
use Psr\Log\NullLogger;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// No Symfony kernel, .env, credentials or real DB connection. Any attempted
// query/inspection by a migration must fail before a driver connection opens.
$driver = new class(new Driver()) extends AbstractDriverMiddleware {
    public function connect(#[SensitiveParameter] array $params): DriverConnection
    {
        throw new LogicException('Offline migration inventory cannot connect to a database');
    }
};
$connection = new Connection(['serverVersion' => '9.0.0'], $driver);
if (['--verify-connection-denial'] === array_slice($argv, 1)) {
    try {
        $connection->getNativeConnection();
    } catch (LogicException $exception) {
        echo $exception->getMessage() . "\n";
        exit(0);
    }
    throw new LogicException('Offline connection guard failed');
}
if ([] !== array_slice($argv, 1)) {
    throw new InvalidArgumentException('Only --verify-connection-denial is supported');
}
$root = dirname(__DIR__, 2);
$files = glob($root . '/migrations/Version*.php');
if (false === $files) {
    throw new RuntimeException('Cannot list migration files');
}
sort($files, \SORT_STRING);
$migrations = [];
foreach ($files as $file) {
    // B0.2 compares the fixed pre-correction lineage. Later migrations are
    // tested separately against this historical baseline.
    if (basename($file) > 'Version20260216_SimplifyRolesAndUserMgmt.php') {
        continue;
    }
    require_once $file;
    $class = 'DoctrineMigrations\\' . basename($file, '.php');
    if (!is_subclass_of($class, AbstractMigration::class)) {
        throw new LogicException('Unexpected migration class');
    }
    $migration = new $class($connection, new NullLogger());
    $migration->up(new Schema()); // Queue statements only; never execute them.
    $migrations[] = [
        'id' => $class,
        'file_sha256' => hash_file('sha256', $file),
        'statements' => array_map(static fn ($query): string => $query->getStatement(), $migration->getSql()),
    ];
}

$config = ORMSetup::createAttributeMetadataConfiguration([$root . '/src/Entity'], true);
$config->enableNativeLazyObjects(true); // Matches the application's PHP 8.4 runtime.
$config->setNamingStrategy(new UnderscoreNamingStrategy(\CASE_LOWER));
$entityManager = new EntityManager($connection, $config);
$metadata = $entityManager->getMetadataFactory()->getAllMetadata();
$baselineMetadata = array_values(array_filter(
    $metadata,
    static fn ($mapping): bool => !in_array($mapping->getName(), [
        App\Entity\WegMembershipRecord::class,
        App\Entity\LegacyWegAssignment::class,
        App\Entity\WegWirtschaftsplanConfig::class,
        App\Entity\AiQueryResponseWeg::class,
        App\Entity\KostenkontoVorschlag::class,
        App\Entity\Accounting\AccountingPeriod::class,
        App\Entity\Accounting\AccountingPeriodStatusChange::class,
        App\Entity\Accounting\AccountingEntry::class,
        App\Entity\Accounting\AccountingEntryRevision::class,
        App\Entity\Accounting\AccountingEntryInvoiceLink::class,
        App\Entity\Accounting\LegacySourceMapping::class,
        App\Entity\Accounting\DocumentVersion::class,
        App\Entity\Accounting\EvidenceReference::class,
        App\Entity\Accounting\AccountingEntryEvidence::class,
        App\Entity\Accounting\BankAccount::class,
        App\Entity\Accounting\BankTransaction::class,
        App\Entity\Accounting\AccountingEntryPaymentAllocation::class,
        App\Entity\Accounting\LegacyBackfillBatch::class,
        App\Entity\Accounting\LegacyBackfillBatchItem::class,
        App\Entity\Accounting\AccountingHgaInputSnapshot::class,
    ], true),
));
$schemaTool = new SchemaTool($entityManager);
$ormSchema = $schemaTool->getSchemaFromMetadata($baselineMetadata);
$tables = [];
foreach ($ormSchema->getTables() as $table) {
    $columns = [];
    foreach ($table->getColumns() as $column) {
        $columns[] = $column->getName();
    }
    sort($columns, \SORT_STRING);
    $tables[$table->getName()] = $columns;
}
ksort($tables);

echo json_encode([
    'format_version' => 1,
    'mode' => 'offline_queue_only',
    'database_access' => 'denied_by_driver',
    'connected' => $connection->isConnected(),
    'migrations' => $migrations,
    'orm_tables' => $tables,
    'orm_create_sql' => $schemaTool->getCreateSchemaSql($baselineMetadata),
    'mapping_errors' => (new SchemaValidator($entityManager))->validateMapping(),
], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR) . "\n";
