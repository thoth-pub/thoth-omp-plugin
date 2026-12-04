<?php

class ThothChapterCleanupException extends RuntimeException
{
    public function __construct(string $workId, Throwable $cause)
    {
        parent::__construct("Could not remove the newly created Thoth chapter {$workId}", 0, $cause);
    }
}
