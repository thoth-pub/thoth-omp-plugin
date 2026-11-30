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

use ThothApi\Exception\QueryException;

import('plugins.generic.thoth.classes.facades.ThothService');
import('plugins.generic.thoth.classes.facades.ThothRepo');
import('plugins.generic.thoth.classes.exceptions.MetadataSynchronizationException');
import('plugins.generic.thoth.classes.exceptions.ThothRegistrationException');
import('plugins.generic.thoth.classes.notification.ThothNotification');
import('plugins.generic.thoth.classes.services.ThothMeCacheService');
import('plugins.generic.thoth.classes.services.ThothWorkLinkService');
import('lib.pkp.classes.security.authorization.StageRolePolicy');

require_once __DIR__ . '/../notification/ThothErrorFormatter.inc.php';

class ThothEndpoint
{
    public function addEndpoints($hookName, $args)
    {
        $endpoints = & $args[0];
        $handler = $args[1];

        if (!is_a($handler, 'PKPSubmissionHandler')) {
            return false;
        }

        $rootPattern = $handler->getEndpointPattern();

        array_unshift(
            $endpoints['PUT'],
            [
                'pattern' => $handler->getEndpointPattern() . '/{submissionId}/register',
                'handler' => [$this, 'register'],
                'roles' => [ROLE_ID_MANAGER, ROLE_ID_SUB_EDITOR],
            ]
        );

        $handler->requiresSubmissionAccess[] = 'register';

        array_unshift(
            $endpoints['GET'],
            [
                'pattern' => $rootPattern . '/{submissionId}/thothWorkStatus',
                'handler' => [$this, 'getWorkStatus'],
                'roles' => [ROLE_ID_MANAGER, ROLE_ID_SUB_EDITOR, ROLE_ID_ASSISTANT],
            ]
        );

        $handler->requiresSubmissionAccess[] = 'getWorkStatus';

        array_unshift(
            $endpoints['DELETE'],
            [
                'pattern' => $rootPattern . '/{submissionId}/thothWork',
                'handler' => [$this, 'unlinkWork'],
                'roles' => [ROLE_ID_MANAGER, ROLE_ID_SUB_EDITOR, ROLE_ID_ASSISTANT],
            ]
        );

        $handler->requiresSubmissionAccess[] = 'unlinkWork';

        array_unshift(
            $endpoints['PUT'],
            [
                'pattern' => $rootPattern
                    . '/{submissionId}/publications/{publicationId}/synchronize',
                'handler' => [$this, 'synchronize'],
                'roles' => [ROLE_ID_MANAGER, ROLE_ID_SUB_EDITOR, ROLE_ID_ASSISTANT],
            ]
        );

        $handler->requiresSubmissionAccess[] = 'synchronize';
        $handler->requiresPublicationWriteAccess[] = 'synchronize';

        $endpoints['POST'][] = [
            'pattern' => "{$rootPattern}/{submissionId:\d+}/featureVideo",
            'handler' => [$this, 'uploadFeatureVideo'],
            'roles' => [
                ROLE_ID_MANAGER,
                ROLE_ID_SUB_EDITOR,
                ROLE_ID_ASSISTANT,
            ],
        ];

        $handler->requiresSubmissionAccess[] = 'uploadFeatureVideo';

        return false;
    }

