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
            $warning = $this->connection->transaction(
                function () use ($publication, $submission, $thothBookId): ?string {
                    $warning = $this->frontcoverService->sync($publication, $thothBookId);
                    $this->submissionRepository->edit($submission, ['thothWorkId' => $thothBookId]);
                    return $warning;
                }
            );
        } catch (Throwable $e) {
            foreach ($previousPublicationData as $field => $value) {
                $publication->setData($field, $value);
            }
            $compensationFailures = [];
            foreach ([...$createdChapterIds, $thothBookId] as $workId) {
                try {
                    $this->repository->delete($workId);
                } catch (Throwable $compensationFailure) {
                    $compensationFailures[$workId] = $compensationFailure;
                }
            }
            if ($compensationFailures) {
                throw new ThothRegistrationException($thothBookId, $e, $compensationFailures);
            }
            throw $e;
        }

        return new ThothBookRegistrationResult($thothBookId, $warning === null ? [] : [$warning]);
    }

    private function registerMetadata($publication, string $thothBookId): void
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
