<?php

declare(strict_types=1);

function ensureRequestEmployeeColumns(mysqli $conn): void
{
    $columnsByTable = [
        'justificativas_falta' => [
            'funcionario_id' => 'INT NULL',
            'departamento_id' => 'INT NULL',
        ],
        'solicitacoes_servico_externo' => [
            'funcionario_id' => 'INT NULL',
            'departamento_id' => 'INT NULL',
        ],
    ];

    foreach ($columnsByTable as $table => $columns) {
        foreach ($columns as $column => $definition) {
            $result = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
            if (!$result) {
                throw new RuntimeException("Não foi possível verificar a coluna `$table`.`$column`: " . $conn->error);
            }

            $exists = $result->num_rows > 0;
            $result->free();
            if ($exists) {
                continue;
            }

            if (!$conn->query("ALTER TABLE `$table` ADD COLUMN `$column` $definition")) {
                throw new RuntimeException("Não foi possível criar a coluna `$table`.`$column`: " . $conn->error);
            }
        }
    }
}
