<?php
// Limpa permissões legadas de usuários, removendo ações que não existem mais no modelo atual.
// Execute com o PHP do XAMPP somente após revisar o banco configurado.

require_once __DIR__ . '/cli-bootstrap.php';

$conn = intranetDatabase();
if ($conn->connect_error) {
    die('Erro de conexão: ' . $conn->connect_error);
}

function decodePermissions($value)
{
    if ($value === null || $value === '') {
        return [];
    }

    if (is_array($value)) {
        return $value;
    }

    if (is_string($value)) {
        $decoded = json_decode($value, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $unserialized = @unserialize($value);
        if (is_array($unserialized)) {
            return $unserialized;
        }
    }

    return [];
}

$allowedActions = [
    'horas_extras' => ['access', 'create', 'approve', 'cancel'],
    'justificativa' => ['access', 'create', 'approve'],
    'troca_turno' => ['access', 'create', 'approve'],
    'servico_externo' => ['access', 'create', 'approve'],
    'consultar' => ['access'],
    'central' => ['access', 'approve_horas', 'approve_justificativa', 'approve_troca', 'approve_servico', 'reject', 'bulk_approve'],
];

function normalizePermissions(array $perms, array $allowedActions)
{
    $normalized = [];

    foreach ($perms as $module => $actions) {
        if (!isset($allowedActions[$module]) || !is_array($actions)) {
            continue;
        }

        foreach ($actions as $actionKey => $actionValue) {
            if (!in_array($actionKey, $allowedActions[$module], true)) {
                continue;
            }

            if ($actionValue === false || $actionValue === null || $actionValue === '' || $actionValue === '0') {
                continue;
            }

            $normalized[$module][$actionKey] = $actionValue === true ? '1' : (string)$actionValue;
        }
    }

    return $normalized;
}

$result = $conn->query("SELECT id, login, permissions FROM usuarios");
if (!$result) {
    die('Erro ao ler usuários: ' . $conn->error);
}

$updated = 0;
$checked = 0;

while ($row = $result->fetch_assoc()) {
    $checked++;
    $currentPermissions = decodePermissions($row['permissions']);
    $normalizedPermissions = normalizePermissions($currentPermissions, $allowedActions);

    if ($normalizedPermissions !== $currentPermissions) {
        $json = json_encode($normalizedPermissions, JSON_UNESCAPED_UNICODE);
        $stmt = $conn->prepare("UPDATE usuarios SET permissions = ? WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param('si', $json, $row['id']);
            $stmt->execute();
            if ($stmt->affected_rows > 0) {
                $updated++;
                echo "Atualizado usuário {$row['login']} (id {$row['id']})\n";
            }
            $stmt->close();
        } else {
            echo "Falha ao preparar update para usuário {$row['login']}: " . $conn->error . "\n";
        }
    }
}

$result->free();
$conn->close();

echo "\nTotal de usuários verificados: {$checked}\n";
echo "Total de usuários atualizados: {$updated}\n";
