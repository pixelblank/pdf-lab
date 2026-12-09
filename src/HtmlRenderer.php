<?php

declare(strict_types=1);

namespace PdfLab;

final class HtmlRenderer
{
    /**
     * Génère le code final (WordPress / Newsletter / Markdown) + l'aperçu HTML local (toujours visible même avant upload distant).
     *
     * @param array<string, mixed> $ast
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function render(array $ast, array $options = []): array
    {
        $profile = in_array($options['profile'] ?? 'wordpress', ['wordpress', 'newsletter', 'markdown'], true)
            ? (string) $options['profile']
            : 'wordpress';

        $includeImages = isset($options['include_images']) ? (bool) $options['include_images'] : true;
        $skipFirstImage = !empty($options['skip_first_image']);
        $imageFormat = ($options['image_format'] ?? 'original') === 'webp' ? 'webp' : 'original';
        $imageBaseUrl = rtrim(trim((string) ($options['image_base_url'] ?? '')), '/');
        $includeDownloadBox = isset($options['include_download_box'])
            ? (bool) $options['include_download_box']
            : ($profile === 'wordpress');
        $pdfPublicUrl = trim((string) ($options['pdf_public_url'] ?? ''));
        $accentColor = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($options['accent_color'] ?? ''))
            ? (string) $options['accent_color']
            : '#266D00';
        $stripHeadersFooters = isset($options['strip_headers_footers']) ? (bool) $options['strip_headers_footers'] : true;
        $includeTitle = isset($options['include_title']) ? (bool) $options['include_title'] : ($profile !== 'wordpress');
        $lockStyles = isset($options['lock_styles']) ? (bool) $options['lock_styles'] : true;
        $iconSize = max(10, min(48, (int) ($options['icon_size'] ?? 16)));

        // Index des images par index
        $imagesByIndex = [];
        foreach ($ast['images'] ?? [] as $img) {
            $imagesByIndex[(int) $img['index']] = $img;
        }

        $imagesUsed = [];
        $codeParts = [];
        $previewParts = [];

        $effectivePdfUrl = $pdfPublicUrl !== '' ? $pdfPublicUrl : (string) ($ast['pdf_url'] ?? '#');
        $pdfLabel = (string) ($ast['original_filename'] ?? 'document.pdf');
        $pageCount = (int) ($ast['page_count'] ?? 1);

        // Encadré de téléchargement du PDF original en tête (mode WordPress / Markdown)
        if ($includeDownloadBox) {
            if ($profile === 'markdown') {
                $codeParts[] = "> 📄 **Document PDF original ({$pageCount} pages) :** [Consulter ou télécharger {$pdfLabel}]({$effectivePdfUrl})\n";
            } else {
                $boxHtml = $this->renderDownloadBox($effectivePdfUrl, $pdfLabel, $pageCount, $accentColor);
                $codeParts[] = $boxHtml;
            }
            $previewParts[] = $this->renderDownloadBox((string) ($ast['pdf_url'] ?? '#'), $pdfLabel, $pageCount, $accentColor);
        }

        $seenFirstImage = false;
        $skippedMainTitle = false;

        foreach ($ast['blocks'] ?? [] as $block) {
            if ($stripHeadersFooters && !empty($block['header_footer'])) {
                continue;
            }

            $type = (string) ($block['type'] ?? '');

            if ($type === 'hr') {
                if ($profile === 'markdown') {
                    $codeParts[] = "---\n";
                } elseif ($profile === 'newsletter' || $lockStyles) {
                    $codeParts[] = '<hr style="border:0;border-top:1px solid #C0CBB8;margin:20px 0;">';
                } else {
                    $codeParts[] = '<hr />';
                }
                $previewParts[] = '<hr style="border:0;border-top:1px solid #C0CBB8;margin:20px 0;">';
                continue;
            }

            if ($type === 'image') {
                $imgIdx = (int) ($block['image_index'] ?? 0);
                if (!$includeImages || !isset($imagesByIndex[$imgIdx])) {
                    continue;
                }
                if (!$seenFirstImage) {
                    $seenFirstImage = true;
                    if ($skipFirstImage) {
                        continue;
                    }
                }

                $img = $imagesByIndex[$imgIdx];
                $fileName = $imageFormat === 'webp' ? $img['webp_filename'] : $img['original_filename'];
                $localUrl = $imageFormat === 'webp' ? $img['webp_url'] : $img['original_url'];
                $exportUrl = $imageBaseUrl !== '' ? ($imageBaseUrl . '/' . $fileName) : $localUrl;
                $maxW = min(680, max(240, (int) ($img['display_width'] ?? 580)));

                $imagesUsed[] = [
                    'filename' => $fileName,
                    'local_url' => $localUrl,
                    'export_url' => $exportUrl,
                ];

                if ($profile === 'markdown') {
                    $codeParts[] = "![]({$exportUrl})\n";
                } elseif ($profile === 'newsletter' || $lockStyles) {
                    $codeParts[] = '<div style="margin:18px 0;text-align:center;">'
                        . '<img src="' . htmlspecialchars($exportUrl, ENT_QUOTES, 'UTF-8') . '" alt="" loading="lazy" style="max-width:100%;width:' . min(640, $maxW) . 'px;height:auto;border-radius:12px;border:1px solid #E4EAE0;display:inline-block;">'
                        . '</div>';
                } else {
                    $codeParts[] = '<figure class="wp-block-image aligncenter">'
                        . '<img src="' . htmlspecialchars($exportUrl, ENT_QUOTES, 'UTF-8') . '" alt="" loading="lazy" style="max-width:100%;height:auto;border-radius:12px;">'
                        . '</figure>';
                }

                $previewParts[] = '<figure style="margin: 18px 0; text-align: center;">'
                    . '<img src="' . htmlspecialchars($localUrl, ENT_QUOTES, 'UTF-8') . '" alt="" style="max-width: 100%; width: ' . $maxW . 'px; height: auto; border-radius: 12px; border: 1px solid #E4EAE0; display: inline-block;">'
                    . '</figure>';
                continue;
            }

            if ($type === 'h2') {
                if (!$includeTitle && !$skippedMainTitle) {
                    $skippedMainTitle = true;
                    continue;
                }
                $html = (string) $block['html'];
                $plain = (string) $block['plain'];

                if ($profile === 'markdown') {
                    $codeParts[] = "## {$plain}\n";
                } elseif ($profile === 'newsletter' || $lockStyles) {
                    $codeParts[] = '<h2 style="font-size:22px;font-weight:800;color:' . $accentColor . ';margin:22px 0 10px 0;line-height:1.3;text-transform:none;letter-spacing:normal;">' . $html . '</h2>';
                } else {
                    $codeParts[] = '<h2>' . $html . '</h2>';
                }
                $previewParts[] = '<h2 style="font-size: 22px; font-weight: 800; color: ' . $accentColor . '; margin: 22px 0 12px 0; line-height: 1.3;">' . $html . '</h2>';
                continue;
            }

            if ($type === 'h3') {
                $html = (string) $block['html'];
                $plain = (string) $block['plain'];
                $color = (!empty($block['color']) && $block['color'] !== '#000000' && $block['color'] !== '#131E11')
                    ? (string) $block['color']
                    : $accentColor;

                if ($profile === 'markdown') {
                    $codeParts[] = "### {$plain}\n";
                } elseif ($profile === 'newsletter' || $lockStyles) {
                    $codeParts[] = '<h3 style="font-size:17px;font-weight:700;color:' . htmlspecialchars($color, ENT_QUOTES, 'UTF-8') . ';margin:20px 0 8px 0;line-height:1.35;text-transform:none;letter-spacing:normal;">' . $html . '</h3>';
                } else {
                    $codeParts[] = '<h3>' . strip_tags($html, '<a><em><strong><img>') . '</h3>';
                }
                $previewParts[] = '<h3 style="font-size: 17px; font-weight: 700; color: ' . htmlspecialchars($color, ENT_QUOTES, 'UTF-8') . '; margin: 20px 0 8px 0; line-height: 1.35;">' . $html . '</h3>';
                continue;
            }

            if ($type === 'table') {
                $headers = $block['headers'] ?? [];
                $rows = $block['rows'] ?? [];
                if (empty($headers) && empty($rows)) {
                    continue;
                }

                $tableStyledHtml = $this->renderStyledTableHtml($headers, $rows, $accentColor);
                $previewParts[] = $tableStyledHtml;

                if ($profile === 'markdown') {
                    $hPlain = array_map(fn (string $c) => str_replace('|', '\|', $this->inlineHtmlToMarkdown($c)), $headers);
                    $sep = array_fill(0, count($hPlain), '---');
                    $mdRows = [
                        '| ' . implode(' | ', $hPlain) . ' |',
                        '| ' . implode(' | ', $sep) . ' |',
                    ];
                    foreach ($rows as $row) {
                        $rPlain = array_map(fn (string $c) => str_replace('|', '\|', $this->inlineHtmlToMarkdown($c)), $row);
                        $mdRows[] = '| ' . implode(' | ', $rPlain) . ' |';
                    }
                    $codeParts[] = implode("\n", $mdRows) . "\n";
                } elseif ($profile === 'newsletter' || $lockStyles) {
                    $codeParts[] = $tableStyledHtml;
                } else {
                    $thead = '<thead><tr>' . implode('', array_map(fn (string $h) => '<th>' . $this->cleanSemanticInline($h) . '</th>', $headers)) . '</tr></thead>';
                    $tbodyRows = [];
                    foreach ($rows as $row) {
                        $tbodyRows[] = '<tr>' . implode('', array_map(fn (string $c) => '<td>' . $this->cleanSemanticInline($c) . '</td>', $row)) . '</tr>';
                    }
                    $codeParts[] = '<figure class="wp-block-table"><table>' . $thead . '<tbody>' . implode('', $tbodyRows) . '</tbody></table></figure>';
                }
                continue;
            }

            if ($type === 'ul') {
                $items = $block['items'] ?? [];
                if (empty($items)) {
                    continue;
                }

                if ($profile === 'markdown') {
                    $mdLines = array_map(fn (array $li) => '- ' . $this->inlineHtmlToMarkdown((string) $li['html']), $items);
                    $codeParts[] = implode("\n", $mdLines) . "\n";
                } elseif ($profile === 'newsletter' || $lockStyles) {
                    $lis = array_map(fn (array $li) => '<li style="margin:0 0 6px 0;padding:0;list-style-type:disc;line-height:1.65;">' . $li['html'] . '</li>', $items);
                    $codeParts[] = '<ul style="margin:8px 0 16px 20px;padding:0 0 0 18px;list-style-type:disc;">' . implode('', $lis) . '</ul>';
                } else {
                    $lis = array_map(fn (array $li) => '  <li>' . $this->cleanSemanticInline((string) $li['html']) . '</li>', $items);
                    $codeParts[] = "<ul>\n" . implode("\n", $lis) . "\n</ul>";
                }

                $previewLis = array_map(fn (array $li) => '<li style="margin-bottom: 6px;">' . $li['html'] . '</li>', $items);
                $previewParts[] = '<ul style="margin: 8px 0 16px 20px; padding-left: 16px; list-style-type: disc;">' . implode('', $previewLis) . '</ul>';
                continue;
            }

            if ($type === 'p') {
                $html = (string) $block['html'];
                $centered = !empty($block['centered']);

                if ($profile === 'markdown') {
                    $codeParts[] = $this->inlineHtmlToMarkdown($html) . "\n";
                } elseif ($profile === 'newsletter' || $lockStyles) {
                    $align = $centered ? 'text-align:center;' : 'text-align:left;';
                    $codeParts[] = '<p style="margin:0 0 12px 0;padding:0;font-size:15px;line-height:1.7;color:#1F2937;' . $align . '">' . $html . '</p>';
                } else {
                    $cleanHtml = $this->cleanSemanticInline($html);
                    $codeParts[] = $centered
                        ? '<p style="text-align:center;">' . $cleanHtml . '</p>'
                        : '<p>' . $cleanHtml . '</p>';
                }

                $align = $centered ? ' text-align: center;' : '';
                $previewParts[] = '<p style="margin: 0 0 12px 0; line-height: 1.65;' . $align . '">' . $html . '</p>';
            }
        }

        // En mode HTML blindé (WordPress / Newsletter), AUCUNE ligne vide (\n\n) afin d'empêcher wpautop() d'injecter des <p>/<br> parasites !
        $separator = $profile === 'markdown' ? "\n" : ($lockStyles || $profile === 'newsletter' ? "\n" : "\n\n");
        $finalCode = trim(implode($separator, $codeParts));
        $previewHtml = implode("\n", $previewParts);

        // Normalisation de toutes les icônes inline : classe `.pdflab-icon` + taille choisie (`icon_size` en px)
        if ($profile !== 'markdown') {
            $finalCode = $this->normalizeIconImgs($finalCode, $iconSize, $profile === 'newsletter' || $lockStyles);
        }
        $previewHtml = $this->normalizeIconImgs($previewHtml, $iconSize, true);

        if ($profile === 'wordpress' && $lockStyles && $finalCode !== '') {
            $finalCode = '<div class="pdflab-article" style="max-width:820px;margin:0 auto;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.7;color:#1F2937;text-align:left;">'
                . "\n" . $finalCode . "\n"
                . '</div>';
        }

        if ($profile !== 'markdown' && $finalCode !== '') {
            $finalCode = $this->prettyIndentHtml($finalCode);
        }

        return [
            'profile' => $profile,
            'code' => $finalCode,
            'preview_html' => $previewHtml,
            'images_used' => $imagesUsed,
            'options' => [
                'profile' => $profile,
                'include_images' => $includeImages,
                'skip_first_image' => $skipFirstImage,
                'image_format' => $imageFormat,
                'image_base_url' => $imageBaseUrl,
                'include_download_box' => $includeDownloadBox,
                'pdf_public_url' => $pdfPublicUrl,
                'accent_color' => $accentColor,
                'strip_headers_footers' => $stripHeadersFooters,
                'include_title' => $includeTitle,
                'lock_styles' => $lockStyles,
                'icon_size' => $iconSize,
            ],
        ];
    }

    /**
     * Génère une vraie page HTML5 autonome complète (DOCTYPE + CSS intégré + images embarquées en Base64 OU en chemins relatifs pour ZIP).
     *
     * @param array<string, mixed> $ast
     * @param array<string, mixed> $options
     * @param 'base64'|'relative' $imageMode
     */
    public function renderStandaloneDocument(array $ast, array $options, JobStore $store, string $imageMode = 'base64', ?string $customBodyHtml = null): string
    {
        if ($customBodyHtml !== null && trim($customBodyHtml) !== '') {
            $bodyHtml = $customBodyHtml;
            // Si le code édité contenait une URL distante (`image_base_url`), la remapper vers `/jobs/{jobId}/images/...` pour embarquement Base64
            $baseUrl = rtrim(trim((string) ($options['image_base_url'] ?? '')), '/');
            $jobId = (string) ($ast['job_id'] ?? '');
            if ($baseUrl !== '' && $jobId !== '') {
                $bodyHtml = preg_replace(
                    '#src=["\']' . preg_quote($baseUrl, '#') . '/([^"\']+)["\']#i',
                    'src="/jobs/' . $jobId . '/images/$1"',
                    $bodyHtml
                ) ?? $bodyHtml;
            }
        } else {
            $renderOptions = $options;
            $renderOptions['include_title'] = true;
            // En mode fichier HTML autonome, si aucune URL publique n'est saisie pour le PDF, on masque le bouton cassé
            if ($imageMode === 'base64' && trim((string) ($options['pdf_public_url'] ?? '')) === '') {
                $renderOptions['include_download_box'] = false;
            }

            $rendered = $this->render($ast, $renderOptions);
            $bodyHtml = $rendered['preview_html'];
        }

        $jobId = (string) ($ast['job_id'] ?? '');
        $imagesDir = $store->getPublicDir($jobId) . '/images';

        // Remplacement des URLs locales `/jobs/{jobId}/images/{file}` soit en Data URI Base64 (100 % autonome), soit en `./{file}` (pour ZIP)
        $bodyHtml = preg_replace_callback(
            '#src="(/jobs/[^"]+/images/([^"]+))"#i',
            function (array $matches) use ($imagesDir, $imageMode): string {
                $fileName = basename(rawurldecode($matches[2]));
                if ($imageMode === 'relative') {
                    return 'src="./' . htmlspecialchars($fileName, ENT_QUOTES, 'UTF-8') . '"';
                }

                $fullPath = $imagesDir . '/' . $fileName;
                if (!is_file($fullPath)) {
                    return $matches[0];
                }

                $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                $mime = match ($ext) {
                    'png' => 'image/png',
                    'webp' => 'image/webp',
                    'gif' => 'image/gif',
                    default => 'image/jpeg',
                };
                $b64 = base64_encode((string) file_get_contents($fullPath));
                return 'src="data:' . $mime . ';base64,' . $b64 . '"';
            },
            $bodyHtml
        ) ?? $bodyHtml;

        // Si le bouton de téléchargement du PDF est présent dans un ZIP, pointer sur `./{pdf_filename}` si pas d'URL publique
        if ($imageMode === 'relative' && trim((string) ($options['pdf_public_url'] ?? '')) === '' && !empty($ast['pdf_filename'])) {
            $bodyHtml = preg_replace(
                '#href="/jobs/[^"]+\.pdf"#i',
                'href="./' . htmlspecialchars((string) $ast['pdf_filename'], ENT_QUOTES, 'UTF-8') . '"',
                $bodyHtml
            ) ?? $bodyHtml;
        } elseif ($imageMode === 'base64' && trim((string) ($options['pdf_public_url'] ?? '')) !== '') {
            $safePdfUrl = htmlspecialchars(trim((string) $options['pdf_public_url']), ENT_QUOTES, 'UTF-8');
            $bodyHtml = preg_replace(
                '#href="/jobs/[^"]+\.pdf"#i',
                'href="' . $safePdfUrl . '"',
                $bodyHtml
            ) ?? $bodyHtml;
        }

        $title = htmlspecialchars((string) ($ast['title'] ?? 'Document'), ENT_QUOTES, 'UTF-8');
        $accentColor = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($options['accent_color'] ?? ''))
            ? (string) $options['accent_color']
            : '#266D00';
        $iconSize = max(10, min(48, (int) ($options['icon_size'] ?? 16)));

