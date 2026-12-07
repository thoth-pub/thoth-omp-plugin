<?php

/**
 * @file plugins/generic/thoth/classes/components/form/RegisterForm.inc.php
 *
 * Copyright (c) 2014-2021 Simon Fraser University
 * Copyright (c) 2000-2021 John Willinsky
 * Copyright (c) 2024-2025 Lepidus Tecnologia
 * Copyright (c) 2024-2025 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class RegisterForm
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief A preset form for confirming a publication's issue before publishing.
 *   It may also be used for scheduling a publication in an issue for later
 *   publication.
 */

use APP\submission\Submission;
use PKP\components\forms\FieldHTML;
use PKP\components\forms\FieldSelect;
use PKP\components\forms\FormComponent;
use ThothApi\GraphQL\Enums\WorkType;

import('plugins.generic.thoth.classes.components.forms.ThothValidationMessageFormatter');

class RegisterForm extends FormComponent
{
    public $id = 'register';

    public $method = 'PUT';

    private $linkTarget = [];
    private $versionId;

    public function __construct($action, $imprints, $workType, $errors, ?array $candidate = null)
    {
        $this->action = $action;

        if ($errors || $candidate !== null) {
            $this->addValidationResult($errors, $candidate);
            return;
        }

        $imprintOptions = [];
        foreach ($imprints as $imprint) {
            $imprintOptions[] = [
                'value' => $imprint->getImprintId(),
                'label' => $imprint->getImprintName()
            ];
        }

        $msg = '<p>' . __('plugins.generic.thoth.register.confirmation') . '</p>'
            . '<p>' . __('plugins.generic.thoth.register.forthcomingNotice') . '</p>';
        $submitLabel = __('plugins.generic.thoth.register');
        $this->addPage([
            'id' => 'default',
            'submitButton' => [
                'label' => $submitLabel,
            ],
        ]);

        $this->addGroup([
            'id' => 'default',
            'pageId' => 'default',
        ])
            ->addField(new FieldHTML('validation', [
                'description' => $msg,
                'groupId' => 'default',
            ]))
            ->addField(new FieldSelect('thothImprintId', [
                'label' => __('plugins.generic.thoth.imprint'),
                'options' => $imprintOptions,
                'required' => true,
                'groupId' => 'default',
                'value' => $imprintOptions[0]['value'] ?? null
            ]));

        if ($workType !== Submission::WORK_TYPE_AUTHORED_WORK) {
            return;
        }

        $workTypeOptions = [
            [
                'value' => WorkType::MONOGRAPH,
                'label' => __('plugins.generic.thoth.workType.monograph')
            ],
            [
                'value' => WorkType::TEXTBOOK,
                'label' => __('plugins.generic.thoth.workType.textbook')
            ],
        ];

        $this->addField(new \PKP\components\forms\FieldSelect('thothWorkType', [
            'label' => __('plugins.generic.thoth.workType'),
            'options' => $workTypeOptions,
            'required' => true,
            'groupId' => 'default',
            'value' => $workTypeOptions[0]['value'] ?? null
        ]));
    }

    public function getConfig()
    {
        return parent::getConfig() + ['linkTarget' => $this->linkTarget, 'versionId' => $this->versionId];
    }

    public function setPublicationVersions(int $publicationId, array $options): void
    {
        $this->versionId = $publicationId;
        if (count($options) > 1) {
            $nextField = $this->getField('thothImprintId') ?? $this->fields[0];
            $this->addField(new FieldSelect('publicationId', [
                'label' => __('plugins.generic.thoth.register.publicationVersion'),
                'description' => __('plugins.generic.thoth.register.publicationVersion.description'),
                'options' => $options,
                'required' => true,
                'groupId' => 'default',
                'value' => $publicationId,
            ]), [FIELD_POSITION_BEFORE, $nextField->name]);
        }
    }

    private function addValidationResult(array $errors, ?array $candidate): void
    {
        $page = ['id' => 'default'];
        if ($candidate !== null) {
            $page['submitButton'] = ['label' => __('plugins.generic.thoth.link')];
        }
        $this->addPage($page)->addGroup(['id' => 'default', 'pageId' => 'default']);

        if ($errors) {
            $this->addField(new FieldHTML('registerNotice', [
                'description' => ThothValidationMessageFormatter::formatWarning($errors),
                'groupId' => 'default',
            ]));
        }
        if ($candidate === null) {
            return;
        }

        $this->addField(new FieldHTML('linkDetails', [
            'description' => $candidate['description'],
            'groupId' => 'default',
        ]));
        $this->linkTarget = ['workId' => $candidate['workId'], 'imprintId' => $candidate['imprintId']];
    }
}
