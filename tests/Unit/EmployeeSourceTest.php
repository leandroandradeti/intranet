<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/RhStaffCsv.php';
require_once __DIR__ . '/../../includes/EmployeeSource.php';
require_once __DIR__ . '/../../includes/AppConfig.php';

final class EmployeeSourceTest extends TestCase
{
    public function testReferenceModeIsLocalOnlyAndCanBeDisabled(): void
    {
        $originalAppEnv = getenv('APP_ENV');
        $originalSourceMode = getenv('EMPLOYEE_SOURCE_MODE');
        $hadHttpHost = array_key_exists('HTTP_HOST', $_SERVER);
        $originalHttpHost = $_SERVER['HTTP_HOST'] ?? null;

        try {
            $_SERVER['HTTP_HOST'] = '127.0.0.1';
            putenv('APP_ENV=production');
            putenv('EMPLOYEE_SOURCE_MODE=reference');
            self::assertFalse(isEmployeeSourceReferenceMode());

            putenv('APP_ENV=local');
            self::assertTrue(isEmployeeSourceReferenceMode());

            putenv('EMPLOYEE_SOURCE_MODE');
            self::assertTrue(isEmployeeSourceReferenceMode());

            putenv('EMPLOYEE_SOURCE_MODE=files');
            self::assertFalse(isEmployeeSourceReferenceMode());
        } finally {
            $originalAppEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $originalAppEnv);
            $originalSourceMode === false
                ? putenv('EMPLOYEE_SOURCE_MODE')
                : putenv('EMPLOYEE_SOURCE_MODE=' . $originalSourceMode);
            if ($hadHttpHost) {
                $_SERVER['HTTP_HOST'] = $originalHttpHost;
            } else {
                unset($_SERVER['HTTP_HOST']);
            }
        }
    }

    public function testReferenceEmployeeRecordsAreSeparatedBySource(): void
    {
        $records = getReferenceEmployeeSourceRecords();
        self::assertSame(['Principal', 'Complementar'], array_keys($records));

        $matriculas = [];
        $cpfs = [];
        foreach ($records as $sourceRecords) {
            self::assertCount(1, $sourceRecords);
            foreach ($sourceRecords as $record) {
                self::assertStringContainsString('REF-', $record['matricula']);
                self::assertStringEndsWith('@example.test', $record['email']);
                self::assertSame(11, strlen($record['cpf']));
                $matriculas[] = $record['matricula'];
                $cpfs[] = $record['cpf'];
            }
        }

        self::assertCount(count(array_unique($matriculas)), $matriculas);
        self::assertCount(count(array_unique($cpfs)), $cpfs);
    }

    public function testSourceIdsAreStableAndLoginsAvoidCrossSourceCollisions(): void
    {
        self::assertSame(1, employeeSourceId('Principal'));
        self::assertSame(2, employeeSourceId('Complementar'));
        self::assertSame('A-123', employeeSourceLogin('A-123', EMPLOYEE_SOURCE_PRIMARY));
        self::assertSame('SRC2-A-123', employeeSourceLogin('A-123', EMPLOYEE_SOURCE_SECONDARY));
        self::assertSame('', employeeSourceLogin('!@#', EMPLOYEE_SOURCE_SECONDARY));
    }

    public function testDailyScanDetectsPrimaryChangesEvenWhenSecondaryIsUnchanged(): void
    {
        $lastScan = [
            'arquivo_path' => 'C:\\reference-data\\secondary\\temporarios.xlsx',
            'arquivo_tamanho' => 1200,
            'arquivo_modificado' => 100,
            'primary_path' => 'C:\\reference-data\\principal\\employees.csv',
            'primary_size' => 5000,
            'primary_modified' => 200,
            'primary_terminated_path' => 'C:\\reference-data\\principal\\terminated.csv',
            'primary_terminated_size' => 800,
            'primary_terminated_modified' => 150,
        ];
        $currentFiles = [
            'Principal' => [
                'path' => 'C:\\reference-data\\principal\\employees.csv',
                'size' => 5000,
                'modified' => 200,
            ],
            'Complementar' => [
                'path' => 'C:\\reference-data\\secondary\\temporarios.xlsx',
                'size' => 1200,
                'modified' => 100,
            ],
            'Principal desligados' => [
                'path' => 'C:\\reference-data\\principal\\terminated.csv',
                'size' => 800,
                'modified' => 151,
            ],
        ];

        self::assertSame(['Principal desligados'], employeeSourceFilesNeedingScan($lastScan, $currentFiles));
        self::assertSame(['Principal', 'Complementar', 'Principal desligados'], employeeSourceFilesNeedingScan(null, $currentFiles));
        self::assertSame([], employeeSourceFilesNeedingScan($lastScan, [
            'Principal' => [
                'path' => 'C:\\reference-data\\principal\\employees.csv',
                'size' => 5000,
                'modified' => 200,
            ],
            'Complementar' => [
                'path' => 'C:\\reference-data\\secondary\\temporarios.xlsx',
                'size' => 1200,
                'modified' => 100,
            ],
            'Principal desligados' => [
                'path' => 'C:\\reference-data\\principal\\terminated.csv',
                'size' => 800,
                'modified' => 150,
            ],
        ]));
    }

    public function testUnknownSourceCannotBeMappedToAnIdOrLogin(): void
    {
        $this->expectException(InvalidArgumentException::class);
        employeeSourceId('Outra');
    }

    public function testPrimarySourceTakesPrecedenceOverSecondaryForDuplicateEmployees(): void
    {
        self::assertTrue(employeeSourceTakesPrecedence(EMPLOYEE_SOURCE_PRIMARY, EMPLOYEE_SOURCE_SECONDARY));
        self::assertFalse(employeeSourceTakesPrecedence(EMPLOYEE_SOURCE_SECONDARY, EMPLOYEE_SOURCE_PRIMARY));
        self::assertFalse(employeeSourceTakesPrecedence(EMPLOYEE_SOURCE_PRIMARY, EMPLOYEE_SOURCE_PRIMARY));
    }

    public function testFindsOnlyActiveEmployeesAbsentFromBothSources(): void
    {
        $sourceMatriculas = employeeSourceMatriculaIndex(
            [['matricula' => 'A-001']],
            [['matricula' => 'B-001']]
        );
        $missing = findActiveEmployeeUsersMissingFromSources([
            ['id' => 1, 'ativo' => 1, 'funcionario' => 1, 'matricula' => ' a-001 '],
            ['id' => 2, 'ativo' => 1, 'funcionario' => 1, 'matricula' => 'A-002'],
            ['id' => 3, 'ativo' => 0, 'funcionario' => 1, 'matricula' => 'A-003'],
            ['id' => 4, 'ativo' => 1, 'funcionario' => 0, 'matricula' => 'B-001'],
            ['id' => 5, 'ativo' => 1, 'funcionario' => 1, 'matricula' => ''],
        ], $sourceMatriculas);

        self::assertSame([2, 5], array_column($missing, 'id'));
    }

    public function testTerminatedMatriculaMatchesOnlyActiveEmployeeUsers(): void
    {
        $users = [
            ['id' => 1, 'ativo' => 1, 'funcionario' => 1, 'matricula' => ' A-001 '],
            ['id' => 2, 'ativo' => 0, 'funcionario' => 1, 'matricula' => 'A-001'],
            ['id' => 3, 'ativo' => 1, 'funcionario' => 0, 'matricula' => 'A-001'],
            ['id' => 4, 'ativo' => 1, 'funcionario' => 1, 'matricula' => 'A-002'],
        ];

        self::assertSame([1], array_column(findActiveUsersForTerminatedMatricula($users, 'a-001'), 'id'));
        self::assertSame([], findActiveUsersForTerminatedMatricula($users, ''));
    }

    public function testPrimaryMatriculaPromotionRequiresSameCpfAndDifferentMatricula(): void
    {
        self::assertTrue(shouldPromoteUserToPrimaryMatricula(
            EMPLOYEE_SOURCE_PRIMARY,
            '000.000.000-00',
            '00000000000',
            '1346',
            '26263'
        ));
        self::assertFalse(shouldPromoteUserToPrimaryMatricula(
            EMPLOYEE_SOURCE_SECONDARY,
            '00000078901',
            '00000078901',
            '1346',
            '26263'
        ));
        self::assertFalse(shouldPromoteUserToPrimaryMatricula(
            EMPLOYEE_SOURCE_PRIMARY,
            '00000078901',
            '98765432100',
            '1346',
            '26263'
        ));
        self::assertFalse(shouldPromoteUserToPrimaryMatricula(
            EMPLOYEE_SOURCE_PRIMARY,
            '00000078901',
            '00000078901',
            '26263',
            '26263'
        ));
        self::assertFalse(shouldPromoteUserToPrimaryMatricula(
            EMPLOYEE_SOURCE_PRIMARY,
            '',
            '00000078901',
            '1346',
            '26263'
        ));
    }

    public function testPendingSecondaryDuplicateIsSupersededByPrimaryRecord(): void
    {
        $selection = selectEmployeeSourcePendingRecord([
            ['rh_fonte_id' => EMPLOYEE_SOURCE_SECONDARY, 'rh_matricula' => 'SRC2-1', 'origem' => 'Complementar | Geral'],
            ['rh_fonte_id' => EMPLOYEE_SOURCE_PRIMARY, 'rh_matricula' => 'Principal-1', 'origem' => 'Setor Principal'],
        ], EMPLOYEE_SOURCE_SECONDARY, 'SRC2-1');

        self::assertNull($selection['record']);
        self::assertTrue($selection['superseded']);
    }

    public function testPrimaryRefreshPromotesAnExistingSecondaryPendingRecord(): void
    {
        $secondaryPending = [
            'id' => 42,
            'rh_fonte_id' => EMPLOYEE_SOURCE_SECONDARY,
            'rh_matricula' => 'SRC2-1',
            'origem' => 'Complementar | Geral',
        ];
        $selection = selectEmployeeSourcePendingRecord(
            [$secondaryPending],
            EMPLOYEE_SOURCE_PRIMARY,
            'Principal-1'
        );

        self::assertSame($secondaryPending, $selection['record']);
        self::assertFalse($selection['superseded']);
    }

    public function testPrimarySourcePendingWithSameCpfWinsRegardlessOfRecordOrder(): void
    {
        $principalPending = [
            'id' => 7,
            'rh_fonte_id' => EMPLOYEE_SOURCE_PRIMARY,
            'rh_matricula' => 'Principal-1',
            'origem' => 'Setor Principal',
        ];
        $secondaryPending = [
            'id' => 42,
            'rh_fonte_id' => EMPLOYEE_SOURCE_SECONDARY,
            'rh_matricula' => 'SRC2-1',
            'origem' => 'Complementar | Geral',
        ];

        $selection = selectEmployeeSourcePendingRecord(
            [$secondaryPending, $principalPending],
            EMPLOYEE_SOURCE_SECONDARY,
            'SRC2-1'
        );

        self::assertNull($selection['record']);
        self::assertTrue($selection['superseded']);
    }

    public function testExactPrimaryPendingIsSelectedOverSecondaryDuplicate(): void
    {
        $principalPending = [
            'id' => 7,
            'rh_fonte_id' => EMPLOYEE_SOURCE_PRIMARY,
            'rh_matricula' => 'Principal-1',
            'origem' => 'Setor Principal',
        ];
        $secondaryPending = [
            'id' => 42,
            'rh_fonte_id' => EMPLOYEE_SOURCE_SECONDARY,
            'rh_matricula' => 'SRC2-1',
            'origem' => 'Complementar | Geral',
        ];

        $selection = selectEmployeeSourcePendingRecord(
            [$secondaryPending, $principalPending],
            EMPLOYEE_SOURCE_PRIMARY,
            'Principal-1'
        );

        self::assertSame($principalPending, $selection['record']);
        self::assertFalse($selection['superseded']);
    }
}
