<?php

/**
 * @file plugins/generic/thoth/classes/services/ThothWorkLinkService.inc.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothWorkLinkService
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief Check whether a locally linked Work still exists in Thoth
 */

use Illuminate\Database\Capsule\Manager as Capsule;
use Symfony\Component\HttpKernel\Exception\HttpException;
use ThothApi\Exception\QueryException;
use ThothApi\GraphQL\Enums\WorkType;

import('plugins.generic.thoth.classes.factories.ThothBookFactory');
import('plugins.generic.thoth.classes.repositories.ThothBookRepository');

class ThothWorkLinkService
{
    private const WORK_NOT_FOUND_MESSAGE = 'No record was found for the given ID';

    private $repository;
    private $factory;

    public function __construct(ThothBookRepository $repository, ThothBookFactory $factory)
    {
        $this->repository = $repository;
        $this->factory = $factory;
    }

    public function getStatus($thothWorkId)
    {
        try {
            return $this->repository->get($thothWorkId)->getWorkStatus();
        } catch (QueryException $exception) {
            if (
                $exception->getStatusCode() === 200
                && rtrim($exception->getMessage(), '.') === self::WORK_NOT_FOUND_MESSAGE
            ) {
                return null;
            }

            throw $exception;
        }
    }

    public function getCandidate($publication): ?array
    {
        $doi = $this->factory->getDoi($publication);
        if (!$doi) {
            return null;
        }

        $work = $this->repository->getByDoi($doi, [
            'workId', 'doi', 'title', 'workType', 'workStatus',
            'imprint' => ['imprintId', 'imprintName', 'publisherId'],
            'publications' => ['isbn'],
        ]);
        if (!$work || $work->getWorkType() === WorkType::JOURNAL_ISSUE || strcasecmp($doi, (string) $work->getDoi()) !== 0) {
            return null;
        }

        $imprint = $work->getImprint();
        $publisherId = $imprint ? $imprint->getPublisherId() : null;
        if (!$publisherId || !$imprint->getImprintId() || !$this->repository->canEditPublisherWorks($publisherId)) {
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
    public function link($submission, int $publicationId, string $workId, string $imprintId, $request): bool
    {
        return Capsule::connection()->transaction(function () use (
            $submission,
            $publicationId,
            $workId,
            $imprintId,
            $request
        ): bool {
            $contextId = (int) $submission->getData('contextId');
            $submissionId = $submission->getId();
            // New registration takes the same press lock before creating a work.
            Capsule::connection()->table('presses')->where('press_id', $contextId)->lockForUpdate()->first();
            Capsule::connection()->table('submissions')->where('submission_id', $submissionId)->lockForUpdate()->first();
            $current = Services::get('submission')->get($submissionId);
            $publication = $current && (int) $current->getData('contextId') === $contextId
                ? $current->getCurrentPublication()
                : null;
            if (!$publication || (int) $publication->getId() !== $publicationId) {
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
            if (DAORegistry::getDAO('SubmissionDAO')->getIdsBySetting('thothWorkId', $workId, $contextId)) {
                throw new HttpException(409, 'plugins.generic.thoth.link.usedByAnotherSubmission');
            }

            Services::get('submission')->edit($current, ['thothWorkId' => $workId], $request);
            return true;
        });
    }
}
