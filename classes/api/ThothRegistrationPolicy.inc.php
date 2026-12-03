<?php

/**
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 */

use APP\core\Application;
use PKP\security\authorization\AuthorizationPolicy;
use PKP\security\authorization\StageRolePolicy;
use PKP\security\Role;

class ThothRegistrationPolicy extends StageRolePolicy
{
    public const ROLES = [Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_ASSISTANT];

    public function __construct()
    {
        parent::__construct([Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_ASSISTANT], WORKFLOW_STAGE_ID_PRODUCTION, false);
    }

    public function effect()
    {
        $roles = (array) $this->getAuthorizedContextObject(Application::ASSOC_TYPE_USER_ROLES);
        if (array_intersect([Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER], $roles)) {
            return AuthorizationPolicy::AUTHORIZATION_PERMIT;
        }

        return parent::effect();
    }
}
