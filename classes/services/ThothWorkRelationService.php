<?php

/**
 * @file plugins/generic/thoth/classes/services/ThothWorkRelationService.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothWorkRelationService
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief Helper class that encapsulates business logic for Thoth work relations
 */

namespace APP\plugins\generic\thoth\classes\services;

use APP\plugins\generic\thoth\classes\exceptions\MetadataSynchronizationException;
use APP\plugins\generic\thoth\classes\exceptions\ThothChapterCleanupException;
use APP\plugins\generic\thoth\classes\exceptions\ThothChapterRegistrationException;
use APP\plugins\generic\thoth\classes\notification\ThothErrorFormatter;
use APP\plugins\generic\thoth\classes\repositories\ThothWorkRelationRepository;
use PKP\db\DAORegistry;
use ThothApi\Exception\QueryException;
use ThothApi\GraphQL\Enums\RelationType;
use ThothApi\GraphQL\Enums\WorkType;
use Throwable;

class ThothWorkRelationService
{
    private ThothWorkRelationRepository $repository;
    private ThothChapterService $chapterService;

    public function __construct(ThothWorkRelationRepository $repository, ThothChapterService $chapterService)
    {
        $this->repository = $repository;
        $this->chapterService = $chapterService;
    }

    public function register($chapter, $thothRelatedWorkId, $thothImprintId, ?callable $onChapterCreated = null)
    {
        $thothChapterId = $this->chapterService->register(
            $chapter,
            $thothImprintId,
            onChapterCreated: $onChapterCreated
        );

        $thothWorkRelation = $this->repository->new([
            'relatorWorkId' => $thothChapterId,
            'relatedWorkId' => $thothRelatedWorkId,
            'relationType' => RelationType::IS_CHILD_OF,
            'relationOrdinal' => ((int) $chapter->getSequence() + 1)
        ]);

        return $this->repository->add($thothWorkRelation);
    }

    public function registerByPublication($publication, $thothImprintId, ?callable $onChapterCreated = null)
    {
        $thothBookId = $publication->getData('thothBookId');
        $chapters = DAORegistry::getDAO('ChapterDAO')
            ->getByPublicationId($publication->getId())
            ->toArray();
        foreach ($chapters as $index => $chapter) {
            try {
                $this->register($chapter, $thothBookId, $thothImprintId, $onChapterCreated);
            } catch (QueryException $error) {
                try {
                    $title = $chapter->getLocalizedData('title');
                } catch (Throwable) {
                    // A title lookup must not replace the original registration error.
                    $title = null;
                }
                throw new ThothChapterRegistrationException($index + 1, $error, is_string($title) ? trim($title) : '');
            }
        }
    }

    public function synchronizeByPublication($publication, string $thothBookId): array
    {
        $chapters = DAORegistry::getDAO('ChapterDAO')
            ->getByPublicationId($publication->getId())
            ->toArray();
        $thothBook = $this->repository->getByWorkId($thothBookId);

        $deletionsSkipped = $this->update(
            $chapters,
            $thothBookId,
            $thothBook['imprintId'],
            $thothBook['relations'] ?? []
        );
        return $deletionsSkipped ? [ThothPublicationService::DELETION_SKIPPED_WARNING] : [];
    }

