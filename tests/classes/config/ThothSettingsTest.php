<?php

/**
 * @file plugins/generic/thoth/tests/classes/config/ThothSettingsTest.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothSettingsTest
 *
 * @ingroup plugins_generic_thoth_tests
 *
 * @see ThothSettings
 *
 * @brief Test class for the ThothSettings class
 */

namespace APP\plugins\generic\thoth\tests\classes\config;

use APP\plugins\generic\thoth\classes\config\ThothSettings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PKP\tests\PKPTestCase;

class ThothSettingsTest extends PKPTestCase
{
    public function testReturnsSettingsWithDecryptedToken(): void
    {
        $settings = new ThothSettings(
            $this->getPluginSettingsDao([
                'customThothApi' => true,
                'customThothApiUrl' => 'https://api.example.test',
                'token' => 'encrypted-token',
            ]),
            2,
            fn (string $token): string => "decrypted-{$token}"
        );

        $this->assertSame([
            'customThothApi' => true,
            'customThothApiUrl' => 'https://api.example.test',
            'token' => 'decrypted-encrypted-token',
        ], $settings->toArray());
    }

    public function testReturnsEmptyTokenWhenTokenCannotBeDecrypted(): void
    {
        $settings = new ThothSettings(
            $this->getPluginSettingsDao(['token' => 'invalid-token']),
            2,
            function (): void {
                throw new DecryptException();
            }
        );

        $this->assertSame('', $settings->toArray()['token']);
    }

    public function testOldFormCannotChangeTheDestinationAfterAnotherSaveRotatesTheToken(): void
    {
        $settings = new ThothSettings(
            $this->getPluginSettingsDao([
                'token' => 'replacement-ciphertext',
                'customThothApi' => true,
                'customThothApiUrl' => 'https://new.example/graphql',
            ]),
            2
        );
        $press = $this->createMock(Builder::class);
        $press->method('where')->willReturnSelf();
        $press->expects($this->once())->method('lockForUpdate')->willReturnSelf();
        $press->method('first')->willReturn((object) ['press_id' => 2]);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('table')->with('presses')->willReturn($press);
        $connection->method('transaction')->willReturnCallback(fn ($callback) => $callback());
        $database = $this->createStub(DatabaseManager::class);
        $database->method('connection')->willReturn($connection);
        $originalDatabase = DB::getFacadeRoot();
        DB::swap($database);
        try {
            self::assertFalse($settings->save(true, 'https://old.example/graphql', null));
        } finally {
            DB::swap($originalDatabase);
        }
    }

    private function getPluginSettingsDao(array $settings)
    {
        return new class ($settings) {
            private array $settings;

            public function __construct(array $settings)
            {
                $this->settings = $settings;
            }

            public function retrieve($sql, $bindings, $callHooks)
            {
                foreach ($this->settings as $name => $value) {
                    yield (object) ['setting_name' => $name, 'setting_value' => $value, 'setting_type' => null];
                }
            }

            public function convertFromDB($value, $type)
            {
                return $value;
            }
        };
    }
}
