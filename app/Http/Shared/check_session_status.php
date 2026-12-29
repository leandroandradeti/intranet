<?php
/**
 * check_session_status.php
 * Retorna o status da sessão em JSON para verificação via JavaScript
 * Endpoint para frontend verificar status de timeout
 */


// Headers para JSON
header('Content-Type: application/json');
header('Cache-Control: no-store, private');

// Tempo de inatividade permitido (em segundos)
$INATIVIDADE_LIMITE = 900; // 15 minutos = 900 segundos

$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId > 0) {
    $conn = intranetDatabase();
    if ($conn->connect_error) {
        error_log('Session status active-user check could not connect to database: ' . $conn->connect_error);
        http_response_code(503);
        echo json_encode(['status' => 'indisponivel', 'tempo_restante' => 0]);
        exit();
    }

    $activeUserStmt = $conn->prepare('SELECT nivel FROM usuarios WHERE id = ? AND ativo = 1 LIMIT 1');
    if (!$activeUserStmt) {
        error_log('Session status active-user query could not be prepared: ' . $conn->error);
        $conn->close();
        http_response_code(503);
        echo json_encode(['status' => 'indisponivel', 'tempo_restante' => 0]);
        exit();
    }
    $activeUserStmt->bind_param('i', $userId);
    $activeUserLoaded = $activeUserStmt->execute();
    $activeUser = $activeUserLoaded ? $activeUserStmt->get_result()->fetch_assoc() : null;
    $activeUserStmt->close();
    $conn->close();

    if (!$activeUserLoaded) {
        error_log('Session status active-user query failed.');
        http_response_code(503);
        echo json_encode(['status' => 'indisponivel', 'tempo_restante' => 0]);
        exit();
    }
    if (!$activeUser) {
        $_SESSION = [];
        session_destroy();
        http_response_code(401);
        echo json_encode(['status' => 'expirada', 'tempo_restante' => 0]);
        exit();
    }
    $_SESSION['nivel'] = (int)$activeUser['nivel'];
}

// Se recebeu requisição para renovar sessão
if (isset($_GET["renovar"]) && $_GET["renovar"] === "true") {
    if (isset($_SESSION["user_id"])) {
        $_SESSION["ultimo_acesso"] = time();
        // Remover flag de sessão expirando
        if (isset($_SESSION["sessao_expirando"])) {
            unset($_SESSION["sessao_expirando"]);
        }
        if (isset($_SESSION["tempo_restante"])) {
            unset($_SESSION["tempo_restante"]);
        }
        echo json_encode([
            "status" => "renovado",
            "tempo_restante" => $INATIVIDADE_LIMITE
        ]);
    } else {
        echo json_encode([
            "status" => "expirada",
            "tempo_restante" => 0
        ]);
    }
    exit();
}

// Se não está autenticado
if (!isset($_SESSION["user_id"])) {
    echo json_encode([
        "status" => "expirada",
        "tempo_restante" => 0
    ]);
    exit();
}

// Se não tem último acesso registrado
if (!isset($_SESSION["ultimo_acesso"])) {
    $_SESSION["ultimo_acesso"] = time();
    echo json_encode([
        "status" => "ativo",
        "tempo_restante" => $INATIVIDADE_LIMITE
    ]);
    exit();
}

// Calcular tempo desde último acesso
$tempo_decorrido = time() - $_SESSION["ultimo_acesso"];

// Calcular tempo restante
$tempo_restante = $INATIVIDADE_LIMITE - $tempo_decorrido;

// Determinar status
$status = "ativo";

// Se passou do limite, sessão expirada
if ($tempo_restante <= 0) {
    $status = "expirada";
}
// Se faltam 2 minutos ou menos (120 segundos), avisar
elseif ($tempo_restante <= 120) {
    $status = "expirando";
}

// Retornar como JSON
echo json_encode([
    "status" => $status,
    "tempo_restante" => max(0, $tempo_restante),
    "tempo_decorrido" => $tempo_decorrido
]);
?>
