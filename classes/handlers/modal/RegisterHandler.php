<?php

/**
 * @file classes/handlers/modal/RegisterHandler.php
 *
 * Copyright (c) 2014-2021 Simon Fraser University
 * Copyright (c) 2003-2021 John Willinsky
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class RegisterHandler
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief A handler to load Thoth register confirmation
 */

namespace APP\plugins\generic\thoth\classes\handlers\modal;

use APP\core\Application;
use APP\handler\Handler;
use APP\plugins\generic\thoth\classes\api\ThothRegistrationAuthorization;
use APP\plugins\generic\thoth\classes\components\forms\RegisterForm;
use APP\plugins\generic\thoth\classes\facades\ThothService;
use APP\plugins\generic\thoth\classes\notification\ThothErrorFormatter;
use APP\template\TemplateManager;
use Exception;
use Illuminate\Support\Str;
use PKP\core\JSONMessage;
use PKP\core\PKPApplication;
use PKP\core\PKPRequest;
use PKP\plugins\PluginRegistry;
use PKP\security\authorization\PublicationAccessPolicy;
use Symfony\Component\HttpKernel\Exception\HttpException;

class RegisterHandler extends Handler
{
    public $submission;

    public $publication;

    public function __construct()
    {
        parent::__construct();
        $this->addRoleAssignment(ThothRegistrationAuthorization::ROLES, ['register']);
    }

    /**
     * @copydoc PKPHandler::initialize()
     *
     * @param null|mixed $args
     */
    public function initialize($request, $args = null)
    {
        parent::initialize($request, $args);
        $this->submission = $this->getAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION);
        $this->publication = $this->getAuthorizedContextObject(Application::ASSOC_TYPE_PUBLICATION);
        $this->setupTemplate($request);
    }

    /**
     * @copydoc PKPHandler::authorize()
     */
    public function authorize($request, &$args, $roleAssignments)
    {
        $this->addPolicy(new PublicationAccessPolicy($request, $args, $roleAssignments));
        $this->addPolicy(ThothRegistrationAuthorization::stagePolicy($request));
        return parent::authorize($request, $args, $roleAssignments);
    }

    /**
     * Display a Thoth registration confirmation form
     *
     * @param array $args
     * @param PKPRequest $request
     *
     * @return JSONMessage JSON object
     */
    public function register($args, $request)
    {
        $plugin = PluginRegistry::getPlugin('generic', 'thothplugin');

        $templateMgr = TemplateManager::getManager($request);

        $submissionContext = $request->getContext();
        if (
            !$submissionContext
            || $submissionContext->getId() !== $this->submission->getData('contextId')
        ) {
            $submissionContext = app()->get('context')->get($this->submission->getData('contextId'));
        }

        $publicationApiUrl = $request->getDispatcher()->url(
            $request,
            PKPApplication::ROUTE_API,
            $submissionContext->getPath(),
            '_submissions/' . $this->submission->getId() . '/register'
        );

        $imprints = [];
        $candidate = null;
        $workType = $this->submission->getData('workType');
        try {
            $errors = ThothService::book()->validate($this->publication);

            if (empty($errors)) {
                $imprints = ThothService::me()->getImprints();
            }
        } catch (Exception $e) {
            ThothErrorFormatter::log($e, ['action' => __METHOD__]);
            $errors = [ThothErrorFormatter::registrationMessage($e)];
        }

        if (
            $errors && !$this->submission->getData('thothWorkId')
            && array_intersect(
                ThothRegistrationAuthorization::MANAGER_ROLES,
                (array) $this->getAuthorizedContextObject(Application::ASSOC_TYPE_USER_ROLES)
            )
            && $this->publication->getId() === $this->submission->getCurrentPublication()?->getId()
        ) {
            try {
                $candidate = ThothService::workLink()->getCandidate($this->publication);
            } catch (HttpException) {
                // Link eligibility does not change the registration warning.
            } catch (Exception $e) {
                ThothErrorFormatter::log($e, ['action' => __METHOD__]);
            }
        }

        if ($candidate !== null) {
            $publicationApiUrl = $request->getDispatcher()->url(
                $request,
                PKPApplication::ROUTE_API,
                $submissionContext->getPath(),
                '_submissions/' . $this->submission->getId() . '/publications/'
                    . $this->publication->getId() . '/linkThothWork'
            );
            $statusKey = $candidate['workStatus']
                ? 'plugins.generic.thoth.workStatus.' . Str::camel(strtolower($candidate['workStatus']))
                : 'common.noneProvided';
            $templateMgr->assign('thothLinkCandidate', [
                ...$candidate,
                'statusLabel' => __($statusKey),
                'url' => 'https://thoth.pub/books/' . rawurlencode($candidate['workId']),
            ]);
            $candidate['description'] = $templateMgr->fetch($plugin->getTemplateResource('thoth/linkWorkDetails.tpl'));
        }
        $registerForm = new RegisterForm($publicationApiUrl, $imprints, $workType, $errors, $candidate);
        $versionOptions = [];
        foreach ($this->submission->getData('publications') as $version) {
            $versionOptions[] = [
                'value' => $version->getId(),
                'label' => __('plugins.generic.thoth.register.publicationVersion.option', ['version' => $version->getData('version')]),
            ];
        }
        $registerForm->setPublicationVersions($this->publication->getId(), $versionOptions);
        $formConfig = $registerForm->getConfig();
        if ($request->getUserVar('formConfig')) {
            return new JSONMessage(true, $formConfig);
        }

        $versionUrl = $request->getDispatcher()->url(
            $request,
            PKPApplication::ROUTE_PAGE,
            $submissionContext->getPath(),
            'thoth',
            'register',
            null,
            ['submissionId' => $this->submission->getId()]
        );
        $settingsData = ['components' => ['register' => ['initialForm' => $formConfig, 'versionUrl' => $versionUrl]]];

        $templateMgr->assign('registerData', $settingsData);

        return $templateMgr->fetchJson($plugin->getTemplateResource('thoth/register.tpl'));
    }
}
