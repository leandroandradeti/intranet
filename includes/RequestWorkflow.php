<?php

declare(strict_types=1);

function isOptionalOvertimeBenefitWindowOpen(int $hour, int $minute = 0): bool
{
    return $hour < 14 || ($hour === 14 && $minute === 0);
}

function hasOptionalOvertimeBenefits(array $snacks, array $taxis): bool
{
    foreach ([$snacks, $taxis] as $benefits) {
        foreach ($benefits as $selected) {
            if (!empty($selected)) {
                return true;
            }
        }
    }

    return false;
}

function overtimeStatusAfterSupervisorApproval(bool $requiresAdministrativeReview): string
{
    return 'concluido';
}

function externalServiceStatusAfterSupervisorApproval(): string
{
    return 'aprovado_rh';
}

function overtimeWriteOffStatusAfterApproval(bool $requiresWriteOff): string
{
    return $requiresWriteOff ? 'pendente' : 'nao_aplicavel';
}

function overtimeApprovalType(string $approvedAt): string
{
    $date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $approvedAt, new DateTimeZone('America/Sao_Paulo'));
    if (!$date) {
        throw new InvalidArgumentException('Data de aprovação inválida para classificar a hora extra.');
    }

    $dayOfWeek = (int)$date->format('N');
    $afterThursdayNoon = $dayOfWeek === 4 && $date->format('H:i:s') > '12:00:00';

    return in_array($dayOfWeek, [5, 6, 7], true) || $afterThursdayNoon
        ? 'final_de_semana'
        : 'comum';
}

function overtimeEmailDispatchMode(string $approvedAt): string
{
    $date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $approvedAt, new DateTimeZone('America/Sao_Paulo'));
    if (!$date) {
        throw new InvalidArgumentException('Data de aprovação inválida para definir o envio.');
    }

    $dayOfWeek = (int)$date->format('N');
    $atOrBeforeNoon = $date->format('H:i:s') <= '12:00:00';
    $isConsolidationDay = in_array($dayOfWeek, [1, 2, 3, 4], true);

    return $isConsolidationDay && $atOrBeforeNoon
        ? 'consolidado_departamento'
        : 'individual_solicitante';
}
