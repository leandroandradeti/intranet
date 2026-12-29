<?php
// Importa uma vez a base completa de localidades para o banco local.
// Uso: C:\xampp\php\php.exe scripts/import_localizacoes.php

require_once __DIR__ . '/cli-bootstrap.php';

date_default_timezone_set('America/Sao_Paulo');

$conn = intranetDatabase();

$schema = file_get_contents(__DIR__ . '/../sql/criar_tabelas_localizacao.sql');
if ($schema === false || !$conn->multi_query($schema)) {
    fwrite(STDERR, "Erro ao criar tabelas: {$conn->error}\n");
    exit(1);
}
do {
    if ($result = $conn->store_result()) {
        $result->free();
    }
} while ($conn->more_results() && $conn->next_result());

function apiRequest($endpoint, $body = null) {
    $options = [
        'http' => [
            'method' => $body === null ? 'GET' : 'POST',
            'header' => "Content-Type: application/json\r\nUser-Agent: intranet localizacao importer/1.0\r\nAccept-Encoding: identity\r\n",
            'ignore_errors' => true,
            'timeout' => 45,
        ],
        'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
        ],
    ];
    if ($body !== null) {
        $options['http']['content'] = json_encode($body);
    }
    $response = file_get_contents('https://countriesnow.space/api/v0.1' . $endpoint, false, stream_context_create($options));
    if ($response === false) {
        throw new RuntimeException('Falha HTTP');
    }
    $payload = json_decode($response, true);
    if (!is_array($payload) || !empty($payload['error'])) {
        throw new RuntimeException($payload['msg'] ?? 'Resposta invalida da fonte');
    }
    return $payload['data'];
}

try {
    $countries = apiRequest('/countries/positions');
    $countryStmt = $conn->prepare('INSERT INTO paises (nome, nome_exibicao, codigo_iso2) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE nome_exibicao = VALUES(nome_exibicao), codigo_iso2 = VALUES(codigo_iso2), ativo = 1');
    $countryIdStmt = $conn->prepare('SELECT id FROM paises WHERE nome = ?');
    $stateStmt = $conn->prepare('INSERT INTO estados (pais_id, nome, nome_exibicao) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE nome_exibicao = VALUES(nome_exibicao), ativo = 1');
    $stateIdStmt = $conn->prepare('SELECT id FROM estados WHERE pais_id = ? AND nome = ?');
    $cityStmt = $conn->prepare('INSERT INTO cidades (estado_id, nome, nome_exibicao) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE nome_exibicao = VALUES(nome_exibicao), ativo = 1');

    $countryCount = 0;
    $stateCount = 0;
    $cityCount = 0;
    foreach ($countries as $country) {
        $countryName = trim((string)($country['name'] ?? ''));
        if ($countryName === '') {
            continue;
        }
        $countryDisplay = $countryName;
        $iso2 = strtoupper(trim((string)($country['iso2'] ?? '')));
        $countryStmt->bind_param('sss', $countryName, $countryDisplay, $iso2);
        $countryStmt->execute();
        $countryIdStmt->bind_param('s', $countryName);
        $countryIdStmt->execute();
        $countryId = (int)$countryIdStmt->get_result()->fetch_assoc()['id'];
        $countryCount++;

        try {
            $stateData = apiRequest('/countries/states', ['country' => $countryName]);
            $states = $stateData['states'] ?? [];
        } catch (Throwable $error) {
            echo "Aviso: estados indisponiveis para {$countryName}: {$error->getMessage()}\n";
            continue;
        }

        foreach ($states as $state) {
            $stateName = trim((string)($state['name'] ?? ''));
            if ($stateName === '') {
                continue;
            }
            $stateDisplay = $stateName;
            $stateStmt->bind_param('iss', $countryId, $stateName, $stateDisplay);
            $stateStmt->execute();
            $stateIdStmt->bind_param('is', $countryId, $stateName);
            $stateIdStmt->execute();
            $stateId = (int)$stateIdStmt->get_result()->fetch_assoc()['id'];
            $stateCount++;

            try {
                $cityData = apiRequest('/countries/state/cities', ['country' => $countryName, 'state' => $stateName]);
            } catch (Throwable $error) {
                echo "Aviso: cidades indisponiveis para {$countryName}/{$stateName}: {$error->getMessage()}\n";
                continue;
            }
            foreach ((array)$cityData as $cityName) {
                $cityName = trim((string)$cityName);
                if ($cityName === '') {
                    continue;
                }
                $cityDisplay = $cityName;
                $cityStmt->bind_param('iss', $stateId, $cityName, $cityDisplay);
                $cityStmt->execute();
                $cityCount++;
            }
        }
        echo "Importado: {$countryName}\n";
    }
    echo "Concluido: {$countryCount} paises, {$stateCount} estados, {$cityCount} cidades processados.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Erro na importacao: {$error->getMessage()}\n");
    exit(1);
}

$conn->close();
