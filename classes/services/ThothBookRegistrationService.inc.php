<?php

/**
 * @file plugins/generic/thoth/classes/services/ThothBookRegistrationService.inc.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothBookRegistrationService
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief Coordinates full Thoth book registration workflows
 */

use Illuminate\Database\Capsule\Manager as Capsule;
use ThothApi\GraphQL\Enums\WorkStatus;

import('plugins.generic.thoth.classes.services.ThothBookRegistrationResult');
import('plugins.generic.thoth.classes.exceptions.ThothRegistrationException');

class ThothBookRegistrationService
{
    private $factory;
    private $repository;
    private $abstractService;
    private $contributionService;
    private $languageService;
    private $publicationService;
    private $referenceService;
    private $subjectService;
    private $titleService;
    private $workRelationService;
    private $frontcoverService;

    public function __construct(
        $factory,
        $repository,
        $abstractService,
        $contributionService,
        $languageService,
        $publicationService,
        $referenceService,
        $subjectService,
        $titleService,
        $workRelationService,
        $frontcoverService = null
    ) {
        $this->factory = $factory;
        $this->repository = $repository;
        $this->abstractService = $abstractService;
        $this->contributionService = $contributionService;
        $this->languageService = $languageService;
        $this->publicationService = $publicationService;
        $this->referenceService = $referenceService;
        $this->subjectService = $subjectService;
        $this->titleService = $titleService;
        $this->workRelationService = $workRelationService;
        $this->frontcoverService = $frontcoverService;
    }

    public function register($publication, $thothImprintId, ?callable $persistWorkId = null)
    {
        $thothBook = $this->factory->createFromPublication($publication);
        $thothBook->setImprintId($thothImprintId);

        $thothBook->setWorkStatus(WorkStatus::FORTHCOMING);

        $previousPublicationData = [];
        foreach (['thothBookId', 'thothUploadFrontcover', 'thothFrontcoverSha256', 'thothFrontcoverUrl'] as $field) {
            $previousPublicationData[$field] = $publication->getData($field);
        }
        $submissionId = (int) $publication->getData('submissionId');
        $submission = $submissionId ? Services::get('submission')->get($submissionId) : null;
        if ($submissionId && !$submission) {
            throw new RuntimeException('The submission no longer exists.');
        }
        $contextId = $submission ? (int) $submission->getData('contextId') : null;
        $thothBookId = null;
        $createdChapterIds = [];

        $register = function () use (
            $publication,
            $thothBook,
            $thothImprintId,
            $submissionId,
            $contextId,
            $persistWorkId,
            &$thothBookId,
            &$createdChapterIds
        ): ?string {
            $current = null;
            if ($contextId !== null) {
                // Use the same lock as linking before a new work is visible in Thoth.
                Capsule::connection()->table('presses')->where('press_id', $contextId)->lockForUpdate()->first();
                Capsule::connection()->table('submissions')
                    ->where('submission_id', $submissionId)->lockForUpdate()->first();
                $current = Services::get('submission')->get($submissionId);
                if (!$current || (int) $current->getData('contextId') !== $contextId || $current->getData('thothWorkId')) {
                    throw new RuntimeException('The submission already has a Thoth link or no longer exists.');
                }
            }

            $thothBookId = $this->repository->add($thothBook);
            $publication->setData('thothBookId', $thothBookId);
            $this->registerMetadata($publication, $thothBookId);
            $this->contributionService->registerByPublication($publication);
            $this->publicationService->registerByPublication($publication);
            $this->languageService->registerByPublication($publication);
            $this->subjectService->registerByPublication($publication);
            $this->referenceService->registerByPublication($publication);
            $this->workRelationService->registerByPublication(
                $publication,
                $thothImprintId,
                static function (string $chapterId) use (&$createdChapterIds): void {
                    $createdChapterIds[] = $chapterId;
                }
            );

            $warning = $this->frontcoverService ? $this->frontcoverService->sync($publication, $thothBookId) : null;
            if ($persistWorkId !== null) {
                $persistWorkId($thothBookId, $current);
            }
            return $warning;
        };

        try {
            $warning = $contextId !== null || $this->frontcoverService || $persistWorkId !== null
                ? Capsule::connection()->transaction($register)
                : $register();
        } catch (Throwable $e) {
            foreach ($previousPublicationData as $field => $value) {
                $publication->setData($field, $value);
            }
            if ($thothBookId !== null) {
                try {
                    $compensationFailures = $this->compensate($contextId, $thothBookId, $createdChapterIds);
                } catch (Throwable $compensationFailure) {
                    $compensationFailures = [$thothBookId => $compensationFailure];
                }
                if ($compensationFailures) {
                    throw new ThothRegistrationException($e, $compensationFailures);
                }
            }
            throw $e;
        }

        $registrationResult = new ThothBookRegistrationResult($thothBookId);
        $registrationResult->setWarning($warning);
        return $registrationResult;
    }

    private function compensate(?int $contextId, string $workId, array $chapterIds): array
    {
        $deleteWorks = function () use ($contextId, $workId, $chapterIds): array {
            if ($contextId !== null) {
                Capsule::connection()->table('presses')->where('press_id', $contextId)->lockForUpdate()->first();
                if (DAORegistry::getDAO('SubmissionDAO')->getIdsBySetting('thothWorkId', $workId, $contextId)) {
                    return [];
                }
            }

            $failures = [];
            foreach (array_merge($chapterIds, [$workId]) as $createdId) {
                try {
                    $this->repository->delete($createdId);
                } catch (Throwable $e) {
                    $failures[$createdId] = $e;
                }
            }
            return $failures;
        };

        return $contextId !== null ? Capsule::connection()->transaction($deleteWorks) : $deleteWorks();
    }

    private function registerMetadata($publication, $thothBookId)
    {
        $this->titleService->registerByPublication(
            $publication,
            $thothBookId,
            $publication->getData('locale')
        );
        $this->abstractService->registerByPublication(
            $publication,
            $thothBookId,
            $publication->getData('locale')
        );
    }
}
