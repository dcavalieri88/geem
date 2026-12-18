<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Crea il primo super admin (comitato_id NULL, ruolo Administrator).
// Solo CLI. Credenziali da variabili d'ambiente, mai da argomenti visibili.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Solo da riga di comando.\n");
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/PasswordPolicy.php';

$username = trim((string)(getenv('GEEM_ADMIN_USERNAME') ?: 'admin'));
$password = (string)(getenv('GEEM_ADMIN_PASSWORD') ?: '');
$nome = trim((string)(getenv('GEEM_ADMIN_NAME') ?: 'Amministratore'));
$cognome = trim((string)(getenv('GEEM_ADMIN_SURNAME') ?: 'Generale'));
$email = trim((string)(getenv('GEEM_ADMIN_EMAIL') ?: ''));

if ($username === '' || PasswordPolicy::validate($password, $username) !== null) {
    fwrite(STDERR, "Imposta GEEM_ADMIN_USERNAME e GEEM_ADMIN_PASSWORD conforme alla politica password (minimo 12 caratteri, passphrase unica).\n");
    exit(1);
}

$pdo = DB::pdo();
PasswordPolicy::ensureSchema();
$roleId = $pdo->query("SELECT id FROM roles WHERE name = 'Administrator' LIMIT 1")->fetchColumn();
if (!$roleId) {
    fwrite(STDERR, "Ruolo Administrator assente: importa prima database/schema.sql.\n");
    exit(1);
}

$stmt = $pdo->prepare(
    "INSERT INTO users (username, password, nome, cognome, email, role_id, active, comitato_id)
     VALUES (?, ?, ?, ?, ?, ?, 1, NULL)"
);
$stmt->execute([
    $username,
    password_hash($password, PASSWORD_DEFAULT),
    $nome,
    $cognome,
    $email !== '' ? $email : null,
    (int)$roleId,
]);

PasswordPolicy::forceChange((int)$pdo->lastInsertId());
echo "Super admin creato: {$username}. Cambio password obbligatorio al primo accesso.\n";
