<?php

declare(strict_types=1);

/**
 * Build a continuous global protocol sequence for a mixed list of request items.
 *
 * Each item must include at least: 'id' (int), 'tipo' (string), 'data' (datetime string).
 * The function sorts items by date asc then id asc and returns an array mapping original
 * keys to sequential protocol numbers starting at 1.
 *
 * @param array<int,array{ id:int, tipo:string, data:string }>|array $items
 * @return array<int,int> // protocol sequence keyed by original numeric index
 */
function buildGlobalProtocolSequence(array $items): array
{
    $indexed = [];
    foreach ($items as $k => $item) {
        $id = (int)($item['id'] ?? 0);
        $tipo = (string)($item['tipo'] ?? '');
        $date = $item['data'] ?? ($item['created_at'] ?? null) ?? null;
        $ts = $date !== null ? strtotime((string)$date) : PHP_INT_MAX;
        $indexed[] = ['orig_index' => $k, 'id' => $id, 'tipo' => $tipo, 'ts' => $ts, 'date' => $date];
    }

    usort($indexed, static function ($a, $b) {
        if ($a['ts'] === $b['ts']) {
            return $a['id'] <=> $b['id'];
        }
        return $a['ts'] <=> $b['ts'];
    });

    $seq = [];
    $counter = 1;
    foreach ($indexed as $row) {
        $seq[$row['orig_index']] = $counter++;
    }

    return $seq;
}
