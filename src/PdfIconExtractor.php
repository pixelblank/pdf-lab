<?php

declare(strict_types=1);

namespace PdfLab;

/**
 * Extrait en PNG transparent (2x Retina + Data URI Base64) les icônes et emojis couleur
 * exportés par Microsoft Word (SegoeUIEmoji, AppleColorEmoji, etc.) dont Poppler ne dispose pas de CMap Unicode.
 */
final class PdfIconExtractor
{
    /**
     * @param list<array{id: string, top: int, left: int, width: int, height: int}> $iconBoxes
     * @return array<string, array{filename: string, url: string, data_uri: string}>
     */
    public static function extractForPage(
        string $pdfPath,
        int $pageNum,
        int $xmlPageWidth,
        int $xmlPageHeight,
        array $iconBoxes,
        string $imagesDir,
        string $jobId,
        string $slug
    ): array {
        if (empty($iconBoxes) || !function_exists('imagecreatefrompng')) {
            return [];
        }

        // Rendre la page en PNG à ~2x la résolution XML (largeur ~1784px) pour des icônes ultra-nettes
        $scale = 2;
        $targetWidth = max(800, $xmlPageWidth * $scale);
        $tmpPrefix = sys_get_temp_dir() . '/pdflab_p_' . md5($pdfPath . '_' . $pageNum) . '_' . getmypid();
        $tmpPng = $tmpPrefix . '.png';

        $cmd = sprintf(
            'pdftoppm -png -f %d -l %d -scale-to-x %d -scale-to-y -1 -singlefile %s %s 2>/dev/null',
            $pageNum,
            $pageNum,
            $targetWidth,
            escapeshellarg($pdfPath),
            escapeshellarg($tmpPrefix)
        );
        shell_exec($cmd);

        if (!is_file($tmpPng)) {
            return [];
        }

        $pageImg = @imagecreatefrompng($tmpPng);
        @unlink($tmpPng);
        if (!$pageImg) {
            return [];
        }

        $imgW = imagesx($pageImg);
        $imgH = imagesy($pageImg);
        $scaleX = $imgW / max(1, $xmlPageWidth);
        $scaleY = $imgH / max(1, $xmlPageHeight);

        $results = [];
        $counter = 0;

        foreach ($iconBoxes as $box) {
            $counter++;
            $pad = 3;
            $x = max(0, (int) floor(($box['left'] - $pad) * $scaleX));
            $y = max(0, (int) floor(($box['top'] - $pad) * $scaleY));
            $w = min($imgW - $x, (int) ceil(($box['width'] + ($pad * 2)) * $scaleX));
            $h = min($imgH - $y, (int) ceil(($box['height'] + ($pad * 2)) * $scaleY));

            if ($w < 8 || $h < 8) {
                continue;
            }

            $crop = imagecreatetruecolor($w, $h);
            imagealphablending($crop, false);
            imagesavealpha($crop, true);
            $transparent = imagecolorallocatealpha($crop, 255, 255, 255, 127);
            imagefill($crop, 0, 0, $transparent);

            // Copier pixel par pixel en rendant le fond blanc pur transparent et en calculant la boîte utile (auto-trim)
            $minX = $w;
            $minY = $h;
            $maxX = -1;
            $maxY = -1;

            for ($cy = 0; $cy < $h; $cy++) {
                for ($cx = 0; $cx < $w; $cx++) {
                    $rgb = imagecolorat($pageImg, $x + $cx, $y + $cy);
                    $r = ($rgb >> 16) & 0xFF;
                    $g = ($rgb >> 8) & 0xFF;
                    $b = $rgb & 0xFF;

                    // Fond blanc / quasi-blanc -> transparent (avec léger anti-aliasing sur les bords)
                    if ($r >= 246 && $g >= 246 && $b >= 246) {
                        continue;
                    }

                    $alpha = 0;
                    if ($r >= 225 && $g >= 225 && $b >= 225) {
                        $avg = ($r + $g + $b) / 3;
                        $alpha = (int) min(120, max(0, round((($avg - 220) / 35) * 120)));
                    }

                    $col = imagecolorallocatealpha($crop, $r, $g, $b, $alpha);
                    imagesetpixel($crop, $cx, $cy, $col);

                    if ($alpha < 100) {
                        if ($cx < $minX) $minX = $cx;
                        if ($cy < $minY) $minY = $cy;
                        if ($cx > $maxX) $maxX = $cx;
                        if ($cy > $maxY) $maxY = $cy;
                    }
                }
            }

            // Si aucun pixel coloré trouvé (simple espace vide), ignorer
            if ($maxX < $minX || $maxY < $minY) {
                imagedestroy($crop);
                continue;
            }

            $trimW = ($maxX - $minX) + 1;
            $trimH = ($maxY - $minY) + 1;
            $final = imagecreatetruecolor($trimW + 2, $trimH + 2);
            imagealphablending($final, false);
            imagesavealpha($final, true);
            $trans2 = imagecolorallocatealpha($final, 255, 255, 255, 127);
            imagefill($final, 0, 0, $trans2);
            imagecopy($final, $crop, 1, 1, $minX, $minY, $trimW, $trimH);
            imagedestroy($crop);

            $fileName = sprintf('%s-icon-p%02d-%02d.png', $slug, $pageNum, $counter);
            $destPath = $imagesDir . '/' . $fileName;
            imagepng($final, $destPath, 9);
            imagedestroy($final);

            if (is_file($destPath)) {
                $b64 = base64_encode((string) file_get_contents($destPath));
                $results[$box['id']] = [
                    'filename' => $fileName,
                    'url' => "/jobs/{$jobId}/images/{$fileName}",
                    'data_uri' => 'data:image/png;base64,' . $b64,
                ];
            }
        }

        imagedestroy($pageImg);
        return $results;
    }
}
