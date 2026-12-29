<?php
// Atualiza somente o nome exibido dos países para português.
// O campo paises.nome continua sendo o identificador técnico original.
// Uso: C:\xampp\php\php.exe scripts/traduzir_paises_ptbr.php caminho\countries.json

require_once __DIR__ . '/cli-bootstrap.php';

$source = $argv[1] ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'countries-translations.json');
$json = is_file($source) ? file_get_contents($source) : false;
$data = $json === false ? null : json_decode($json, true);
if (!is_array($data)) {
    fwrite(STDERR, "Arquivo de traducoes invalido: {$source}\n");
    exit(1);
}

$conn = intranetDatabase();

$translations = [];
foreach ($data as $country) {
    $iso2 = strtoupper(trim((string)($country['cca2'] ?? '')));
    $translated = trim((string)($country['translations']['por']['common'] ?? ''));
    if ($iso2 !== '' && $translated !== '') {
        $translations[$iso2] = $translated;
    }
}

$update = $conn->prepare('UPDATE paises SET nome_exibicao = ? WHERE UPPER(codigo_iso2) = ?');
foreach ($translations as $iso2 => $translated) {
    $update->bind_param('ss', $translated, $iso2);
    $update->execute();
}
$update->close();

$result = $conn->query('SELECT COUNT(*) AS total FROM paises WHERE ativo = 1 AND (nome_exibicao IS NULL OR nome_exibicao = "" OR nome_exibicao = nome)');
$untranslated = (int)($result->fetch_assoc()['total'] ?? 0);
$result = $conn->query('SELECT COUNT(*) AS total FROM paises WHERE ativo = 1');
$total = (int)($result->fetch_assoc()['total'] ?? 0);

$conn->close();
echo "Paises atualizados: {$total}; sem traducao detectada: {$untranslated}.\n";
if ($untranslated > 0) exit(2);
