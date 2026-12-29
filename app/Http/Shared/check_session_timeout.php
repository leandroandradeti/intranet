<?php
/**
 * check_session_timeout.php
 * Verifica se a sessão expirou por inatividade (15 minutos)
 * Incluir em todas as páginas autenticadas
 */

// Tempo de inatividade permitido (em segundos)
$INATIVIDADE_LIMITE = 900; // 15 minutos = 900 segundos

// Se o usuário não está autenticado, não fazer nada
if (!isset($_SESSION["user_id"])) {
    return;
}

$activeUserConnection = intranetDatabase();
if ($activeUserConnection->connect_error) {
    error_log('Active session validation database connection failed: ' . $activeUserConnection->connect_error);
    http_response_code(503);
    exit('Não foi possível validar a sessão.');
}
$activeUserId = (int)$_SESSION["user_id"];
$activeUserStmt = $activeUserConnection->prepare('SELECT id, nivel FROM usuarios WHERE id = ? AND ativo = 1 LIMIT 1');
if (!$activeUserStmt) {
    error_log('Active session validation query could not be prepared: ' . $activeUserConnection->error);
    $activeUserConnection->close();
    http_response_code(503);
    exit('Não foi possível validar a sessão.');
}
$activeUserStmt->bind_param('i', $activeUserId);
$activeUserLoaded = $activeUserStmt->execute();
$activeUser = $activeUserLoaded ? $activeUserStmt->get_result()->fetch_assoc() : null;
$activeUserStmt->close();
$activeUserConnection->close();
if (!$activeUserLoaded) {
    error_log('Active session validation query failed.');
    http_response_code(503);
    exit('Não foi possível validar a sessão.');
}
if (!$activeUser) {
    session_unset();
    session_destroy();
    $isJsonResponse = $_SERVER['REQUEST_METHOD'] === 'POST'
        || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    foreach (headers_list() as $responseHeader) {
        if (stripos($responseHeader, 'Content-Type: application/json') === 0) {
            $isJsonResponse = true;
            break;
        }
    }
    if ($isJsonResponse) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'status' => 'expirada', 'mensagem' => 'Conta desativada. Entre em contato com a administração.']);
        exit();
    }
    header("Location: intranet_login.php");
    exit();
}
$_SESSION['nivel'] = (int)$activeUser['nivel'];

// Se é a primeira vez que o usuário acessa, ou o último acesso não foi registrado
if (!isset($_SESSION["ultimo_acesso"])) {
    $_SESSION["ultimo_acesso"] = time();
    return;
}

// Calcular tempo desde o último acesso
$tempo_decorrido = time() - $_SESSION["ultimo_acesso"];

// Se passou do limite, destruir a sessão
if ($tempo_decorrido > $INATIVIDADE_LIMITE) {
    // Armazenar mensagem de expiração
    $usuario_nome = htmlspecialchars($_SESSION["nome"] ?? "Usuário");
    
    // Destruir sessão
    session_destroy();
    
    // Redirecionar com mensagem
    header("Location: intranet_login.php?timeout=true&user=" . urlencode($usuario_nome));
    exit();
}

// Calcular tempo restante (em segundos)
$tempo_restante = $INATIVIDADE_LIMITE - $tempo_decorrido;

// Se faltam menos de 2 minutos (120 segundos), armazenar flag de aviso
if ($tempo_restante <= 120 && $tempo_restante > 0) {
    $_SESSION["sessao_expirando"] = true;
    $_SESSION["tempo_restante"] = $tempo_restante;
} else {
    if (isset($_SESSION["sessao_expirando"])) {
        unset($_SESSION["sessao_expirando"]);
    }
}
?>
