<?php

/**
 * @file plugins/generic/thoth/classes/exceptions/ThothRegistrationException.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothRegistrationException
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief Preserves the registration failure and the deletion failure for each remaining work
 */

namespace APP\plugins\generic\thoth\classes\exceptions;

use RuntimeException;
use Throwable;

class ThothRegistrationException extends RuntimeException
{
    /** @param non-empty-array<string, Throwable> $compensationFailures */
    public function __construct(
        private string $workId,
        Throwable $failure,
        private array $compensationFailures
    ) {
        $workIds = implode(', ', array_keys($compensationFailures));
        $workIds = htmlspecialchars($workIds, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        parent::__construct('Thoth registration rollback could not delete work IDs ' . $workIds, 0, $failure);
    }

    public function getWorkId(): string
    {
        return $this->workId;
    }

    public function getCompensationFailure(): Throwable
    {
        return $this->compensationFailures[$this->workId] ?? reset($this->compensationFailures);
    }

    /** @return non-empty-array<string, Throwable> */
    public function getCompensationFailures(): array
    {
        return $this->compensationFailures;
    }
}
