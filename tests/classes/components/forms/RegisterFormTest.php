<?php

/**
 * @file plugins/generic/thoth/tests/classes/components/forms/RegisterFormTest.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 */

namespace APP\plugins\generic\thoth\tests\classes\components\forms;

require_once(__DIR__ . '/../../../../vendor/autoload.php');

use APP\plugins\generic\thoth\classes\components\forms\RegisterForm;
use APP\plugins\generic\thoth\classes\components\forms\ThothValidationMessageFormatter;
use APP\submission\Submission;
use PKP\tests\PKPTestCase;

class RegisterFormTest extends PKPTestCase
{
    public function testConfirmationIncludesForthcomingNotice(): void
    {
        $form = new RegisterForm('/register', [], Submission::WORK_TYPE_AUTHORED_WORK, []);
        $confirmation = $form->fields[0]->getConfig();

        self::assertStringContainsString(__('plugins.generic.thoth.register.confirmation'), $confirmation['description']);
        self::assertStringContainsString(__('plugins.generic.thoth.register.forthcomingNotice'), $confirmation['description']);
    }

    public function testShowsTheDuplicateDoiWarningBeforeOfferingToLink(): void
    {
        $details = '<table class="pkpTable"><tr><th>Status</th><td>Forthcoming</td></tr></table>';
        $form = new RegisterForm('/linkThothWork', [], Submission::WORK_TYPE_AUTHORED_WORK, ['Duplicate DOI'], [
            'workId' => 'existing-work',
            'imprintId' => 'imprint',
            'description' => $details,
        ]);
        self::assertCount(2, $form->fields);
        $warning = $form->fields[0]->getConfig();
        $confirmation = $form->fields[1]->getConfig();

        self::assertSame('registerNotice', $warning['name']);
        self::assertSame(ThothValidationMessageFormatter::formatWarning(['Duplicate DOI']), $warning['description']);
        self::assertSame('linkDetails', $confirmation['name']);
        self::assertSame(__('plugins.generic.thoth.link'), $form->pages[0]['submitButton']['label']);
        self::assertSame(['workId' => 'existing-work', 'imprintId' => 'imprint'], $form->hiddenFields);
        self::assertSame($details, $confirmation['description']);
    }

    public function testVersionSelectionWithDescriptionIsImmediatelyBeforeTheImprint(): void
    {
        $form = new RegisterForm('/register', [], Submission::WORK_TYPE_AUTHORED_WORK, []);
        $form->setPublicationVersions(1, [
            ['value' => 1, 'label' => 'Version 1'],
            ['value' => 2, 'label' => 'Version 2'],
        ]);

        self::assertSame(
            ['validation', 'publicationId', 'thothImprintId', 'thothWorkType'],
            array_map(fn ($field) => $field->name, $form->fields)
        );
        self::assertSame(
            __('plugins.generic.thoth.register.publicationVersion.description'),
            $form->fields[1]->getConfig()['description']
        );
    }

    public function testVersionSelectionRemainsAvailableWhenTheSelectedVersionCannotBeRegistered(): void
    {
        $form = new RegisterForm('/register', [], Submission::WORK_TYPE_AUTHORED_WORK, ['Duplicate DOI']);
        $options = [
            ['value' => 1, 'label' => 'Version 1'],
            ['value' => 2, 'label' => 'Version 2'],
        ];
        $form->setPublicationVersions(2, $options);

        $selector = $form->fields[0]->getConfig();
        self::assertSame('publicationId', $selector['name']);
        self::assertSame(2, $selector['value']);
        self::assertSame($options, $selector['options']);
        self::assertSame('registerNotice', $form->fields[1]->getConfig()['name']);
        self::assertArrayNotHasKey('submitButton', $form->pages[0]);
    }

    public function testShowsOnlyTheWarningWhenNoWorkCanBeLinked(): void
    {
        $form = new RegisterForm('/register', [], Submission::WORK_TYPE_AUTHORED_WORK, ['Duplicate DOI']);

        self::assertCount(1, $form->fields);
        $warning = $form->fields[0]->getConfig();
        self::assertSame('registerNotice', $warning['name']);
        self::assertStringContainsString(__('plugins.generic.thoth.register.warning'), $warning['description']);
        self::assertArrayNotHasKey('submitButton', $form->pages[0]);
    }
}
