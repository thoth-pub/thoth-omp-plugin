<?php

namespace APP\plugins\generic\thoth\tests\classes;

use APP\plugins\generic\thoth\classes\config\ThothSettings;
use APP\plugins\generic\thoth\ThothPlugin;
use APP\plugins\generic\thoth\ThothSettingsForm;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use PKP\tests\PKPTestCase;

class ThothSettingsFormTest extends PKPTestCase
{
    public function testSettingsFormDoesNotLoadSavedTokenIntoFormData(): void
    {
        $settings = $this->createStub(ThothSettings::class);
        $settings->method('getStoredSettings')->willReturn(['token' => 'encrypted-token']);
        $form = new ThothSettingsForm($this->createStub(ThothPlugin::class), $settings);
        $form->initData();

        self::assertEmpty($form->getData('token'));
    }

    public function testSavingWithoutAReplacementKeepsTheStoredToken(): void
    {
        $settings = $this->getMockBuilder(ThothSettings::class)
            ->onlyMethods(['getStoredSettings', 'save'])->getMock();
        $settings->method('getStoredSettings')->willReturn(['token' => 'encrypted-token']);
        $settings->expects($this->once())->method('save')
            ->with(false, 'https://thoth.example/graphql', null)->willReturn(true);

        $form = new ThothSettingsForm($this->createStub(ThothPlugin::class), $settings);
        $form->initData();
        $form->setData('customThothApiUrl', 'https://thoth.example/graphql');

        self::assertTrue($this->validateToken($form));
        self::assertTrue($form->execute());
    }

    public function testChangingTheActiveApiRequiresAnExplicitToken(): void
    {
        $settings = $this->getMockBuilder(ThothSettings::class)
            ->onlyMethods(['getStoredSettings'])->getMock();
        $settings->method('getStoredSettings')->willReturn([
            'token' => 'encrypted-token',
            'customThothApi' => true,
            'customThothApiUrl' => 'https://thoth.example/graphql',
        ]);
        $form = new ThothSettingsForm($this->createStub(ThothPlugin::class), $settings);
        $form->initData();
        $form->setData('customThothApiUrl', 'https://other.example/graphql');
        self::assertFalse($this->validateToken($form));

        $form->setData('customThothApi', false);
        self::assertFalse($this->validateToken($form));
    }

    public function testReplacementTokenIsEncryptedBeforeSaving(): void
    {
        $originalEncrypter = Crypt::getFacadeRoot();
        Crypt::swap(new Encrypter(random_bytes(32), 'AES-256-CBC'));
        try {
            $settings = $this->createMock(ThothSettings::class);
            $settings->expects($this->once())->method('save')
                ->with(false, '', self::callback(fn ($value) => Crypt::decrypt($value) === 'new-credential'))
                ->willReturn(true);
            $form = new ThothSettingsForm($this->createStub(ThothPlugin::class), $settings);
            $form->setData('token', ' new-credential ');
            self::assertTrue($form->execute());
        } finally {
            Crypt::swap($originalEncrypter);
        }
    }

    private function validateToken(ThothSettingsForm $form): bool
    {
        foreach ($form->_checks as $check) {
            if ($check->getField() === 'token') {
                return $check->isValid();
            }
        }

        self::fail('The settings form must validate the token field.');
    }
}
