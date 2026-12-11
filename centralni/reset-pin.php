<?php
// Nouzové nastavení PINu z příkazové řádky serveru (např. když zapomene PIN jediný správce).
// Použití:  php reset-pin.php "Jméno uživatele" 1234
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
[$script, $name, $pin] = array_pad($argv, 3, '');
if ($name === '' || !preg_match('/^\d{4,8}$/', $pin)) {
    fwrite(STDERR, "Použití: php reset-pin.php \"Jméno uživatele\" PIN (4–8 číslic)\n");
    exit(1);
}
$config = require __DIR__ . '/config.php';
$file = $config['data_dir'] . '/evidence-barev.sqlite';
if (!is_file($file)) {
    fwrite(STDERR, "Databáze nebyla nalezena: $file\n");
    exit(1);
}
$pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$stmt = $pdo->prepare('UPDATE users SET pin_hash = ?, active = 1 WHERE name = ? COLLATE NOCASE');
$stmt->execute([password_hash($pin, PASSWORD_DEFAULT), $name]);
if ($stmt->rowCount() === 0) {
    $names = $pdo->query('SELECT name FROM users ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
    fwrite(STDERR, "Uživatel \"$name\" neexistuje. Existující uživatelé: " . implode(', ', $names) . "\n");
    exit(1);
}
$pdo->prepare('DELETE FROM login_failures WHERE name = ? COLLATE NOCASE')->execute([$name]);
echo "PIN uživatele \"$name\" byl změněn a účet je aktivní.\n";
