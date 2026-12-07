<?php

declare(strict_types=1);

namespace PdfLab;

/**
 * Détecte et reconstruit de vrais tableaux HTML (`<table>`) à partir des fragments texte/icônes
 * alignés en colonnes dans la sortie XML de Poppler (`pdftohtml -xml`).
 */
final class PdfTableDetector
{
    /**
     * Analyse les fragments d'une page, extrait les zones tabulaires structurées (>= 3 colonnes, >= 3 lignes),
     * et retourne à la fois les tableaux détectés et les fragments restants hors tableau.
     *
     * @param list<array<string, mixed>> $fragments
     * @return array{tables: list<array<string, mixed>>, remaining: list<array<string, mixed>>}
     */
    public static function extractTables(array $fragments): array
    {
        if (count($fragments) < 12) {
            return ['tables' => [], 'remaining' => $fragments];
        }

        // 1. Grouper les fragments par ligne visuelle (tolérance Y <= 6px) pour repérer les lignes multi-colonnes
        $indexed = [];
        foreach ($fragments as $idx => $frag) {
            $frag['_idx'] = $idx;
            $indexed[] = $frag;
        }
        usort($indexed, fn (array $a, array $b) => ($a['top'] <=> $b['top']) ?: ($a['left'] <=> $b['left']));

        $visualLines = [];
        foreach ($indexed as $frag) {
            $last = count($visualLines) - 1;
            if ($last >= 0 && abs($frag['top'] - $visualLines[$last]['top']) <= 6) {
                $visualLines[$last]['frags'][] = $frag;
                $visualLines[$last]['bottom'] = max($visualLines[$last]['bottom'], $frag['top'] + ($frag['height'] ?? 15));
            } else {
                $visualLines[] = [
                    'top' => $frag['top'],
                    'bottom' => $frag['top'] + ($frag['height'] ?? 15),
                    'frags' => [$frag],
                ];
            }
        }

        // 2. Identifier les "cellules" horizontales sur chaque ligne visuelle (gap >= 14px = nouvelle colonne)
        foreach ($visualLines as &$vl) {
            usort($vl['frags'], fn (array $a, array $b) => $a['left'] <=> $b['left']);
            $colStarts = [];
            $prevRight = null;
            foreach ($vl['frags'] as $f) {
                if ($prevRight === null || ($f['left'] - $prevRight) >= 12) {
                    $colStarts[] = $f['left'];
                }
                $prevRight = max($prevRight ?? 0, $f['left'] + ($f['width'] ?? 10));
            }
            $vl['col_starts'] = $colStarts;
            $vl['col_count'] = count($colStarts);
        }
        unset($vl);

        // 3. Repérer les zones continues contenant des lignes à >= 3 colonnes
        $tables = [];
        $usedFragIndices = [];
        $lineCount = count($visualLines);
        $i = 0;

        while ($i < $lineCount) {
            if ($visualLines[$i]['col_count'] < 3) {
                $i++;
                continue;
            }

            // Collecter les ancres de colonnes à partir de cette ligne et des lignes proches (fenêtre initiale)
            $startLine = $i;
            // Inclure une éventuelle ligne juste au-dessus (ex: "Impor-" à top=137 au-dessus de "Sujet | Territoire..." à top=145)
            if (
                $startLine > 0
                && ($visualLines[$startLine]['top'] - $visualLines[$startLine - 1]['top']) <= 18
                && ($visualLines[$startLine - 1]['frags'][0]['size'] ?? 15) <= 16
            ) {
                $startLine--;
            }

            // Étendre la zone vers le bas tant que les lignes restent proches (<= 48px) et dans le gabarit tabulaire
            $endLine = $i;
            $multiColLines = 1;
            for ($j = $i + 1; $j < $lineCount; $j++) {
                $gapY = $visualLines[$j]['top'] - $visualLines[$j - 1]['top'];
                if ($gapY > 48) {
                    break;
                }

                // Si une ligne entière dépasse 500px de large d'un seul bloc, c'est un paragraphe/titre hors tableau
                $hasWideSingleFrag = false;
                foreach ($visualLines[$j]['frags'] as $f) {
                    if (($f['width'] ?? 0) > 460 || ($f['size'] ?? 14) >= 19) {
                        $hasWideSingleFrag = true;
                        break;
                    }
                }
                if ($hasWideSingleFrag) {
                    break;
                }

                $endLine = $j;
                if ($visualLines[$j]['col_count'] >= 3) {
                    $multiColLines++;
                }
            }

            // Un vrai tableau doit comporter au moins 4 lignes multi-colonnes
            if ($multiColLines < 4) {
                $i = $endLine + 1;
                continue;
            }

            // Extraire tous les fragments de la zone [startLine .. endLine]
            $zoneFrags = [];
            for ($k = $startLine; $k <= $endLine; $k++) {
                foreach ($visualLines[$k]['frags'] as $f) {
                    $zoneFrags[] = $f;
                }
            }

            // 4. Découvrir les colonnes exactes (clustering des `left` fréquents, tolérance ±10px)
            $columns = self::discoverColumns($zoneFrags);
            if (count($columns) < 3) {
                $i = $endLine + 1;
                continue;
            }

            // 5. Grouper les fragments de la zone en vraies lignes logiques de tableau (<tr>)
            $builtTable = self::buildTableRows($zoneFrags, $columns);
            if ($builtTable !== null && count($builtTable['rows']) >= 2) {
                $tables[] = $builtTable;
                foreach ($zoneFrags as $f) {
                    $usedFragIndices[$f['_idx']] = true;
                }
            }

            $i = $endLine + 1;
        }

        // Retourner les fragments qui ne font PAS partie d'un tableau
        $remaining = [];
        foreach ($fragments as $idx => $frag) {
            if (!isset($usedFragIndices[$idx])) {
                $remaining[] = $frag;
            }
        }

        return [
            'tables' => $tables,
            'remaining' => $remaining,
        ];
    }

