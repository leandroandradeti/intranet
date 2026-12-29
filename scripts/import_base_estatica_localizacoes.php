<?php
// Importa a base estatica completa baixada do repositorio de localidades.
// Uso: C:\xampp\php\php.exe scripts/import_base_estatica_localizacoes.php caminho\base.json

require_once __DIR__ . '/cli-bootstrap.php';

$source = $argv[1] ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'countries-states-cities.json');
if (!is_file($source)) {
    fwrite(STDERR, "Arquivo nao encontrado: {$source}\n");
    exit(1);
}

$conn = intranetDatabase();

$json = file_get_contents($source);
$data = json_decode($json, true);
if (!is_array($data)) {
    fwrite(STDERR, "JSON invalido ou incompleto.\n");
    exit(1);
}

$conn->begin_transaction();
try {
    $conn->query('DELETE FROM cidades');
    $conn->query('DELETE FROM estados');
    $conn->query('DELETE FROM paises');

    $countryStmt = $conn->prepare('INSERT INTO paises (nome, nome_exibicao, codigo_iso2) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), nome_exibicao = VALUES(nome_exibicao), codigo_iso2 = VALUES(codigo_iso2)');
    $stateStmt = $conn->prepare('INSERT INTO estados (pais_id, nome, nome_exibicao) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), nome_exibicao = VALUES(nome_exibicao)');
    $cityStmt = $conn->prepare('INSERT INTO cidades (estado_id, nome, nome_exibicao) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), nome_exibicao = VALUES(nome_exibicao)');
    $countryCount = $stateCount = $cityCount = 0;

    foreach ($data as $country) {
        $countryName = trim((string)($country['name'] ?? ''));
        if ($countryName === '') continue;
        $iso2 = strtoupper(trim((string)($country['iso2'] ?? '')));
        $countryStmt->bind_param('sss', $countryName, $countryName, $iso2);
        if (!$countryStmt->execute()) throw new RuntimeException($countryStmt->error);
        $countryId = $conn->insert_id;
        $countryCount++;

        foreach ((array)($country['states'] ?? []) as $state) {
            $stateName = trim((string)($state['name'] ?? ''));
            if ($stateName === '') continue;
            $stateStmt->bind_param('iss', $countryId, $stateName, $stateName);
            if (!$stateStmt->execute()) throw new RuntimeException($stateStmt->error);
            $stateId = $conn->insert_id;
            $stateCount++;

            foreach ((array)($state['cities'] ?? []) as $city) {
                $cityName = is_array($city) ? trim((string)($city['name'] ?? '')) : trim((string)$city);
                if ($cityName === '') continue;
                $cityStmt->bind_param('iss', $stateId, $cityName, $cityName);
                if (!$cityStmt->execute()) throw new RuntimeException($cityStmt->error);
                $cityCount++;
            }
        }
    }

    $conn->commit();
    echo "Importacao concluida: {$countryCount} paises, {$stateCount} estados, {$cityCount} cidades.\n";
} catch (Throwable $error) {
    $conn->rollback();
    fwrite(STDERR, "Erro na importacao: {$error->getMessage()}\n");
    exit(1);
}
$conn->close();
