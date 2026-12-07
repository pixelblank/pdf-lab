<?php

declare(strict_types=1);

namespace PdfLab;

final class JobStore
{
    private string $storageRoot;
    private string $publicRoot;

    public function __construct(?string $baseDir = null)
    {
        $root = $baseDir ?? dirname(__DIR__);
        $this->storageRoot = $root . '/storage/jobs';
        $this->publicRoot = $root . '/public/jobs';

        if (!is_dir($this->storageRoot)) {
            mkdir($this->storageRoot, 0775, true);
        }
        if (!is_dir($this->publicRoot)) {
            mkdir($this->publicRoot, 0775, true);
        }
    }

    public function getStorageDir(string $jobId): string
    {
        $safeId = $this->sanitizeId($jobId);
        return $this->storageRoot . '/' . $safeId;
    }

    public function getPublicDir(string $jobId): string
    {
        $safeId = $this->sanitizeId($jobId);
        return $this->publicRoot . '/' . $safeId;
    }

    public function createJobId(string $originalFilename): string
    {
        $slug = self::slugify(pathinfo($originalFilename, PATHINFO_FILENAME));
        $shortSlug = substr($slug, 0, 32);
        return date('Ymd-His') . '-' . $shortSlug . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
    }

    /**
     * @param array<string, mixed> $ast
     */
    public function saveAst(string $jobId, array $ast): void
    {
        $dir = $this->getStorageDir($jobId);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents(
            $dir . '/ast.json',
            json_encode($ast, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadAst(string $jobId): ?array
    {
        $path = $this->getStorageDir($jobId) . '/ast.json';
        if (!is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Liste tous les jobs récents (les plus récents en premier).
     *
     * @return list<array<string, mixed>>
     */
    public function listJobs(): array
    {
        if (!is_dir($this->storageRoot)) {
            return [];
        }

        $jobs = [];
        foreach (scandir($this->storageRoot) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $ast = $this->loadAst($entry);
            if (!$ast) {
                continue;
            }
            $jobs[] = [
                'job_id' => $ast['job_id'],
                'slug' => $ast['slug'],
                'original_filename' => $ast['original_filename'],
                'title' => $ast['title'],
                'page_count' => $ast['page_count'],
                'word_count' => $ast['word_count'],
                'image_count' => count($ast['images'] ?? []),
                'cover_url' => $ast['cover']['original_url'] ?? null,
                'created_at' => $ast['created_at'],
            ];
        }

        usort($jobs, fn (array $a, array $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
        return $jobs;
    }

    public function deleteJob(string $jobId): void
    {
        $safeId = $this->sanitizeId($jobId);
        $this->removeDirectory($this->storageRoot . '/' . $safeId);
        $this->removeDirectory($this->publicRoot . '/' . $safeId);
    }

    public function sanitizeId(string $jobId): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_-]/', '', $jobId) ?? '';
        if ($clean === '') {
            throw new \InvalidArgumentException('Identifiant de document invalide.');
        }
        return $clean;
    }

    public static function slugify(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $map = [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c', 'œ' => 'oe', 'æ' => 'ae',
            'À' => 'a', 'Â' => 'a', 'Ä' => 'a', 'É' => 'e', 'È' => 'e', 'Ê' => 'e', 'Ë' => 'e',
            'Î' => 'i', 'Ï' => 'i', 'Ô' => 'o', 'Ö' => 'o', 'Ù' => 'u', 'Û' => 'u', 'Ü' => 'u',
            'Ç' => 'c', 'Œ' => 'oe', 'Æ' => 'ae',
        ];
        $text = strtr(mb_strtolower($text, 'UTF-8'), $map);
        $text = preg_replace('/[^a-z0-9]+/', '-', $text) ?? $text;
        return trim($text, '-') ?: 'document';
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