    public function update(
        array $chapters,
        string $thothBookId,
        string $thothImprintId,
        array $existingRelations
    ): bool {
        $existingRelations = array_values(array_filter(
            $existingRelations,
            function (array $relation): bool {
                return ($relation['relationType'] ?? null) === RelationType::HAS_CHILD
                    && ($relation['relatedWork']['workType'] ?? null) === WorkType::BOOK_CHAPTER;
            }
        ));
        $desiredChapters = $this->getDesiredChapters($chapters, $thothImprintId);
        $this->assertUniqueDesiredDois($desiredChapters);
        $desiredLandingPageCounts = $this->countDesiredValues($desiredChapters, 'landingPage');
        $desiredTitleCounts = $this->countDesiredValues($desiredChapters, 'title');

        $remainingRelations = $existingRelations;
        $matchedChapters = [];
        $newChapters = [];
        foreach ($desiredChapters as $desiredChapter) {
            $relationKey = $this->findMatchingRelationKey(
                $desiredChapter,
                $remainingRelations,
                $desiredLandingPageCounts,
                $desiredTitleCounts
            );
            if ($relationKey === null) {
                $newChapters[] = $desiredChapter;
                continue;
            }

            $matchedChapters[] = [
                'desired' => $desiredChapter,
                'relation' => $remainingRelations[$relationKey],
            ];
            unset($remainingRelations[$relationKey]);
        }

        foreach ($remainingRelations as $relation) {
            $this->repository->delete($relation['workRelationId']);
            $this->chapterService->delete($relation['relatedWork']['workId']);
        }

        $relationsToReorder = array_filter(
            $matchedChapters,
            function (array $match): bool {
                return (int) $match['relation']['relationOrdinal'] !== $match['desired']['ordinal'];
            }
        );
        $temporaryOrdinal = $this->getTemporaryOrdinal($existingRelations, $desiredChapters);
        foreach ($relationsToReorder as $match) {
            $this->editRelationOrdinal($match['relation'], $temporaryOrdinal++);
        }

        $deletionsSkipped = false;
        foreach ($matchedChapters as $match) {
            $deletionsSkipped = $this->chapterService->update(
                $match['desired']['chapter'],
                $match['relation']['relatedWork'],
                $thothImprintId,
                $match['desired']['work']
            ) || $deletionsSkipped;
        }

        foreach ($relationsToReorder as $match) {
            $this->editRelationOrdinal($match['relation'], $match['desired']['ordinal']);
        }

        foreach ($newChapters as $desiredChapter) {
            $chapter = $desiredChapter['chapter'];
            $previousChapterId = $chapter->getData('thothChapterId');
            $createdChapterId = null;
            try {
                $thothChapterId = $this->chapterService->register(
                    $chapter,
                    $thothImprintId,
                    $desiredChapter['work'],
                    static function (string $workId) use (&$createdChapterId): void {
                        $createdChapterId = $workId;
                    }
                );
                $relation = $this->repository->new([
                    'relatorWorkId' => $thothBookId,
                    'relatedWorkId' => $thothChapterId,
                    'relationType' => RelationType::HAS_CHILD,
                    'relationOrdinal' => $desiredChapter['ordinal'],
                ]);
                $this->repository->add($relation);
            } catch (Throwable $error) {
                if ($createdChapterId !== null) {
                    $chapter->setData('thothChapterId', $previousChapterId);
                    try {
                        $this->chapterService->delete($createdChapterId);
                    } catch (Throwable $cleanupError) {
                        ThothErrorFormatter::log(
                            ThothErrorFormatter::message("Failed to remove Thoth chapter {$createdChapterId}", $cleanupError),
                            ['action' => __METHOD__]
                        );
                        throw new ThothChapterCleanupException($createdChapterId, $error);
                    }
                }
                throw $error;
            }
        }

        return $deletionsSkipped;
    }

    private function getDesiredChapters(array $chapters, string $thothImprintId): array
    {
        $desiredChapters = [];
        foreach ($chapters as $chapter) {
            $work = $this->chapterService->getDesiredWork($chapter, $thothImprintId);
            $desiredChapters[] = [
                'chapter' => $chapter,
                'work' => $work,
                'ordinal' => (int) $chapter->getSequence() + 1,
                'doi' => $this->normalizeDoi($work->getDoi()),
                'landingPage' => $this->normalizeUrl($work->getLandingPage()),
                'title' => $this->normalizeTitle($chapter->getLocalizedFullTitle()),
            ];
        }

        return $desiredChapters;
    }

