<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Este utilitário deve ser executado pela CLI.\n");
}

require_once __DIR__ . '/cli-bootstrap.php';
$conn = intranetDatabase();

$lookup = $conn->prepare("SELECT id FROM usuarios WHERE login = 'admin' LIMIT 1");
if (!$lookup || !$lookup->execute()) {
    fwrite(STDERR, "Não foi possível localizar a conta admin.\n");
    $conn->close();
    exit(1);
}

$result = $lookup->get_result();
$account = $result->fetch_assoc();
$lookup->close();
if (!$account) {
    fwrite(STDERR, "A conta admin não existe na tabela usuarios.\n");
    $conn->close();
    exit(1);
}

fwrite(STDOUT, "Digite a nova senha da conta admin: ");
$password = rtrim((string) fgets(STDIN), "\r\n");
if (strlen($password) < 8) {
    fwrite(STDERR, "A senha deve ter pelo menos 8 caracteres.\n");
    $conn->close();
    exit(1);
}

$passwordHash = password_hash($password, PASSWORD_DEFAULT);
$update = $conn->prepare("UPDATE usuarios SET senha = ?, nivel = 5, ativo = 1 WHERE id = ?");
if (!$update) {
    fwrite(STDERR, "Não foi possível preparar a atualização da conta admin.\n");
    $conn->close();
    exit(1);
}

$update->bind_param('si', $passwordHash, $account['id']);
$success = $update->execute();
$update->close();
$conn->close();

if (!$success) {
    fwrite(STDERR, "Não foi possível atualizar a conta admin.\n");
    exit(1);
}

fwrite(STDOUT, "Senha atualizada; conta admin ativa com nível 5.\n");