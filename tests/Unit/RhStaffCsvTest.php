<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/RhStaffCsv.php';

final class RhStaffCsvTest extends TestCase
{
    public function testFindsMostRecentlyModifiedSecondaryXlsxAndIgnoresTemporaryFiles(): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'secondary-files-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory));
        $olderDirectory = $directory . DIRECTORY_SEPARATOR . 'older';
        $newerDirectory = $directory . DIRECTORY_SEPARATOR . 'newer';
        self::assertTrue(mkdir($olderDirectory));
        self::assertTrue(mkdir($newerDirectory));
        $olderPath = $olderDirectory . DIRECTORY_SEPARATOR . 'funcionarios-antigos.xlsx';
        $newerPath = $newerDirectory . DIRECTORY_SEPARATOR . 'Lista Demonstrativa.xlsx';
        $temporaryPath = $directory . DIRECTORY_SEPARATOR . '~$planilha.xlsx';
        $unsupportedPath = $directory . DIRECTORY_SEPARATOR . 'nao-suportado.xls';

        try {
            file_put_contents($olderPath, 'old');
            file_put_contents($newerPath, 'new');
            file_put_contents($temporaryPath, 'locked');
            file_put_contents($unsupportedPath, 'legacy format');
            touch($olderPath, time() - 120);
            touch($newerPath, time() - 30);
            touch($temporaryPath, time());
            touch($unsupportedPath, time() + 30);

            self::assertSame($newerPath, findLatestSecondaryStaffXlsx($directory));
        } finally {
            foreach ([$olderPath, $newerPath, $temporaryPath, $unsupportedPath] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($olderDirectory);
            rmdir($newerDirectory);
            rmdir($directory);
        }
    }

    public function testFindLatestSecondaryXlsxReportsMissingDirectoryOrWorkbook(): void
    {
        $missingDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'secondary-missing-' . bin2hex(random_bytes(6));
        try {
            findLatestSecondaryStaffXlsx($missingDirectory);
            self::fail('Expected missing Secondary directory to raise an exception.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('pasta configurada', $exception->getMessage());
            self::assertStringNotContainsString($missingDirectory, $exception->getMessage());
        }

        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'secondary-empty-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory));
        try {
            file_put_contents($directory . DIRECTORY_SEPARATOR . 'readme.txt', 'no workbook');
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Nenhuma planilha XLSX válida');
            findLatestSecondaryStaffXlsx($directory);
        } finally {
            unlink($directory . DIRECTORY_SEPARATOR . 'readme.txt');
            rmdir($directory);
        }
    }

    public function testReturnsSecondaryWorkbookMetadataForChangeDetection(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'secondary-metadata-');
        self::assertNotFalse($path);
        file_put_contents($path, 'workbook contents');
        touch($path, time() - 10);

        try {
            $metadata = getSecondaryStaffXlsxMetadata($path);

            self::assertSame($path, $metadata['path']);
            self::assertSame(basename($path), $metadata['name']);
            self::assertSame(filesize($path), $metadata['size']);
            self::assertSame(filemtime($path), $metadata['modified']);
        } finally {
            unlink($path);
        }
    }

    public function testSecondaryWorkbookMetadataRejectsMissingFiles(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('não está acessível para leitura');
        getSecondaryStaffXlsxMetadata(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'missing-secondary-file.xlsx');
    }

