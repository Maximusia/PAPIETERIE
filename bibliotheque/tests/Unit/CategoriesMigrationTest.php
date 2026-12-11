<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Command\MigrateCommand;
use PHPUnit\Framework\TestCase;

class CategoriesMigrationTest extends TestCase
{
    private string $dbPath;

    protected function setUp(): void
    {
        $this->dbPath = sys_get_temp_dir() . '/flight_categories_' . uniqid('', true) . '.sqlite';
    }

    protected function tearDown(): void
    {
        if (is_file($this->dbPath)) {
            unlink($this->dbPath);
        }
    }

    public function testCategoryMigrationIsDiscoveredAndCreatesSchema(): void
    {
        $projectRoot = dirname(__DIR__, 2);
        $migrationFile = $projectRoot . '/migrations/20261211000003_create_categories.sql';

        $this->assertFileExists($migrationFile);
        $migrationFiles = MigrateCommand::listMigrationFiles(
            $projectRoot . '/migrations',
            'sqlite'
        );

        $normalizedMigrationFile = str_replace('\\', '/', $migrationFile);
        $normalizedMigrationFiles = array_map(
            static fn (string $file): string => str_replace('\\', '/', $file),
            $migrationFiles
        );

        $this->assertContains($normalizedMigrationFile, $normalizedMigrationFiles);

        $pdo = new \PDO('sqlite:' . $this->dbPath);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE livres (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');

        $sql = file_get_contents($migrationFile);
        $this->assertIsString($sql);

        $command = new MigrateCommand([]);
        $method = new \ReflectionMethod(MigrateCommand::class, 'splitSql');
        $method->setAccessible(true);

        /** @var array<int, string> $statements */
        $statements = $method->invoke($command, $sql);

        foreach ($statements as $statement) {
            $pdo->exec($statement);
        }

        $tablesStatement = $pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'categories'"
        );
        $this->assertInstanceOf(\PDOStatement::class, $tablesStatement);
        $this->assertCount(1, $tablesStatement->fetchAll());

        $columnsStatement = $pdo->query('PRAGMA table_info(livres)');
        $this->assertInstanceOf(\PDOStatement::class, $columnsStatement);

        $columns = $columnsStatement->fetchAll(\PDO::FETCH_ASSOC);
        $columnNames = array_column($columns, 'name');

        $this->assertContains('id_categorie', $columnNames);

        $countStatement = $pdo->query('SELECT COUNT(*) FROM categories');
        $this->assertInstanceOf(\PDOStatement::class, $countStatement);

        $this->assertSame(4, (int) $countStatement->fetchColumn());
    }
}
