<?php

/**
 * @file plugins/generic/thoth/classes/api/ThothEndpoint.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothEndpoint
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief Thoth endpoints for OMP API
 */

namespace APP\plugins\generic\thoth\classes\api;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\thoth\classes\components\forms\FeatureVideoForm;
use APP\plugins\generic\thoth\classes\exceptions\MetadataSynchronizationException;
use APP\plugins\generic\thoth\classes\exceptions\ThothChapterCleanupException;
use APP\plugins\generic\thoth\classes\exceptions\ThothChapterRegistrationException;
use APP\plugins\generic\thoth\classes\notification\ThothErrorFormatter;
use APP\plugins\generic\thoth\classes\notification\ThothNotification;
use APP\submission\Submission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as IlluminateRequest;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PKP\core\PKPBaseController;
use PKP\core\PKPRequest;
use PKP\db\DAORegistry;
use PKP\handler\APIHandler;
use PKP\plugins\interfaces\HasAuthorizationPolicy;
use PKP\security\authorization\SubmissionAccessPolicy;
use PKP\security\Role;
use PKP\userGroup\UserGroup;
use Symfony\Component\HttpKernel\Exception\HttpException;
use ThothApi\Exception\QueryException;

class ThothEndpoint implements HasAuthorizationPolicy
{
    public function __construct(
        private \Closure $bookService,
        private \Closure $registrationService,
        private \Closure $synchronizationService,
        private \Closure $workLinkService,
        private \Closure $meService,
        private \Closure $featureVideoService,
        private \Closure $workRepository,
        private ThothNotification $notification
    ) {
    }

    public function addEndpoints(string $hookName, PKPBaseController $apiController, APIHandler $apiHandler): bool
    {
        $apiHandler->addRoute(
            'PUT',
            '{submissionId}/register',
            $this->register(...),
            'thoth.register',
            ThothRegistrationAuthorization::ROLES,
            new ThothRegistrationAuthorization()
        );

        $apiHandler->addRoute(
            'PUT',
            '{submissionId}/publications/{publicationId}/linkThothWork',
            $this->linkWork(...),
            'thoth.linkWork',
            [
                Role::ROLE_ID_SITE_ADMIN,
                Role::ROLE_ID_MANAGER,
            ],
            new ThothWriteAuthorization(true)
        );

        $apiHandler->addRoute(
            'GET',
            '{submissionId}/thothWorkStatus',
            $this->getWorkStatus(...),
            'thoth.workStatus',
            [
                Role::ROLE_ID_SITE_ADMIN,
                Role::ROLE_ID_MANAGER,
                Role::ROLE_ID_SUB_EDITOR,
                Role::ROLE_ID_ASSISTANT,
            ],
            $this
        );

        $apiHandler->addRoute(
            'DELETE',
            '{submissionId}/thothWork',
            $this->unlinkWork(...),
            'thoth.unlinkWork',
            [
                Role::ROLE_ID_SITE_ADMIN,
                Role::ROLE_ID_MANAGER,
                Role::ROLE_ID_SUB_EDITOR,
                Role::ROLE_ID_ASSISTANT,
            ],
            new ThothWriteAuthorization(false)
        );

        $apiHandler->addRoute(
            'PUT',
            '{submissionId}/publications/{publicationId}/synchronize',
            $this->synchronize(...),
            'thoth.synchronize',
            [
                Role::ROLE_ID_SITE_ADMIN,
                Role::ROLE_ID_MANAGER,
                Role::ROLE_ID_SUB_EDITOR,
                Role::ROLE_ID_ASSISTANT,
            ],
            new ThothWriteAuthorization(true)
        );

        $apiHandler->addRoute(
            'GET',
            '{submissionId}/featureVideo',
            $this->getFeatureVideoForm(...),
            'thoth.featureVideo.form',
            [
                Role::ROLE_ID_SITE_ADMIN,
                Role::ROLE_ID_MANAGER,
                Role::ROLE_ID_SUB_EDITOR,
                Role::ROLE_ID_ASSISTANT,
            ],
            $this
        );

        $apiHandler->addRoute(
            'POST',
            '{submissionId}/featureVideo',
            $this->uploadFeatureVideo(...),
            'thoth.featureVideo.upload',
            [
                Role::ROLE_ID_SITE_ADMIN,
                Role::ROLE_ID_MANAGER,
                Role::ROLE_ID_SUB_EDITOR,
                Role::ROLE_ID_ASSISTANT,
            ],
            new ThothWriteAuthorization(false)
        );

        return false;
    }

