<?php

declare(strict_types=1);

function isEmployeeSourceReferenceMode(): bool
{
    $sourceMode = strtolower(trim(appEnv('EMPLOYEE_SOURCE_MODE', 'reference')));

    return appIsLocalEnvironment() && $sourceMode === 'reference';
}

function getReferenceEmployeeSourceRecords(): array
{
    return [
        'Principal' => [
            [
                'cpf' => '00000000001',
                'matricula' => 'REF-PRIMARY-0001',
                'nome' => 'Registro Local Principal',
                'cargo' => 'Cargo de referência local',
                'email' => 'principal.reference@example.test',
                'estabelecimento' => 'Unidade local',
                'setor' => 'Operações de referência',
                'data_admissao' => '2025-01-01',
            ],
        ],
        'Complementar' => [
            [
                'cpf' => '00000000002',
                'matricula' => 'REF-SRC2-0001',
                'nome' => 'Registro Local Complementar',
                'cargo' => 'Cargo de referência local',
                'email' => 'secondary.reference@example.test',
                'estabelecimento' => 'Unidade local',
                'setor' => 'Operações de referência',
                'endereco' => 'Endereço local não operacional',
                'data_admissao' => null,
            ],
        ],
    ];
}

function findLatestSecondaryStaffXlsx(string $directory): string
{
    if (!is_dir($directory)) {
        throw new RuntimeException('A pasta configurada para as planilhas complementares não está acessível.');
    }

    try {
        $files = [];
        $directoryIterator = new RecursiveDirectoryIterator(
            $directory,
            FilesystemIterator::SKIP_DOTS
        );
        foreach (new RecursiveIteratorIterator($directoryIterator) as $entry) {
            if (!$entry->isFile()
                || strtolower($entry->getExtension()) !== 'xlsx'
                || str_starts_with($entry->getFilename(), '~$')
                || $entry->getSize() <= 0
            ) {
                continue;
            }

            $files[] = [
                'path' => $entry->getPathname(),
                'name' => $entry->getFilename(),
                'modified' => $entry->getMTime(),
            ];
        }
    } catch (UnexpectedValueException $exception) {
        throw new RuntimeException('Não foi possível pesquisar a pasta configurada para as planilhas complementares.', 0, $exception);
    }

    if ($files === []) {
        throw new RuntimeException('Nenhuma planilha XLSX válida foi encontrada na pasta configurada para a fonte complementar.');
    }

    usort($files, static function (array $left, array $right): int {
        $modifiedOrder = $right['modified'] <=> $left['modified'];
        return $modifiedOrder !== 0 ? $modifiedOrder : strnatcasecmp($right['name'], $left['name']);
    });

    return $files[0]['path'];
}

function getSecondaryStaffXlsxMetadata(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('A planilha complementar mais recente não está acessível para leitura.');
    }

    $size = filesize($path);
    $modified = filemtime($path);
    if ($size === false || $size <= 0 || $modified === false) {
        throw new RuntimeException('Não foi possível identificar o tamanho e a data da planilha complementar mais recente.');
    }

    return [
        'path' => $path,
        'name' => basename($path),
        'size' => $size,
        'modified' => $modified,
    ];
}

function getUploadedSecondaryStaffXlsxMetadata(array $upload): array
{
    $uploadError = (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadError !== UPLOAD_ERR_OK) {
        $message = $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
            ? 'A planilha enviada excede o limite de tamanho permitido.'
            : 'NÃ£o foi possÃ­vel receber a planilha enviada.';
        throw new RuntimeException($message);
    }

    $name = basename((string)($upload['name'] ?? ''));
    if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'xlsx') {
        throw new RuntimeException('Envie uma planilha no formato .xlsx.');
    }

    $temporaryPath = (string)($upload['tmp_name'] ?? '');
    if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
        throw new RuntimeException('O arquivo enviado nÃ£o passou pela validaÃ§Ã£o de upload.');
    }

    $metadata = getSecondaryStaffXlsxMetadata($temporaryPath);
    if ($metadata['size'] > 20 * 1024 * 1024) {
        throw new RuntimeException('A planilha enviada excede o limite de 20 MB.');
    }
    $metadata['name'] = $name;

    return $metadata;
}

