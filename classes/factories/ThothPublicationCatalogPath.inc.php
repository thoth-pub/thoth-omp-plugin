<?php

/**
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 */

class ThothPublicationCatalogPath
{
    public static function forPublication($submission, $publication): array
    {
        $publicationId = (int) $publication->getId();
        if ($publicationId === (int) $submission->getData('currentPublicationId')) {
            return [$submission->getBestId()];
        }

        return [$submission->getId(), 'version', $publicationId];
    }
}
