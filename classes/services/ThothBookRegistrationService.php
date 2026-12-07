<?php

/**
 * @file plugins/generic/thoth/classes/services/ThothBookRegistrationService.php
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

namespace APP\plugins\generic\thoth\classes\services;

use APP\plugins\generic\thoth\classes\exceptions\ThothRegistrationException;
use APP\plugins\generic\thoth\classes\factories\ThothBookFactory;
use APP\plugins\generic\thoth\classes\pkp\OmpMetadataSource;
use APP\plugins\generic\thoth\classes\repositories\ThothWorkRepository;
use APP\publication\Publication;
use APP\submission\Repository as SubmissionRepository;
use APP\submission\Submission;
use Illuminate\Database\ConnectionInterface;
use ThothApi\GraphQL\Enums\WorkStatus;
use Throwable;

class ThothBookRegistrationService
{
    private ThothBookFactory $factory;
    private ThothWorkRepository $repository;
    private ThothAbstractService $abstractService;
    private ThothContributionService $contributionService;
    private ThothLanguageService $languageService;
    private ThothPublicationService $publicationService;
    private ThothReferenceService $referenceService;
    private ThothSubjectService $subjectService;
    private ThothTitleService $titleService;
    private ThothWorkRelationService $workRelationService;
    private ThothFrontcoverService $frontcoverService;

    public function __construct(
        ThothBookFactory $factory,
        ThothWorkRepository $repository,
        ThothAbstractService $abstractService,
        ThothContributionService $contributionService,
        ThothLanguageService $languageService,
        ThothPublicationService $publicationService,
        ThothReferenceService $referenceService,
        ThothSubjectService $subjectService,
        ThothTitleService $titleService,
        ThothWorkRelationService $workRelationService,
        private OmpMetadataSource $metadataSource,
        ThothFrontcoverService $frontcoverService,
        private SubmissionRepository $submissionRepository,
        private ConnectionInterface $connection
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

    public function register(
        Publication $publication,
        string $thothImprintId,
        Submission $submission,
        ?string $workType = null
    ): ThothBookRegistrationResult {
        $thothBook = $this->factory->createFromPublication(
            $publication,
            $this->metadataSource->getBookContext($publication),
            $workType
        );
        $thothBook->setImprintId($thothImprintId);

        $thothBook->setWorkStatus(WorkStatus::FORTHCOMING);

        $previousPublicationData = [];
        foreach (['thothBookId', 'thothUploadFrontcover', 'thothFrontcoverSha256', 'thothFrontcoverUrl'] as $field) {
            $previousPublicationData[$field] = $publication->getData($field);
        }
        $contextId = (int) $submission->getData('contextId');
        $submissionId = $submission->getId();
        $thothBookId = null;
        $createdChapterIds = [];

        try {
            $warning = $this->connection->transaction(function () use (
                $publication,
                $thothBook,
                $thothImprintId,
                $contextId,
                $submissionId,
                &$thothBookId,
                &$createdChapterIds
            ): ?string {
                // Other submissions may register while link operations wait for the press.
                $this->connection->table('presses')->where('press_id', $contextId)->sharedLock()->first();
                $this->connection->table('submissions')->where('submission_id', $submissionId)->lockForUpdate()->first();
                $current = $this->submissionRepository->get($submissionId, $contextId);
                if (!$current || $current->getData('thothWorkId')) {
                    throw new \RuntimeException('The submission already has a Thoth link or no longer exists.');
                }

                $thothBookId = $this->repository->add($thothBook);
                $publication->setData('thothBookId', $thothBookId);
                $this->registerMetadata(
                    $publication,
                    $thothBookId,
                    $thothImprintId,
                    static function (string $chapterId) use (&$createdChapterIds): void {
                        $createdChapterIds[] = $chapterId;
                    }
                );
                $warning = $this->frontcoverService->sync($publication, $thothBookId);
                $this->submissionRepository->edit($current, ['thothWorkId' => $thothBookId]);
                return $warning;
            });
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
                    throw new ThothRegistrationException($thothBookId, $e, $compensationFailures);
                }
            }
            throw $e;
        }

        return new ThothBookRegistrationResult(
            $thothBookId,
            $thothBook->getWorkStatus(),
            $warning === null ? [] : [$warning]
        );
    }

    private function compensate(int $contextId, string $workId, array $chapterIds): array
    {
        return $this->connection->transaction(function () use ($contextId, $workId, $chapterIds): array {
            $this->connection->table('presses')->where('press_id', $contextId)->sharedLock()->first();
            if ($this->submissionRepository->getIdsBySetting('thothWorkId', $workId, $contextId)->isNotEmpty()) {
                return [];
            }

            $failures = [];
            foreach ([...$chapterIds, $workId] as $createdId) {
                try {
                    $this->repository->delete($createdId);
                } catch (Throwable $e) {
                    $failures[$createdId] = $e;
                }
            }
            return $failures;
        });
    }

    private function registerMetadata(
        Publication $publication,
        string $thothBookId,
        string $thothImprintId,
        callable $onChapterCreated
    ): void {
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
        $this->contributionService->registerByPublication($publication);
        $this->publicationService->registerByPublication($publication);
        $this->languageService->registerByPublication($publication);
        $this->subjectService->registerByPublication($publication);
        $this->referenceService->registerByPublication($publication);
        $this->workRelationService->registerByPublication($publication, $thothImprintId, $onChapterCreated);
    }
}
