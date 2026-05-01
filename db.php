<?php
declare(strict_types=1);

function getDb(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dbPath = __DIR__ . DIRECTORY_SEPARATOR . "cinema.sqlite";
    $pdo = new PDO("sqlite:" . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("PRAGMA foreign_keys = ON;");
    initializeDatabase($pdo);

    return $pdo;
}

function initializeDatabase(PDO $db): void
{
    $schemaPath = __DIR__ . DIRECTORY_SEPARATOR . "schema.sql";
    if (!file_exists($schemaPath)) {
        throw new RuntimeException("File schema.sql non trovato.");
    }

    $schemaSql = file_get_contents($schemaPath);
    if ($schemaSql === false) {
        throw new RuntimeException("Impossibile leggere schema.sql.");
    }

    $db->exec($schemaSql);
    applySeedSql($db);

    seedDefaults($db);
}

function applySeedSql(PDO $db): void
{
    $seedPath = __DIR__ . DIRECTORY_SEPARATOR . "seed.sql";
    if (!file_exists($seedPath)) {
        return;
    }

    $seedSql = file_get_contents($seedPath);
    if ($seedSql === false) {
        throw new RuntimeException("Impossibile leggere seed.sql.");
    }
    $db->exec($seedSql);
}

function seedDefaults(PDO $db): void
{
    $countUsers = (int) $db->query("SELECT COUNT(*) FROM UTENTE")->fetchColumn();
    if ($countUsers === 0) {
        $stmt = $db->prepare("INSERT INTO UTENTE (Username, Email, Password, Ruolo) VALUES (?, ?, ?, ?)");
        $stmt->execute([
            "admin",
            "admin@cinema.local",
            password_hash("admin123", PASSWORD_DEFAULT),
            "admin"
        ]);
    }

    $saleRows = $db->query("SELECT ID_Sala, Capienza_Totale FROM SALA")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($saleRows as $sala) {
        $salaId = (int) $sala["ID_Sala"];
        $capienza = max(1, (int) $sala["Capienza_Totale"]);
        $countPostiStmt = $db->prepare("SELECT COUNT(*) FROM POSTO WHERE FK_Sala = ?");
        $countPostiStmt->execute([$salaId]);
        $countPosti = (int) $countPostiStmt->fetchColumn();
        if ($countPosti === 0) {
            createSeatsForSala($db, $salaId, $capienza);
        }
    }
}

function createSeatsForSala(PDO $db, int $salaId, int $capienza): void
{
    $perRow = 10;
    $letters = range("A", "Z");
    $stmt = $db->prepare("INSERT OR IGNORE INTO POSTO (Fila, Numero, FK_Sala) VALUES (?, ?, ?)");
    for ($i = 0; $i < $capienza; $i++) {
        $rowIndex = intdiv($i, $perRow);
        $seatNum = ($i % $perRow) + 1;
        $fila = $letters[$rowIndex] ?? ("R" . ($rowIndex + 1));
        $stmt->execute([$fila, $seatNum, $salaId]);
    }
}
