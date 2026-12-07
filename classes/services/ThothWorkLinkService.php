<?php

/**
 * @file plugins/generic/thoth/classes/services/ThothWorkLinkService.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothWorkLinkService
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief Find and link existing Thoth books and check linked work status.
 */

namespace APP\plugins\generic\thoth\classes\services;

use APP\plugins\generic\thoth\classes\factories\ThothBookFactory;
use APP\plugins\generic\thoth\classes\pkp\OmpMetadataSource;
use APP\plugins\generic\thoth\classes\repositories\ThothBookRepository;
use APP\publication\Publication;
use APP\submission\Repository as SubmissionRepository;
use APP\submission\Submission;
use Illuminate\Database\ConnectionInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;
use ThothApi\GraphQL\Enums\WorkType;

class ThothWorkLinkService
{
    public function __construct(
        private ThothBookRepository $repository,
        private ThothBookFactory $factory,
        private OmpMetadataSource $metadataSource,
        private SubmissionRepository $submissions,
        private ConnectionInterface $connection
    ) {
    }

    public function getStatus(string $thothWorkId): ?string
    {
        return $this->repository->findById($thothWorkId)?->getWorkStatus();
    }

    public function getCandidate(Publication $publication): ?array
    {
        $doi = $this->factory->getDoi($publication, $this->metadataSource->getFallbackBookDoi($publication));
        if (!$doi) {
            return null;
        }

        $work = $this->repository->getByDoi($doi, [
            'workId', 'doi', 'title', 'workType', 'workStatus',
            'imprint' => ['imprintId', 'imprintName', 'publisherId'],
            'publications' => ['isbn'],
        ]);
        if (!$work || $work->getWorkType() === WorkType::JOURNAL_ISSUE || strcasecmp($doi, (string) $work->getDoi())) {
            return null;
        }

        $imprint = $work->getImprint();
        $publisherId = $imprint?->getPublisherId();
        if (!$imprint?->getImprintId() || !$publisherId || !$this->repository->canEditPublisherWorks($publisherId)) {
            throw new HttpException(403, 'plugins.generic.thoth.link.denied');
        }

        $isbns = [];
        foreach ($work->getPublications() ?? [] as $format) {
            if ($isbn = $format->getIsbn()) {
                $isbns[] = $isbn;
            }
        }

        return [
            'workId' => $work->getWorkId(),
            'title' => $work->getTitle(),
            'workStatus' => $work->getWorkStatus(),
            'doi' => $work->getDoi(),
            'imprintId' => $imprint->getImprintId(),
            'imprintName' => $imprint->getImprintName(),
            'isbns' => array_values(array_unique($isbns)),
        ];
    }

    /** Returns true when this call creates the link. */
    public function link(Submission $submission, int $publicationId, string $workId, string $imprintId): bool
    {
        return $this->connection->transaction(function () use ($submission, $publicationId, $workId, $imprintId): bool {
            $contextId = (int) $submission->getData('contextId');
            $submissionId = $submission->getId();
            // Wait for registrations and compensation before checking who owns this work.
            $this->connection->table('presses')->where('press_id', $contextId)->lockForUpdate()->first();
            $this->connection->table('submissions')->where('submission_id', $submissionId)->lockForUpdate()->first();
            $current = $this->submissions->get($submissionId, $contextId);
            $publication = $current?->getCurrentPublication();
            if (!$publication || $publication->getId() !== $publicationId) {
                throw new HttpException(409, 'plugins.generic.thoth.link.changed');
            }

            $linkedWorkId = $current->getData('thothWorkId');
            if ($linkedWorkId === $workId) {
                return false;
            }
            if ($linkedWorkId) {
                throw new HttpException(409, 'plugins.generic.thoth.link.changed');
            }

            $candidate = $this->getCandidate($publication);
            if ($candidate === null || $candidate['workId'] !== $workId || $candidate['imprintId'] !== $imprintId) {
                throw new HttpException(409, 'plugins.generic.thoth.link.changed');
            }
            if ($this->submissions->getIdsBySetting('thothWorkId', $workId, $contextId)->isNotEmpty()) {
                throw new HttpException(409, 'plugins.generic.thoth.link.usedByAnotherSubmission');
            }

            $this->submissions->edit($current, ['thothWorkId' => $workId]);
            return true;
        });
    }
}
