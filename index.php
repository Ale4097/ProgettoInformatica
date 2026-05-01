<?php
declare(strict_types=1);
session_start();
require_once __DIR__ . "/db.php";

$db = getDb();
$message = "";
$error = "";

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

function currentUser(): ?array
{
    return $_SESSION["user"] ?? null;
}

function isAdmin(): bool
{
    $u = currentUser();
    return $u !== null && ($u["Ruolo"] ?? "") === "admin";
}

function redirectTo(string $url): void
{
    header("Location: " . $url);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = $_POST["action"] ?? "";

    try {
        if ($action === "register") {
            $username = trim($_POST["username"] ?? "");
            $email = trim($_POST["email"] ?? "");
            $password = $_POST["password"] ?? "";

            if ($username === "" || $email === "" || $password === "") {
                throw new RuntimeException("Compila tutti i campi per registrarti.");
            }

            $stmt = $db->prepare("INSERT INTO UTENTE (Username, Email, Password, Ruolo) VALUES (?, ?, ?, 'cliente')");
            $stmt->execute([$username, $email, password_hash($password, PASSWORD_DEFAULT)]);
            $message = "Registrazione completata. Ora puoi fare login.";
        }

        if ($action === "login") {
            $email = trim($_POST["email"] ?? "");
            $password = $_POST["password"] ?? "";

            $stmt = $db->prepare("SELECT * FROM UTENTE WHERE Email = ?");
            $stmt->execute([$email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user || !password_verify($password, $user["Password"])) {
                throw new RuntimeException("Credenziali non valide.");
            }

            unset($user["Password"]);
            $_SESSION["user"] = $user;
            redirectTo("index.php");
        }

        if ($action === "logout") {
            session_destroy();
            redirectTo("index.php");
        }

        if ($action === "add_film" && isAdmin()) {
            $stmt = $db->prepare("
                INSERT INTO FILM (Titolo, Genere, Durata, Trama, Locandina, Film_Del_Momento)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                trim($_POST["titolo"] ?? ""),
                trim($_POST["genere"] ?? ""),
                (int) ($_POST["durata"] ?? 0),
                trim($_POST["trama"] ?? ""),
                trim($_POST["locandina"] ?? ""),
                isset($_POST["del_momento"]) ? 1 : 0
            ]);
            $message = "Film inserito.";
        }

        if ($action === "add_sala" && isAdmin()) {
            $nome = trim($_POST["nome_sala"] ?? "");
            $capienza = max(1, (int) ($_POST["capienza"] ?? 1));
            $stmt = $db->prepare("INSERT INTO SALA (Nome, Capienza_Totale) VALUES (?, ?)");
            $stmt->execute([$nome, $capienza]);
            $salaId = (int) $db->lastInsertId();
            createSeatsForSala($db, $salaId, $capienza);
            $message = "Sala creata con posti automatici.";
        }

        if ($action === "add_proiezione" && isAdmin()) {
            $stmt = $db->prepare("
                INSERT INTO PROIEZIONE (Data, Ora, Prezzo_Base, FK_Film, FK_Sala)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $_POST["data"] ?? "",
                $_POST["ora"] ?? "",
                (float) ($_POST["prezzo_base"] ?? 0),
                (int) ($_POST["film_id"] ?? 0),
                (int) ($_POST["sala_id"] ?? 0)
            ]);
            $message = "Proiezione aggiunta.";
        }

        if ($action === "add_bar" && isAdmin()) {
            $stmt = $db->prepare("INSERT INTO PRODOTTO_BAR (Nome, Prezzo) VALUES (?, ?)");
            $stmt->execute([trim($_POST["nome_prod"] ?? ""), (float) ($_POST["prezzo_prod"] ?? 0)]);
            $message = "Prodotto bar aggiunto.";
        }

        if ($action === "buy_ticket") {
            $u = currentUser();
            if (!$u) {
                throw new RuntimeException("Effettua il login per acquistare un biglietto.");
            }

            $proiezioneId = (int) ($_POST["proiezione_id"] ?? 0);
            $postoId = (int) ($_POST["posto_id"] ?? 0);
            $promoCode = trim($_POST["promo_code"] ?? "");
            $useAbbonamento = isset($_POST["usa_abbonamento"]);

            $stmt = $db->prepare("
                SELECT p.*, s.ID_Sala
                FROM PROIEZIONE p
                JOIN SALA s ON s.ID_Sala = p.FK_Sala
                WHERE p.ID_Proiezione = ?
            ");
            $stmt->execute([$proiezioneId]);
            $proiezione = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$proiezione) {
                throw new RuntimeException("Proiezione non trovata.");
            }

            $stmt = $db->prepare("SELECT * FROM POSTO WHERE ID_Posto = ? AND FK_Sala = ?");
            $stmt->execute([$postoId, $proiezione["FK_Sala"]]);
            $posto = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$posto) {
                throw new RuntimeException("Posto non valido per la sala scelta.");
            }

            $stmt = $db->prepare("SELECT COUNT(*) FROM BIGLIETTO WHERE FK_Proiezione = ? AND FK_Posto = ?");
            $stmt->execute([$proiezioneId, $postoId]);
            if ((int) $stmt->fetchColumn() > 0) {
                throw new RuntimeException("Posto gia occupato.");
            }

            $prezzoFinale = (float) $proiezione["Prezzo_Base"];

            if ($useAbbonamento) {
                $stmt = $db->prepare("
                    SELECT * FROM ABBONAMENTO
                    WHERE FK_Utente = ? AND Crediti_Rimanenti > 0 AND Data_Scadenza >= date('now')
                    ORDER BY ID_Abbo DESC
                    LIMIT 1
                ");
                $stmt->execute([$u["ID_Utente"]]);
                $abbo = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$abbo) {
                    throw new RuntimeException("Nessun abbonamento valido con crediti.");
                }
                $prezzoFinale = 0.0;
                $stmt = $db->prepare("UPDATE ABBONAMENTO SET Crediti_Rimanenti = Crediti_Rimanenti - 1 WHERE ID_Abbo = ?");
                $stmt->execute([$abbo["ID_Abbo"]]);
            }

            $stmt = $db->prepare("
                INSERT INTO BIGLIETTO (Prezzo_Finale, Data_Acquisto, FK_Utente, FK_Proiezione, FK_Posto)
                VALUES (?, datetime('now'), ?, ?, ?)
            ");
            $stmt->execute([$prezzoFinale, $u["ID_Utente"], $proiezioneId, $postoId]);
            $ticketId = (int) $db->lastInsertId();

            if ($promoCode !== "") {
                $stmt = $db->prepare("SELECT * FROM PRODOTTO_BAR ORDER BY ID_Prod LIMIT 1");
                $bar = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($bar) {
                    $stmt = $db->prepare("
                        INSERT INTO PROMOZIONE (Codice_Sconto, Descrizione, FK_Biglietto, FK_Prodotto)
                        VALUES (?, ?, ?, ?)
                    ");
                    $stmt->execute([$promoCode, "Promo collegata all'acquisto biglietto", $ticketId, $bar["ID_Prod"]]);
                }
            }

            $message = "Biglietto acquistato con successo.";
        }

        if ($action === "buy_abbonamento") {
            $u = currentUser();
            if (!$u) {
                throw new RuntimeException("Effettua il login per acquistare un abbonamento.");
            }
            $tipo = trim($_POST["tipo_abbo"] ?? "Famiglia");
            $crediti = max(1, (int) ($_POST["crediti"] ?? 5));
            $giorni = max(1, (int) ($_POST["giorni"] ?? 30));
            $stmt = $db->prepare("
                INSERT INTO ABBONAMENTO (Tipo, Crediti_Rimanenti, Data_Scadenza, FK_Utente)
                VALUES (?, ?, date('now', ?), ?)
            ");
            $stmt->execute([$tipo, $crediti, "+" . $giorni . " day", $u["ID_Utente"]]);
            $message = "Abbonamento attivato.";
        }

        if ($action === "import_api_films" && isAdmin()) {
            $json = @file_get_contents("https://api.tvmaze.com/shows?page=1");
            if ($json === false) {
                throw new RuntimeException("Import API non riuscito: connessione non disponibile.");
            }
            $items = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $count = 0;
            $stmt = $db->prepare("
                INSERT OR IGNORE INTO FILM
                (ID_Sorgente_Esterna, Titolo, Genere, Durata, Trama, Locandina, Film_Del_Momento)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            foreach (array_slice($items, 0, 20) as $item) {
                $extId = "tvmaze_" . (string) ($item["id"] ?? "");
                $title = trim((string) ($item["name"] ?? ""));
                if ($title === "") {
                    continue;
                }
                $genres = isset($item["genres"]) && is_array($item["genres"]) ? implode(", ", $item["genres"]) : "";
                $duration = (int) ($item["runtime"] ?? 0);
                $summary = trim(strip_tags((string) ($item["summary"] ?? "")));
                $poster = (string) ($item["image"]["medium"] ?? "");
                $hot = ((float) ($item["rating"]["average"] ?? 0) >= 8.0) ? 1 : 0;
                $stmt->execute([$extId, $title, $genres, $duration, $summary, $poster, $hot]);
                $count += (int) $stmt->rowCount();
            }
            $message = "Import API completato: {$count} nuovi film.";
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$user = currentUser();

$films = $db->query("SELECT * FROM FILM ORDER BY Film_Del_Momento DESC, Titolo ASC")->fetchAll(PDO::FETCH_ASSOC);
$sale = $db->query("SELECT * FROM SALA ORDER BY Nome ASC")->fetchAll(PDO::FETCH_ASSOC);
$barProducts = $db->query("SELECT * FROM PRODOTTO_BAR ORDER BY Nome ASC")->fetchAll(PDO::FETCH_ASSOC);

$proiezioni = $db->query("
    SELECT p.*, f.Titolo, s.Nome AS NomeSala
    FROM PROIEZIONE p
    JOIN FILM f ON f.ID_Film = p.FK_Film
    JOIN SALA s ON s.ID_Sala = p.FK_Sala
    ORDER BY p.Data ASC, p.Ora ASC
")->fetchAll(PDO::FETCH_ASSOC);

$postiDisponibiliMap = [];
$postiDisponibiliRows = $db->query("
    SELECT
        pr.ID_Proiezione,
        po.ID_Posto,
        po.Fila,
        po.Numero
    FROM PROIEZIONE pr
    JOIN POSTO po ON po.FK_Sala = pr.FK_Sala
    LEFT JOIN BIGLIETTO b
        ON b.FK_Proiezione = pr.ID_Proiezione
        AND b.FK_Posto = po.ID_Posto
    WHERE b.ID_Biglietto IS NULL
    ORDER BY pr.ID_Proiezione, po.Fila, po.Numero
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($postiDisponibiliRows as $row) {
    $idProiezione = (int) $row["ID_Proiezione"];
    if (!isset($postiDisponibiliMap[$idProiezione])) {
        $postiDisponibiliMap[$idProiezione] = [];
    }
    $postiDisponibiliMap[$idProiezione][] = [
        "id" => (int) $row["ID_Posto"],
        "label" => $row["Fila"] . $row["Numero"]
    ];
}

$myTickets = [];
$myAbbonamenti = [];
if ($user) {
    $stmt = $db->prepare("
        SELECT b.*, f.Titolo, p.Data, p.Ora, po.Fila, po.Numero
        FROM BIGLIETTO b
        JOIN PROIEZIONE p ON p.ID_Proiezione = b.FK_Proiezione
        JOIN FILM f ON f.ID_Film = p.FK_Film
        JOIN POSTO po ON po.ID_Posto = b.FK_Posto
        WHERE b.FK_Utente = ?
        ORDER BY b.ID_Biglietto DESC
    ");
    $stmt->execute([$user["ID_Utente"]]);
    $myTickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $db->prepare("SELECT * FROM ABBONAMENTO WHERE FK_Utente = ? ORDER BY ID_Abbo DESC");
    $stmt->execute([$user["ID_Utente"]]);
    $myAbbonamenti = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cinema Manager</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <header class="topbar">
        <h1>Cinema Manager - 5BIA</h1>
        <div class="topbar-actions">
            <?php if ($user): ?>
                <span>Ciao, <?= h($user["Username"]) ?> (<?= h($user["Ruolo"]) ?>)</span>
                <form method="post">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit">Logout</button>
                </form>
            <?php else: ?>
                <span>Non autenticato</span>
            <?php endif; ?>
        </div>
    </header>

    <main class="container">
        <?php if ($message !== ""): ?><div class="notice success"><?= h($message) ?></div><?php endif; ?>
        <?php if ($error !== ""): ?><div class="notice error"><?= h($error) ?></div><?php endif; ?>

        <?php if (!$user): ?>
            <section class="grid two">
                <article class="card">
                    <h2>Registrazione</h2>
                    <form method="post" class="stack">
                        <input type="hidden" name="action" value="register">
                        <input required name="username" placeholder="Username">
                        <input required type="email" name="email" placeholder="Email">
                        <input required type="password" name="password" placeholder="Password">
                        <button type="submit">Registrati</button>
                    </form>
                </article>
                <article class="card">
                    <h2>Login</h2>
                    <form method="post" class="stack">
                        <input type="hidden" name="action" value="login">
                        <input required type="email" name="email" placeholder="Email">
                        <input required type="password" name="password" placeholder="Password">
                        <button type="submit">Entra</button>
                    </form>
                    <p class="hint">Utente admin demo: admin@cinema.local / admin123</p>
                </article>
            </section>
        <?php endif; ?>

        <section class="card">
            <h2>Catalogo Film</h2>
            <div class="films">
                <?php foreach ($films as $film): ?>
                    <article class="film">
                        <?php if (!empty($film["Locandina"])): ?>
                            <img src="<?= h($film["Locandina"]) ?>" alt="Locandina <?= h($film["Titolo"]) ?>">
                        <?php endif; ?>
                        <h3><?= h($film["Titolo"]) ?> <?= (int)$film["Film_Del_Momento"] === 1 ? "🔥" : "" ?></h3>
                        <p><strong>Genere:</strong> <?= h($film["Genere"]) ?></p>
                        <p><strong>Durata:</strong> <?= h((string)$film["Durata"]) ?> min</p>
                        <p><?= h($film["Trama"]) ?></p>
                    </article>
                <?php endforeach; ?>
                <?php if (count($films) === 0): ?>
                    <p>Nessun film presente. Usa import API o inserisci manualmente.</p>
                <?php endif; ?>
            </div>
        </section>

        <section class="card">
            <h2>Programmazione Proiezioni</h2>
            <div class="stack">
                <?php foreach ($proiezioni as $p): ?>
                    <article class="projection">
                        <h3><?= h($p["Titolo"]) ?> - <?= h($p["Data"]) ?> <?= h($p["Ora"]) ?></h3>
                        <p>Sala: <?= h($p["NomeSala"]) ?> | Prezzo base: EUR <?= number_format((float)$p["Prezzo_Base"], 2, ",", ".") ?></p>
                        <?php if ($user): ?>
                            <form method="post" class="stack">
                                <input type="hidden" name="action" value="buy_ticket">
                                <input type="hidden" name="proiezione_id" value="<?= (int)$p["ID_Proiezione"] ?>">
                                <label>
                                    Seleziona posto
                                    <select
                                        name="posto_id"
                                        class="seat-select"
                                        data-proiezione-id="<?= (int)$p["ID_Proiezione"] ?>"
                                        required
                                    >
                                        <option value="">-- scegli --</option>
                                    </select>
                                </label>
                                <input name="promo_code" placeholder="Codice promo bar (opzionale)">
                                <label class="inline">
                                    <input type="checkbox" name="usa_abbonamento"> Usa un credito abbonamento
                                </label>
                                <button type="submit">Acquista biglietto</button>
                            </form>
                        <?php else: ?>
                            <p class="hint">Fai login per comprare.</p>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
                <?php if (count($proiezioni) === 0): ?>
                    <p>Nessuna proiezione programmata.</p>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($user): ?>
            <section class="grid two">
                <article class="card">
                    <h2>I miei biglietti</h2>
                    <?php foreach ($myTickets as $t): ?>
                        <p>#<?= (int)$t["ID_Biglietto"] ?> - <?= h($t["Titolo"]) ?> (<?= h($t["Data"]) ?> <?= h($t["Ora"]) ?>) posto <?= h($t["Fila"]) ?><?= h((string)$t["Numero"]) ?> - EUR <?= number_format((float)$t["Prezzo_Finale"], 2, ",", ".") ?></p>
                    <?php endforeach; ?>
                    <?php if (count($myTickets) === 0): ?><p>Nessun biglietto acquistato.</p><?php endif; ?>
                </article>
                <article class="card">
                    <h2>Abbonamenti</h2>
                    <form method="post" class="stack">
                        <input type="hidden" name="action" value="buy_abbonamento">
                        <input name="tipo_abbo" value="Famiglia" required>
                        <input name="crediti" type="number" min="1" value="5" required>
                        <input name="giorni" type="number" min="1" value="30" required>
                        <button type="submit">Attiva abbonamento</button>
                    </form>
                    <?php foreach ($myAbbonamenti as $a): ?>
                        <p><?= h($a["Tipo"]) ?> - crediti: <?= h((string)$a["Crediti_Rimanenti"]) ?> - scade: <?= h($a["Data_Scadenza"]) ?></p>
                    <?php endforeach; ?>
                </article>
            </section>
        <?php endif; ?>

        <section class="card">
            <h2>Bar</h2>
            <div class="bar-grid">
                <?php foreach ($barProducts as $bp): ?>
                    <div class="pill"><?= h($bp["Nome"]) ?> - EUR <?= number_format((float)$bp["Prezzo"], 2, ",", ".") ?></div>
                <?php endforeach; ?>
                <?php if (count($barProducts) === 0): ?><p>Nessun prodotto bar.</p><?php endif; ?>
            </div>
        </section>

        <?php if (isAdmin()): ?>
            <section class="grid two">
                <article class="card">
                    <h2>Admin: Nuovo film</h2>
                    <form method="post" class="stack">
                        <input type="hidden" name="action" value="add_film">
                        <input required name="titolo" placeholder="Titolo">
                        <input name="genere" placeholder="Genere">
                        <input type="number" name="durata" placeholder="Durata (min)">
                        <textarea name="trama" placeholder="Trama"></textarea>
                        <input name="locandina" placeholder="URL locandina">
                        <label class="inline"><input type="checkbox" name="del_momento"> Film del momento</label>
                        <button type="submit">Salva film</button>
                    </form>
                </article>
                <article class="card">
                    <h2>Admin: Sale e Proiezioni</h2>
                    <form method="post" class="stack">
                        <input type="hidden" name="action" value="add_sala">
                        <input required name="nome_sala" placeholder="Nome sala">
                        <input required type="number" min="1" name="capienza" placeholder="Capienza">
                        <button type="submit">Aggiungi sala</button>
                    </form>
                    <hr>
                    <form method="post" class="stack">
                        <input type="hidden" name="action" value="add_proiezione">
                        <select name="film_id" required>
                            <option value="">Film</option>
                            <?php foreach ($films as $f): ?><option value="<?= (int)$f["ID_Film"] ?>"><?= h($f["Titolo"]) ?></option><?php endforeach; ?>
                        </select>
                        <select name="sala_id" required>
                            <option value="">Sala</option>
                            <?php foreach ($sale as $s): ?><option value="<?= (int)$s["ID_Sala"] ?>"><?= h($s["Nome"]) ?></option><?php endforeach; ?>
                        </select>
                        <input required type="date" name="data">
                        <input required type="time" name="ora">
                        <input required type="number" step="0.01" name="prezzo_base" placeholder="Prezzo base">
                        <button type="submit">Aggiungi proiezione</button>
                    </form>
                </article>
            </section>

            <section class="grid two">
                <article class="card">
                    <h2>Admin: Prodotti Bar</h2>
                    <form method="post" class="stack">
                        <input type="hidden" name="action" value="add_bar">
                        <input required name="nome_prod" placeholder="Nome prodotto">
                        <input required type="number" step="0.01" name="prezzo_prod" placeholder="Prezzo">
                        <button type="submit">Aggiungi prodotto</button>
                    </form>
                </article>
                <article class="card">
                    <h2>Admin: Integrazione API esterna</h2>
                    <p>Importa automaticamente film tramite API REST (TVMaze demo).</p>
                    <form method="post">
                        <input type="hidden" name="action" value="import_api_films">
                        <button type="submit">Importa film da API</button>
                    </form>
                </article>
            </section>
        <?php endif; ?>
    </main>
    <script>
        const postiDisponibiliMap = <?= json_encode($postiDisponibiliMap, JSON_UNESCAPED_UNICODE) ?>;
    </script>
    <script src="script.js"></script>
</body>
</html>
