<?php

declare(strict_types=1);

namespace Luna\Controller;

use Luna\Core\Auth;
use Luna\Core\PermissionGate;
use Luna\Service\ReleaseNotes;
use Throwable;

final class HelpController extends BaseController
{
    private function notes(): ReleaseNotes
    {
        return new ReleaseNotes($this->db, $this->config, dirname(__DIR__, 2) . '/config/whats-new');
    }

    public function guide(): never
    {
        $this->requirePermission('workspace.read');
        $gate = new PermissionGate($this->config['permissions']);
        $this->view->render('help/guide', [
            'title' => 'Guida rapida',
            'showImports' => !empty($this->view->features()['imports']['enabled']) && $gate->allows(Auth::user()['role'], 'imports.read')
                && ReleaseNotes::importsAudience(Auth::user()['role']),
        ]);
    }

    public function archive(): never
    {
        $this->requirePermission('workspace.read');
        header('Cache-Control: private, no-store');
        $filter = is_string($_GET['release'] ?? null) ? $_GET['release'] : '';
        $category = is_string($_GET['category'] ?? null) ? $_GET['category'] : '';
        $catalogUnavailable = false;
        try {
            $releases = $this->notes()->available(Auth::id(), Auth::organizationId(), false);
        } catch (Throwable) {
            $releases = [];
            $catalogUnavailable = true;
            error_log('Luna2: archivio novità non disponibile.');
        }
        $versions = array_column($releases, 'display_version', 'release_id');
        $category = isset(ReleaseNotes::CATEGORIES[$category]) ? $category : '';
        $filter = isset($versions[$filter]) ? $filter : '';
        foreach ($releases as $id => &$release) {
            if ($filter !== '' && $filter !== $id) {
                unset($releases[$id]);
            } elseif ($category !== '') {
                $release['entries'] = array_values(array_filter($release['entries'], static fn (array $entry): bool => $entry['category'] === $category));
                if (!$release['entries']) {
                    unset($releases[$id]);
                }
            }
        }
        unset($release);
        $this->view->render('help/whats-new', [
            'title' => 'Novità di Luna', 'releases' => $releases, 'versions' => $versions,
            'filter' => $filter, 'category' => $category, 'catalogUnavailable' => $catalogUnavailable,
        ]);
    }

    public function pending(): never
    {
        if (($_SESSION['release_notes_deferred'] ?? '') === $this->config['app']['version']) {
            $this->json(['releases' => []]);
        }
        try {
            $this->json(['releases' => array_values($this->notes()->available(Auth::id(), Auth::organizationId(), true))]);
        } catch (Throwable) {
            error_log('Luna2: avviso novità non disponibile.');
            $this->json(['releases' => []]);
        }
    }

    public function acknowledge(): never
    {
        $id = $_POST['release'] ?? null;
        if (!is_string($id) || !preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $id)) {
            $this->json(['saved' => false], 422);
        }
        try {
            $saved = $this->notes()->acknowledge(Auth::id(), Auth::organizationId(), $id);
            $this->json(['saved' => $saved], $saved ? 200 : 404);
        } catch (Throwable) {
            error_log('Luna2: presa visione novità non salvata.');
            $this->json(['saved' => false], 503);
        }
    }

    public function defer(): never
    {
        $_SESSION['release_notes_deferred'] = $this->config['app']['version'];
        $this->json(['deferred' => true]);
    }

    private function json(array $data, int $status = 200): never
    {
        header('Cache-Control: private, no-store');
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($status);
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    }
}
