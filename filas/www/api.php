<?php
declare(strict_types=1);

$isHttps = (!empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off")
    || (strtolower((string)($_SERVER["HTTP_X_FORWARDED_PROTO"] ?? "")) === "https");

session_set_cookie_params([
    "lifetime" => 0,
    "path" => "/",
    "httponly" => true,
    "samesite" => "Lax",
    "secure" => $isHttps,
]);
session_start();

header("Content-Type: application/json; charset=utf-8");

const LIMITE_POR_CATEGORIA = 200;
const HORA_INICIO_DISTRIBUICAO = 8;
const HORA_FIM_DISTRIBUICAO = 14;

function db_config(): array {
    return [
        "host" => getenv("DB_HOST") ?: "127.0.0.1",
        "name" => getenv("DB_NAME") ?: "farmacia_fila",
        "user" => getenv("DB_USER") ?: "fila_user",
        "pass" => getenv("DB_PASS") ?: "ZuxXiDSjG1e",
    ];
}

function pdo(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $cfg = db_config();
        $pdo = new PDO(
            "mysql:host=" . $cfg["host"] . ";dbname=" . $cfg["name"] . ";charset=utf8mb4",
            $cfg["user"],
            $cfg["pass"],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    }
    return $pdo;
}

function json_out(int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function ip_cliente(): string {
    $ip = trim((string)($_SERVER["REMOTE_ADDR"] ?? ""));
    // Se usar proxy reverso confiável da prefeitura, configure mod_remoteip
    // ou valide X-Forwarded-For apenas após verificar REMOTE_ADDR.
    if (filter_var($ip, FILTER_VALIDATE_IP)) {
        return $ip;
    }
    return "0.0.0.0";
}

function registrar_log_login(
    PDO $db,
    ?int $operadorId,
    string $email,
    ?string $perfil,
    bool $sucesso,
    ?string $motivo = null
): void {
    try {
        $agora = (new DateTimeImmutable("now", new DateTimeZone("America/Sao_Paulo")))
            ->format("Y-m-d H:i:s");
        $ua = substr((string)($_SERVER["HTTP_USER_AGENT"] ?? ""), 0, 255);

        $stmt = $db->prepare(
            "INSERT INTO logs_acesso
               (operador_id, email, perfil, sucesso, motivo, ip_origem, user_agent, criado_em)
             VALUES
               (:op_id, :email, :perfil, :sucesso, :motivo, :ip, :ua, :criado_em)"
        );
        $stmt->execute([
            ":op_id" => $operadorId,
            ":email" => $email !== "" ? $email : "(vazio)",
            ":perfil" => $perfil,
            ":sucesso" => $sucesso ? 1 : 0,
            ":motivo" => $motivo,
            ":ip" => ip_cliente(),
            ":ua" => $ua !== "" ? $ua : null,
            ":criado_em" => $agora,
        ]);
    } catch (Throwable $e) {
        error_log("Falha ao gravar logs_acesso: " . $e->getMessage());
    }
}

function operador_atual(PDO $db): ?array {
    if (empty($_SESSION["operador_id"])) {
        return null;
    }
    $stmt = $db->prepare(
        "SELECT id, email, nome, perfil, ativo
         FROM operadores
         WHERE id = :id
         LIMIT 1"
    );
    $stmt->execute([":id" => (int)$_SESSION["operador_id"]]);
    $op = $stmt->fetch();
    return ($op && (int)$op["ativo"] === 1) ? $op : null;
}

function exigir_auth(PDO $db): array {
    $op = operador_atual($db);
    if (!$op) {
        json_out(401, ["ok" => false, "erro" => "Não autenticado."]);
    }
    return $op;
}

function exigir_admin(PDO $db): array {
    $op = exigir_auth($db);
    if (($op["perfil"] ?? "operador") !== "admin") {
        json_out(403, ["ok" => false, "erro" => "Acesso restrito a administradores."]);
    }
    return $op;
}

function dia_valido(?string $dia): string {
    if ($dia && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia)) {
        return $dia;
    }
    return (new DateTimeImmutable("now", new DateTimeZone("America/Sao_Paulo")))->format("Y-m-d");
}

function formatar_senha(string $cat, int $num): string {
    return strtoupper($cat) . "-" . str_pad((string)$num, 3, "0", STR_PAD_LEFT);
}

function garantir_linhas_dia(PDO $db, string $dia): void {
    $stmt = $db->prepare(
        "INSERT IGNORE INTO filas_dia (dia, cat, emitida, chamada) VALUES
         (:dia, 'G', 0, 0),
         (:dia, 'C', 0, 0),
         (:dia, 'P', 0, 0)"
    );
    $stmt->execute([":dia" => $dia]);
}

$acao = $_GET["acao"] ?? "";
$metodo = $_SERVER["REQUEST_METHOD"] ?? "GET";
$body = json_decode(file_get_contents("php://input") ?: "{}", true);
if (!is_array($body)) {
    $body = [];
}

try {
    $db = pdo();

    // --- Sessão e Autenticação ---
    if ($acao === "sessao") {
        $op = operador_atual($db);
        json_out(200, [
            "ok" => true,
            "autenticado" => (bool)$op,
            "email" => $op["email"] ?? null,
            "nome" => $op["nome"] ?? null,
            "perfil" => $op["perfil"] ?? null,
        ]);
    }

    if ($acao === "login" && $metodo === "POST") {
        $email = strtolower(trim((string)($body["email"] ?? "")));
        $senha = (string)($body["senha"] ?? "");

        $stmt = $db->prepare(
            "SELECT id, email, nome, perfil, senha_hash, ativo
             FROM operadores
             WHERE email = :email
             LIMIT 1"
        );
        $stmt->execute([":email" => $email]);
        $op = $stmt->fetch();

        if (!$op) {
            registrar_log_login($db, null, $email, null, false, "usuario_inexistente");
            json_out(401, ["ok" => false, "erro" => "E-mail ou senha inválidos."]);
        }

        if ((int)$op["ativo"] !== 1) {
            registrar_log_login($db, (int)$op["id"], $op["email"], $op["perfil"], false, "usuario_inativo");
            json_out(401, ["ok" => false, "erro" => "E-mail ou senha inválidos."]);
        }

        if (!password_verify($senha, $op["senha_hash"])) {
            registrar_log_login($db, (int)$op["id"], $op["email"], $op["perfil"], false, "senha_invalida");
            json_out(401, ["ok" => false, "erro" => "E-mail ou senha inválidos."]);
        }

        session_regenerate_id(true);
        $_SESSION["operador_id"] = (int)$op["id"];
        $_SESSION["operador_email"] = $op["email"];
        $_SESSION["operador_perfil"] = $op["perfil"];

        registrar_log_login($db, (int)$op["id"], $op["email"], $op["perfil"], true, "ok");

        json_out(200, [
            "ok" => true,
            "email" => $op["email"],
            "nome" => $op["nome"],
            "perfil" => $op["perfil"],
        ]);
    }

    if ($acao === "logout" && $metodo === "POST") {
        $_SESSION = [];
        if (ini_get("session.use_cookies")) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                "",
                time() - 42000,
                $params["path"],
                $params["domain"],
                (bool)$params["secure"],
                (bool)$params["httponly"]
            );
        }
        session_destroy();
        json_out(200, ["ok" => true]);
    }

    // --- Consulta Pública / Operacional do Dia ---
    if ($acao === "estado") {
        $dia = dia_valido($_GET["dia"] ?? null);
        garantir_linhas_dia($db, $dia);

        $stmt = $db->prepare("SELECT cat, emitida, chamada FROM filas_dia WHERE dia = :dia");
        $stmt->execute([":dia" => $dia]);
        $filas = [
            "G" => ["emitida" => 0, "chamada" => 0],
            "C" => ["emitida" => 0, "chamada" => 0],
            "P" => ["emitida" => 0, "chamada" => 0],
        ];
        foreach ($stmt->fetchAll() as $row) {
            $filas[$row["cat"]] = [
                "emitida" => (int)$row["emitida"],
                "chamada" => (int)$row["chamada"],
            ];
        }

        $stmtAtual = $db->prepare(
            "SELECT senha, cat, num, guiche, repetida, ts_ms AS ts
             FROM chamadas_dia
             WHERE dia = :dia
             ORDER BY id DESC
             LIMIT 1"
        );
        $stmtAtual->execute([":dia" => $dia]);
        $atual = $stmtAtual->fetch() ?: null;
        if ($atual) {
            $atual["num"] = (int)$atual["num"];
            $atual["guiche"] = (int)$atual["guiche"];
            $atual["repetida"] = (int)$atual["repetida"];
            $atual["ts"] = (int)$atual["ts"];
        }

        $stmtHist = $db->prepare(
            "SELECT senha, cat, num, guiche, repetida, ts_ms AS ts
             FROM chamadas_dia
             WHERE dia = :dia
             ORDER BY id DESC
             LIMIT 30"
        );
        $stmtHist->execute([":dia" => $dia]);
        $historico = array_map(static function (array $r): array {
            $r["num"] = (int)$r["num"];
            $r["guiche"] = (int)$r["guiche"];
            $r["repetida"] = (int)$r["repetida"];
            $r["ts"] = (int)$r["ts"];
            return $r;
        }, $stmtHist->fetchAll());

        json_out(200, [
            "ok" => true,
            "dia" => $dia,
            "filas" => $filas,
            "atual" => $atual,
            "historico" => $historico,
        ]);
    }