function normalizeRhStaffCsvValue(?string $value): string
{
    $value = trim((string)$value);
    if ($value !== '' && str_starts_with($value, "\xEF\xBB\xBF")) {
        $value = substr($value, 3);
    }
    if ($value !== '' && !mb_check_encoding($value, 'UTF-8')) {
        $value = mb_convert_encoding($value, 'UTF-8', ['Windows-1252', 'ISO-8859-1']);
    }

    return trim(str_replace(["\r", "\n"], ' ', $value));
}

function readRhStaffCsv(string $path, ?array &$stats = null): array
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('Não foi possível abrir o arquivo de funcionários do RH.');
    }

    try {
        $header = fgetcsv($handle, 0, ';');
        if ($header === false || count($header) < 29) {
            throw new RuntimeException('O arquivo de funcionários do RH está vazio ou tem formato inválido.');
        }

        $header = array_map(
            static fn($value): string => normalizeRhStaffCsvValue((string)$value),
            $header
        );
        foreach (['CPF', 'Matrícula', 'Nome'] as $requiredHeader) {
            if (!in_array($requiredHeader, $header, true)) {
                throw new RuntimeException('O arquivo de funcionários do RH não contém as colunas esperadas.');
            }
        }

        $rows = [];
        $rowsWithData = 0;
        $skippedRows = 0;
        while (($row = fgetcsv($handle, 0, ';')) !== false) {
            if (count(array_filter($row, static fn($value): bool => trim((string)$value) !== '')) === 0) {
                continue;
            }
            $rowsWithData++;
            if (count($row) < 29) {
                $skippedRows++;
                continue;
            }

            $cpf = preg_replace('/\D+/', '', normalizeRhStaffCsvValue($row[2] ?? '')) ?? '';
            $matricula = normalizeRhStaffCsvValue($row[4] ?? '');
            $nome = normalizeRhStaffCsvValue($row[5] ?? '');
            if (strlen($cpf) !== 11 || $matricula === '' || $nome === '') {
                $skippedRows++;
                continue;
            }

            $admissionDate = normalizeRhStaffCsvValue($row[16] ?? '');
            $date = $admissionDate === '' ? false : DateTime::createFromFormat('!d/m/Y', $admissionDate);
            $dateErrors = DateTime::getLastErrors();
            if ($date === false || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
                $admissionDate = null;
            } else {
                $admissionDate = $date->format('Y-m-d');
            }

            $rows[] = [
                'cpf' => $cpf,
                'matricula' => $matricula,
                'nome' => $nome,
                'cargo' => normalizeRhStaffCsvValue($row[7] ?? ''),
                'email' => strtolower(normalizeRhStaffCsvValue($row[8] ?? '')),
                'estabelecimento' => normalizeRhStaffCsvValue($row[12] ?? ''),
                'setor' => normalizeRhStaffCsvValue($row[14] ?? ''),
                'data_admissao' => $admissionDate,
            ];
        }

        if ($stats !== null) {
            $stats = [
                'rows_with_data' => $rowsWithData,
                'valid_rows' => count($rows),
                'skipped_rows' => $skippedRows,
            ];
        }

        return $rows;
    } finally {
        fclose($handle);
    }
}

function normalizeSecondaryStaffHeader(string $value): string
{
    $value = mb_strtolower(normalizeRhStaffCsvValue($value), 'UTF-8');
    $value = strtr($value, [
        'á' => 'a', 'â' => 'a', 'ã' => 'a', 'à' => 'a',
        'é' => 'e', 'ê' => 'e', 'è' => 'e',
        'í' => 'i', 'î' => 'i', 'ì' => 'i',
        'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ò' => 'o',
        'ú' => 'u', 'û' => 'u', 'ù' => 'u',
        'ç' => 'c',
    ]);

    return preg_replace('/[^a-z0-9]+/', '', $value) ?? '';
}

