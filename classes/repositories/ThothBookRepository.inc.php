<?php

/**
 * @file plugins/generic/thoth/tests/classes/repositories/ThothBookRepository.inc.php
 *
 * Copyright (c) 2024-2025 Lepidus Tecnologia
 * Copyright (c) 2024-2025 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothBookRepository
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief A repository to manage Thoth books
 */

use ThothApi\Exception\QueryException;

import('plugins.generic.thoth.classes.repositories.ThothWorkRepository');

class ThothBookRepository extends ThothWorkRepository
{
    public function getByDoi($doi, array $selection = [])
    {
        try {
            return $selection
                ? $this->thothClient->bookByDoi($doi, $selection)
                : $this->thothClient->bookByDoi($doi);
        } catch (QueryException $e) {
            if ($e->getStatusCode() === 200 && rtrim($e->getMessage(), '.') === 'No record was found for the given ID') {
                return null;
            }
            throw $e;
        }
    }

    public function canEditPublisherWorks(string $publisherId): bool
    {
        // Thoth requires the same publisher role for this read and for editing work metadata.
        $query = <<<'GRAPHQL'
            query($publisherId: Uuid!) {
                publisherServiceConfiguration(publisherId: $publisherId) { __typename }
            }
            GRAPHQL;
        try {
            $result = $this->thothClient->rawQuery($query, ['publisherId' => $publisherId]);
        } catch (QueryException $exception) {
            if (
                in_array($exception->getStatusCode(), [401, 403], true)
                || ($exception->getDetails()['extensions']['type'] ?? null) === 'NO_ACCESS'
            ) {
                return false;
            }
            throw $exception;
        }

        return isset($result['publisherServiceConfiguration']['__typename']);
    }

    public function find($filter)
    {
        $thothBooks = $this->thothClient->books([
            'filter' => $filter,
            'limit' => 1
        ]);

        if (empty($thothBooks)) {
            return null;
        }

        return array_shift($thothBooks);
    }
}
