<?php

/**
 * @file plugins/generic/thoth/classes/exceptions/ThothChapterRegistrationException.php
 *
 * Copyright (c) 2026 Lepidus Tecnologia
 * Copyright (c) 2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 */

namespace APP\plugins\generic\thoth\classes\exceptions;

use RuntimeException;
use ThothApi\Exception\QueryException;

class ThothChapterRegistrationException extends RuntimeException
{
    public function __construct(
        public readonly int $chapterNumber,
        QueryException $cause,
        public readonly string $chapterTitle = ''
    ) {
        parent::__construct("Thoth chapter {$chapterNumber} registration failed", 0, $cause);
    }
}