    public function testUploadedSecondaryWorkbookRejectsUploadErrorsAndNonXlsxFiles(): void
    {
        try {
            getUploadedSecondaryStaffXlsxMetadata([
                'error' => UPLOAD_ERR_INI_SIZE,
                'name' => 'temporarios.xlsx',
            ]);
            self::fail('Expected an oversized upload to be rejected.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('limite de tamanho', $exception->getMessage());
        }

        try {
            getUploadedSecondaryStaffXlsxMetadata([
                'error' => UPLOAD_ERR_OK,
                'name' => 'temporarios.csv',
            ]);
            self::fail('Expected a non-XLSX file to be rejected.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('.xlsx', $exception->getMessage());
        }
    }

    public function testReadsValidRowsAndSkipsIncompleteRows(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'rh-staff-');
        self::assertNotFalse($path);

        $header = array_fill(0, 29, 'Campo');
        $header[2] = 'CPF';
        $header[4] = 'Matrícula';
        $header[5] = 'Nome';
        $row = array_fill(0, 29, '');
        $row[2] = '000.000.000-00';
        $row[4] = 'A-123';
        $row[5] = 'Funcionário de Teste';
        $row[7] = 'Analista';
        $row[8] = 'user@example.test';
        $row[12] = 'Unidade';
        $row[14] = 'Setor Teste';
        $row[16] = '21/10/2026';
        $invalidRow = array_fill(0, 29, '');
        $invalidRow[2] = 'CPF inválido';

        $contents = implode(';', $header) . "\r\n"
            . implode(';', $row) . "\r\n"
            . implode(';', $invalidRow) . "\r\n";
        file_put_contents($path, $contents);

        try {
            $stats = [];
            $employees = readRhStaffCsv($path, $stats);
        } finally {
            unlink($path);
        }

        self::assertCount(1, $employees);
        self::assertSame([
            'rows_with_data' => 2,
            'valid_rows' => 1,
            'skipped_rows' => 1,
        ], $stats);
        self::assertSame('00000000000', $employees[0]['cpf']);
        self::assertSame('A-123', $employees[0]['matricula']);
        self::assertSame('Setor Teste', $employees[0]['setor']);
        self::assertSame('2026-10-21', $employees[0]['data_admissao']);
        self::assertSame('A-123', rhStaffLogin(' A-123 '));
    }

    public function testReadsSecondaryXlsxUsingSharedStringsAndHeaderNames(): void
    {
        $path = $this->createSecondaryWorkbook(
            ['Matricula', 'Nome', 'Email', 'CPF', 'Cargo', 'Setor', 'Endereço Residencial'],
            [
                ['SRC2-42', 'Funcionário Teste', 'user@example.test', '00000078901', 'Técnico', 'Montagem', 'Rua A, 123'],
                ['SRC2-43', 'Ignorado', '', 'CPF inválido', 'Auxiliar', 'Montagem', 'Rua B'],
            ]
        );

        $stats = [];
        try {
            $employees = readSecondaryStaffXlsx($path, $stats);
        } finally {
            unlink($path);
        }

        self::assertSame([
            'rows_with_data' => 2,
            'valid_rows' => 1,
            'skipped_rows' => 1,
        ], $stats);
        self::assertCount(1, $employees);
        self::assertSame('00000078901', $employees[0]['cpf']);
        self::assertSame('SRC2-42', $employees[0]['matricula']);
        self::assertSame('Funcionário Teste', $employees[0]['nome']);
        self::assertSame('user@example.test', $employees[0]['email']);
        self::assertSame('Montagem', $employees[0]['setor']);
        self::assertSame('Rua A, 123', $employees[0]['endereco']);
        self::assertNull($employees[0]['data_admissao']);
    }

    public function testFindsRequiredHeadersAfterWorkbookTitleRows(): void
    {
        $path = $this->createSecondaryWorkbook(
            ['Matricula', 'Nome', 'CPF', 'Cargo', 'Setor'],
            [
                ['SRC2-84', 'Funcionário Teste', '00000078901', 'Técnico', 'Montagem'],
            ],
            [['Temporários da empresa'], ['Período', 'Novembro']]
        );

        try {
            $employees = readSecondaryStaffXlsx($path);
        } finally {
            unlink($path);
        }

        self::assertCount(1, $employees);
        self::assertSame('SRC2-84', $employees[0]['matricula']);
        self::assertSame('Montagem', $employees[0]['setor']);
    }

    public function testRejectsSecondaryXlsxMissingRequiredHeaders(): void
    {
        $path = $this->createSecondaryWorkbook(
            ['CPF', 'Matricula', 'Nome', 'Cargo'],
            []
        );

        try {
            $this->expectException(RuntimeException::class);
            readSecondaryStaffXlsx($path);
        } finally {
            unlink($path);
        }
    }

    private function createSecondaryWorkbook(array $headers, array $rows, array $leadingRows = []): string
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'secondary-xlsx-');
        self::assertNotFalse($temporaryPath);
        unlink($temporaryPath);
        $path = $temporaryPath . '.xlsx';

        $strings = [];
        foreach (array_merge($leadingRows, [$headers], $rows) as $row) {
            $strings = array_merge($strings, $row);
        }
        $sharedStringsXml = '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="'
            . count($strings) . '" uniqueCount="' . count($strings) . '">';
        foreach ($strings as $string) {
            $sharedStringsXml .= '<si><t>' . htmlspecialchars((string)$string, ENT_XML1, 'UTF-8') . '</t></si>';
        }
        $sharedStringsXml .= '</sst>';

        $worksheetXml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        $allRows = array_merge($leadingRows, [$headers], $rows);
        $sharedStringIndex = 0;
        foreach ($allRows as $rowIndex => $row) {
            $worksheetXml .= '<row r="' . ($rowIndex + 1) . '">';
            foreach ($row as $columnIndex => $_value) {
                $column = '';
                for ($number = $columnIndex + 1; $number > 0; $number = intdiv($number - 1, 26)) {
                    $column = chr(65 + (($number - 1) % 26)) . $column;
                }
                $worksheetXml .= '<c r="' . $column . ($rowIndex + 1) . '" t="s"><v>'
                    . $sharedStringIndex++ . '</v></c>';
            }
            $worksheetXml .= '</row>';
        }
        $worksheetXml .= '</sheetData></worksheet>';

        $archive = new PharData($path, 0, null, Phar::ZIP);
        $archive->addFromString(
            'xl/workbook.xml',
            '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Temporarios" sheetId="1" r:id="rId1"/></sheets></workbook>'
        );
        $archive->addFromString(
            'xl/_rels/workbook.xml.rels',
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>'
        );
        $archive->addFromString('xl/sharedStrings.xml', $sharedStringsXml);
        $archive->addFromString('xl/worksheets/sheet1.xml', $worksheetXml);
        unset($archive);

        return $path;
    }
}