    private function findMatchingRelationKey(
        array $desiredChapter,
        array $relations,
        array $desiredLandingPageCounts,
        array $desiredTitleCounts
    ): ?int {
        $key = $this->findUniqueMatch(
            $relations,
            fn (array $relation): bool => $desiredChapter['doi'] !== null
                && $this->normalizeDoi($relation['relatedWork']['doi'] ?? null) === $desiredChapter['doi'],
            'DOI'
        );
        if ($key !== null) {
            return $key;
        }

        $landingPage = $desiredChapter['landingPage'];
        if ($landingPage !== null && ($desiredLandingPageCounts[$landingPage] ?? 0) === 1) {
            $key = $this->findUniqueMatch(
                $relations,
                fn (array $relation): bool => $this->normalizeUrl(
                    $relation['relatedWork']['landingPage'] ?? null
                ) === $landingPage,
                'landing page'
            );
            if ($key !== null) {
                return $key;
            }
        }

        $title = $desiredChapter['title'];
        if ($title !== '' && ($desiredTitleCounts[$title] ?? 0) === 1) {
            $key = $this->findUniqueMatch(
                $relations,
                fn (array $relation): bool => $this->normalizeTitle(
                    $relation['relatedWork']['fullTitle'] ?? null
                ) === $title,
                'title'
            );
            if ($key !== null) {
                return $key;
            }
        }

        return $this->findUniqueMatch(
            $relations,
            fn (array $relation): bool => (int) ($relation['relationOrdinal'] ?? 0)
                === $desiredChapter['ordinal'],
            'relation ordinal'
        );
    }

    private function findUniqueMatch(array $relations, callable $matches, string $identity): ?int
    {
        $matchingKeys = [];
        foreach ($relations as $key => $relation) {
            if ($matches($relation)) {
                $matchingKeys[] = $key;
            }
        }

        if (count($matchingKeys) > 1) {
            throw new MetadataSynchronizationException(
                "Ambiguous Thoth chapters with the same {$identity}"
            );
        }

        return $matchingKeys[0] ?? null;
    }

    private function assertUniqueDesiredDois(array $desiredChapters): void
    {
        $counts = $this->countDesiredValues($desiredChapters, 'doi');
        foreach ($counts as $count) {
            if ($count > 1) {
                throw new MetadataSynchronizationException('OMP chapters have the same DOI');
            }
        }
    }

    private function countDesiredValues(array $desiredChapters, string $key): array
    {
        $counts = [];
        foreach ($desiredChapters as $desiredChapter) {
            $value = $desiredChapter[$key];
            if ($value === null || $value === '') {
                continue;
            }
            $counts[$value] = ($counts[$value] ?? 0) + 1;
        }

        return $counts;
    }

    private function getTemporaryOrdinal(array $existingRelations, array $desiredChapters): int
    {
        $ordinals = array_map(
            fn (array $relation): int => (int) ($relation['relationOrdinal'] ?? 0),
            $existingRelations
        );
        $ordinals = array_merge($ordinals, array_column($desiredChapters, 'ordinal'));

        return max([0, ...$ordinals]) + count($existingRelations) + 1;
    }

    private function editRelationOrdinal(array $relation, int $ordinal): void
    {
        $thothRelation = $this->repository->new([
            'workRelationId' => $relation['workRelationId'],
            'relatorWorkId' => $relation['relatorWorkId'],
            'relatedWorkId' => $relation['relatedWorkId'],
            'relationType' => $relation['relationType'],
            'relationOrdinal' => $ordinal,
        ]);
        $this->repository->edit($thothRelation);
    }

    private function normalizeDoi(?string $doi): ?string
    {
        if (empty($doi)) {
            return null;
        }

        $doi = preg_replace('#^(?:https?://(?:dx\.)?doi\.org/|doi:\s*)#i', '', trim($doi));
        return strtolower(rtrim($doi, '/'));
    }

    private function normalizeUrl(?string $url): ?string
    {
        if (empty($url)) {
            return null;
        }

        return rtrim(trim($url), '/');
    }

    private function normalizeTitle(?string $title): string
    {
        return preg_replace('/\s+/', ' ', mb_strtolower(trim((string) $title)));
    }
}
