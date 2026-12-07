<?php

namespace APP\plugins\generic\thoth\classes\migrations;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PKP\config\Config;
use PKP\db\DAORegistry;

class LaravelEncryptionMigration extends Migration
{
    private const BASE64_PREFIX = 'base64:';

    public function up(): void
    {
        $secret = Config::getVar('security', 'api_key_secret', '');
        if ($secret === '') {
            return;
        }

        $legacyEncrypter = new Encrypter(hash('sha256', $secret, true), 'AES-256-CBC');
        $settings = DAORegistry::getDAO('PluginSettingsDAO');

        $convertedContexts = DB::transaction(function () use ($legacyEncrypter, $settings): array {
            $convertedContexts = [];
            $legacyTokens = DB::table('plugin_settings')
                ->where('plugin_name', 'thothplugin')
                ->where('setting_name', 'token')
                ->where('setting_value', 'like', self::BASE64_PREFIX . '%')
                ->lockForUpdate()
                ->get(['context_id', 'setting_value']);

            foreach ($legacyTokens as $row) {
                if (!str_starts_with($row->setting_value, self::BASE64_PREFIX)) {
                    continue;
                }
                $payload = base64_decode(substr($row->setting_value, strlen(self::BASE64_PREFIX)), true);
                if ($payload === false) {
                    continue;
                }

                try {
                    $token = $legacyEncrypter->decrypt($payload);
                } catch (DecryptException $exception) {
                    continue;
                }

                if (is_string($token)) {
                    $settings->updateSetting($row->context_id, 'thothplugin', 'token', Crypt::encrypt($token), 'string');
                    $convertedContexts[] = $row->context_id;
                }
            }
            return $convertedContexts;
        });

        // Refresh the settings after commit in case they were read during the migration.
        foreach ($convertedContexts as $contextId) {
            $settings->getPluginSettings($contextId, 'thothplugin');
        }
    }
}
