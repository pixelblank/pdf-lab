<?php

declare(strict_types=1);

namespace PdfLab;

use DOMDocument;
use DOMElement;
use DOMNode;

final class PdfParser
{
    private JobStore $store;

    public function __construct(JobStore $store)
    {
        $this->store = $store;
    }

    /**
     * Analyse un PDF uploadé via Poppler (`pdftohtml -xml`, `pdftoppm`, `pdfinfo`)
     * et produit un AST JSON réutilisable + images nommées proprement (Original + WebP) + couverture Page 1.
     *
     * @return array<string, mixed>
     */
    public function parseUploadedPdf(string $tmpFilePath, string $originalFilename): array
    {
        if (!is_file($tmpFilePath)) {
            throw new \RuntimeException('Fichier PDF temporaire introuvable.');
        }

        $jobId = $this->store->createJobId($originalFilename);
        $slug = JobStore::slugify(pathinfo($originalFilename, PATHINFO_FILENAME));

        $storageDir = $this->store->getStorageDir($jobId);
        $rawDir = $storageDir . '/raw';
        $publicDir = $this->store->getPublicDir($jobId);
        $imagesDir = $publicDir . '/images';

        foreach ([$storageDir, $rawDir, $publicDir, $imagesDir] as $dir) {
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
        }

        $pdfFileName = $slug . '.pdf';
        $pdfDestPath = $publicDir . '/' . $pdfFileName;
        if (!move_uploaded_file($tmpFilePath, $pdfDestPath)) {
            if (!copy($tmpFilePath, $pdfDestPath)) {
                throw new \RuntimeException('Impossible d\'enregistrer le fichier PDF.');
            }
        }

        // 1. Métadonnées rapides via pdfinfo
        $pdfInfo = $this->readPdfInfo($pdfDestPath);

        // 2. Capture haute qualité de la Page 1 en couverture (JPEG + WebP)
        $cover = $this->generateCover($pdfDestPath, $imagesDir, $jobId, $slug);

        // 3. Extraction XML structurelle + images intégrées via pdftohtml
        $xmlPrefix = $rawDir . '/doc';
        $xmlPath = $xmlPrefix . '.xml';
        $cmd = 'pdftohtml -xml -fmt jpg '
            . escapeshellarg($pdfDestPath) . ' '
            . escapeshellarg($xmlPrefix) . ' 2>/dev/null';
        shell_exec($cmd);

        if (!is_file($xmlPath)) {
            throw new \RuntimeException('Poppler (pdftohtml) n\'a pas pu lire ce PDF. Vérifiez qu\'il n\'est pas protégé par mot de passe.');
        }

        $xmlContent = (string) file_get_contents($xmlPath);
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadXML($xmlContent);
        libxml_clear_errors();

        // Index des polices (<fontspec>)
        $fonts = [];
        foreach ($dom->getElementsByTagName('fontspec') as $fontNode) {
            if (!$fontNode instanceof DOMElement) {
                continue;
            }
            $id = $fontNode->getAttribute('id');
            $family = $fontNode->getAttribute('family');
            $fonts[$id] = [
                'size' => (int) $fontNode->getAttribute('size'),
                'color' => $fontNode->getAttribute('color') ?: '#131E11',
                'bold' => stripos($family, 'Bold') !== false,
                'italic' => stripos($family, 'Italic') !== false || stripos($family, 'Oblique') !== false,
                'is_emoji' => stripos($family, 'Emoji') !== false || stripos($family, 'Wingdings') !== false || stripos($family, 'Webdings') !== false,
            ];
        }

        // Pré-passe : détecter les lignes répétitives (en-têtes / pieds de page récurrents sur >= 3 pages)
        $pages = [];
        foreach ($dom->getElementsByTagName('page') as $p) {
            if ($p instanceof DOMElement) {
                $pages[] = $p;
            }
        }
        $pageCount = max($pdfInfo['pages'], count($pages));
        $repetitiveLines = $this->detectRepetitiveLines($pages);

        $detectedTitle = '';
        $images = [];
        $blocks = [];
        $imageIndex = 0;

        foreach ($pages as $pageIdx => $pageNode) {
            $pageNum = (int) ($pageNode->getAttribute('number') ?: ($pageIdx + 1));
            $pageHeight = (int) ($pageNode->getAttribute('height') ?: 1262);
            $pageWidth = (int) ($pageNode->getAttribute('width') ?: 892);

            $rawTextFragments = [];
            $pageImages = [];
            $pageIconBoxes = [];
            $pageImgCounter = 0;

            // Pré-passe anti-mosaïque / anti-bandelettes PDF : détecte les tuiles répétitives identiques (>= 6 fois même WxH sur la page)
            $pageImgDimCounts = [];
            foreach ($pageNode->childNodes as $probeChild) {
                if ($probeChild instanceof DOMElement && $probeChild->tagName === 'image') {
                    $dimKey = $probeChild->getAttribute('width') . 'x' . $probeChild->getAttribute('height');
                    $pageImgDimCounts[$dimKey] = ($pageImgDimCounts[$dimKey] ?? 0) + 1;
                }
            }

            foreach ($pageNode->childNodes as $child) {
                if (!$child instanceof DOMElement) {
                    continue;
                }

                if ($child->tagName === 'image') {
                    $w = (int) $child->getAttribute('width');
                    $h = (int) $child->getAttribute('height');
                    $src = $child->getAttribute('src');
                    // Rejeter les minuscules fragments/puces (< 60x45) et les mosaïques répétitives (>= 6 occurrences identiques sur la page)
                    if ($w < 60 || $h < 45 || !$src || !is_file($src)) {
                        continue;
                    }
                    $dimKey = $w . 'x' . $h;
                    if (($pageImgDimCounts[$dimKey] ?? 0) >= 6) {
                        continue;
                    }

                    $imgDimProbe = @getimagesize($src);
                    $realW = $imgDimProbe ? (int) $imgDimProbe[0] : $w;
                    $realH = $imgDimProbe ? (int) $imgDimProbe[1] : $h;
                    if ($realW < 50 || $realH < 40) {
                        continue;
                    }

                    $imageIndex++;
                    $pageImgCounter++;
                    $ext = strtolower(pathinfo($src, PATHINFO_EXTENSION)) ?: 'jpg';
                    if ($ext === 'jpeg') {
                        $ext = 'jpg';
                    }

                    $cleanOrigName = sprintf('%s-p%02d-img%d.%s', $slug, $pageNum, $pageImgCounter, $ext);
                    $destOrigPath = $imagesDir . '/' . $cleanOrigName;
                    copy($src, $destOrigPath);

                    $origSize = filesize($destOrigPath) ?: 0;

                    // Génération du jumeau WebP optimisé
                    $webpName = sprintf('%s-p%02d-img%d.webp', $slug, $pageNum, $pageImgCounter);
                    $destWebpPath = $imagesDir . '/' . $webpName;
                    $hasWebp = $this->convertToWebp($destOrigPath, $destWebpPath, 82);
                    $webpSize = ($hasWebp && is_file($destWebpPath)) ? (filesize($destWebpPath) ?: 0) : 0;

                    $imgRecord = [
                        'index' => $imageIndex,
                        'page' => $pageNum,
                        'display_width' => $w,
                        'display_height' => $h,
                        'natural_width' => $realW,
                        'natural_height' => $realH,
                        'original_filename' => $cleanOrigName,
                        'original_url' => "/jobs/{$jobId}/images/{$cleanOrigName}",
                        'original_bytes' => $origSize,
                        'webp_filename' => $hasWebp ? $webpName : $cleanOrigName,
                        'webp_url' => $hasWebp ? "/jobs/{$jobId}/images/{$webpName}" : "/jobs/{$jobId}/images/{$cleanOrigName}",
                        'webp_bytes' => $hasWebp ? $webpSize : $origSize,
                    ];

                    $images[] = $imgRecord;
                    $pageImages[] = [
                        'type' => 'image',
                        'top' => (int) $child->getAttribute('top'),
                        'left' => (int) $child->getAttribute('left'),
                        'image' => $imgRecord,
                    ];
                    continue;
                }

                if ($child->tagName === 'text') {
                    $top = (int) $child->getAttribute('top');
                    $left = (int) $child->getAttribute('left');
                    $width = (int) $child->getAttribute('width');
                    $height = (int) ($child->getAttribute('height') ?: 16);
                    $fontId = $child->getAttribute('font');
                    $font = $fonts[$fontId] ?? ['size' => 15, 'color' => '#131E11', 'bold' => false, 'italic' => false, 'is_emoji' => false];

                    $innerHtml = $this->serializeInnerHtml($child);
                    $plainRaw = html_entity_decode(strip_tags($innerHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $plain = trim($plainRaw);

                    // Icônes / Emojis couleur Word (SegoeUIEmoji) exportés sans CMap Unicode : on enregistre leur boîte (top, left, w, h) dédupliquée
                    if ($plain === '' && !empty($font['is_emoji']) && $width >= 8 && $height >= 8) {
                        $duplicate = false;
                        foreach ($pageIconBoxes as &$existingBox) {
                            if (abs($existingBox['top'] - $top) <= 5 && abs($existingBox['left'] - $left) <= 5) {
                                $existingBox['width'] = max($existingBox['width'], $width);
                                $existingBox['height'] = max($existingBox['height'], $height);
                                $duplicate = true;
                                break;
                            }
                        }
                        unset($existingBox);

                        if (!$duplicate) {
                            $pageIconBoxes[] = [
                                'id' => 'ico_' . count($pageIconBoxes),
                                'top' => $top,
                                'left' => $left,
                                'width' => $width,
                                'height' => $height,
                                'size' => $font['size'],
                            ];
                        }
                        continue;
                    }

                    if ($plain === '') {
                        continue;
                    }

                    // Ignorer les numéros de page isolés ("- 1 -", "1-", "2 -", "Page 3", "3 / 10")
                    $isEdgeY = ($top <= 105 || $top >= ($pageHeight - 105));
                    if (
                        ($isEdgeY && preg_match('/^[-–—]?\s*(page\s*)?\d+(\s*[-–—\/]\s*\d*|\s*[-–—])?$/iu', $plain))
                        || preg_match('/^[-–—]\s*\d+\s*[-–—]$/u', $plain)
                    ) {
                        continue;
                    }

                    $hasBoldTag = stripos($innerHtml, '<b>') !== false || stripos($innerHtml, '<strong>') !== false || $font['bold'];

                    $rawTextFragments[] = [
                        'top' => $top,
                        'left' => $left,
                        'width' => $width,
                        'height' => $height,
                        'size' => $font['size'],
                        'color' => $font['color'],
                        'bold' => $hasBoldTag,
                        'is_icon' => false,
                        'html' => $innerHtml,
                        'plain_raw' => $plainRaw,
                        'plain' => $plain,
                    ];
                }
            }

            // Extraction PNG transparente des icônes/emojis couleur détectés sur cette page
            if (!empty($pageIconBoxes)) {
                $extractedIcons = PdfIconExtractor::extractForPage(
                    $pdfDestPath,
                    $pageNum,
                    $pageWidth,
                    $pageHeight,
                    $pageIconBoxes,
                    $imagesDir,
                    $jobId,
                    $slug
                );
                foreach ($pageIconBoxes as $box) {
                    if (!isset($extractedIcons[$box['id']])) {
                        continue;
                    }
                    $ico = $extractedIcons[$box['id']];
                    $iconHtml = '<img class="pdflab-icon" src="' . $ico['data_uri'] . '" data-icon-file="'
                        . htmlspecialchars($ico['filename'], ENT_QUOTES, 'UTF-8')
                        . '" alt="" style="height:16px;width:auto;vertical-align:-0.16em;display:inline-block;margin:0 4px 0 0;border:0;border-radius:0;">';

                    $rawTextFragments[] = [
                        'top' => $box['top'],
                        'left' => $box['left'],
                        'width' => $box['width'],
                        'height' => $box['height'],
                        'size' => $box['size'],
                        'color' => '#000000',
                        'bold' => true,
                        'is_icon' => true,
                        'html' => $iconHtml,
                        'plain_raw' => '',
                        'plain' => '',
                    ];
                }
            }

            // Détection & extraction des vrais tableaux structurés (>= 3 colonnes) AVANT le regroupement en paragraphes
            $tableExtraction = PdfTableDetector::extractTables($rawTextFragments);
            $pageTables = $tableExtraction['tables'];
            $rawTextFragments = $tableExtraction['remaining'];

            // Regroupement par ligne horizontale (tolérance Y = 6px)
            usort($rawTextFragments, fn (array $a, array $b) => ($a['top'] <=> $b['top']) ?: ($a['left'] <=> $b['left']));
            $lines = [];
            foreach ($rawTextFragments as $frag) {
                $lastIdx = count($lines) - 1;
                if ($lastIdx >= 0 && abs($frag['top'] - $lines[$lastIdx]['top']) <= 6) {
                    $lines[$lastIdx]['fragments'][] = $frag;
                    $lines[$lastIdx]['size'] = max($lines[$lastIdx]['size'], $frag['size']);
                    $lines[$lastIdx]['left'] = min($lines[$lastIdx]['left'], $frag['left']);
                    if (!$frag['bold']) {
                        $lines[$lastIdx]['all_bold'] = false;
                    }
                    if ($frag['color'] !== '#000000' && $frag['color'] !== '#131E11') {
                        $lines[$lastIdx]['color'] = $frag['color'];
                    }
                } else {
                    $lines[] = [
                        'type' => 'line',
                        'top' => $frag['top'],
                        'left' => $frag['left'],
                        'size' => $frag['size'],
                        'color' => $frag['color'],
                        'all_bold' => $frag['bold'],
                        'fragments' => [$frag],
                    ];
                }
            }

            foreach ($lines as &$line) {
                usort($line['fragments'], fn (array $a, array $b) => $a['left'] <=> $b['left']);
                $lineHtml = '';
                $linePlain = '';
                $prevRight = null;
                $prevEndedWithSpace = false;
                foreach ($line['fragments'] as $f) {
                    if (!empty($f['is_icon'])) {
                        $lineHtml .= ($lineHtml !== '' ? ' ' : '') . $f['html'];
                        $prevRight = $f['left'] + $f['width'];
                        $prevEndedWithSpace = true;
                        continue;
                    }

                    $gap = $prevRight !== null ? ($f['left'] - $prevRight) : 0;
                    $startsWithSpace = preg_match('/^\s/u', (string) ($f['plain_raw'] ?? '')) === 1;
                    $needSpace = $prevRight !== null
                        && ($gap >= 2 || $prevEndedWithSpace || $startsWithSpace)
                        && !str_ends_with($linePlain, ' ')
                        && !str_ends_with($linePlain, '’')
                        && !str_ends_with($linePlain, '\'')
                        && !str_ends_with($linePlain, '(')
                        && !str_ends_with($linePlain, '-')
                        && !str_starts_with($f['plain'], ',')
                        && !str_starts_with($f['plain'], '.')
                        && !str_starts_with($f['plain'], ')');

                    $pieceHtml = trim($f['html']);
                    if ($f['bold'] && stripos($pieceHtml, '<b>') === false && stripos($pieceHtml, '<strong>') === false) {
                        $pieceHtml = "<strong>{$pieceHtml}</strong>";
                    }
                    if ($f['color'] !== '#000000' && $f['color'] !== '#131E11') {
                        $pieceHtml = '<span style="color:' . htmlspecialchars($f['color'], ENT_QUOTES, 'UTF-8') . ';">' . $pieceHtml . '</span>';
                    }

                    $lineHtml .= ($needSpace ? ' ' : '') . $pieceHtml;
                    $linePlain .= ($needSpace ? ' ' : '') . $f['plain'];
                    $prevRight = $f['left'] + $f['width'];
                    $prevEndedWithSpace = preg_match('/\s$/u', (string) ($f['plain_raw'] ?? '')) === 1;
                }
                $line['html'] = trim($lineHtml);
                $line['plain'] = trim((string) preg_replace('/\s+/', ' ', $linePlain));
            }
            unset($line);

            // Fusion verticale textes + images + tableaux détectés
            $pageItems = array_merge($lines, $pageImages, $pageTables);
            usort($pageItems, fn (array $a, array $b) => $a['top'] <=> $b['top']);

            $currentParagraph = null;
            $currentH2 = null;
            $currentHeading = null;
            $currentListItems = [];

            $flushH2 = function () use (&$currentH2, &$blocks, &$detectedTitle): void {
                if ($currentH2 !== null && trim($currentH2['plain']) !== '') {
                    $cleanPlain = trim((string) preg_replace('/\s+/', ' ', $currentH2['plain']));
                    if ($detectedTitle === '') {
                        $detectedTitle = $cleanPlain;
                    }
                    $blocks[] = [
                        'type' => 'h2',
                        'html' => trim((string) preg_replace('/\s+/', ' ', $currentH2['html'])),
                        'plain' => $cleanPlain,
                        'color' => $currentH2['color'],
                        'header_footer' => false,
                    ];
                }
                $currentH2 = null;
            };

            $flushHeading = function () use (&$currentHeading, &$blocks): void {
                if ($currentHeading !== null && trim($currentHeading['plain']) !== '') {
                    $blocks[] = [
                        'type' => 'h3',
                        'html' => trim($currentHeading['html']),
                        'plain' => trim($currentHeading['plain']),
                        'color' => $currentHeading['color'],
                        'header_footer' => false,
                    ];
                }
                $currentHeading = null;
            };

            $flushParagraph = function () use (&$currentParagraph, &$blocks): void {
                if ($currentParagraph !== null && trim($currentParagraph['plain']) !== '') {
                    // Trouver le dernier bloc de contenu réel (en ignorant d'éventuels en-têtes/pieds de page entre deux pages)
                    $lastContentIdx = null;
                    for ($bi = count($blocks) - 1; $bi >= 0; $bi--) {
                        if (empty($blocks[$bi]['header_footer'])) {
                            $lastContentIdx = $bi;
                            break;
                        }
                    }

                    // Recoller une phrase coupée entre deux pages PDF
                    if (
                        !$currentParagraph['centered']
                        && !$currentParagraph['header_footer']
                        && $lastContentIdx !== null
                        && $blocks[$lastContentIdx]['type'] === 'p'
                        && !preg_match('/[\.\!\?\:\;»"\)]\s*$/u', $blocks[$lastContentIdx]['plain'])
                    ) {
                        $blocks[$lastContentIdx]['html'] .= ' ' . trim($currentParagraph['html']);
                        $blocks[$lastContentIdx]['plain'] .= ' ' . trim($currentParagraph['plain']);
                    } else {
                        $blocks[] = [
                            'type' => 'p',
                            'html' => trim($currentParagraph['html']),
                            'plain' => trim($currentParagraph['plain']),
                            'centered' => $currentParagraph['centered'],
                            'header_footer' => $currentParagraph['header_footer'],
                        ];
                    }
                }
                $currentParagraph = null;
            };

            $flushList = function () use (&$currentListItems, &$blocks): void {
                if (!empty($currentListItems)) {
                    $blocks[] = [
                        'type' => 'ul',
                        'items' => $currentListItems,
                        'header_footer' => false,
                    ];
                    $currentListItems = [];
                }
            };

            $totalItems = count($pageItems);
            foreach ($pageItems as $itemIdx => $item) {
                if ($item['type'] === 'image') {
                    $flushH2();
                    $flushHeading();
                    $flushParagraph();
                    $flushList();

                    $imgW = (int) ($item['image']['display_width'] ?? 0);
                    $imgH = max(1, (int) ($item['image']['display_height'] ?? 1));
                    $imgTop = (int) ($item['top'] ?? 0);
                    $imgPage = (int) ($item['image']['page'] ?? 1);
                    $isLetterheadBanner = ($imgPage === 1 && $imgTop <= 190 && $imgW >= 420 && ($imgW / $imgH) >= 3.0);

                    $blocks[] = [
                        'type' => 'image',
                        'image_index' => $item['image']['index'],
                        'header_footer' => $isLetterheadBanner,
                    ];
                    continue;
                }

                if ($item['type'] === 'table') {
                    $flushH2();
                    $flushHeading();
                    $flushParagraph();
                    $flushList();

                    $blocks[] = $item;
                    continue;
                }

                $plain = $item['plain'];
                $html = $item['html'];
                $size = $item['size'];
                $left = $item['left'];
                $top = $item['top'];

                if ($plain === '' || preg_match('/^_{8,}$/', $plain)) {
                    continue;
                }

                // Séparateurs décoratifs isolés ("°-°-°-°-°-°", "***", "---", "~~~") -> filet <hr> propre
                if (preg_match('/^[\s°•*_\-–—~=.·]{5,}$/u', $plain)) {
                    $flushH2();
                    $flushHeading();
                    $flushParagraph();
                    $flushList();
                    $blocks[] = [
                        'type' => 'hr',
                        'header_footer' => false,
                    ];
                    continue;
                }

                $normKey = mb_strtolower((string) preg_replace('/\s+/', ' ', $plain), 'UTF-8');
                $normDigitsKey = (string) preg_replace('/\d+/', '#', $normKey);
                $isNearPageEdge = ($top <= 115 || $top >= ($pageHeight - 150));
                $matchesKnownFooter = $isNearPageEdge && (
                    preg_match('/(président\s*:|secrétaire\s*:|trésorier\s*:|courriel\s*:|e-?mail\s*:|tél\s*:|adresse\s*:|siège social|facebook\s*:|siret\s*:|association loi 1901|©|copyright|cc\s+by|citation\s+eccla)/iu', $plain) === 1
                    || preg_match('/^bulletin d[\'’]information de l[\'’]association/iu', $plain) === 1
                );
                $isInternalDocCode = ($pageNum === 1 && $top <= 240 && str_contains($plain, '_') && mb_strlen($plain, 'UTF-8') <= 80 && preg_match('/^[A-Z0-9_\-\sÉÈÊÀÇ]+$/u', $plain) === 1);

                $isHeaderFooter = isset($repetitiveLines[$normKey])
                    || isset($repetitiveLines[$normDigitsKey])
                    || preg_match('/^_{6,}/', $plain) === 1
                    || $matchesKnownFooter
                    || $isInternalDocCode;

                if ($isHeaderFooter) {
                    $flushH2();
                    $flushHeading();
                    $flushParagraph();
                    $flushList();
                    $blocks[] = [
                        'type' => 'p',
                        'html' => $html,
                        'plain' => $plain,
                        'centered' => false,
                        'header_footer' => true,
                    ];
                    continue;
                }

                // A. Grand titre principal (size >= 21) — fusionne les lignes consécutives d'un même grand titre !
                if ($size >= 21) {
                    $flushHeading();
                    $flushParagraph();
                    $flushList();
                    $cleanH2Html = strip_tags($html, '<a><span><img>');
                    if ($currentH2 !== null && ($top - $currentH2['last_top']) <= 45) {
                        $currentH2['html'] .= ' ' . $cleanH2Html;
                        $currentH2['plain'] .= ' ' . $plain;
                        $currentH2['last_top'] = $top;
                    } else {
                        $flushH2();
                        $currentH2 = [
                            'html' => $cleanH2Html,
                            'plain' => $plain,
                            'color' => $item['color'],
                            'last_top' => $top,
                        ];
                    }
                    continue;
                }

                $flushH2();

                // B. Puce de liste ("- ...", "• ...", "➢ ...", " ...")
                if (preg_match('/^[-•➢►–▪]\s*(.+)$/u', $plain)) {
                    $flushHeading();
                    $flushParagraph();
                    $cleanBulletHtml = preg_replace('/^(\s*<[^>]+>)*\s*[-•➢►–▪]\s*/u', '$1', $html) ?: $html;
                    $cleanBulletPlain = trim((string) preg_replace('/^[-•➢►–▪]\s*/u', '', $plain));
                    $currentListItems[] = [
                        'html' => trim($cleanBulletHtml),
                        'plain' => $cleanBulletPlain,
                    ];
                    continue;
                }

                // Continuation d'une puce de liste sur la ligne suivante
                if (!empty($currentListItems) && $left >= 120) {
                    $lastLi = count($currentListItems) - 1;
                    if (str_ends_with($currentListItems[$lastLi]['plain'], '-')) {
                        $currentListItems[$lastLi]['html'] = rtrim($currentListItems[$lastLi]['html'], '-') . $html;
                        $currentListItems[$lastLi]['plain'] = rtrim($currentListItems[$lastLi]['plain'], '-') . $plain;
                    } else {
                        $currentListItems[$lastLi]['html'] .= ' ' . $html;
                        $currentListItems[$lastLi]['plain'] .= ' ' . $plain;
                    }
                    continue;
                }

                $flushList();

                // Regarder la ligne suivante pour éviter de transformer une phrase en gras coupée en <h3>
                $nextItem = ($itemIdx + 1 < $totalItems && $pageItems[$itemIdx + 1]['type'] === 'line')
                    ? $pageItems[$itemIdx + 1]
                    : null;
                $nextGap = $nextItem !== null ? ($nextItem['top'] - $top) : 999;
                $nextStartsLower = $nextItem !== null && preg_match('/^[a-zàâéèêëîïôùûç]/u', $nextItem['plain']) === 1;
                $looksLikeBrokenBoldSentence = str_ends_with($plain, '-')
                    || ($nextItem !== null && $nextGap <= 24 && $nextStartsLower && !$nextItem['all_bold']);

                // C. Sous-titre de section (size >= 18, ou ligne courte entièrement en gras qui n'est PAS une phrase coupée)
                $isHeading = $size >= 18
                    || ($item['all_bold'] && mb_strlen($plain) < 105 && !$looksLikeBrokenBoldSentence);
                if ($isHeading) {
                    $flushParagraph();
                    if ($currentHeading !== null && ($top - $currentHeading['last_top']) <= 28) {
                        $currentHeading['html'] .= ' ' . $html;
                        $currentHeading['plain'] .= ' ' . $plain;
                        $currentHeading['last_top'] = $top;
                    } else {
                        $flushHeading();
                        $currentHeading = [
                            'html' => $html,
                            'plain' => $plain,
                            'color' => $item['color'],
                            'last_top' => $top,
                        ];
                    }
                    continue;
                }

                $flushHeading();

                // D. Paragraphe standard
                $isCentered = $left >= 180 && $left <= ($pageWidth * 0.45) && mb_strlen($plain) < 85;
                if (
                    $currentParagraph !== null
                    && ($top - $currentParagraph['last_top']) <= 25
                    && !$isCentered
                    && !$currentParagraph['centered']
                    && !($item['all_bold'] && $left <= 90 && !$looksLikeBrokenBoldSentence)
                ) {
                    if (str_ends_with($currentParagraph['plain'], '-') && preg_match('/^[a-zàâéèêëîïôùûç]/u', $plain)) {
                        $currentParagraph['html'] = preg_replace('/-(<\/(strong|em|span)>)*$/', '$1', $currentParagraph['html']) . $html;
                        $currentParagraph['plain'] = rtrim($currentParagraph['plain'], '-') . $plain;
                    } elseif (str_ends_with($currentParagraph['plain'], '-')) {
                        $currentParagraph['html'] .= $html;
                        $currentParagraph['plain'] .= $plain;
                    } else {
                        $currentParagraph['html'] .= ' ' . $html;
                        $currentParagraph['plain'] .= ' ' . $plain;
                    }
                    $currentParagraph['last_top'] = $top;
                } else {
                    $flushParagraph();
                    $currentParagraph = [
                        'html' => $html,
                        'plain' => $plain,
                        'last_top' => $top,
                        'centered' => $isCentered,
                        'header_footer' => false,
                    ];
                }
            }

            $flushH2();
            $flushHeading();
            $flushParagraph();
            $flushList();
        }

        // Titre final de secours
        $finalTitle = $detectedTitle !== ''
            ? $detectedTitle
            : ($pdfInfo['title'] !== '' ? $pdfInfo['title'] : ucfirst(str_replace('-', ' ', $slug)));

        // Calcul du nombre de mots et d'un extrait automatique
        $allPlain = [];
        foreach ($blocks as $b) {
            if (!empty($b['header_footer'])) {
                continue;
            }
            if ($b['type'] === 'p' || $b['type'] === 'h2' || $b['type'] === 'h3') {
                $allPlain[] = $b['plain'];
            } elseif ($b['type'] === 'ul') {
                foreach ($b['items'] as $li) {
                    $allPlain[] = $li['plain'];
                }
            } elseif ($b['type'] === 'table') {
                $allPlain[] = implode(' ', $b['headers_plain'] ?? []);
                foreach ($b['rows_plain'] ?? [] as $rowCells) {
                    $allPlain[] = implode(' ', $rowCells);
                }
            }
        }
        $fullText = trim(implode(' ', $allPlain));
        $wordCount = $fullText !== '' ? count(preg_split('/\s+/u', $fullText) ?: []) : 0;
        $excerpt = mb_substr($fullText, 0, 220, 'UTF-8') . (mb_strlen($fullText, 'UTF-8') > 220 ? '…' : '');

        $ast = [
            'job_id' => $jobId,
            'slug' => $slug,
            'original_filename' => $originalFilename,
            'pdf_filename' => $pdfFileName,
            'pdf_url' => "/jobs/{$jobId}/{$pdfFileName}",
            'pdf_bytes' => filesize($pdfDestPath) ?: 0,
            'title' => $finalTitle,
            'excerpt' => $excerpt,
            'page_count' => $pageCount,
            'word_count' => $wordCount,
            'cover' => $cover,
            'images' => $images,
            'blocks' => $blocks,
            'created_at' => date('c'),
        ];

        $this->store->saveAst($jobId, $ast);
        return $ast;
    }

    /**
     * Détecte les lignes identiques répétées sur au moins 3 pages (en-têtes / pieds de page d'association).
     *
     * @param list<DOMElement> $pages
     * @return array<string, bool>
     */
    private function detectRepetitiveLines(array $pages): array
    {
        if (count($pages) < 2) {
            return [];
        }

        $occurrences = [];
        foreach ($pages as $pageNode) {
            $pageHeight = (int) ($pageNode->getAttribute('height') ?: 1262);
            $seenOnThisPage = [];
            foreach ($pageNode->childNodes as $child) {
                if (!$child instanceof DOMElement || $child->tagName !== 'text') {
                    continue;
                }
                $top = (int) $child->getAttribute('top');
                $isEdge = ($top <= 115 || $top >= ($pageHeight - 150));
                if (!$isEdge) {
                    continue;
                }
                $plain = trim((string) preg_replace('/\s+/', ' ', $child->textContent ?? ''));
                if (mb_strlen($plain, 'UTF-8') < 10) {
                    continue;
                }
                $norm = mb_strtolower($plain, 'UTF-8');
                $normDigits = (string) preg_replace('/\d+/', '#', $norm);
                $seenOnThisPage[$norm] = true;
                $seenOnThisPage[$normDigits] = true;
            }
            foreach (array_keys($seenOnThisPage) as $norm) {
                $occurrences[$norm] = ($occurrences[$norm] ?? 0) + 1;
            }
        }

        $repetitive = [];
        $threshold = count($pages) <= 3 ? 2 : max(3, (int) floor(count($pages) * 0.45));
        foreach ($occurrences as $norm => $count) {
            if ($count >= $threshold) {
                $repetitive[$norm] = true;
            }
        }

        return $repetitive;
    }

    /**
     * @return array{pages: int, title: string}
     */
    private function readPdfInfo(string $pdfPath): array
    {
        $out = (string) shell_exec('pdfinfo ' . escapeshellarg($pdfPath) . ' 2>/dev/null');
        $pages = 0;
        $title = '';
        if (preg_match('/^Pages:\s*(\d+)/m', $out, $m)) {
            $pages = (int) $m[1];
        }
        if (preg_match('/^Title:\s*(.+)$/m', $out, $m)) {
            $title = trim($m[1]);
        }
        return ['pages' => $pages, 'title' => $title];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function generateCover(string $pdfPath, string $imagesDir, string $jobId, string $slug): ?array
    {
        $coverBase = $slug . '-cover';
        $outPrefix = $imagesDir . '/' . $coverBase;
        $cmd = 'pdftoppm -jpeg -f 1 -l 1 -scale-to 1200 -singlefile '
            . escapeshellarg($pdfPath) . ' '
            . escapeshellarg($outPrefix) . ' 2>/dev/null';
        shell_exec($cmd);

        $jpgFile = $coverBase . '.jpg';
        $jpgPath = $imagesDir . '/' . $jpgFile;
        if (!is_file($jpgPath)) {
            return null;
        }

        $dim = @getimagesize($jpgPath);
        $webpFile = $coverBase . '.webp';
        $webpPath = $imagesDir . '/' . $webpFile;
        $hasWebp = $this->convertToWebp($jpgPath, $webpPath, 84);

        return [
            'original_filename' => $jpgFile,
            'original_url' => "/jobs/{$jobId}/images/{$jpgFile}",
            'original_bytes' => filesize($jpgPath) ?: 0,
            'webp_filename' => $hasWebp ? $webpFile : $jpgFile,
            'webp_url' => $hasWebp ? "/jobs/{$jobId}/images/{$webpFile}" : "/jobs/{$jobId}/images/{$jpgFile}",
            'webp_bytes' => ($hasWebp && is_file($webpPath)) ? (filesize($webpPath) ?: 0) : (filesize($jpgPath) ?: 0),
            'width' => $dim ? (int) $dim[0] : 0,
            'height' => $dim ? (int) $dim[1] : 0,
        ];
    }

    private function convertToWebp(string $sourcePath, string $destWebpPath, int $quality = 82): bool
    {
        if (!function_exists('imagewebp')) {
            return false;
        }

        $info = @getimagesize($sourcePath);
        if (!$info) {
            return false;
        }

        $img = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($sourcePath),
            IMAGETYPE_PNG => @imagecreatefrompng($sourcePath),
            IMAGETYPE_GIF => @imagecreatefromgif($sourcePath),
            IMAGETYPE_WEBP => @imagecreatefromwebp($sourcePath),
            default => false,
        };

        if (!$img) {
            return false;
        }

        imagepalettetotruecolor($img);
        imagealphablending($img, true);
        imagesavealpha($img, true);

        $ok = @imagewebp($img, $destWebpPath, $quality);
        imagedestroy($img);
        return (bool) $ok && is_file($destWebpPath);
    }

    private function serializeInnerHtml(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $out .= htmlspecialchars($child->nodeValue ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            } elseif ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                $inner = $this->serializeInnerHtml($child);
                if ($tag === 'b' || $tag === 'strong') {
                    $out .= "<strong>{$inner}</strong>";
                } elseif ($tag === 'i' || $tag === 'em') {
                    $out .= "<em>{$inner}</em>";
                } elseif ($tag === 'a') {
                    $href = htmlspecialchars($child->getAttribute('href'), ENT_QUOTES, 'UTF-8');
                    $out .= '<a href="' . $href . '" target="_blank" rel="noopener">' . $inner . '</a>';
                } else {
                    $out .= $inner;
                }
            }
        }
        return $out;
    }
}
