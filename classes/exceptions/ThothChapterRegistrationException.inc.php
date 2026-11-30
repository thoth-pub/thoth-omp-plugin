<?php

/**
 * @file plugins/generic/thoth/classes/exceptions/ThothChapterRegistrationException.inc.php
 *
 * Copyright (c) 2026 Lepidus Tecnologia
 * Copyright (c) 2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 */

use ThothApi\Exception\QueryException;

class ThothChapterRegistrationException extends RuntimeException
{
    public int $chapterNumber;
    public string $chapterTitle;

    public function __construct(int $chapterNumber, QueryException $cause, string $chapterTitle = '')
    {
        parent::__construct("Thoth chapter {$chapterNumber} registration failed", 0, $cause);
        $this->chapterNumber = $chapterNumber;
        $this->chapterTitle = $chapterTitle;
    }
}
