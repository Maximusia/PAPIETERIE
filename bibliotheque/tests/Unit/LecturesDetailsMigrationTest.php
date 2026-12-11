<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Command\MigrateCommand;
use PHPUnit\Framework\TestCase;

class LecturesDetailsMigrationTest extends TestCase
{
    private string $dbPath;

    protected function setUp(): void
    {
        $this->dbPath = sys_get_temp_dir() . '/flight_lectures_details_' . uniqid('', true) . '.sqlite';
    }

    protected function tearDown(): void
    {
        if (is_file($this->dbPath)) {
            unlink($this->dbPath);
        }
    }

    public function testMigrationCreatesParentAndDetailTables(): void
    {
        $projectRoot = dirname(__DIR__, 2);
        $migrationFile = $projectRoot . '/migrations/20261212000000_create_lectures_details.sql';
        $this->assertFileExists($migrationFile);

        $pdo = new \PDO('sqlite:' . $this->dbPath);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec("CREATE TABLE utilisateurs (id INTEGER PRIMARY KEY, role VARCHAR(50), nom TEXT)");
        $pdo->exec("INSERT INTO utilisateurs (id, role, nom) VALUES (1, 'lecteur', 'Lecteur')");
        $pdo->exec("CREATE TABLE livres (id INTEGER PRIMARY KEY, title TEXT)");
        $pdo->exec("INSERT INTO livres (id, title) VALUES (1, 'Livre A'), (2, 'Livre B')");
        $pdo->exec("CREATE TABLE lectures (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            id_lecteur INTEGER,
            role_lecteur VARCHAR(50) DEFAULT 'lecteur',
            id_livre INTEGER,
            statut VARCHAR(20),
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("INSERT INTO lectures (id_lecteur, id_livre, statut) VALUES (1, 1, 'en_cours'), (1, 2, 'termine')");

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

        $detailsTable = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'lectures_details'");
        $this->assertInstanceOf(\PDOStatement::class, $detailsTable);
        $this->assertCount(1, $detailsTable->fetchAll());

        $detailCountStatement = $pdo->query('SELECT COUNT(*) FROM lectures_details');
        $this->assertInstanceOf(\PDOStatement::class, $detailCountStatement);
        $this->assertSame(2, (int) $detailCountStatement->fetchColumn());

        $parentStatement = $pdo->query("SELECT statut FROM lectures WHERE id_lecteur = 1");
        $this->assertInstanceOf(\PDOStatement::class, $parentStatement);
        $this->assertSame('en_cours', $parentStatement->fetchColumn());
    }
}