    /**
     * Regroupe les positions `left` les plus fréquentes pour trouver les X de début de chaque colonne.
     *
     * @param list<array<string, mixed>> $zoneFrags
     * @return list<int>
     */
    private static function discoverColumns(array $zoneFrags): array
    {
        // Ne retenir comme candidats d'ancres de colonnes que les fragments qui démarrent réellement une cellule
        // (soit en début de ligne, soit séparés du fragment précédent sur la même ligne par un espace >= 10px)
        $sorted = $zoneFrags;
        usort($sorted, fn (array $a, array $b) => (abs($a['top'] - $b['top']) <= 6) ? ($a['left'] <=> $b['left']) : ($a['top'] <=> $b['top']));

        $cellStartXs = [];
        $prevTop = null;
        $prevRight = null;
        foreach ($sorted as $f) {
            $sameLine = ($prevTop !== null && abs($f['top'] - $prevTop) <= 6);
            $gap = $sameLine ? ($f['left'] - ($prevRight ?? 0)) : 999;
            if (!$sameLine || $gap >= 10) {
                $cellStartXs[] = (int) $f['left'];
            }
            $prevTop = $f['top'];
            $prevRight = $sameLine ? max($prevRight ?? 0, $f['left'] + ($f['width'] ?? 10)) : ($f['left'] + ($f['width'] ?? 10));
        }

        $leftCounts = [];
        foreach ($cellStartXs as $x) {
            $matched = null;
            foreach (array_keys($leftCounts) as $anchor) {
                if (abs($x - $anchor) <= 12) {
                    $matched = $anchor;
                    break;
                }
            }
            if ($matched !== null) {
                $leftCounts[$matched]++;
            } else {
                $leftCounts[$x] = 1;
            }
        }

        // Conserver les ancres qui apparaissent au moins 3 fois
        $anchors = [];
        foreach ($leftCounts as $x => $cnt) {
            if ($cnt >= 3) {
                $anchors[] = (int) $x;
            }
        }
        sort($anchors);

        // Fusionner deux ancres trop proches (< 35px, ex: icône à 307 + texte à 326 dans la même colonne Importance!)
        $merged = [];
        foreach ($anchors as $x) {
            $lastIdx = count($merged) - 1;
            if ($lastIdx >= 0 && ($x - $merged[$lastIdx]) < 35) {
                continue;
            }
            $merged[] = $x;
        }

        return $merged;
    }