// --- Sincronização do Monitor de QR do Paciente ---
    if ($acao === "qr_monitor_set" && $metodo === "POST") {
        exigir_auth($db);

        $dia = dia_valido($body["dia"] ?? null);
        $cat = strtoupper((string)($body["cat"] ?? ""));
        $num = (int)($body["num"] ?? 0);
        $reemissao = !empty($body["reemissao"]) ? 1 : 0;
        $tsMs = (int)($body["ts"] ?? (microtime(true) * 1000));

        if (!in_array($cat, ["G", "C", "P"], true) || $num < 1 || $num > LIMITE_POR_CATEGORIA) {
            json_out(400, ["ok" => false, "erro" => "Parâmetros de QR inválidos."]);
        }

        if ($reemissao === 1) {
            $stmtCheck = $db->prepare(
                "SELECT emitida
                 FROM filas_dia
                 WHERE dia = :dia AND cat = :cat
                 LIMIT 1"
            );
            $stmtCheck->execute([":dia" => $dia, ":cat" => $cat]);
            $emitida = (int)($stmtCheck->fetchColumn() ?: 0);

            if ($emitida < 1 || $num > $emitida) {
                json_out(409, [
                    "ok" => false,
                    "erro" => "Ficha não emitida para {$cat} em {$dia} (emitidas até " . str_pad((string)$emitida, 3, "0", STR_PAD_LEFT) . ").",
                ]);
            }
        }

        $stmt = $db->prepare(
            "INSERT INTO qr_monitor_dia (dia, cat, num, reemissao, ts_ms)
             VALUES (:dia, :cat, :num, :reemissao, :ts_ms)
             ON DUPLICATE KEY UPDATE
               cat = VALUES(cat),
               num = VALUES(num),
               reemissao = VALUES(reemissao),
               ts_ms = VALUES(ts_ms)"
        );
        $stmt->execute([
            ":dia" => $dia,
            ":cat" => $cat,
            ":num" => $num,
            ":reemissao" => $reemissao,
            ":ts_ms" => $tsMs,
        ]);

        json_out(200, [
            "ok" => true,
            "qr" => [
                "dia" => $dia,
                "cat" => $cat,
                "num" => $num,
                "reemissao" => (bool)$reemissao,
                "ts" => $tsMs,
            ],
        ]);
    }

    // --- Operação: Recepção e Guichês ---
    if ($acao === "emitir" && $metodo === "POST") {
        exigir_auth($db);

        $cat = strtoupper((string)($body["cat"] ?? ""));
        if (!in_array($cat, ["G", "C", "P"], true)) {
            json_out(400, ["ok" => false, "erro" => "Categoria inválida."]);
        }
        $dia = dia_valido($body["dia"] ?? null);

        $db->beginTransaction();
        garantir_linhas_dia($db, $dia);

        $stmt = $db->prepare(
            "SELECT emitida FROM filas_dia WHERE dia = :dia AND cat = :cat FOR UPDATE"
        );
        $stmt->execute([":dia" => $dia, ":cat" => $cat]);
        $emitida = (int)$stmt->fetchColumn();

        if ($emitida >= LIMITE_POR_CATEGORIA) {
            $db->rollBack();
            json_out(409, ["ok" => false, "erro" => "Limite diário atingido."]);
        }

        $novo = $emitida + 1;
        $db->prepare("UPDATE filas_dia SET emitida = :novo WHERE dia = :dia AND cat = :cat")
           ->execute([":novo" => $novo, ":dia" => $dia, ":cat" => $cat]);
        $db->commit();

        json_out(200, [
            "ok" => true,
            "cat" => $cat,
            "num" => $novo,
            "senha" => formatar_senha($cat, $novo),
        ]);
    }

    if ($acao === "chamar" && $metodo === "POST") {
        exigir_auth($db);

        $cat = strtoupper((string)($body["cat"] ?? ""));
        $guiche = max(1, (int)($body["guiche"] ?? 1));
        if (!in_array($cat, ["G", "C", "P"], true)) {
            json_out(400, ["ok" => false, "erro" => "Categoria inválida."]);
        }
        $dia = dia_valido($body["dia"] ?? null);

        $db->beginTransaction();
        garantir_linhas_dia($db, $dia);

        $stmt = $db->prepare(
            "SELECT emitida, chamada FROM filas_dia WHERE dia = :dia AND cat = :cat FOR UPDATE"
        );
        $stmt->execute([":dia" => $dia, ":cat" => $cat]);
        $row = $stmt->fetch();

        $emitida = (int)$row["emitida"];
        $chamada = (int)$row["chamada"];
        if ($chamada >= $emitida || $chamada >= LIMITE_POR_CATEGORIA) {
            $db->rollBack();
            json_out(409, ["ok" => false, "erro" => "Não há novas fichas aguardando."]);
        }

        $novoChamado = $chamada + 1;
        $db->prepare("UPDATE filas_dia SET chamada = :c WHERE dia = :dia AND cat = :cat")
           ->execute([":c" => $novoChamado, ":dia" => $dia, ":cat" => $cat]);

        $senha = formatar_senha($cat, $novoChamado);
        $ts = (int)(microtime(true) * 1000);
        $db->prepare(
            "INSERT INTO chamadas_dia (dia, senha, cat, num, guiche, repetida, ts_ms)
             VALUES (:dia, :senha, :cat, :num, :guiche, 0, :ts)"
        )->execute([
            ":dia" => $dia,
            ":senha" => $senha,
            ":cat" => $cat,
            ":num" => $novoChamado,
            ":guiche" => $guiche,
            ":ts" => $ts,
        ]);
        $db->commit();

        json_out(200, [
            "ok" => true,
            "senha" => $senha,
            "cat" => $cat,
            "num" => $novoChamado,
            "guiche" => $guiche,
            "ts" => $ts,
        ]);
    }

    if ($acao === "repetir" && $metodo === "POST") {
        exigir_auth($db);

        $dia = dia_valido($body["dia"] ?? null);
        $stmt = $db->prepare(
            "SELECT senha, cat, num, guiche
             FROM chamadas_dia
             WHERE dia = :dia
             ORDER BY id DESC
             LIMIT 1"
        );
        $stmt->execute([":dia" => $dia]);
        $ult = $stmt->fetch();
        if (!$ult) {
            json_out(404, ["ok" => false, "erro" => "Nenhuma chamada para repetir."]);
        }

        $ts = (int)(microtime(true) * 1000);
        $db->prepare(
            "INSERT INTO chamadas_dia (dia, senha, cat, num, guiche, repetida, ts_ms)
             VALUES (:dia, :senha, :cat, :num, :guiche, 1, :ts)"
        )->execute([
            ":dia" => $dia,
            ":senha" => $ult["senha"],
            ":cat" => $ult["cat"],
            ":num" => (int)$ult["num"],
            ":guiche" => (int)$ult["guiche"],
            ":ts" => $ts,
        ]);

        json_out(200, [
            "ok" => true,
            "atual" => [
                "senha" => $ult["senha"],
                "cat" => $ult["cat"],
                "num" => (int)$ult["num"],
                "guiche" => (int)$ult["guiche"],
                "repetida" => 1,
                "ts" => $ts,
            ],
        ]);
    }

    // --- Administração: Usuários ---
    if ($acao === "admin_usuarios") {
        exigir_admin($db);
        $rows = $db->query(
            "SELECT id, email, nome, perfil, ativo
             FROM operadores
             ORDER BY email ASC"
        )->fetchAll();
        json_out(200, ["ok" => true, "usuarios" => $rows]);
    }

    if ($acao === "admin_criar_usuario" && $metodo === "POST") {
        exigir_admin($db);

        $email = strtolower(trim((string)($body["email"] ?? "")));
        $nome = trim((string)($body["nome"] ?? ""));
        $senha = (string)($body["senha"] ?? "");
        $perfil = (($body["perfil"] ?? "operador") === "admin") ? "admin" : "operador";

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($senha) < 6) {
            json_out(400, ["ok" => false, "erro" => "Informe e-mail válido e senha com ao menos 6 caracteres."]);
        }

        $hash = password_hash($senha, PASSWORD_DEFAULT);
        $stmt = $db->prepare(
            "INSERT INTO operadores (email, senha_hash, nome, perfil, ativo)
             VALUES (:email, :hash, :nome, :perfil, 1)"
        );
        try {
            $stmt->execute([
                ":email" => $email,
                ":hash" => $hash,
                ":nome" => $nome !== "" ? $nome : explode("@", $email)[0],
                ":perfil" => $perfil,
            ]);
        } catch (PDOException $e) {
            json_out(409, ["ok" => false, "erro" => "Já existe um usuário com este e-mail."]);
        }
        json_out(200, ["ok" => true]);
    }

    if ($acao === "admin_toggle_usuario" && $metodo === "POST") {
        $admin = exigir_admin($db);

        $id = (int)($body["id"] ?? 0);
        $ativo = !empty($body["ativo"]) ? 1 : 0;

        if ($id === (int)$admin["id"] && $ativo === 0) {
            json_out(400, ["ok" => false, "erro" => "Você não pode desativar sua própria conta."]);
        }

        $db->prepare("UPDATE operadores SET ativo = :ativo WHERE id = :id")
           ->execute([":ativo" => $ativo, ":id" => $id]);
        json_out(200, ["ok" => true]);
    }

    if ($acao === "admin_reset_senha" && $metodo === "POST") {
        exigir_admin($db);

        $id = (int)($body["id"] ?? 0);
        $senha = (string)($body["senha"] ?? "");
        if ($id <= 0 || strlen($senha) < 6) {
            json_out(400, ["ok" => false, "erro" => "ID inválido ou senha com menos de 6 caracteres."]);
        }

        $hash = password_hash($senha, PASSWORD_DEFAULT);
        $db->prepare("UPDATE operadores SET senha_hash = :hash WHERE id = :id")
           ->execute([":hash" => $hash, ":id" => $id]);
        json_out(200, ["ok" => true]);
    }

    // --- Administração: Logs de Acesso ---
    if ($acao === "admin_logs_acesso") {
        exigir_admin($db);

        $inicio = dia_valido($_GET["inicio"] ?? null);
        $fim = dia_valido($_GET["fim"] ?? null);
        $emailFiltro = strtolower(trim((string)($_GET["email"] ?? "")));
        $statusFiltro = $_GET["sucesso"] ?? "";
        $limite = max(1, min(1000, (int)($_GET["limite"] ?? 200)));

        $sql = "SELECT id, operador_id, email, perfil, sucesso, motivo, ip_origem, user_agent, criado_em
                FROM logs_acesso
                WHERE DATE(criado_em) BETWEEN :inicio AND :fim";
        $params = [":inicio" => $inicio, ":fim" => $fim];

        if ($emailFiltro !== "") {
            $sql .= " AND email LIKE :email";
            $params[":email"] = "%{$emailFiltro}%";
        }
        if ($statusFiltro === "1" || $statusFiltro === "0") {
            $sql .= " AND sucesso = :sucesso";
            $params[":sucesso"] = (int)$statusFiltro;
        }

        $sql .= " ORDER BY id DESC LIMIT {$limite}";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $logs = array_map(static function (array $r): array {
            $r["id"] = (int)$r["id"];
            $r["operador_id"] = $r["operador_id"] !== null ? (int)$r["operador_id"] : null;
            $r["sucesso"] = (int)$r["sucesso"];
            return $r;
        }, $stmt->fetchAll());

        json_out(200, [
            "ok" => true,
            "inicio" => $inicio,
            "fim" => $fim,
            "logs" => $logs,
        ]);
    }

    if ($acao === "admin_logs_csv") {
        exigir_admin($db);

        $inicio = dia_valido($_GET["inicio"] ?? null);
        $fim = dia_valido($_GET["fim"] ?? null);
        $emailFiltro = strtolower(trim((string)($_GET["email"] ?? "")));
        $statusFiltro = $_GET["sucesso"] ?? "";

        header("Content-Type: text/csv; charset=utf-8");
        header("Content-Disposition: attachment; filename=\"logs_acesso_{$inicio}_{$fim}.csv\"");

        $out = fopen("php://output", "w");
        fputcsv($out, ["data_hora", "email", "perfil", "status", "motivo", "ip_origem", "user_agent"], ";");

        $sql = "SELECT criado_em, email, perfil, sucesso, motivo, ip_origem, user_agent
                FROM logs_acesso
                WHERE DATE(criado_em) BETWEEN :inicio AND :fim";
        $params = [":inicio" => $inicio, ":fim" => $fim];

        if ($emailFiltro !== "") {
            $sql .= " AND email LIKE :email";
            $params[":email"] = "%{$emailFiltro}%";
        }
        if ($statusFiltro === "1" || $statusFiltro === "0") {
            $sql .= " AND sucesso = :sucesso";
            $params[":sucesso"] = (int)$statusFiltro;
        }
        $sql .= " ORDER BY id DESC LIMIT 5000";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $r) {
            fputcsv($out, [
                $r["criado_em"],
                $r["email"],
                $r["perfil"] ?? "",
                ((int)$r["sucesso"] === 1) ? "SUCESSO" : "FALHA",
                $r["motivo"] ?? "",
                $r["ip_origem"],
                $r["user_agent"] ?? "",
            ], ";");
        }
        fclose($out);
        exit;
    }

    // --- Administração: Relatórios ---
    if ($acao === "admin_relatorio") {
        exigir_admin($db);

        $inicio = dia_valido($_GET["inicio"] ?? null);
        $fim = dia_valido($_GET["fim"] ?? null);

        $stmtFilas = $db->prepare(
            "SELECT dia, cat, emitida, chamada
             FROM filas_dia
             WHERE dia BETWEEN :inicio AND :fim
             ORDER BY dia DESC, cat ASC"
        );
        $stmtFilas->execute([":inicio" => $inicio, ":fim" => $fim]);

        $stmtGuiches = $db->prepare(
            "SELECT dia, guiche, cat, COUNT(*) AS total_chamadas, COALESCE(SUM(repetida), 0) AS repeticoes
             FROM chamadas_dia
             WHERE dia BETWEEN :inicio AND :fim
             GROUP BY dia, guiche, cat
             ORDER BY dia DESC, guiche ASC, cat ASC"
        );
        $stmtGuiches->execute([":inicio" => $inicio, ":fim" => $fim]);

        json_out(200, [
            "ok" => true,
            "inicio" => $inicio,
            "fim" => $fim,
            "filas" => $stmtFilas->fetchAll(),
            "guiches" => $stmtGuiches->fetchAll(),
        ]);
    }

    if ($acao === "admin_relatorio_avancado") {
        exigir_admin($db);

        $inicio = dia_valido($_GET["inicio"] ?? null);
        $fim = dia_valido($_GET["fim"] ?? null);
        $maxGapSeg = max(60, min(14400, (int)($_GET["max_gap_seg"] ?? 1800)));

        $stmtFilas = $db->prepare(
            "SELECT dia, cat, emitida, chamada
             FROM filas_dia
             WHERE dia BETWEEN :inicio AND :fim
             ORDER BY dia DESC, cat ASC"
        );
        $stmtFilas->execute([":inicio" => $inicio, ":fim" => $fim]);
        $filas = $stmtFilas->fetchAll();

        $stmtCham = $db->prepare(
            "SELECT id, dia, senha, cat, num, guiche, repetida, ts_ms
             FROM chamadas_dia
             WHERE dia BETWEEN :inicio AND :fim
             ORDER BY dia ASC, guiche ASC, id ASC"
        );
        $stmtCham->execute([":inicio" => $inicio, ":fim" => $fim]);
        $chamadas = $stmtCham->fetchAll();

        $tz = new DateTimeZone("America/Sao_Paulo");

        $gapPorCat = ["G" => [], "C" => [], "P" => []];
        $gapPorDia = [];
        $gapPorGuiche = [];
        $gapPorMes = [];

        $gradeHoras = [];
        for ($h = HORA_INICIO_DISTRIBUICAO; $h <= 19; $h++) {
            $gradeHoras[str_pad((string)$h, 2, "0", STR_PAD_LEFT)] = 0;
        }

        $nomesDiaSemana = [
            0 => "Dom", 1 => "Seg", 2 => "Ter", 3 => "Qua",
            4 => "Qui", 5 => "Sex", 6 => "Sáb",
        ];
        $porDiaSemana = array_fill_keys(array_values($nomesDiaSemana), 0);

        $volDiaHora = [];
        $repPorDia = [];
        $chamAte14PorDia = [];
        $chamApos14PorDia = [];
        $chamPorDiaGuicheCat = [];
        $ultimoTsPorGuicheDia = [];

        foreach ($chamadas as $c) {
            $dia = (string)$c["dia"];
            $mes = substr($dia, 0, 7);
            $cat = (string)$c["cat"];
            $guiche = (int)$c["guiche"];
            $rep = (int)$c["repetida"] === 1;
            $tsMs = (int)$c["ts_ms"];
            $seg = (int)floor($tsMs / 1000);

            $dt = (new DateTimeImmutable("@{$seg}"))->setTimezone($tz);
            $horaStr = $dt->format("H");
            $horaInt = (int)$dt->format("G");
            $dowNome = $nomesDiaSemana[(int)$dt->format("w")];

            $repPorDia[$dia] = ($repPorDia[$dia] ?? 0) + ($rep ? 1 : 0);

            $kGgc = "{$dia}|{$guiche}|{$cat}";
            if (!isset($chamPorDiaGuicheCat[$kGgc])) {
                $chamPorDiaGuicheCat[$kGgc] = [
                    "dia" => $dia,
                    "guiche" => $guiche,
                    "cat" => $cat,
                    "total_chamadas" => 0,
                    "repeticoes" => 0,
                ];
            }
            $chamPorDiaGuicheCat[$kGgc]["total_chamadas"]++;
            if ($rep) {
                $chamPorDiaGuicheCat[$kGgc]["repeticoes"]++;
            }

            if (!$rep) {
                if (!isset($gradeHoras[$horaStr])) {
                    $gradeHoras[$horaStr] = 0;
                }
                $gradeHoras[$horaStr]++;

                $porDiaSemana[$dowNome]++;

                $kDH = "{$dia}|{$horaStr}";
                $volDiaHora[$kDH] = ($volDiaHora[$kDH] ?? 0) + 1;

                if ($horaInt < HORA_FIM_DISTRIBUICAO) {
                    $chamAte14PorDia[$dia] = ($chamAte14PorDia[$dia] ?? 0) + 1;
                } else {
                    $chamApos14PorDia[$dia] = ($chamApos14PorDia[$dia] ?? 0) + 1;
                }

                $kGD = "{$dia}|{$guiche}";
                if (isset($ultimoTsPorGuicheDia[$kGD])) {
                    $gap = ($tsMs - $ultimoTsPorGuicheDia[$kGD]) / 1000.0;
                    if ($gap > 5 && $gap <= $maxGapSeg) {
                        $gapPorCat[$cat][] = $gap;
                        $gapPorDia[$dia][] = $gap;
                        $gapPorGuiche[$guiche][] = $gap;
                        $gapPorMes[$mes][] = $gap;
                    }
                }
                $ultimoTsPorGuicheDia[$kGD] = $tsMs;
            }
        }

        $stats = static function (array $vals): array {
            $n = count($vals);
            if ($n === 0) {
                return ["n" => 0, "media_min" => null, "dp_min" => null];
            }
            $media = array_sum($vals) / $n;
            if ($n < 2) {
                return ["n" => $n, "media_min" => round($media / 60, 2), "dp_min" => 0.0];
            }
            $somaQuad = 0.0;
            foreach ($vals as $v) {
                $d = $v - $media;
                $somaQuad += $d * $d;
            }
            $dp = sqrt($somaQuad / ($n - 1));
            return [
                "n" => $n,
                "media_min" => round($media / 60, 2),
                "dp_min" => round($dp / 60, 2),
            ];
        };

        $porCategoria = [];
        foreach (["P", "C", "G"] as $cat) {
            $emit = 0;
            $cham = 0;
            foreach ($filas as $f) {
                if ($f["cat"] === $cat) {
                    $emit += (int)$f["emitida"];
                    $cham += (int)$f["chamada"];
                }
            }
            $s = $stats($gapPorCat[$cat]);
            $porCategoria[] = [
                "cat" => $cat,
                "emitida" => $emit,
                "chamada" => $cham,
                "pendente" => max(0, $emit - $cham),
                "amostras_intervalo" => $s["n"],
                "tempo_medio_min" => $s["media_min"],
                "desvio_padrao_min" => $s["dp_min"],
            ];
        }

        $guichesResumo = [];
        foreach ($chamPorDiaGuicheCat as $item) {
            $g = $item["guiche"];
            $guichesResumo[$g]["guiche"] = $g;
            $guichesResumo[$g]["total_chamadas"] = ($guichesResumo[$g]["total_chamadas"] ?? 0) + $item["total_chamadas"];
            $guichesResumo[$g]["repeticoes"] = ($guichesResumo[$g]["repeticoes"] ?? 0) + $item["repeticoes"];
        }
        foreach ($guichesResumo as $g => &$gr) {
            $s = $stats($gapPorGuiche[$g] ?? []);
            $gr["amostras_intervalo"] = $s["n"];
            $gr["tempo_medio_min"] = $s["media_min"];
            $gr["desvio_padrao_min"] = $s["dp_min"];
        }
        unset($gr);
        ksort($guichesResumo);

        $diasMap = [];
        foreach ($filas as $f) {
            $d = $f["dia"];
            if (!isset($diasMap[$d])) {
                $diasMap[$d] = [
                    "dia" => $d,
                    "emitida" => 0,
                    "chamada" => 0,
                    "pendente" => 0,
                    "repeticoes" => $repPorDia[$d] ?? 0,
                    "chamadas_ate_14h" => $chamAte14PorDia[$d] ?? 0,
                    "chamadas_apos_14h" => $chamApos14PorDia[$d] ?? 0,
                    "pct_apos_14h" => 0.0,
                    "pico_hora" => null,
                    "pico_qtd" => 0,
                ];
            }
            $diasMap[$d]["emitida"] += (int)$f["emitida"];
            $diasMap[$d]["chamada"] += (int)$f["chamada"];
            $diasMap[$d]["pendente"] = max(0, $diasMap[$d]["emitida"] - $diasMap[$d]["chamada"]);
        }

        foreach ($volDiaHora as $kDH => $qtd) {
            [$d, $h] = explode("|", $kDH);
            if (!isset($diasMap[$d])) {
                continue;
            }
            if ($qtd > $diasMap[$d]["pico_qtd"]) {
                $diasMap[$d]["pico_qtd"] = $qtd;
                $diasMap[$d]["pico_hora"] = "{$h}h";
            }
        }

        $alertas = [];
        foreach ($diasMap as $d => &$dm) {
            $s = $stats($gapPorDia[$d] ?? []);
            $dm["taxa_conclusao_pct"] = $dm["emitida"] > 0
                ? round(($dm["chamada"] / $dm["emitida"]) * 100, 1)
                : 0.0;
            $dm["pct_apos_14h"] = $dm["chamada"] > 0
                ? round(($dm["chamadas_apos_14h"] / $dm["chamada"]) * 100, 1)
                : 0.0;
            $dm["tempo_medio_min"] = $s["media_min"];
            $dm["desvio_padrao_min"] = $s["dp_min"];

            if ($dm["pct_apos_14h"] >= 30.0 && $dm["chamadas_apos_14h"] >= 10) {
                $alertas[] = "Dia {$d}: {$dm["pct_apos_14h"]}% das chamadas ({$dm["chamadas_apos_14h"]}) ocorreram após as 14h — avaliar reforço no fim da janela de distribuição.";
            }
        }
        unset($dm);
        krsort($diasMap);

        $mesesMap = [];
        foreach ($diasMap as $d => $dm) {
            $mes = substr($d, 0, 7);
            if (!isset($mesesMap[$mes])) {
                $mesesMap[$mes] = [
                    "mes" => $mes,
                    "dias_com_movimento" => 0,
                    "emitida" => 0,
                    "chamada" => 0,
                    "pendente" => 0,
                    "repeticoes" => 0,
                    "chamadas_ate_14h" => 0,
                    "chamadas_apos_14h" => 0,
                    "pct_apos_14h" => 0.0,
                    "taxa_conclusao_pct" => 0.0,
                    "dia_pico" => null,
                    "dia_pico_qtd" => 0,
                    "tempo_medio_min" => null,
                    "desvio_padrao_min" => null,
                ];
            }
            $mm = &$mesesMap[$mes];
            $mm["dias_com_movimento"]++;
            $mm["emitida"] += (int)$dm["emitida"];
            $mm["chamada"] += (int)$dm["chamada"];
            $mm["pendente"] += (int)$dm["pendente"];
            $mm["repeticoes"] += (int)$dm["repeticoes"];
            $mm["chamadas_ate_14h"] += (int)$dm["chamadas_ate_14h"];
            $mm["chamadas_apos_14h"] += (int)$dm["chamadas_apos_14h"];
            if ((int)$dm["chamada"] > $mm["dia_pico_qtd"]) {
                $mm["dia_pico_qtd"] = (int)$dm["chamada"];
                $mm["dia_pico"] = $d;
            }
            unset($mm);
        }
        foreach ($mesesMap as $mes => &$mm) {
            $s = $stats($gapPorMes[$mes] ?? []);
            $mm["taxa_conclusao_pct"] = $mm["emitida"] > 0
                ? round(($mm["chamada"] / $mm["emitida"]) * 100, 1)
                : 0.0;
            $mm["pct_apos_14h"] = $mm["chamada"] > 0
                ? round(($mm["chamadas_apos_14h"] / $mm["chamada"]) * 100, 1)
                : 0.0;
            $mm["tempo_medio_min"] = $s["media_min"];
            $mm["desvio_padrao_min"] = $s["dp_min"];
        }
        unset($mm);
        krsort($mesesMap);

        foreach ($porCategoria as $pc) {
            if ($pc["pendente"] >= 10) {
                $alertas[] = "Fila {$pc["cat"]} com {$pc["pendente"]} fichas não chamadas no período: avaliar no-show ou capacidade.";
            }
        }

        $dps = array_values(array_filter(
            array_column($guichesResumo, "desvio_padrao_min"),
            static fn($v) => $v !== null
        ));
        if (count($dps) >= 2 && (max($dps) - min($dps)) >= 4.0) {
            $alertas[] = "Dispersão relevante de desvio padrão entre guichês (" . min($dps) . " min a " . max($dps) . " min): verificar casos complexos ou padronização.";
        }

        $diaMaiorVol = null;
        foreach ($diasMap as $dm) {
            if ($diaMaiorVol === null || $dm["chamada"] > $diaMaiorVol["chamada"]) {
                $diaMaiorVol = $dm;
            }
        }
        if ($diaMaiorVol && $diaMaiorVol["chamada"] > 0) {
            $alertas[] = "Maior volume no dia {$diaMaiorVol["dia"]} ({$diaMaiorVol["chamada"]} chamadas; pico às " . ($diaMaiorVol["pico_hora"] ?? "—") . ").";
        }

        ksort($gradeHoras);
        $horasLista = [];
        foreach ($gradeHoras as $h => $qtd) {
            $horasLista[] = [
                "hora" => "{$h}:00",
                "periodo" => ((int)$h < HORA_FIM_DISTRIBUICAO) ? "Distribuição (08h–14h)" : "Encerramento (14h+)",
                "chamadas" => $qtd,
            ];
        }

        json_out(200, [
            "ok" => true,
            "inicio" => $inicio,
            "fim" => $fim,
            "criterio_tempo" => "Intervalo entre chamadas consecutivas do mesmo guichê (exclui repetições e pausas > " . round($maxGapSeg / 60) . " min; distribuição 08h–14h, atendimento até concluir).",
            "por_categoria" => $porCategoria,
            "por_guiche" => array_values($guichesResumo),
            "diario" => array_values($diasMap),
            "mensal" => array_values($mesesMap),
            "por_hora" => $horasLista,
            "por_dia_semana" => $porDiaSemana,
            "alertas" => $alertas,
        ]);
    }

    if ($acao === "admin_relatorio_csv") {
        exigir_admin($db);

        $inicio = dia_valido($_GET["inicio"] ?? null);
        $fim = dia_valido($_GET["fim"] ?? null);

        header("Content-Type: text/csv; charset=utf-8");
        header("Content-Disposition: attachment; filename=\"relatorio_fila_{$inicio}_{$fim}.csv\"");

        $out = fopen("php://output", "w");
        fputcsv($out, ["dia", "categoria", "emitida", "chamada", "aguardando"], ";");

        $stmt = $db->prepare(
            "SELECT dia, cat, emitida, chamada
             FROM filas_dia
             WHERE dia BETWEEN :inicio AND :fim
             ORDER BY dia ASC, cat ASC"
        );
        $stmt->execute([":inicio" => $inicio, ":fim" => $fim]);
        foreach ($stmt->fetchAll() as $r) {
            $emitida = (int)$r["emitida"];
            $chamada = (int)$r["chamada"];
            $aguardando = max(0, $emitida - $chamada);
            fputcsv($out, [$r["dia"], $r["cat"], $emitida, $chamada, $aguardando], ";");
        }
        fclose($out);
        exit;
    }

    json_out(404, ["ok" => false, "erro" => "Ação inválida."]);
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    json_out(500, ["ok" => false, "erro" => "Erro interno no servidor local."]);
}
