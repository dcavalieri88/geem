<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Crea il primo super admin (comitato_id NULL, ruolo Administrator).
// Solo CLI. Credenziali da variabili d'ambiente, mai da argomenti visibili.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Solo da riga di comando.\n");
}

require_once __DIR__ . '/../config/database.php';

$username = trim((string)(getenv('GEEM_ADMIN_USERNAME') ?: 'admin'));
$password = (string)(getenv('GEEM_ADMIN_PASSWORD') ?: '');
$nome = trim((string)(getenv('GEEM_ADMIN_NAME') ?: 'Amministratore'));
$cognome = trim((string)(getenv('GEEM_ADMIN_SURNAME') ?: 'Generale'));
$email = trim((string)(getenv('GEEM_ADMIN_EMAIL') ?: ''));

if ($username === '' || strlen($password) < 12) {
    fwrite(STDERR, "Imposta GEEM_ADMIN_USERNAME e GEEM_ADMIN_PASSWORD (minimo 12 caratteri).\n");
    exit(1);
}

$pdo = DB::pdo();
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

echo "Super admin creato: {$username}\n";
