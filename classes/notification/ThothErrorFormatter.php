<?php

/**
 * @file plugins/generic/thoth/classes/notification/ThothErrorFormatter.php
 *
 * Copyright (c) 2026 Lepidus Tecnologia
 * Copyright (c) 2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothErrorFormatter
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief Formats error causes and safe diagnostic context for Thoth operations
 */

namespace APP\plugins\generic\thoth\classes\notification;

use APP\plugins\generic\thoth\classes\exceptions\ThothChapterRegistrationException;
use APP\plugins\generic\thoth\classes\exceptions\ThothRegistrationException;
use APP\publication\Publication;
use PKP\core\PKPString;
use ThothApi\Exception\QueryException;
use Throwable;

class ThothErrorFormatter
{
    public static function reason($error): ?string
    {
        if ($error === null) {
            return null;
        }
        if ($error instanceof \Throwable) {
            $messages = [];
            do {
                $messages[] = self::sanitize($error->getMessage());
                $error = $error->getPrevious();
            } while ($error !== null);
            return implode(': ', array_unique($messages));
        }
        if (is_scalar($error)) {
            return self::sanitize((string) $error);
        }
        if (is_object($error) && method_exists($error, 'getMessage')) {
            return self::sanitize($error->getMessage());
        }
        $reason = json_encode($error, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return $reason === false ? null : self::sanitize($reason);
    }

    private static function sanitize(string $message): string
    {
        $message = preg_replace_callback('~https?://[^\s<>"`]+~i', static function (array $match): string {
            $url = parse_url(rtrim($match[0], "'"));
            if ($url === false || !isset($url['scheme'], $url['host'])) {
                return '[URL redacted]';
            }
            return $url['scheme'] . '://' . $url['host']
                . (isset($url['port']) ? ':' . $url['port'] : '') . ($url['path'] ?? '');
        }, $message);
        $message = preg_replace('/(\b(?:Bearer|Basic)\s+)[^\s;,]+/i', '$1[redacted]', $message);
        $credentials = <<<'REGEX'
~((?:["']?)(?:password|token|secret|api[_-]?key|X-Amz-Signature|X-Amz-Credential|X-Amz-Security-Token)(?:["']?)\s*[:=]\s*)(?:"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|[^\s,;]+)~i
REGEX;
        return preg_replace($credentials, '$1[redacted]', $message);
    }

    public static function message(string $message, $error, bool $escape = false): string
    {
        $reason = self::reason($error);
        if ($reason === null || $reason === '') {
            return $message;
        }
        return ($message === '' ? '' : $message . ': ')
            . ($escape ? htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $reason);
    }

    public static function registrationMessage(Throwable $error, ?Publication $publication = null): string
    {
        if ($error instanceof ThothRegistrationException) {
            return __('plugins.generic.thoth.register.partial');
        }
        $chapterError = $error instanceof ThothChapterRegistrationException;
        $queryError = $chapterError ? $error->getPrevious() : $error;
        if (!$queryError instanceof QueryException) {
            return __('plugins.generic.thoth.register.failed');
        }
        $status = $queryError->getStatusCode();
        if ($status === null || $status >= 500) {
            return __('plugins.generic.thoth.connectionError');
        }
        if ($status === 401 || $status === 403) {
            return __('plugins.generic.thoth.register.permissionDenied');
        }
        $messageKey = 'plugins.generic.thoth.register.remoteError';
        if ($status === 200) {
            $messageKey = match (rtrim(trim($queryError->getMessage()), '.')) {
                'A work with this DOI already exists' => 'plugins.generic.thoth.register.duplicateDoi',
                'Unsupported file format' => 'plugins.generic.thoth.register.unsupportedFormat',
                default => $messageKey,
            };
        }
        $reason = __($messageKey);
        if ($chapterError) {
            return __('plugins.generic.thoth.register.chapterError', [
                'chapter' => $error->chapterTitle !== '' ? $error->chapterTitle : $error->chapterNumber,
                'reason' => $reason,
            ]);
        }

        $operation = self::context($queryError)['field'] ?? null;
        if ($operation === 'createWork' && $messageKey === 'plugins.generic.thoth.register.duplicateDoi') {
            return self::bookDuplicateDoi($publication);
        }
        $target = match ($operation) {
            'createWork' => __('plugins.generic.thoth.register.target.book'),
            'createTitle' => __('plugins.generic.thoth.register.target.title'),
            'createPublication' => __('plugins.generic.thoth.register.target.publicationFormat'),
            default => null,
        };

        return $target === null
            ? $reason
            : __('plugins.generic.thoth.register.errorTarget', ['target' => $target, 'reason' => $reason]);
    }

    public static function bookDuplicateDoi(?Publication $publication): string
    {
        try {
            $title = $publication?->getLocalizedData('title');
        } catch (Throwable) {
            // A title lookup must not replace the original registration error.
            $title = null;
        }
        $title = is_string($title) ? trim(PKPString::html2text($title)) : '';
        $reason = __('plugins.generic.thoth.register.duplicateDoi');

        return $title === ''
            ? __('plugins.generic.thoth.register.bookError', ['reason' => $reason])
            : __('plugins.generic.thoth.register.bookErrorWithTitle', ['title' => $title, 'reason' => $reason]);
    }

    public static function context($error, array $context = []): array
    {
        $context['reason'] = self::reason($error);
        if ($error instanceof \Throwable) {
            $context['exception'] = get_class($error);
            do {
                if ($error instanceof QueryException) {
                    $context['status'] = $error->getStatusCode();
                    // Inspect only operation structure. Never log query literals or variable values.
                    $query = preg_replace('/""".*?"""|"(?:\\\\.|[^"\\\\])*"|#[^\r\n]*/s', '', $error->getQuery() ?? '');
                    if (preg_match('/^\s*(query|mutation|subscription)\b/', $query, $match)) {
                        $context['operation'] = $match[1];
                    } elseif (preg_match('/^\s*\{/', $query)) {
                        $context['operation'] = 'query';
                    }
                    if (preg_match('/\{\s*(?:[A-Za-z_][A-Za-z_0-9]*\s*:\s*)?([A-Za-z_][A-Za-z_0-9]*)/', $query, $match)) {
                        $context['field'] = $match[1];
                    }
                    break;
                }
                $error = $error->getPrevious();
            } while ($error !== null);
        }
        return $context;
    }

    public static function log($error, array $context = []): void
    {
        $context = self::context($error, $context);
        $operation = $context['operation'] ?? 'request';
        if (!empty($context['field'])) {
            $operation .= ' ' . $context['field'];
        }

        $details = [];
        foreach ([
            'status' => 'HTTP',
            'submissionId' => 'submission',
            'contextId' => 'context',
        ] as $key => $label) {
            if (isset($context[$key]) && $context[$key] !== '') {
                $details[] = $label . ' ' . $context[$key];
            }
        }

        $message = 'Thoth ' . $operation . ' failed';
        if ($details) {
            $message .= ' (' . implode(', ', $details) . ')';
        }
        if (isset($context['reason']) && $context['reason'] !== '') {
            $message .= ': ' . $context['reason'];
        }
        // Keep one physical log line, including when a remote error contains control characters.
        error_log(preg_replace('/[\x00-\x1F\x7F]/', ' ', self::sanitize($message)));
    }
}