    public function getPolicies(PKPRequest $request, array &$args, array $roleAssignments): array
    {
        return [new SubmissionAccessPolicy($request, $args, $roleAssignments)];
    }

    public function register(IlluminateRequest $illuminateRequest): JsonResponse
    {
        $request = Application::get()->getRequest();
        $submissionId = (int) $illuminateRequest->route('submissionId');
        $submission = Repo::submission()->get($submissionId);

        $thothImprintId = $illuminateRequest->input('thothImprintId');
        if (!$thothImprintId) {
            return response()->json(
                ['thothImprintId' => [__('plugins.generic.thoth.imprint.required')]],
                Response::HTTP_BAD_REQUEST
            );
        }

        if (!$submission) {
            return response()->json(
                ['error' => __('api.404.resourceNotFound')],
                Response::HTTP_NOT_FOUND
            );
        }

        if (!$request->getContext()) {
            return response()->json(
                ['error' => __('api.submissions.403.contextRequired')],
                Response::HTTP_FORBIDDEN
            );
        }

        if ($submission->getData('thothWorkId')) {
            return response()->json(
                ['error' => __('plugins.generic.thoth.api.403.alreadyRegistered')],
                Response::HTTP_FORBIDDEN
            );
        }

        if ($illuminateRequest->has('publicationId')) {
            $publicationId = $illuminateRequest->input('publicationId');
            $validId = (is_int($publicationId) || is_string($publicationId))
                && filter_var($publicationId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false;
            $publication = $validId ? Repo::publication()->get((int) $publicationId, $submissionId) : null;
        } else {
            $publication = $submission->getCurrentPublication();
        }
        if (!$publication) {
            return response()->json(
                ['error' => __('api.404.resourceNotFound')],
                Response::HTTP_NOT_FOUND
            );
        }

        $failure = [
            'id' => $submission->getId(),
            'errors' => []
        ];

        try {
            $failure['errors'] = ($this->bookService)()->validate($publication);
        } catch (\Exception $e) {
            ThothErrorFormatter::log($e, ['action' => __METHOD__]);
            $failure['errors'][] = ThothErrorFormatter::registrationMessage($e);
        }

        if ($failure['errors']) {
            return response()->json($failure, Response::HTTP_BAD_REQUEST);
        }

        $disableNotification = (bool) $illuminateRequest->input('disableNotification', false);
        try {
            $registrationResult = ($this->registrationService)()->register(
                $publication,
                $thothImprintId,
                $submission,
                $illuminateRequest->input('thothWorkType')
            );
        } catch (\Throwable $e) {
            $message = ThothErrorFormatter::registrationMessage($e, $publication);
            $this->notification->notifyRegistrationError(
                $request,
                $submission,
                $e,
                $message,
                $disableNotification || (bool) $illuminateRequest->input('disableErrorNotification', false)
            );
            $failure['errors'][] = $message;
            if ($e instanceof QueryException || $e instanceof ThothChapterRegistrationException) {
                return response()->json($failure, Response::HTTP_BAD_REQUEST);
            }
            $failure['errorMessage'] = $message;
            return response()->json($failure, Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $thothBookId = $registrationResult->getWorkId();
        $this->handleNotification(
            $request,
            $submission,
            true,
            $disableNotification,
            null,
            $registrationResult->getWarnings()
        );

        $thothWork = ($this->workRepository)()->get($thothBookId);
        $thothWorkStatus = $thothWork->getWorkStatus();

        $submission = Repo::submission()->get($submission->getId());

        $userGroups = UserGroup::withContextIds($submission->getData('contextId'))->get();

        $genreDao = DAORegistry::getDAO('GenreDAO');
        $genres = $genreDao->getByContextId($submission->getData('contextId'))->toArray();

        $routeController = PKPBaseController::getRouteController();
        $userRoles = (array) $routeController->getAuthorizedContextObject(Application::ASSOC_TYPE_USER_ROLES);

        $submissionProps = Repo::submission()->getSchemaMap()->map(
            $submission,
            $userGroups,
            $genres,
            $userRoles
        );
        $submissionProps['thothWorkStatus'] = $thothWorkStatus;

        return response()->json(
            $submissionProps,
            Response::HTTP_OK
        );
    }

    public function getWorkStatus(IlluminateRequest $illuminateRequest): JsonResponse
    {
        $submissionId = (int) $illuminateRequest->route('submissionId');
        $submission = Repo::submission()->get($submissionId);

        if (!$submission) {
            return response()->json(
                ['error' => __('api.404.resourceNotFound')],
                Response::HTTP_NOT_FOUND
            );
        }

        $thothWorkId = $submission->getData('thothWorkId');
        if (!$thothWorkId) {
            return response()->json(
                ['error' => __('plugins.generic.thoth.status.unregistered')],
                Response::HTTP_NOT_FOUND
            );
        }

        try {
            $workStatus = ($this->workLinkService)()->getStatus($thothWorkId);
            if ($workStatus === null) {
                return response()->json(
                    [
                        'error' => __('plugins.generic.thoth.status.notFound'),
                        'workNotFound' => true,
                    ],
                    Response::HTTP_NOT_FOUND
                );
            }

            return response()->json(
                ['workStatus' => $workStatus],
                Response::HTTP_OK
            );
        } catch (\Exception $e) {
            ThothErrorFormatter::log($e, ['action' => __METHOD__]);
            return response()->json(
                ['error' => ThothErrorFormatter::message(__('plugins.generic.thoth.connectionError'), $e)],
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    public function linkWork(IlluminateRequest $illuminateRequest): JsonResponse
    {
        $request = Application::get()->getRequest();
        $context = $request->getContext();
        if (!$context) {
            return response()->json(['error' => __('api.submissions.403.contextRequired')], 403);
        }
        $submission = Repo::submission()->get((int) $illuminateRequest->route('submissionId'), $context->getId());
        if (!$submission) {
            return response()->json(['error' => __('api.404.resourceNotFound')], 404);
        }

        $workId = $illuminateRequest->input('workId');
        $imprintId = $illuminateRequest->input('imprintId');
        $publicationId = (int) $illuminateRequest->route('publicationId');
        if (!Str::isUuid($workId) || !Str::isUuid($imprintId)) {
            return response()->json(['error' => __('plugins.generic.thoth.link.changed')], 422);
        }

        try {
            $linked = ($this->workLinkService)()->link($submission, $publicationId, $workId, $imprintId);
        } catch (HttpException $e) {
            return response()->json(['error' => __($e->getMessage())], $e->getStatusCode());
        } catch (QueryException $e) {
            ThothErrorFormatter::log($e, ['action' => __METHOD__]);
            return response()->json(['error' => __('plugins.generic.thoth.connectionError')], 502);
        }

        if ($linked) {
            try {
                $warnings = $this->synchronizeLinkedMetadata($submission, $publicationId, $workId, currentOnly: true);
            } catch (\Throwable $e) {
                ThothErrorFormatter::log($e, ['action' => __METHOD__]);
                return response()->json([
                    'status' => true,
                    'warning' => __('plugins.generic.thoth.link.synchronizationFailed'),
                ]);
            }
            $this->handleNotification($request, $submission, true, false, null, $warnings);
        }

        return response()->json(['status' => true]);
    }

    public function unlinkWork(IlluminateRequest $illuminateRequest): JsonResponse
    {
        $submissionId = (int) $illuminateRequest->route('submissionId');
        $submission = Repo::submission()->get($submissionId);

        if (!$submission) {
            return response()->json(
                ['error' => __('api.404.resourceNotFound')],
                Response::HTTP_NOT_FOUND
            );
        }

        $thothWorkId = $submission->getData('thothWorkId');
        if (!$thothWorkId) {
            return response()->json(
                ['error' => __('plugins.generic.thoth.status.unregistered')],
                Response::HTTP_NOT_FOUND
            );
        }

        try {
            $workStatus = ($this->workLinkService)()->getStatus($thothWorkId);
            if ($workStatus !== null) {
                return response()->json(
                    ['error' => __('plugins.generic.thoth.unlink.existingWork')],
                    Response::HTTP_CONFLICT
                );
            }
        } catch (\Exception $e) {
            ThothErrorFormatter::log($e, ['action' => __METHOD__]);
            return response()->json(
                ['error' => ThothErrorFormatter::message(__('plugins.generic.thoth.connectionError'), $e)],
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }

        return DB::transaction(function () use ($submission, $submissionId, $thothWorkId): JsonResponse {
            DB::table('submissions')->where('submission_id', $submissionId)->lockForUpdate()->first();
            $current = Repo::submission()->get($submissionId, (int) $submission->getData('contextId'));
            if (!$current) {
                return response()->json(['error' => __('api.404.resourceNotFound')], 404);
            }
            $currentWorkId = $current->getData('thothWorkId');
            if ($currentWorkId && $currentWorkId !== $thothWorkId) {
                return response()->json(['error' => __('plugins.generic.thoth.link.changed')], 409);
            }
            if ($currentWorkId) {
                Repo::submission()->edit($current, ['thothWorkId' => null]);
            }
            return response()->json(['status' => true], Response::HTTP_OK);
        });
    }

    public function synchronize(IlluminateRequest $illuminateRequest): JsonResponse
    {
        $request = Application::get()->getRequest();
        $context = $request->getContext();
        $submission = Repo::submission()->get((int) $illuminateRequest->route('submissionId'));
        $publication = Repo::publication()->get((int) $illuminateRequest->route('publicationId'));

        if (
            !$submission
            || !$publication
            || (int) $publication->getData('submissionId') !== (int) $submission->getId()
        ) {
            return response()->json(
                ['errorMessage' => __('api.404.resourceNotFound')],
                Response::HTTP_NOT_FOUND
            );
        }

        if (!$context || (int) $submission->getData('contextId') !== (int) $context->getId()) {
            return response()->json(
                ['errorMessage' => __('api.submissions.403.contextRequired')],
                Response::HTTP_FORBIDDEN
            );
        }

        $thothWorkId = $submission->getData('thothWorkId');
        if (!$thothWorkId) {
            return response()->json(
                ['errorMessage' => __('plugins.generic.thoth.status.unregistered')],
                Response::HTTP_FORBIDDEN
            );
        }

        try {
            $warning = $this->synchronizeLinkedMetadata($submission, $publication->getId(), $thothWorkId);
            $this->handleNotification($request, $submission, true, false, null, $warning);
        } catch (HttpException $exception) {
            return response()->json(['errorMessage' => __($exception->getMessage())], $exception->getStatusCode());
        } catch (MetadataSynchronizationException $exception) {
            return response()->json(
                ['errorMessage' => __('plugins.generic.thoth.synchronize.ambiguousMetadata')],
                Response::HTTP_CONFLICT
            );
        } catch (ThothChapterCleanupException $exception) {
            ThothErrorFormatter::log($exception, ['action' => __METHOD__]);
            $message = ThothErrorFormatter::message('', $exception->getMessage(), true);
            $this->handleNotification($request, $submission, false, false, $message);
            return response()->json(['errorMessage' => $message], Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (QueryException $exception) {
            $this->handleNotification($request, $submission, false, false, $exception);
            return response()->json(
                ['errorMessage' => ThothErrorFormatter::message(__('plugins.generic.thoth.connectionError'), $exception)],
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }

        return response()->json(['status' => true], Response::HTTP_OK);
    }

    private function synchronizeLinkedMetadata(
        Submission $submission,
        int $publicationId,
        string $workId,
        bool $currentOnly = false
    ): array {
        $result = DB::transaction(function () use ($submission, $publicationId, $workId, $currentOnly): array|\Throwable {
            $submissionId = $submission->getId();
            DB::table('submissions')->where('submission_id', $submissionId)->lockForUpdate()->first();
            $current = Repo::submission()->get($submissionId, (int) $submission->getData('contextId'));
            if (!$current || $current->getData('thothWorkId') !== $workId) {
                throw new HttpException(409, 'plugins.generic.thoth.link.changed');
            }
            $publication = $currentOnly ? $current->getCurrentPublication()
                : Repo::publication()->get($publicationId, $submissionId);
            if (!$publication || $publication->getId() !== $publicationId) {
                throw new HttpException(409, 'plugins.generic.thoth.link.changed');
            }
            try {
                return ($this->synchronizationService)()->synchronize($publication, $workId);
            } catch (\Throwable $e) {
                // Preserve local changes for remote steps that already succeeded before the failure.
                return $e;
            }
        });
        if ($result instanceof \Throwable) {
            throw $result;
        }
        return $result;
    }

    public function getFeatureVideoForm(IlluminateRequest $illuminateRequest): JsonResponse
    {
        $submissionId = (int) $illuminateRequest->route('submissionId');
        $submission = Repo::submission()->get($submissionId);
        if (!$submission) {
            return response()->json(
                ['error' => __('api.404.resourceNotFound')],
                Response::HTTP_NOT_FOUND
            );
        }

        $request = Application::get()->getRequest();
        $context = $request->getContext();
        if (!$context || (int) $submission->getData('contextId') !== (int) $context->getId()) {
            return response()->json(
                ['error' => __('api.submissions.403.contextRequired')],
                Response::HTTP_FORBIDDEN
            );
        }

        $dispatcher = $request->getDispatcher();
        $featureVideoUrl = $dispatcher->url(
            $request,
            Application::ROUTE_API,
            $context->getData('urlPath'),
            '_submissions/' . $submissionId . '/featureVideo'
        );
        $temporaryFilesUrl = $dispatcher->url(
            $request,
            Application::ROUTE_API,
            $context->getData('urlPath'),
            'temporaryFiles'
        );
        try {
            $existingVideo = $submission->getData('thothWorkId')
                ? ($this->workRepository)()->getFeatureVideo($submission->getData('thothWorkId'))
                : null;
            $form = new FeatureVideoForm(
                $featureVideoUrl,
                $temporaryFilesUrl,
                ($this->meService)()->hasCdnWritePermission(),
                (bool) $existingVideo
            );
        } catch (\Throwable $exception) {
            ThothErrorFormatter::log($exception, ['action' => __METHOD__]);
            return response()->json(
                ['error' => ThothErrorFormatter::message(__('plugins.generic.thoth.connectionError'), $exception)],
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }

        return response()->json($form->getConfig(), Response::HTTP_OK);
    }

    public function uploadFeatureVideo(IlluminateRequest $illuminateRequest): JsonResponse
    {
        $request = Application::get()->getRequest();
        $context = $request->getContext();
        $user = $request->getUser();
        $submissionId = (int) $illuminateRequest->route('submissionId');
        $submission = Repo::submission()->get($submissionId);
        if (!$submission) {
            return response()->json(
                ['error' => __('api.404.resourceNotFound')],
                Response::HTTP_NOT_FOUND
            );
        }
        if (!$context || (int) $submission->getData('contextId') !== (int) $context->getId() || !$user) {
            return response()->json(
                ['error' => __('api.submissions.403.contextRequired')],
                Response::HTTP_FORBIDDEN
            );
        }

        $title = trim((string) $illuminateRequest->input('title'));
        $temporaryFileId = (int) $illuminateRequest->input('video.temporaryFileId');
        $errors = [];
        if ($title === '') {
            $errors['title'] = [__('form.required')];
        }
        if (!$temporaryFileId) {
            $errors['video'] = [__('form.required')];
        }
        if ($errors) {
            return response()->json($errors, Response::HTTP_BAD_REQUEST);
        }

        try {
            if (!($this->meService)()->hasCdnWritePermission()) {
                return response()->json(
                    ['video' => [__('plugins.generic.thoth.fileUpload.error.missingCdnWritePermission')]],
                    Response::HTTP_FORBIDDEN
                );
            }

            $metadata = ($this->featureVideoService)()->upload(
                $submission,
                $title,
                $temporaryFileId,
                (int) $user->getId()
            );
            return response()->json($metadata, Response::HTTP_OK);
        } catch (InvalidArgumentException $exception) {
            return response()->json(
                ['video' => [__('plugins.generic.thoth.featureVideo.invalidFile')]],
                Response::HTTP_BAD_REQUEST
            );
        } catch (\Throwable $exception) {
            ThothErrorFormatter::log($exception, ['action' => __METHOD__]);
            return response()->json(
                ['error' => ThothErrorFormatter::message(__('plugins.generic.thoth.connectionError'), $exception)],
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    private function handleNotification(
        $request,
        $submission,
        $success,
        $disableNotification,
        $errorMessage = null,
        array $warnings = []
    ): void {
        if ($disableNotification) {
            $this->notification->logInfo(
                $request,
                $submission,
                $success ? 'plugins.generic.thoth.register.success.log' : 'plugins.generic.thoth.register.error.log',
                $errorMessage
            );
            return;
        }

        $success
            ? $this->notification->notifySuccess($request, $submission)
            : $this->notification->notifyError($request, $submission, $errorMessage);
        foreach ($warnings as $warningMessage) {
            $this->notification->notifyWarning($request, $submission, $warningMessage);
        }
    }
}