    /**
     * Découpe les fragments de la zone en rangées logiques (`<tr>`) et remplit chaque cellule (`<td>`).
     *
     * @param list<array<string, mixed>> $zoneFrags
     * @param list<int> $columns
     * @return array<string, mixed>|null
     */
    private static function buildTableRows(array $zoneFrags, array $columns): ?array
    {
        usort($zoneFrags, fn (array $a, array $b) => ($a['top'] <=> $b['top']) ?: ($a['left'] <=> $b['left']));

        $colCount = count($columns);
        $minTop = (int) $zoneFrags[0]['top'];

        // Regrouper en rangées logiques : un saut vertical > 21px par rapport au dernier `top` vu démarre une nouvelle rangée `<tr>`
        $rowBuckets = [];
        $currentBucket = [];
        $lastTop = null;

        foreach ($zoneFrags as $f) {
            $t = (int) $f['top'];
            if ($lastTop !== null && ($t - $lastTop) > 21) {
                if (!empty($currentBucket)) {
                    $rowBuckets[] = $currentBucket;
                }
                $currentBucket = [$f];
            } else {
                $currentBucket[] = $f;
            }
            $lastTop = $t;
        }
        if (!empty($currentBucket)) {
            $rowBuckets[] = $currentBucket;
        }

        if (count($rowBuckets) < 2) {
            return null;
        }

        $formattedRows = [];
        foreach ($rowBuckets as $bucket) {
            $cells = array_fill(0, $colCount, []);
            foreach ($bucket as $f) {
                $colIdx = self::resolveColumnIndex((int) $f['left'], $columns);

                // Cas particulier Poppler : deux cellules adjacentes fusionnées dans un même <text> par >= 2 espaces
                if (
                    $colIdx + 1 < $colCount
                    && empty($f['is_icon'])
                    && (($f['left'] + ($f['width'] ?? 0)) > ($columns[$colIdx + 1] + 20))
                    && preg_match('/\s{2,}/', (string) ($f['plain_raw'] ?? ''))
                ) {
                    $parts = preg_split('/\s{2,}/', trim((string) $f['html']), 2);
                    if (is_array($parts) && count($parts) === 2) {
                        $f1 = $f;
                        $f1['html'] = trim($parts[0]);
                        $f1['plain'] = trim(strip_tags($parts[0]));
                        $f2 = $f;
                        $f2['left'] = $columns[$colIdx + 1];
                        $f2['html'] = trim($parts[1]);
                        $f2['plain'] = trim(strip_tags($parts[1]));
                        $cells[$colIdx][] = $f1;
                        $cells[$colIdx + 1][] = $f2;
                        continue;
                    }
                }

                $cells[$colIdx][] = $f;
            }

            $rowHtmlCells = [];
            $rowPlainCells = [];
            foreach ($cells as $cellFrags) {
                [$cHtml, $cPlain] = self::joinCellFragments($cellFrags);
                $rowHtmlCells[] = $cHtml;
                $rowPlainCells[] = $cPlain;
            }

            // Ignorer une rangée entièrement vide
            if (implode('', $rowPlainCells) === '' && implode('', $rowHtmlCells) === '') {
                continue;
            }

            $formattedRows[] = [
                'html' => $rowHtmlCells,
                'plain' => $rowPlainCells,
            ];
        }

        if (count($formattedRows) < 2) {
            return null;
        }

        $headerRow = array_shift($formattedRows);

        return [
            'type' => 'table',
            'top' => $minTop,
            'headers' => array_map(fn (string $h) => strip_tags($h, '<img><strong><em>'), $headerRow['html']),
            'headers_plain' => $headerRow['plain'],
            'rows' => array_map(fn (array $r) => $r['html'], $formattedRows),
            'rows_plain' => array_map(fn (array $r) => $r['plain'], $formattedRows),
            'header_footer' => false,
        ];
    }

    /**
     * @param list<int> $columns
     */
    private static function resolveColumnIndex(int $left, array $columns): int
    {
        $best = 0;
        for ($c = 0; $c < count($columns); $c++) {
            if ($left >= ($columns[$c] - 14)) {
                $best = $c;
            }
        }
        return $best;
    }

    /**
     * Joint proprement les fragments d'une cellule en recollant les mots coupés avec tiret (ex: "Impor-" + "tance" -> "Importance").
     *
     * @param list<array<string, mixed>> $cellFrags
     * @return array{0: string, 1: string}
     */
    private static function joinCellFragments(array $cellFrags): array
    {
        if (empty($cellFrags)) {
            return ['', ''];
        }

        usort($cellFrags, fn (array $a, array $b) => (abs($a['top'] - $b['top']) <= 6) ? ($a['left'] <=> $b['left']) : ($a['top'] <=> $b['top']));

        $html = '';
        $plain = '';
        $prevTop = null;

        foreach ($cellFrags as $f) {
            $pieceHtml = trim((string) ($f['html'] ?? ''));
            $piecePlain = trim((string) ($f['plain'] ?? ''));

            if (!empty($f['is_icon'])) {
                $html .= ($html !== '' ? ' ' : '') . $pieceHtml;
                $prevTop = $f['top'];
                continue;
            }

            if ($piecePlain === '') {
                continue;
            }

            if (!empty($f['bold']) && stripos($pieceHtml, '<b>') === false && stripos($pieceHtml, '<strong>') === false) {
                $pieceHtml = "<strong>{$pieceHtml}</strong>";
            }

            $isNewLine = $prevTop !== null && abs($f['top'] - $prevTop) > 6;

            // Recoller les coupures de mots avec tiret en fin de ligne de cellule (si la suite commence par une minuscule)
            if ($isNewLine && str_ends_with($plain, '-') && preg_match('/^[a-zàâéèêëîïôùûç]/u', $piecePlain)) {
                $html = preg_replace('/-(<\/(strong|em|span|b)>)*$/', '$1', $html) . $pieceHtml;
                $plain = rtrim($plain, '-') . $piecePlain;
            } elseif ($html === '') {
                $html = $pieceHtml;
                $plain = $piecePlain;
            } elseif ($plain === '') {
                // Texte juste après une icône en début de cellule
                $html .= ' ' . $pieceHtml;
                $plain = $piecePlain;
            } else {
                $html .= ' ' . $pieceHtml;
                $plain .= ' ' . $piecePlain;
            }

            $prevTop = $f['top'];
        }

        return [
            trim((string) preg_replace('/\s+/', ' ', $html)),
            trim((string) preg_replace('/\s+/', ' ', $plain)),
        ];
    }
}
