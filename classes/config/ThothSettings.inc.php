<?php

/**
 * @file plugins/generic/thoth/classes/config/ThothSettings.inc.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothSettings
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief Reads Thoth plugin settings for the current context
 */

import('plugins.generic.thoth.classes.encryption.DataEncryption');
use Illuminate\Database\Capsule\Manager as Capsule;

class ThothSettings
{
    private $pluginSettingsDao;
    private $contextId;
    private $encryption;

    public function __construct($pluginSettingsDao = null, $contextId = null, $encryption = null)
    {
        $this->pluginSettingsDao = $pluginSettingsDao;
        $this->contextId = $contextId;
        $this->encryption = $encryption;
    }

    public function toArray(): array
    {
        $settings = $this->getStoredSettings();

        return [
            'customThothApi' => $settings['customThothApi'] ?? null,
            'customThothApiUrl' => $settings['customThothApiUrl'] ?? null,
            'token' => $this->decryptToken($settings['token'] ?? ''),
        ];
    }

    public function getStoredSettings(): array
    {
        $dao = $this->getPluginSettingsDao();
        $rows = $dao->retrieve(
            'SELECT setting_name, setting_value, setting_type FROM plugin_settings
             WHERE context_id = ? AND plugin_name = ? AND setting_name IN (?, ?, ?)',
            [$this->getContextId(), 'thothplugin', 'token', 'customThothApi', 'customThothApiUrl'],
            false
        );

        $settings = [];
        foreach ($rows as $row) {
            $settings[$row->setting_name] = $dao->convertFromDB($row->setting_value, $row->setting_type);
        }
        return $settings;
    }

    public function save(bool $customApi, string $apiUrl, ?string $encryptedToken): bool
    {
        $contextId = $this->getContextId();
        $connection = Capsule::connection();
        $saved = $connection->transaction(function () use ($connection, $contextId, $customApi, $apiUrl, $encryptedToken) {
            $press = $connection->table('presses')->where('press_id', $contextId)->lockForUpdate()->first();
            if (!$press) {
                return false;
            }

            $settings = $this->getStoredSettings();
            if ($encryptedToken === null && (
                empty($settings['token']) || $this->hasApiDestinationChanged($settings, $customApi, $apiUrl)
            )) {
                return false;
            }

            $values = ['customThothApi' => $customApi ? '1' : '', 'customThothApiUrl' => $apiUrl];
            if ($encryptedToken !== null) {
                $values['token'] = $encryptedToken;
            }

            $rows = [];
            foreach ($values as $name => $value) {
                if ($value !== (string) ($settings[$name] ?? '')) {
                    $rows[] = [
                        'context_id' => $contextId,
                        'plugin_name' => 'thothplugin',
                        'setting_name' => $name,
                        'setting_value' => $value,
                        'setting_type' => 'string',
                    ];
                }
            }

            if ($rows) {
                $this->getPluginSettingsDao()->replace(
                    'plugin_settings',
                    $rows,
                    ['context_id', 'plugin_name', 'setting_name']
                );
            }

            return true;
        });

        if ($saved) {
            // Refresh the core plugin settings cache after the entire configuration is committed.
            $this->getPluginSettingsDao()->getPluginSettings($contextId, 'ThothPlugin');
        }

        return $saved;
    }

    public function hasApiDestinationChanged(array $stored, bool $customApi, string $apiUrl): bool
    {
        return $customApi !== (bool) ($stored['customThothApi'] ?? false)
            || ($customApi && $apiUrl !== trim((string) ($stored['customThothApiUrl'] ?? '')));
    }

    private function getPluginSettingsDao()
    {
        if ($this->pluginSettingsDao !== null) {
            return $this->pluginSettingsDao;
        }

        return DAORegistry::getDAO('PluginSettingsDAO');
    }

    private function getContextId()
    {
        if ($this->contextId !== null) {
            return $this->contextId;
        }

        return Application::get()->getRequest()->getContext()->getId();
    }

    private function decryptToken(string $token): string
    {
        if (!$token) {
            return '';
        }

        try {
            return $this->getEncryption()->decryptString($token);
        } catch (Exception $exception) {
            return '';
        }
    }

    private function getEncryption()
    {
        if ($this->encryption !== null) {
            return $this->encryption;
        }

        return new DataEncryption();
    }
}
