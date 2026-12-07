<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/JobStore.php';
require_once dirname(__DIR__) . '/src/PdfIconExtractor.php';
require_once dirname(__DIR__) . '/src/PdfTableDetector.php';
require_once dirname(__DIR__) . '/src/PdfParser.php';
require_once dirname(__DIR__) . '/src/HtmlRenderer.php';
require_once dirname(__DIR__) . '/src/ZipExporter.php';

use PdfLab\HtmlRenderer;
use PdfLab\JobStore;
use PdfLab\PdfParser;
use PdfLab\ZipExporter;

$store = new JobStore();
$parser = new PdfParser($store);
$renderer = new HtmlRenderer();
$zipExporter = new ZipExporter($store, $renderer);

$action = (string) ($_GET['action'] ?? 'jobs');

// Téléchargement direct d'une page HTML5 autonome (CSS + images Base64 intégrées) ou d'un fichier Markdown
if ($action === 'download_html') {
    try {
        $jobId = (string) ($_GET['job_id'] ?? '');
        $ast = $store->loadAst($jobId);
        if (!$ast) {
            http_response_code(404);
            echo 'Document introuvable.';
            exit;
        }

        $options = [
            'profile' => (string) ($_GET['profile'] ?? 'wordpress'),
            'image_format' => (string) ($_GET['image_format'] ?? 'original'),
            'skip_first_image' => !empty($_GET['skip_first_image']),
            'image_base_url' => (string) ($_GET['image_base_url'] ?? ''),
            'pdf_public_url' => (string) ($_GET['pdf_public_url'] ?? ''),
            'accent_color' => (string) ($_GET['accent_color'] ?? '#266D00'),
            'include_images' => ($_GET['include_images'] ?? '1') !== '0',
            'include_download_box' => ($_GET['include_download_box'] ?? '1') !== '0',
            'include_title' => !empty($_GET['include_title']),
            'strip_headers_footers' => ($_GET['strip_headers_footers'] ?? '1') !== '0',
            'icon_size' => (int) ($_GET['icon_size'] ?? 16),
        ];

        $slug = (string) ($ast['slug'] ?? 'document');
        if ($options['profile'] === 'markdown') {
            $rendered = $renderer->render($ast, $options);
            header('Content-Type: text/markdown; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $slug . '.md"');
            echo $rendered['code'];
            exit;
        }

        $customHtml = isset($_POST['custom_html']) ? (string) $_POST['custom_html'] : null;
        $standaloneHtml = $renderer->renderStandaloneDocument($ast, $options, $store, 'base64', $customHtml);
        header('Content-Type: text/html; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $slug . '.html"');
        echo $standaloneHtml;
        exit;
    } catch (\Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Erreur export HTML : ' . $e->getMessage();
        exit;
    }
}

// Téléchargement direct d'une archive ZIP (réponse binaire, pas JSON)
if ($action === 'download_zip') {
    try {
        $jobId = (string) ($_GET['job_id'] ?? '');
        $ast = $store->loadAst($jobId);
        if (!$ast) {
            http_response_code(404);
            echo 'Document introuvable.';
            exit;
        }

        $options = [
            'profile' => (string) ($_GET['profile'] ?? 'wordpress'),
            'image_format' => (string) ($_GET['image_format'] ?? 'original'),
            'skip_first_image' => !empty($_GET['skip_first_image']),
            'include_cover' => !empty($_GET['include_cover']),
            'include_code' => !empty($_GET['include_code']),
            'image_base_url' => (string) ($_GET['image_base_url'] ?? ''),
            'pdf_public_url' => (string) ($_GET['pdf_public_url'] ?? ''),
            'accent_color' => (string) ($_GET['accent_color'] ?? '#266D00'),
            'include_images' => ($_GET['include_images'] ?? '1') !== '0',
            'include_download_box' => ($_GET['include_download_box'] ?? '1') !== '0',
            'include_title' => !empty($_GET['include_title']),
            'strip_headers_footers' => ($_GET['strip_headers_footers'] ?? '1') !== '0',
            'icon_size' => (int) ($_GET['icon_size'] ?? 16),
        ];

        $zipInfo = $zipExporter->buildZip($ast, $options);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $zipInfo['filename'] . '"');
        header('Content-Length: ' . filesize($zipInfo['path']));
        readfile($zipInfo['path']);
        @unlink($zipInfo['path']);
        exit;
    } catch (\Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Erreur ZIP : ' . $e->getMessage();
        exit;
    }
}

header('Content-Type: application/json; charset=utf-8');

try {
    // 1. Lister les documents récents
    if ($action === 'jobs') {
        echo json_encode([
            'ok' => true,
            'jobs' => $store->listJobs(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // 2. Upload & conversion d'un ou plusieurs PDFs
    if ($action === 'convert') {
        if (empty($_FILES['pdfs'])) {
            throw new \InvalidArgumentException('Aucun fichier PDF reçu.');
        }

        $files = $_FILES['pdfs'];
        $isMultiple = is_array($files['name']);
        $count = $isMultiple ? count($files['name']) : 1;

        $converted = [];
        for ($i = 0; $i < $count; $i++) {
            $name = (string) ($isMultiple ? $files['name'][$i] : $files['name']);
            $tmp = (string) ($isMultiple ? $files['tmp_name'][$i] : $files['tmp_name']);
            $err = (int) ($isMultiple ? $files['error'][$i] : $files['error']);

            if ($err !== UPLOAD_ERR_OK || $tmp === '') {
                throw new \RuntimeException("Échec de l'upload pour {$name} (code {$err}).");
            }

            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($ext !== 'pdf') {
                throw new \InvalidArgumentException("Le fichier {$name} n'est pas un PDF.");
            }

            $ast = $parser->parseUploadedPdf($tmp, $name);
            $rendered = $renderer->render($ast, ['profile' => 'wordpress']);
            $converted[] = [
                'ast' => $ast,
                'render' => $rendered,
            ];
        }

        echo json_encode([
            'ok' => true,
            'converted' => $converted,
            'jobs' => $store->listJobs(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // 3. Charger un job existant + rendu avec options
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];

    if ($action === 'render') {
        $jobId = (string) ($body['job_id'] ?? $_GET['job_id'] ?? '');
        $ast = $store->loadAst($jobId);
        if (!$ast) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Document introuvable.']);
            exit;
        }

        $options = is_array($body['options'] ?? null) ? $body['options'] : [];
        $rendered = $renderer->render($ast, $options);

        echo json_encode([
            'ok' => true,
            'ast' => $ast,
            'render' => $rendered,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // 4. Supprimer un job de l'historique
    if ($action === 'delete') {
        $jobId = (string) ($body['job_id'] ?? '');
        $store->deleteJob($jobId);
        echo json_encode([
            'ok' => true,
            'jobs' => $store->listJobs(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Action inconnue : ' . $action]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