function readSecondaryStaffXlsx(string $path, ?array &$stats = null): array
{
    try {
        if (!class_exists(PharData::class)) {
            throw new RuntimeException('A leitura de planilhas XLSX requer suporte Phar no PHP.');
        }

        $archive = new PharData($path);
        $workbook = @simplexml_load_string($archive['xl/workbook.xml']->getContent(), SimpleXMLElement::class, LIBXML_NONET);
        $relationships = @simplexml_load_string(
            $archive['xl/_rels/workbook.xml.rels']->getContent(),
            SimpleXMLElement::class,
            LIBXML_NONET
        );
        if ($workbook === false || $relationships === false) {
            throw new RuntimeException('A planilha XLSX complementar está corrompida.');
        }

        $sheetNodes = $workbook->xpath('//*[local-name()="sheet"]');
        if (!$sheetNodes) {
            throw new RuntimeException('A planilha XLSX complementar não contém páginas de dados.');
        }
        $sheetRelationship = $sheetNodes[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
        $relationshipId = (string)($sheetRelationship['id'] ?? '');
        $sheetTarget = '';
        foreach ($relationships->xpath('//*[local-name()="Relationship"]') ?: [] as $relationship) {
            if ((string)$relationship['Id'] === $relationshipId) {
                $sheetTarget = (string)$relationship['Target'];
                break;
            }
        }
        if ($sheetTarget === '') {
            throw new RuntimeException('Não foi possível localizar a primeira página da planilha complementar.');
        }
        $sheetPath = ltrim($sheetTarget, '/');
        if (!str_starts_with($sheetPath, 'xl/')) {
            $sheetPath = 'xl/' . $sheetPath;
        }
        $worksheet = @simplexml_load_string($archive[$sheetPath]->getContent(), SimpleXMLElement::class, LIBXML_NONET);
        if ($worksheet === false) {
            throw new RuntimeException('Não foi possível ler a primeira página da planilha complementar.');
        }

        $sharedStrings = [];
        if (isset($archive['xl/sharedStrings.xml'])) {
            $sharedStringXml = @simplexml_load_string(
                $archive['xl/sharedStrings.xml']->getContent(),
                SimpleXMLElement::class,
                LIBXML_NONET
            );
            if ($sharedStringXml === false) {
                throw new RuntimeException('A lista de textos da planilha complementar está corrompida.');
            }
            foreach ($sharedStringXml->xpath('//*[local-name()="si"]') ?: [] as $sharedString) {
                $text = '';
                foreach ($sharedString->xpath('.//*[local-name()="t"]') ?: [] as $textNode) {
                    $text .= (string)$textNode;
                }
                $sharedStrings[] = $text;
            }
        }

        $cellValue = static function (SimpleXMLElement $cell) use ($sharedStrings): string {
            $type = (string)$cell['t'];
            if ($type === 'inlineStr') {
                $text = '';
                foreach ($cell->xpath('.//*[local-name()="t"]') ?: [] as $textNode) {
                    $text .= (string)$textNode;
                }
                return $text;
            }

            $valueNodes = $cell->xpath('./*[local-name()="v"]');
            $value = $valueNodes ? (string)$valueNodes[0] : '';
            if ($type === 's') {
                return $sharedStrings[(int)$value] ?? '';
            }

            return $value;
        };
        $columnIndex = static function (string $cellReference): int {
            preg_match('/^[A-Z]+/i', $cellReference, $matches);
            $index = 0;
            foreach (str_split(strtoupper($matches[0] ?? '')) as $letter) {
                $index = ($index * 26) + ord($letter) - ord('A') + 1;
            }

            return max(0, $index - 1);
        };

        $rows = $worksheet->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') ?: [];
        if ($rows === []) {
            throw new RuntimeException('A planilha XLSX complementar está vazia.');
        }
        $requiredHeaders = ['cpf', 'matricula', 'nome', 'cargo', 'setor'];
        $header = [];
        $headerRowIndex = null;
        foreach (array_slice($rows, 0, 50, true) as $rowIndex => $row) {
            $candidateHeader = [];
            foreach ($row->xpath('./*[local-name()="c"]') ?: [] as $cell) {
                $candidateHeader[$columnIndex((string)$cell['r'])] = normalizeSecondaryStaffHeader($cellValue($cell));
            }
            if (count(array_intersect($requiredHeaders, $candidateHeader)) === count($requiredHeaders)) {
                $header = $candidateHeader;
                $headerRowIndex = $rowIndex;
                break;
            }
        }
        if ($headerRowIndex === null) {
            throw new RuntimeException('O arquivo complementar deve conter as colunas Matrícula, CPF, Nome, Cargo e Setor.');
        }
        $headerIndexes = array_flip($header);
        $addressIndex = null;
        foreach (['endereco', 'enderecoresidencial', 'enderecoresidencia', 'enderecodapessoa', 'enderecocompleto', 'logradouro', 'residencia'] as $addressHeader) {
            if (array_key_exists($addressHeader, $headerIndexes)) {
                $addressIndex = $headerIndexes[$addressHeader];
                break;
            }
        }
        foreach ($requiredHeaders as $requiredHeader) {
            if (!array_key_exists($requiredHeader, $headerIndexes)) {
                throw new RuntimeException('O arquivo complementar deve conter as colunas Matrícula, CPF, Nome, Cargo e Setor.');
            }
        }

        $employees = [];
        $rowsWithData = 0;
        $skippedRows = 0;
        foreach (array_slice($rows, $headerRowIndex + 1) as $row) {
            $values = [];
            foreach ($row->xpath('./*[local-name()="c"]') ?: [] as $cell) {
                $values[$columnIndex((string)$cell['r'])] = $cellValue($cell);
            }
            if (count(array_filter($values, static fn(string $value): bool => trim($value) !== '')) === 0) {
                continue;
            }
            $rowsWithData++;
            $cpf = preg_replace('/\D+/', '', (string)($values[$headerIndexes['cpf']] ?? '')) ?? '';
            if (ctype_digit($cpf) && strlen($cpf) < 11) {
                $cpf = str_pad($cpf, 11, '0', STR_PAD_LEFT);
            }
            $matricula = normalizeRhStaffCsvValue((string)($values[$headerIndexes['matricula']] ?? ''));
            $nome = normalizeRhStaffCsvValue((string)($values[$headerIndexes['nome']] ?? ''));
            if (strlen($cpf) !== 11 || $matricula === '' || $nome === '') {
                $skippedRows++;
                continue;
            }

            $employees[] = [
                'cpf' => $cpf,
                'matricula' => $matricula,
                'nome' => $nome,
                'cargo' => normalizeRhStaffCsvValue((string)($values[$headerIndexes['cargo']] ?? '')),
                'email' => strtolower(normalizeRhStaffCsvValue((string)($values[$headerIndexes['email'] ?? -1] ?? ''))),
                'estabelecimento' => '',
                'setor' => normalizeRhStaffCsvValue((string)($values[$headerIndexes['setor']] ?? '')),
                'endereco' => $addressIndex === null
                    ? ''
                    : normalizeRhStaffCsvValue((string)($values[$addressIndex] ?? '')),
                'data_admissao' => null,
            ];
        }

        if ($stats !== null) {
            $stats = [
                'rows_with_data' => $rowsWithData,
                'valid_rows' => count($employees),
                'skipped_rows' => $skippedRows,
            ];
        }

        return $employees;
    } catch (Throwable $exception) {
        if ($exception instanceof RuntimeException) {
            throw $exception;
        }
        throw new RuntimeException('Não foi possível ler a planilha XLSX complementar. Verifique o arquivo e o acesso à pasta configurada.', 0, $exception);
    }
}

function rhStaffLogin(string $matricula): string
{
    return preg_replace('/[^a-zA-Z0-9_.-]/', '', trim($matricula)) ?? '';
}
