<?php

/**
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 */

import('lib.pkp.classes.security.authorization.StageRolePolicy');

class ThothRegistrationPolicy extends StageRolePolicy
{
    public const ROLES = [ROLE_ID_SITE_ADMIN, ROLE_ID_MANAGER, ROLE_ID_SUB_EDITOR, ROLE_ID_ASSISTANT];

    public function __construct()
    {
        parent::__construct([ROLE_ID_SUB_EDITOR, ROLE_ID_ASSISTANT], WORKFLOW_STAGE_ID_PRODUCTION, false);
    }

    public function effect()
    {
        $roles = (array) $this->getAuthorizedContextObject(ASSOC_TYPE_USER_ROLES);
        if (array_intersect([ROLE_ID_SITE_ADMIN, ROLE_ID_MANAGER], $roles)) {
            return AUTHORIZATION_PERMIT;
        }

        return parent::effect();
    }
}
