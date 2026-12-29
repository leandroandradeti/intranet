<?php
// Executa arquivos SQL de migração listados abaixo.
// Uso: php scripts/apply_migrations.php

require_once __DIR__ . '/cli-bootstrap.php';

$files = [
    __DIR__ . '/../sql/migrate_add_servico_externo_fields.sql',
    __DIR__ . '/../sql/migrate_add_motivo_troca_turno.sql',
    __DIR__ . '/../sql/migrate_justificativas_status_workflow.sql',
    __DIR__ . '/../sql/migrate_approval_department_access.sql',
    __DIR__ . '/../sql/migrate_approval_department_area_scopes.sql',
    __DIR__ . '/../sql/migrate_approval_stages_independent.sql',
    __DIR__ . '/../sql/criar_tabelas_localizacao.sql',
    __DIR__ . '/../sql/migrate_split_logistics_departments.sql',
    __DIR__ . '/../sql/migrate_deactivate_empty_logistics.sql',
    __DIR__ . '/../sql/migrate_user_theme_preferences.sql'
];

mysqli_report(MYSQLI_REPORT_OFF);
$conn = intranetDatabase();
if ($conn->connect_error) {
    echo "Erro conexão: " . $conn->connect_error . PHP_EOL;
    exit(1);
}
$conn->set_charset('utf8mb4');

foreach ($files as $f) {
    echo "Aplicando: $f" . PHP_EOL;
    if (!file_exists($f)) {
        echo "  Arquivo não encontrado: $f" . PHP_EOL;
        continue;
    }
    $sql = file_get_contents($f);
    if ($sql === false) {
        echo "  Falha ao ler arquivo: $f" . PHP_EOL;
        continue;
    }

    // Executa como multi_query para permitir múltiplos comandos
    if ($conn->multi_query($sql)) {
        do {
            if ($res = $conn->store_result()) {
                $res->free();
            }
        } while ($conn->more_results() && $conn->next_result());
        if ($conn->errno) {
            echo "  Erro ao aplicar migração: (" . $conn->errno . ") " . $conn->error . PHP_EOL;
        } else {
            echo "  OK" . PHP_EOL;
        }
    } else {
        echo "  Erro: (" . $conn->errno . ") " . $conn->error . PHP_EOL;
    }
}

$conn->close();
echo "Migrações finalizadas." . PHP_EOL;

?>
