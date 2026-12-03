<?php

/**
 * @file controllers/modals/RegisterHandler.inc.php
 *
 * Copyright (c) 2014-2021 Simon Fraser University
 * Copyright (c) 2003-2021 John Willinsky
 * Copyright (c) 2024 Lepidus Tecnologia
 * Copyright (c) 2024 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class RegisterHandler
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief A handler to load Thoth register confirmation
 */

use APP\core\Application;
use APP\core\Services;
use APP\handler\Handler;
use APP\i18n\AppLocale;
use APP\template\TemplateManager;
use Illuminate\Support\Str;
use PKP\core\JSONMessage;
use PKP\plugins\PluginRegistry;
use PKP\security\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

import('plugins.generic.thoth.classes.api.ThothRegistrationPolicy');
import('plugins.generic.thoth.classes.facades.ThothService');
import('plugins.generic.thoth.classes.facades.ThothRepo');
import('plugins.generic.thoth.classes.services.ThothMeCacheService');

require_once __DIR__ . '/../../classes/notification/ThothErrorFormatter.inc.php';

class RegisterHandler extends Handler
{
    public $submission;

    public $publication;

    public function __construct()
    {
        parent::__construct();
        $this->addRoleAssignment(ThothRegistrationPolicy::ROLES, ['register']);
    }

    public function initialize($request)
    {
        parent::initialize($request);
        $this->submission = $this->getAuthorizedContextObject(ASSOC_TYPE_SUBMISSION);
        $this->publication = $this->getAuthorizedContextObject(ASSOC_TYPE_PUBLICATION);
        $this->setupTemplate($request);
    }

    public function authorize($request, &$args, $roleAssignments)
    {
        import('lib.pkp.classes.security.authorization.PublicationAccessPolicy');
        $this->addPolicy(new PublicationAccessPolicy($request, $args, $roleAssignments));
        $this->addPolicy(new ThothRegistrationPolicy());
        return parent::authorize($request, $args, $roleAssignments);
    }

    public function register($args, $request)
    {
        AppLocale::requireComponents(
            LOCALE_COMPONENT_PKP_SUBMISSION,
            LOCALE_COMPONENT_APP_SUBMISSION,
            LOCALE_COMPONENT_PKP_EDITOR,
            LOCALE_COMPONENT_APP_EDITOR
        );

        $plugin = PluginRegistry::getPlugin('generic', 'thothplugin');

        $templateMgr = TemplateManager::getManager($request);

        $submissionContext = $request->getContext();
        if (
            !$submissionContext
            || $submissionContext->getId() !== $this->submission->getData('contextId')
        ) {
            $submissionContext = Services::get('context')->get($this->submission->getData('contextId'));
        }

        $publicationApiUrl = $request->getDispatcher()->url(
            $request,
            ROUTE_API,
            $submissionContext->getPath(),
            'submissions/' . $this->submission->getId() . '/register'
        );

        $imprints = [];
        $candidate = null;
        $workType = $this->submission->getData('workType');
        try {
            $errors = ThothService::book()->validate($this->publication);

            if (empty($errors)) {
                $publishers = (new ThothMeCacheService(ThothRepo::me()))->getLinkedPublishers(
                    $submissionContext->getId()
                );
                $publisherIds = array_column($publishers, 'publisherId');
                $imprints = ThothRepo::imprint()->getMany([
                    'publishers' => $publisherIds
                ], [
                    'imprintId',
                    'imprintName',
                ]);
            }
        } catch (Exception $e) {
            ThothErrorFormatter::log($e, ['action' => __METHOD__]);
            $errors = [ThothErrorFormatter::registrationMessage($e)];
        }

        $plugin->import('classes.components.forms.RegisterForm');
        $roles = (array) $this->getAuthorizedContextObject(Application::ASSOC_TYPE_USER_ROLES);
        $current = $this->submission->getCurrentPublication();
        if (
            $errors && !$this->submission->getData('thothWorkId') && $current
            && $this->publication->getId() === $current->getId()
            && array_intersect([Role::ROLE_ID_MANAGER, Role::ROLE_ID_SITE_ADMIN], $roles)
        ) {
            try {
                $candidate = ThothService::workLink()->getCandidate($this->publication);
            } catch (HttpException $e) {
                // Link eligibility does not change the registration warning.
            } catch (Exception $e) {
                ThothErrorFormatter::log($e, ['action' => __METHOD__]);
            }
        }

        if ($candidate !== null) {
            $publicationApiUrl = $request->getDispatcher()->url(
                $request,
                ROUTE_API,
                $submissionContext->getPath(),
                'submissions/' . $this->submission->getId() . '/publications/'
                    . $this->publication->getId() . '/linkThothWork'
            );
            $statusKey = $candidate['workStatus']
                ? 'plugins.generic.thoth.workStatus.' . Str::camel(strtolower($candidate['workStatus']))
                : 'common.noneProvided';
            $templateMgr->assign('thothLinkCandidate', $candidate + [
                'statusLabel' => __($statusKey),
                'url' => 'https://thoth.pub/books/' . rawurlencode($candidate['workId']),
            ]);
            $candidate['description'] = $templateMgr->fetch(
                $plugin->getTemplateResource('thoth/linkWorkDetails.tpl')
            );
        }
        $registerForm = new RegisterForm($publicationApiUrl, $imprints, $workType, $errors, $candidate);

        $versionOptions = [];
        foreach ($this->submission->getData('publications') as $version) {
            $versionOptions[] = [
                'value' => (int) $version->getId(),
                'label' => __('plugins.generic.thoth.register.publicationVersion.option', ['version' => $version->getData('version')]),
            ];
        }
        $registerForm->setPublicationVersions((int) $this->publication->getId(), $versionOptions);
        $formConfig = $registerForm->getConfig();
        if ($request->getUserVar('formConfig')) {
            return new JSONMessage(true, $formConfig);
        }

        $formConfig['versionUrl'] = $request->getDispatcher()->url(
            $request,
            ROUTE_PAGE,
            $submissionContext->getPath(),
            'thoth',
            'register',
            null,
            ['submissionId' => $this->submission->getId()]
        );
        $settingsData = ['components' => ['register' => $formConfig]];

        $templateMgr->assign('registerData', $settingsData);

        return $templateMgr->fetchJson($plugin->getTemplateResource('thoth/register.tpl'));
    }
}
