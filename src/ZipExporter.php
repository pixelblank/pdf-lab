<?php

declare(strict_types=1);

namespace PdfLab;

use ZipArchive;

final class ZipExporter
{
    private JobStore $store;
    private HtmlRenderer $renderer;

    public function __construct(JobStore $store, HtmlRenderer $renderer)
    {
        $this->store = $store;
        $this->renderer = $renderer;
    }

    /**
     * Crée un fichier ZIP temporaire contenant les images extraites (+ couverture + code HTML/MD)
     * et retourne le chemin du ZIP ainsi que son nom de téléchargement.
     *
     * @param array<string, mixed> $ast
     * @param array<string, mixed> $options
     * @return array{path: string, filename: string}
     */
    public function buildZip(array $ast, array $options = []): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new \RuntimeException('L\'extension PHP ZipArchive n\'est pas disponible.');
        }

        $jobId = (string) $ast['job_id'];
        $slug = (string) $ast['slug'];
        $publicDir = $this->store->getPublicDir($jobId);
        $imagesDir = $publicDir . '/images';

        $imageFormat = ($options['image_format'] ?? 'original') === 'webp' ? 'webp' : 'original';
        $skipFirstImage = !empty($options['skip_first_image']);
        $includeCover = !empty($options['include_cover']);
        $includeCode = !empty($options['include_code']);

        $zipPath = $this->store->getStorageDir($jobId) . '/' . $slug . '-assets.zip';
        if (is_file($zipPath)) {
            @unlink($zipPath);
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Impossible de créer l\'archive ZIP.');
        }

        $added = 0;
        foreach ($ast['images'] ?? [] as $idx => $img) {
            if ($skipFirstImage && $idx === 0) {
                continue;
            }
            $fileName = $imageFormat === 'webp' ? $img['webp_filename'] : $img['original_filename'];
            $fullPath = $imagesDir . '/' . $fileName;
            if (is_file($fullPath)) {
                $zip->addFile($fullPath, $fileName);
                $added++;
            }
        }

        if ($includeCover && !empty($ast['cover'])) {
            $coverFile = $imageFormat === 'webp'
                ? $ast['cover']['webp_filename']
                : $ast['cover']['original_filename'];
            $coverFullPath = $imagesDir . '/' . $coverFile;
            if (is_file($coverFullPath)) {
                $zip->addFile($coverFullPath, $coverFile);
                $added++;
            }
        }

        if ($includeCode) {
            $rendered = $this->renderer->render($ast, $options);
            $ext = ($rendered['profile'] === 'markdown') ? 'md' : 'html';
            $zip->addFromString($slug . '-snippet.' . $ext, $rendered['code']);
            $added++;

            // Ajoute également une vraie page HTML5 autonome avec CSS + chemins relatifs vers les images du ZIP
            $standaloneHtml = $this->renderer->renderStandaloneDocument($ast, $options, $this->store, 'relative');
            $zip->addFromString($slug . '-page-complete.html', $standaloneHtml);
            $added++;

            // Ajoute aussi le PDF original dans le ZIP si présent (pour que le lien relatif fonctionne hors ligne)
            if (!empty($ast['pdf_filename'])) {
                $pdfPath = $publicDir . '/' . $ast['pdf_filename'];
                if (is_file($pdfPath)) {
                    $zip->addFile($pdfPath, (string) $ast['pdf_filename']);
                    $added++;
                }
            }
        }

        $zip->close();

        if ($added === 0 || !is_file($zipPath)) {
            throw new \RuntimeException('Aucun fichier à inclure dans l\'archive ZIP.');
        }

        return [
            'path' => $zipPath,
            'filename' => $slug . '-images.zip',
        ];
    }
}
