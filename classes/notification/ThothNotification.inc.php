<?php

/**
 * @file plugins/generic/thoth/classes/notification/ThothNotification.php
 *
 * Copyright (c) 2024-2025 Lepidus Tecnologia
 * Copyright (c) 2024-2025 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothNotification
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief Manage function to display plugin notifications
 */

require_once __DIR__ . '/ThothErrorFormatter.inc.php';

class ThothNotification
{
    public function notifySuccess($request, $submission)
    {
        $this->notify($request, $submission, NOTIFICATION_TYPE_SUCCESS, 'plugins.generic.thoth.register.success');
    }

    public function notifyError($request, $submission, $error)
    {
        $this->notify(
            $request,
            $submission,
            NOTIFICATION_TYPE_ERROR,
            'plugins.generic.thoth.register.error',
            $error
        );
    }

    public function notifyRegistrationError(
        $request,
        $submission,
        \Throwable $error,
        string $message,
        bool $disableNotification = false
    ): void {
        if (!$disableNotification) {
            // The legacy notification template inserts the stored message as HTML text.
            $this->sendNotification($request, NOTIFICATION_TYPE_ERROR, str_replace('<', '&lt;', $message));
        }
        $this->logInfo($request, $submission, 'plugins.generic.thoth.register.error.log', $error, $message);
    }

    public function notifyWarning($request, $submission, $messageKey)
    {
        $notificationMgr = new NotificationManager();
        $notificationMgr->createTrivialNotification(
            $request->getUser()->getId(),
            NOTIFICATION_TYPE_WARNING,
            ['contents' => __($messageKey)]
        );
    }

    public function notify($request, $submission, $notificationType, $messageKey, $error = null)
    {
        $contents = __($messageKey);
        $reason = $this->normalizeError($error);
        if ($reason !== null && $reason !== '') {
            $contents .= "\n" . $reason;
        }
        $this->sendNotification($request, $notificationType, $contents);
        $this->logInfo($request, $submission, $messageKey . '.log', $error);
    }

    private function sendNotification($request, $notificationType, string $contents): void
    {
        $notificationMgr = new NotificationManager();
        $notificationMgr->createTrivialNotification(
            $request->getUser()->getId(),
            $notificationType,
            ['contents' => $contents]
        );
    }

    public function logInfo($request, $submission, $messageKey, $error = null, ?string $publicReason = null)
    {
        if ($error !== null) {
            ThothErrorFormatter::log($error, [
                'submissionId' => $submission->getId(),
                'contextId' => $submission->getData('contextId'),
                'action' => $messageKey,
            ]);
        }
        $reason = $publicReason ?? $this->normalizeError($error);
        import('lib.pkp.classes.log.SubmissionLog');
        import('classes.log.SubmissionEventLogEntry');
        SubmissionLog::logEvent(
            $request,
            $submission,
            SUBMISSION_LOG_TYPE_DEFAULT,
            $messageKey,
            ['reason' => $reason]
        );
    }

    protected function normalizeError($error)
    {
        return ThothErrorFormatter::reason($error);
    }

    public function addJavaScriptData($request, $templateMgr)
    {
        $data = ['notificationUrl' => $request->url(null, 'notification', 'fetchNotification')];

        $output = '$.pkp.plugins.generic = $.pkp.plugins.generic || {};';
        $output .= '$.pkp.plugins.generic.thothplugin = $.pkp.plugins.generic.thothplugin || {};';
        $output .= '$.pkp.plugins.generic.thothplugin.notification = ' . json_encode($data) . ';';

        $templateMgr->addJavaScript(
            'notificationData',
            $output,
            [
                'inline' => true,
                'contexts' => 'backend',
            ]
        );
    }

    public function addJavaScript($request, $templateMgr, $plugin)
    {
        $templateMgr->addJavaScript(
            'notification',
            $request->getBaseUrl() . '/' . $plugin->getPluginPath() . '/js/Notification.js',
            [
                'contexts' => 'backend',
                'priority' => STYLE_SEQUENCE_LAST,
            ]
        );
    }
}
