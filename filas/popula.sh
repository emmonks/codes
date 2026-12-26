php -r '
$DB_HOST="127.0.0.1";
$DB_NAME="farmacia_fila";
$DB_USER="fila_user";
$DB_PASS="ZuxXiDSjG1e";

$usuarios = [
  ["admin@farmacia.local",    "Administrador", "admin",    "farmaciaXX@"],
  ["recepcao@farmacia.local", "Recepção",      "operador", "recepcaoXX@"],
  ["opera1@farmacia.local",   "Guichê 1",      "operador", "opera01@"],
  ["opera2@farmacia.local",   "Guichê 2",      "operador", "opera02@"],
  ["opera3@farmacia.local",   "Guichê 3",      "operador", "opera03@"],
  ["opera4@farmacia.local",   "Guichê 4",      "operador", "opera04@"],
  ["opera5@farmacia.local",   "Guichê 5",      "operador", "opera05@"],
  ["opera6@farmacia.local",   "Guichê 6",      "operador", "opera06@"],
];
$pdo = new PDO(
  "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4",
  $DB_USER,
  $DB_PASS,
  [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$stmt = $pdo->prepare(
  "INSERT INTO operadores (email, senha_hash, nome, perfil, ativo)
   VALUES (?, ?, ?, ?, 1)
   ON DUPLICATE KEY UPDATE nome=VALUES(nome), perfil=VALUES(perfil), ativo=1"
);
foreach ($usuarios as [$email, $nome, $perfil, $senha]) {
  $stmt->execute([$email, password_hash($senha, PASSWORD_DEFAULT), $nome, $perfil]);
}
echo "Seed concluido.\n";
'
