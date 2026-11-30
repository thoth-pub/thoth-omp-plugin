<?php

/**
 * @file plugins/generic/thoth/classes/api/ThothEndpoint.inc.php
 *
 * Copyright (c) 2024-2025 Lepidus Tecnologia
 * Copyright (c) 2024-2025 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothEndpoint
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief Thoth endpoints for OMP API
 */

use APP\core\Application;
use APP\facades\Repo;
use APP\i18n\AppLocale;
use PKP\db\DAORegistry;
use PKP\security\authorization\AuthorizationPolicy;
use PKP\security\authorization\StageRolePolicy;
use PKP\security\Role;
use ThothApi\Exception\QueryException;

import('plugins.generic.thoth.classes.facades.ThothService');
import('plugins.generic.thoth.classes.facades.ThothRepo');
import('plugins.generic.thoth.classes.exceptions.MetadataSynchronizationException');
import('plugins.generic.thoth.classes.exceptions.ThothRegistrationException');
import('plugins.generic.thoth.classes.notification.ThothNotification');
import('plugins.generic.thoth.classes.services.ThothMeCacheService');
import('plugins.generic.thoth.classes.services.ThothWorkLinkService');

require_once __DIR__ . '/../notification/ThothErrorFormatter.inc.php';

class ThothEndpoint
{
    /** @var string[] Routes that act on one submission and need the core SubmissionAccessPolicy */
    public const SUBMISSION_ACCESS_ROUTES = ['getWorkStatus', 'unlinkWork', 'synchronize', 'uploadFeatureVideo'];

    /** @var string[] Routes that edit one publication and need the core PublicationWritePolicy */
    public const PUBLICATION_WRITE_ROUTES = ['synchronize'];

    public function addEndpoints($hookName, $args)
    {
        $endpoints = & $args[0];
        $handler = $args[1];

        if (is_a($handler, 'APP\API\v1\_submissions\BackendSubmissionsHandler')) {
            $this->addBackendEndpoints($endpoints);
        } elseif (is_a($handler, 'PKP\API\v1\submissions\PKPSubmissionHandler')) {
            $this->addSubmissionEndpoints($endpoints, $handler);
        }

        return false;
    }

    private function addBackendEndpoints(&$endpoints)
    {
        $rootPattern = '/{contextPath}/api/{version}/_submissions';

        $endpoints['PUT'][] = [
            'pattern' => "{$rootPattern}/{submissionId:\d+}/register",
            'handler' => [$this, 'register'],
            'roles' => [
                Role::ROLE_ID_SITE_ADMIN,
                Role::ROLE_ID_MANAGER,
            ],
        ];
    }

    /**
     * Routes on the submissions API, whose handler applies SubmissionAccessPolicy
     * to the route names listed in requiresSubmissionAccess.
     */
    private function addSubmissionEndpoints(&$endpoints, $handler)
    {
        $rootPattern = $handler->getEndpointPattern();
        $roles = [
            Role::ROLE_ID_SITE_ADMIN,
            Role::ROLE_ID_MANAGER,
            Role::ROLE_ID_SUB_EDITOR,
            Role::ROLE_ID_ASSISTANT,
        ];

        $endpoints['GET'][] = [
            'pattern' => "{$rootPattern}/{submissionId:\d+}/thothWorkStatus",
            'handler' => [$this, 'getWorkStatus'],
            'roles' => $roles,
        ];

        $endpoints['DELETE'][] = [
            'pattern' => "{$rootPattern}/{submissionId:\d+}/thothWork",
            'handler' => [$this, 'unlinkWork'],
            'roles' => $roles,
        ];

        $endpoints['PUT'][] = [
            'pattern' => "{$rootPattern}/{submissionId:\d+}/publications/{publicationId:\d+}/synchronize",
            'handler' => [$this, 'synchronize'],
            'roles' => $roles,
        ];

        $endpoints['POST'][] = [
            'pattern' => "{$rootPattern}/{submissionId:\d+}/featureVideo",
            'handler' => [$this, 'uploadFeatureVideo'],
            'roles' => $roles,
        ];

        $handler->requiresSubmissionAccess = array_values(array_unique(array_merge(
            $handler->requiresSubmissionAccess,
            self::SUBMISSION_ACCESS_ROUTES
        )));
        $handler->requiresPublicationWriteAccess = array_values(array_unique(array_merge(
            $handler->requiresPublicationWriteAccess,
            self::PUBLICATION_WRITE_ROUTES
        )));
    }