        $bodyHtml = $this->prettyIndentHtml($bodyHtml, 2);

        return <<<HTML
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$title}</title>
    <style>
        :root {
            --accent: {$accentColor};
            --bg: #F4F6F3;
            --card: #FFFFFF;
            --text: #1F2937;
            --muted: #52604E;
            --border: #E4EAE0;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 32px 16px 64px;
            background: var(--bg);
            color: var(--text);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            font-size: 16px;
            line-height: 1.72;
            -webkit-font-smoothing: antialiased;
        }
        .document-sheet {
            max-width: 820px;
            margin: 0 auto;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 20px;
            padding: 40px 44px;
            box-shadow: 0 12px 32px rgba(19, 30, 17, 0.06);
        }
        h2 {
            font-size: 1.65rem;
            font-weight: 800;
            color: var(--accent);
            margin: 0 0 1rem 0;
            line-height: 1.28;
        }
        h3 {
            font-size: 1.18rem;
            font-weight: 700;
            color: var(--accent);
            margin: 1.6rem 0 0.6rem 0;
            line-height: 1.35;
        }
        p {
            margin: 0 0 0.95rem 0;
        }
        ul {
            margin: 0.5rem 0 1.1rem 1.4rem;
            padding-left: 0.8rem;
        }
        li {
            margin-bottom: 0.4rem;
        }
        a {
            color: #0284C7;
            text-decoration: underline;
            font-weight: 600;
        }
        figure {
            margin: 1.5rem 0;
            text-align: center;
        }
        img {
            max-width: 100%;
            height: auto;
            border-radius: 12px;
            border: 1px solid var(--border);
        }
        img.pdflab-icon {
            height: {$iconSize}px;
            width: auto;
            vertical-align: -0.16em;
            display: inline-block;
            margin: 0 5px 0 0;
            border: 0;
            border-radius: 0;
        }
        @media (max-width: 640px) {
            body { padding: 14px 10px 36px; font-size: 15px; }
            .document-sheet { padding: 24px 20px; border-radius: 14px; }
        }
        @media print {
            body { background: #ffffff; padding: 0; }
            .document-sheet { border: 0; box-shadow: none; padding: 0; max-width: 100%; }
        }
    </style>
</head>
<body>
    <article class="document-sheet">
{$bodyHtml}
    </article>
</body>
</html>
HTML;
    }

    private function renderDownloadBox(string $pdfUrl, string $fileName, int $pageCount, string $accentColor): string
    {
        $safeUrl = htmlspecialchars($pdfUrl, ENT_QUOTES, 'UTF-8');
        $safeName = htmlspecialchars($fileName, ENT_QUOTES, 'UTF-8');
        return '<div style="margin: 0 0 22px 0; padding: 16px 20px; background: #F6F8F5; border: 1px solid #D9E5D6; border-left: 4px solid ' . $accentColor . '; border-radius: 12px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px;">'
            . '<div>'
            . '<strong style="display:block; font-size:14px; color:#131E11;">📄 Document PDF officiel (' . $pageCount . ' page' . ($pageCount > 1 ? 's' : '') . ')</strong>'
            . '<span style="font-size:12px; color:#52604E;">' . $safeName . '</span>'
            . '</div>'
            . '<a href="' . $safeUrl . '" target="_blank" rel="noopener" style="display:inline-block; padding:9px 18px; background:' . $accentColor . '; color:#ffffff; text-decoration:none; font-size:13px; font-weight:700; border-radius:9px;">Télécharger le PDF ↗</a>'
            . '</div>';
    }

    private function renderStyledTableHtml(array $headers, array $rows, string $accentColor): string
    {
        $ths = [];
        foreach ($headers as $h) {
            $ths[] = '<th style="padding:10px 12px;text-align:left;font-weight:700;font-size:13px;color:#ffffff;background:' . $accentColor . ';border:1px solid #D9E5D6;vertical-align:bottom;">' . $h . '</th>';
        }

        $trs = [];
        foreach ($rows as $rIdx => $row) {
            $bg = ($rIdx % 2 === 1) ? '#F6F8F5' : '#ffffff';
            $tds = [];
            foreach ($row as $cell) {
                $tds[] = '<td style="padding:9px 11px;font-size:13px;line-height:1.5;color:#1F2937;background:' . $bg . ';border:1px solid #E4EAE0;vertical-align:top;">' . $cell . '</td>';
            }
            $trs[] = '<tr>' . implode('', $tds) . '</tr>';
        }

        return '<div style="overflow-x:auto;margin:20px 0;">'
            . '<table style="width:100%;border-collapse:collapse;border-spacing:0;border:1px solid #D9E5D6;font-size:13px;">'
            . '<thead><tr>' . implode('', $ths) . '</tr></thead>'
            . '<tbody>' . implode('', $trs) . '</tbody>'
            . '</table>'
            . '</div>';
    }

    private function normalizeIconImgs(string $html, int $iconSize, bool $withInlineStyle): string
    {
        return preg_replace_callback(
            '/<img\b([^>]*data-icon-file="[^"]+"[^>]*)>/i',
            function (array $m) use ($iconSize, $withInlineStyle): string {
                $attrs = $m[1];
                // Retirer toute classe ou style existant pour reconstruire proprement
                $attrs = preg_replace('/\s*class="[^"]*"/i', '', $attrs) ?? $attrs;
                $attrs = preg_replace('/\s*style="[^"]*"/i', '', $attrs) ?? $attrs;
                $styleAttr = $withInlineStyle
                    ? ' style="height:' . $iconSize . 'px;width:auto;vertical-align:-0.16em;display:inline-block;margin:0 5px 0 0;border:0;border-radius:0;"'
                    : '';
                return '<img class="pdflab-icon"' . $attrs . $styleAttr . '>';
            },
            $html
        ) ?? $html;
    }

    /**
     * Indente proprement le HTML généré (2 espaces par niveau, aucune ligne vide pour rester 100% compatible WordPress wpautop).
     */
    private function prettyIndentHtml(string $html, int $baseIndentLevel = 0): string
    {
        $containers = 'div|figure|table|thead|tbody|tfoot|tr|ul|ol|section|article';
        $leafBlocks = 'h1|h2|h3|h4|h5|h6|p|li|th|td';

        // 1. Insérer des sauts de ligne propres autour des balises structurelles (sans toucher aux balises inline)
        $s = str_replace(["\r\n", "\r"], "\n", trim($html));
        $s = preg_replace('/\n+/', "\n", $s) ?? $s;
        $s = preg_replace('/(<(?:' . $containers . ')\b[^>]*>)/i', "\n$1\n", $s) ?? $s;
        $s = preg_replace('/(<\/(?:' . $containers . ')>)/i', "\n$1\n", $s) ?? $s;
        $s = preg_replace('/(<(?:' . $leafBlocks . ')\b[^>]*>)/i', "\n$1", $s) ?? $s;
        $s = preg_replace('/(<\/(?:' . $leafBlocks . ')>)/i', "$1\n", $s) ?? $s;

        $lines = preg_split('/\n/', $s) ?: [];
        $indent = $baseIndentLevel;
        $out = [];

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }

            $isClosingContainer = preg_match('/^<\/(?:' . $containers . ')>$/i', $line) === 1;
            $isOpeningContainer = preg_match('/^<(?:' . $containers . ')\b[^>]*>$/i', $line) === 1
                && preg_match('/<\/(?:' . $containers . ')>$/i', $line) !== 1;

            if ($isClosingContainer) {
                $indent = max($baseIndentLevel, $indent - 1);
            }

            $out[] = str_repeat('  ', $indent) . $line;

            if ($isOpeningContainer) {
                $indent++;
            }
        }

        return implode("\n", $out);
    }

    private function cleanSemanticInline(string $html): string
    {
        // En mode WordPress sémantique, retire les <span style="color:..."> superflus tout en gardant strong/em/a/img (icônes)
        return trim(strip_tags($html, '<strong><em><b><i><a><img>'));
    }

    private function inlineHtmlToMarkdown(string $html): string
    {
        $md = preg_replace_callback('/<a\s+[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', fn ($m) => '[' . strip_tags($m[2]) . '](' . $m[1] . ')', $html) ?? $html;
        $md = preg_replace('/<(strong|b)>(.*?)<\/\1>/is', '**$2**', $md) ?? $md;
        $md = preg_replace('/<(em|i)>(.*?)<\/\1>/is', '*$2*', $md) ?? $md;
        $md = strip_tags($md);
        return html_entity_decode(trim($md), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
