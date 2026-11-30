<?php

/**
 * @file plugins/generic/thoth/classes/notification/ThothNotification.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothNotification
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief Manage function to display plugin notifications
 */

namespace APP\plugins\generic\thoth\classes\notification;

use APP\core\Application;
use APP\facades\Repo;
use APP\notification\NotificationManager;
use PKP\core\Core;
use PKP\log\event\PKPSubmissionEventLogEntry;
use PKP\notification\Notification;

class ThothNotification
{
    public function notifySuccess($request, $submission)
    {
        $this->notify(
            $request,
            $submission,
            Notification::NOTIFICATION_TYPE_SUCCESS,
            'plugins.generic.thoth.register.success'
        );
    }

    public function notifyError($request, $submission, $error)
    {
        $this->notify(
            $request,
            $submission,
            Notification::NOTIFICATION_TYPE_ERROR,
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
            $this->sendNotification($request, Notification::NOTIFICATION_TYPE_ERROR, str_replace('<', '&lt;', $message));
        }
        $this->logInfo($request, $submission, 'plugins.generic.thoth.register.error.log', $error, $message);
    }

    public function notifyWarning($request, $submission, $messageKey)
    {
        $notificationMgr = new NotificationManager();
        $notificationMgr->createTrivialNotification(
            $request->getUser()->getId(),
            Notification::NOTIFICATION_TYPE_WARNING,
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
        $currentUser = $request->getUser();
        $eventLog = Repo::eventLog()->newDataObject([
            'assocType' => Application::ASSOC_TYPE_SUBMISSION,
            'assocId' => $submission->getId(),
            'eventType' => PKPSubmissionEventLogEntry::SUBMISSION_LOG_CREATE_VERSION,
            'userId' => $currentUser->getId(),
            'message' => $messageKey,
            'isTranslated' => false,
            'reason' => $reason,
            'dateLogged' => Core::getCurrentDate()
        ]);
        Repo::eventLog()->add($eventLog);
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