    public function register($slimRequest, $response, $args)
    {
        $request = Application::get()->getRequest();
        $handler = $request->getRouter()->getHandler();
        $submissionId = (int) $args['submissionId'];
        $submission = Repo::submission()->get($submissionId);
        $params = $slimRequest->getParsedBody();

        $thothImprintId = $params['thothImprintId'];
        if (!$thothImprintId) {
            return $response->withStatus(400)->withJson(
                ['thothImprintId' => [__('plugins.generic.thoth.imprint.required')]]
            );
        }

        if (!$submission) {
            return $response->withStatus(404)->withJsonError('api.404.resourceNotFound');
        }

        $context = $request->getContext();
        if (!$context) {
            return $response->withStatus(403)->withJsonError('api.submissions.403.contextRequired');
        }

        if (!$this->isSubmissionInContext($submission, $context)) {
            return $response->withStatus(404)->withJsonError('api.404.resourceNotFound');
        }

        if (!$this->canEditPublication($request, $submission)) {
            return $response->withStatus(403)->withJsonError('api.submissions.403.userCantEdit');
        }

        if ($submission->getData('thothWorkId')) {
            return $response->withStatus(403)->withJsonError('plugins.generic.thoth.api.403.alreadyRegistered');
        }

        $publication = $submission->getCurrentPublication();

        $failure = [
            'id' => $submission->getId(),
            'errors' => []
        ];

        try {
            $failure['errors'] = ThothService::book()->validate($publication);
        } catch (Exception $e) {
            ThothErrorFormatter::log($e, ['action' => __METHOD__]);
            $failure['errors'][] = ThothErrorFormatter::registrationMessage($e);
        }

        if ($failure['errors']) {
            return $response->withStatus(400)->withJson($failure);
        }

        AppLocale::requireComponents(LOCALE_COMPONENT_PKP_SUBMISSION, LOCALE_COMPONENT_APP_SUBMISSION);

        $disableNotification = (bool) ($params['disableNotification'] ?? false);
        try {
            $registrationResult = ThothService::bookRegistration()->register(
                $publication,
                $thothImprintId,
                static function (string $workId) use ($submission): void {
                    Repo::submission()->edit($submission, ['thothWorkId' => $workId]);
                }
            );
        } catch (Throwable $e) {
            $message = ThothErrorFormatter::registrationMessage($e, $publication);
            (new ThothNotification())->notifyRegistrationError(
                $request,
                $submission,
                $e,
                $message,
                $disableNotification || (bool) ($params['disableErrorNotification'] ?? false)
            );
            $failure['errors'][] = $message;
            if ($e instanceof QueryException || $e instanceof ThothChapterRegistrationException) {
                return $response->withStatus(403)->withJson($failure);
            }
            $failure['errorMessage'] = $message;
            return $response->withStatus(500)->withJson($failure);
        }

        $this->handleNotification(
            $request,
            $submission,
            true,
            $disableNotification,
            null,
            $registrationResult->getWarning()
        );

        $submission = Repo::submission()->get($submission->getId());

        $userGroups = Repo::userGroup()->getCollector()
            ->filterByContextIds([$submission->getData('contextId')])
            ->getMany();

        $genreDao = DAORegistry::getDAO('GenreDAO');
        $genres = $genreDao->getByContextId($submission->getData('contextId'))->toArray();

        return $response->withJson(
            Repo::submission()->getSchemaMap()->mapToSubmissionsList($submission, $userGroups, $genres),
            200
        );
    }

