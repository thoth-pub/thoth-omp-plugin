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
        $thothBookId = $this->repository->add($thothBook);
        $createdChapterIds = [];

        try {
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
            $warning = null;
            if ($this->frontcoverService || $persistWorkId !== null) {
                $warning = Capsule::connection()->transaction(
                    function () use ($publication, $thothBookId, $persistWorkId): ?string {
                        $warning = $this->frontcoverService
                            ? $this->frontcoverService->sync($publication, $thothBookId)
                            : null;
                        if ($persistWorkId !== null) {
                            $persistWorkId($thothBookId);
                        }
                        return $warning;
                    }
                );
            }
        } catch (Throwable $e) {
            foreach ($previousPublicationData as $field => $value) {
                $publication->setData($field, $value);
            }
            $compensationFailures = [];
            foreach (array_merge($createdChapterIds, [$thothBookId]) as $workId) {
                try {
                    $this->repository->delete($workId);
                } catch (Throwable $compensationFailure) {
                    $compensationFailures[$workId] = $compensationFailure;
                }
            }
            if ($compensationFailures) {
                throw new ThothRegistrationException($e, $compensationFailures);
            }
            throw $e;
        }

        $registrationResult = new ThothBookRegistrationResult($thothBookId);
        $registrationResult->setWarning($warning);
        return $registrationResult;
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
