<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/AppConfig.php';
appLoadEnvFile(dirname(__DIR__, 2) . '/.env');
$csvPath = appEnv('SECONDARY_STAFF_CSV_PATH', '');

if ($csvPath === '' || !is_file($csvPath)) {
    fwrite(STDERR, "Configure SECONDARY_STAFF_CSV_PATH com um CSV local de funcionários." . PHP_EOL);
    exit(1);
}

$handle = fopen($csvPath, 'rb');
if ($handle === false) {
    fwrite(STDERR, "Nao foi possivel abrir o arquivo CSV." . PHP_EOL);
    exit(1);
}

echo "Importador de RH: nenhum dado corporativo está incluído." . PHP_EOL;
while (($row = fgetcsv($handle)) !== false) {
    if (is_array($row) && count($row) >= 2) {
        echo implode(';', array_slice($row, 0, 2)) . PHP_EOL;
    }
}
fclose($handle);