    public function uploadFeatureVideo($slimRequest, $response, $args)
    {
        $request = Application::get()->getRequest();
        $submission = Repo::submission()->get((int) $args['submissionId']);
        $context = $request->getContext();
        $user = $request->getUser();
        if (!$submission) {
            return $response->withStatus(404)->withJsonError('api.404.resourceNotFound');
        }
        if (!$context || (int) $submission->getData('contextId') !== (int) $context->getId() || !$user) {
            return $response->withStatus(403)->withJsonError('api.submissions.403.contextRequired');
        }
        if (!$this->canEditPublication($request, $submission)) {
            return $response->withStatus(403)->withJsonError('api.submissions.403.userCantEdit');
        }

        $params = (array) $slimRequest->getParsedBody();
        $title = trim((string) ($params['title'] ?? ''));
        $temporaryFileId = (int) ($params['video']['temporaryFileId'] ?? 0);
        $errors = [];
        if ($title === '') {
            $errors['title'] = [__('form.required')];
        }
        if (!$temporaryFileId) {
            $errors['video'] = [__('form.required')];
        }
        if ($errors) {
            return $response->withStatus(400)->withJson($errors);
        }

        try {
            $canUpload = (new ThothMeCacheService(ThothRepo::me()))
                ->hasCdnWritePermission($context->getId());
            if (!$canUpload) {
                return $response->withStatus(403)->withJson([
                    'video' => [__('plugins.generic.thoth.fileUpload.error.missingCdnWritePermission')],
                ]);
            }
            $metadata = ThothService::featureVideoSubmission()->upload(
                $submission,
                $title,
                $temporaryFileId,
                (int) $user->getId()
            );
            return $response->withJson($metadata, 200);
        } catch (InvalidArgumentException $exception) {
            return $response->withStatus(400)->withJson([
                'video' => [__('plugins.generic.thoth.featureVideo.invalidFile')],
            ]);
        } catch (Throwable $exception) {
            ThothErrorFormatter::log($exception, ['action' => __METHOD__]);
            return $response->withStatus(500)->withJson([
                'error' => 'plugins.generic.thoth.connectionError',
                'errorMessage' => ThothErrorFormatter::message(__('plugins.generic.thoth.connectionError'), $exception),
            ]);
        }
    }

    public function getWorkStatus($slimRequest, $response, $args)
    {
        $request = Application::get()->getRequest();
        $submission = Repo::submission()->get((int) $args['submissionId']);

        if (!$submission || !$this->isSubmissionInContext($submission, $request->getContext())) {
            return $response->withStatus(404)->withJsonError('api.404.resourceNotFound');
        }

        $thothWorkId = $submission->getData('thothWorkId');
        if (!$thothWorkId) {
            return $response->withStatus(404)->withJsonError('plugins.generic.thoth.status.unregistered');
        }

        try {
            $workStatus = (new ThothWorkLinkService(ThothRepo::work()))->getStatus($thothWorkId);
            if ($workStatus === null) {
                return $response->withStatus(404)->withJson([
                    'error' => __('plugins.generic.thoth.status.notFound'),
                    'workNotFound' => true,
                ]);
            }

            return $response->withJson(['workStatus' => $workStatus], 200);
        } catch (QueryException $exception) {
            ThothErrorFormatter::log($exception, ['action' => __METHOD__]);
            return $response->withStatus(500)->withJson([
                'error' => 'plugins.generic.thoth.connectionError',
                'errorMessage' => ThothErrorFormatter::message(__('plugins.generic.thoth.connectionError'), $exception),
            ]);
        }
    }

    public function unlinkWork($slimRequest, $response, $args)
    {
        $request = Application::get()->getRequest();
        $submission = Repo::submission()->get((int) $args['submissionId']);

        if (!$submission || !$this->isSubmissionInContext($submission, $request->getContext())) {
            return $response->withStatus(404)->withJsonError('api.404.resourceNotFound');
        }

        if (!$this->canEditPublication($request, $submission)) {
            return $response->withStatus(403)->withJsonError('api.submissions.403.userCantEdit');
        }

        $thothWorkId = $submission->getData('thothWorkId');
        if (!$thothWorkId) {
            return $response->withStatus(404)->withJsonError('plugins.generic.thoth.status.unregistered');
        }

        try {
            $workStatus = (new ThothWorkLinkService(ThothRepo::work()))->getStatus($thothWorkId);
            if ($workStatus !== null) {
                return $response->withStatus(409)->withJsonError('plugins.generic.thoth.unlink.existingWork');
            }
        } catch (QueryException $exception) {
            ThothErrorFormatter::log($exception, ['action' => __METHOD__]);
            return $response->withStatus(500)->withJson([
                'error' => 'plugins.generic.thoth.connectionError',
                'errorMessage' => ThothErrorFormatter::message(__('plugins.generic.thoth.connectionError'), $exception),
            ]);
        }

        Repo::submission()->edit($submission, ['thothWorkId' => null]);

        return $response->withJson(['status' => true], 200);
    }

