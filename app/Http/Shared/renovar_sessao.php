<?php
/**
 * renovar_sessao.php
 * Endpoint exclusivo para renovar a sessão
 * Usado apenas pelo botão "Continuar Trabalhando"
 */

session_start();
require_once APP_ROOT . '/app/Http/Shared/check_session_timeout.php';

// Headers para JSON
header('Content-Type: application/json');

// Se não está autenticado
if (!isset($_SESSION["user_id"])) {
    http_response_code(401);
    echo json_encode([
        "success" => false,
        "status" => "expirada",
        "mensagem" => "Sessão expirada"
    ]);
    exit();
}

// RENOVAR A SESSÃO AGORA!
// Este é o ponto crítico - atualizar o último acesso
$_SESSION["ultimo_acesso"] = time();

// Remover flags de aviso
if (isset($_SESSION["sessao_expirando"])) {
    unset($_SESSION["sessao_expirando"]);
}
if (isset($_SESSION["tempo_restante"])) {
    unset($_SESSION["tempo_restante"]);
}

// Retornar sucesso
echo json_encode([
    "success" => true,
    "status" => "renovado",
    "mensagem" => "Sessão renovada com sucesso",
    "tempo_acesso" => date('Y-m-d H:i:s', $_SESSION["ultimo_acesso"])
]);
?>