    public function register($slimRequest, $response, $args)
    {
        $request = Application::get()->getRequest();
        $handler = $request->getRouter()->getHandler();
        $submission = $handler->getAuthorizedContextObject(ASSOC_TYPE_SUBMISSION);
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

        if (!$request->getContext()) {
            return $response->withStatus(403)->withJsonError('api.submissions.403.contextRequired');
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
        $registeredSubmission = $submission;
        try {
            $registrationResult = ThothService::bookRegistration()->register(
                $publication,
                $thothImprintId,
                static function (string $workId) use (&$registeredSubmission, $submission, $request): void {
                    $registeredSubmission = Services::get('submission')->edit(
                        $submission,
                        ['thothWorkId' => $workId],
                        $request
                    );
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

        $submission = $registeredSubmission;
        $this->handleNotification(
            $request,
            $submission,
            true,
            $disableNotification,
            null,
            $registrationResult->getWarning()
        );

        $userGroupDao = DAORegistry::getDAO('UserGroupDAO');

        $submissionProps = Services::get('submission')->getFullProperties($submission, [
            'request' => $request,
            'slimRequest' => $slimRequest,
            'userGroups' => $userGroupDao->getByContextId($submission->getData('contextId'))->toArray(),
        ]);

        return $response->withJson($submissionProps, 200);
    }

    public function uploadFeatureVideo($slimRequest, $response, $args)
    {
        $request = Application::get()->getRequest();
        $submission = $this->getSubmissionService()->get((int) $args['submissionId']);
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
            $message = $exception->getMessage();
            if (
                strpos($message, 'temporary video file was not found') !== false
                || strpos($message, 'supported video') !== false
            ) {
                return $response->withStatus(400)->withJson([
                    'video' => [__('plugins.generic.thoth.featureVideo.invalidFile')],
                ]);
            }

            ThothErrorFormatter::log($exception, ['action' => __METHOD__]);
            return $response->withStatus(500)->withJson([
                'error' => 'plugins.generic.thoth.connectionError',
                'errorMessage' => ThothErrorFormatter::message(__('plugins.generic.thoth.connectionError'), $exception),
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
        $handler = $request->getRouter()->getHandler();
        $submission = $handler->getAuthorizedContextObject(ASSOC_TYPE_SUBMISSION);

        if (!$submission) {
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
        $handler = $request->getRouter()->getHandler();
        $submission = $handler->getAuthorizedContextObject(ASSOC_TYPE_SUBMISSION);

        if (!$submission) {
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

        $this->getSubmissionService()->edit($submission, ['thothWorkId' => null], $request);

        return $response->withJson(['status' => true], 200);
    }

    public function synchronize($slimRequest, $response, $args)
    {
        $request = Application::get()->getRequest();
        $context = $request->getContext();
        $submission = Services::get('submission')->get((int) $args['submissionId']);
        $publication = Services::get('publication')->get((int) $args['publicationId']);

        if (
            !$submission
            || !$publication
            || (int) $publication->getData('submissionId') !== (int) $submission->getId()
        ) {
            return $response->withStatus(404)->withJsonError('api.404.resourceNotFound');
        }

        if (!$context || (int) $submission->getData('contextId') !== (int) $context->getId()) {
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
     * assigned to the current stage of the submission (StageRolePolicy, which managers pass by
     * their context role), then PublicationCanBeEditedPolicy: site admins, or users allowed by the
     * submission service canEditPublication(), i.e. managers without assignments or users whose
     * stage assignment can change metadata.
     */
    protected function canEditPublication($request, $submission)
    {
        $authorizedContext = (array) $request->getRouter()->getHandler()->getAuthorizedContext();
        // The core stores the context objects as references: unset before replacing the submission
        // so the authorized context of the handler is not changed.
        unset($authorizedContext[ASSOC_TYPE_SUBMISSION]);
        $authorizedContext[ASSOC_TYPE_SUBMISSION] = $submission;
        $stageRolePolicy = new StageRolePolicy([ROLE_ID_MANAGER, ROLE_ID_SUB_EDITOR, ROLE_ID_ASSISTANT, ROLE_ID_AUTHOR]);
        $stageRolePolicy->setAuthorizedContext($authorizedContext);
        if ($stageRolePolicy->effect() !== AUTHORIZATION_PERMIT) {
            return false;
        }

        $userRoles = isset($authorizedContext[ASSOC_TYPE_USER_ROLES]) ? (array) $authorizedContext[ASSOC_TYPE_USER_ROLES] : [];
        if (in_array(ROLE_ID_SITE_ADMIN, $userRoles)) {
            return true;
        }

        $user = $request->getUser();

        return $user && $this->getSubmissionService()->canEditPublication($submission, $user->getId());
    }

    protected function getSubmissionService()
    {
        return Services::get('submission');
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
