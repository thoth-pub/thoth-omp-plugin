<?php

/**
 * @file plugins/generic/thoth/classes/listeners/PublicationPublishListener.inc.php
 *
 * Copyright (c) 2024-2025 Lepidus Tecnologia
 * Copyright (c) 2024-2025 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PublicationPublishListener
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief Trigger actions on publication publish event
 */

use APP\core\Application;
use APP\facades\Repo;
use ThothApi\Exception\QueryException;

import('plugins.generic.thoth.classes.exceptions.ThothRegistrationException');

import('plugins.generic.thoth.classes.facades.ThothService');
import('plugins.generic.thoth.classes.notification.ThothNotification');

class PublicationPublishListener
{
    public function validate($hookName, $args)
    {
        $errors = & $args[0];
        $request = Application::get()->getRequest();

        $confirmation = $request->getUserVar('registerConfirmation');
        if (!$confirmation || $confirmation == 'false') {
            return;
        }

        $thothImprintId = $request->getUserVar('thothImprintId');
        if (empty($thothImprintId)) {
            $errors['thothImprintId'] = [__('plugins.generic.thoth.imprint.required')];
        }
    }

    public function registerThothBook($hookName, $args)
    {
        $publication = $args[0];
        $submission = $args[2];
        $request = Application::get()->getRequest();

        if ($submission->getData('thothWorkId')) {
            return false;
        }

        $confirmation = $request->getUserVar('registerConfirmation');
        if (!$confirmation || $confirmation == 'false') {
            return false;
        }

        $thothImprintId = $request->getUserVar('thothImprintId');
        $thothNotification = new ThothNotification();
        try {
            $registrationResult = ThothService::bookRegistration()->register(
                $publication,
                $thothImprintId,
                static function (string $workId) use ($submission): void {
                    Repo::submission()->edit($submission, ['thothWorkId' => $workId]);
                }
            );
        } catch (QueryException | ThothRegistrationException $e) {
            $error = $e instanceof ThothRegistrationException ? $e->getMessage() : $e;
            $thothNotification->notifyError($request, $submission, $error);
            return false;
        }

        $thothNotification->notifySuccess($request, $submission);
        if ($warning = $registrationResult->getWarning()) {
            $thothNotification->notifyWarning($request, $submission, $warning);
        }

        return false;
    }
}