    public function synchronize($slimRequest, $response, $args)
    {
        $request = Application::get()->getRequest();
        $context = $request->getContext();
        $submission = Repo::submission()->get((int) $args['submissionId']);
        $publication = Repo::publication()->get((int) $args['publicationId']);

        if (
            !$submission
            || !$publication
            || (int) $publication->getData('submissionId') !== (int) $submission->getId()
        ) {
            return $response->withStatus(404)->withJsonError('api.404.resourceNotFound');
        }

        if (!$this->isSubmissionInContext($submission, $context)) {
            return $response->withStatus(403)->withJsonError('api.submissions.403.contextRequired');
        }

        $thothWorkId = $submission->getData('thothWorkId');
        if (!$thothWorkId) {
            return $response->withStatus(403)->withJsonError('plugins.generic.thoth.status.unregistered');
        }

        try {
            $warning = ThothService::metadataSynchronization()->synchronize($publication, $thothWorkId);
            $this->handleNotification($request, $submission, true, false, null, $warning);
        } catch (MetadataSynchronizationException $exception) {
            return $response->withStatus(409)->withJsonError(
                'plugins.generic.thoth.synchronize.ambiguousMetadata'
            );
        } catch (QueryException $exception) {
            $this->handleNotification($request, $submission, false, false, $exception);
            return $response->withStatus(500)->withJson([
                'error' => 'plugins.generic.thoth.connectionError',
                'errorMessage' => ThothErrorFormatter::message(__('plugins.generic.thoth.connectionError'), $exception),
            ]);
        }

        return $response->withJson(['status' => true], 200);
    }

    /**
     * Same checks as the core PublicationWritePolicy without the publication lookup: a role
     * assigned to the current stage of the submission (StageRolePolicy, which managers and site
     * admins pass by their context role), then PublicationCanBeEditedPolicy: site admins, or users
     * allowed by Repo::submission()->canEditPublication(), i.e. managers or users whose stage
     * assignment can change metadata.
     */
    protected function canEditPublication($request, $submission)
    {
        $authorizedContext = (array) $request->getRouter()->getHandler()->getAuthorizedContext();
        // The core stores the context objects as references: unset before replacing the submission
        // so the authorized context of the handler is not changed.
        unset($authorizedContext[Application::ASSOC_TYPE_SUBMISSION]);
        $authorizedContext[Application::ASSOC_TYPE_SUBMISSION] = $submission;
        $stageRolePolicy = new StageRolePolicy([
            Role::ROLE_ID_MANAGER,
            Role::ROLE_ID_SITE_ADMIN,
            Role::ROLE_ID_SUB_EDITOR,
            Role::ROLE_ID_ASSISTANT,
            Role::ROLE_ID_AUTHOR,
        ]);
        $stageRolePolicy->setAuthorizedContext($authorizedContext);
        if ($stageRolePolicy->effect() !== AuthorizationPolicy::AUTHORIZATION_PERMIT) {
            return false;
        }

        $userRoles = (array) ($authorizedContext[Application::ASSOC_TYPE_USER_ROLES] ?? []);
        if (in_array(Role::ROLE_ID_SITE_ADMIN, $userRoles)) {
            return true;
        }

        $user = $request->getUser();

        return $user && Repo::submission()->canEditPublication((int) $submission->getId(), (int) $user->getId());
    }

    protected function isSubmissionInContext($submission, $context)
    {
        return $submission
            && $context
            && (int) $submission->getData('contextId') === (int) $context->getId();
    }


    public function handleNotification(
        $request,
        $submission,
        $success,
        $disableNotification,
        $errorMessage = null,
        $warning = null
    ) {
        $thothNotification = new ThothNotification();

        if ($disableNotification) {
            $thothNotification->logInfo(
                $request,
                $submission,
                $success ? 'plugins.generic.thoth.register.success.log' : 'plugins.generic.thoth.register.error.log',
                $errorMessage
            );
            return;
        }

        $success
            ? $thothNotification->notifySuccess($request, $submission)
            : $thothNotification->notifyError($request, $submission, $errorMessage);
        foreach ((array) $warning as $warningMessage) {
            $thothNotification->notifyWarning($request, $submission, $warningMessage);
        }
    }
}
