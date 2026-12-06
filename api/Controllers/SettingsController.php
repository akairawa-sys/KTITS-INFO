<?php
declare(strict_types=1);

namespace Ktits\Controllers;

use Ktits\Core\Auth;
use Ktits\Core\Database;
use Ktits\Core\Http;
use PDO;

final class SettingsController
{
    private function pdo(): PDO
    {
        return Database::pdo();
    }

    public function get(): void
    {
        Auth::require('admin');
        $stmt = $this->pdo()->prepare("SELECT setting_value FROM settings WHERE setting_key = 'new_year_enabled'");
        $stmt->execute();
        $value = $stmt->fetchColumn();
        Http::json(['ok' => true, 'new_year_enabled' => $value === '1']);
    }

    public function save(): void
    {
        Auth::require('admin');
        Auth::requireCsrf();
        $input = Http::input();
        if (!\array_key_exists('new_year_enabled', $input) || !\is_bool($input['new_year_enabled'])) {
            Http::error('Передайте состояние новогоднего режима.', 422);
        }
        $enabled = $input['new_year_enabled'];
        $stmt = $this->pdo()->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('new_year_enabled', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $stmt->execute([$enabled ? '1' : '0']);
        Auth::log('save', 'settings', 'new_year_enabled', ['enabled' => $enabled]);
        Http::json([
            'ok' => true,
            'new_year_enabled' => $enabled,
            'message' => $enabled ? 'Новогоднее оформление включено.' : 'Новогоднее оформление выключено.',
        ]);
    }
}
