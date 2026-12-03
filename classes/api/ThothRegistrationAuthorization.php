<?php

/**
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 */

namespace APP\plugins\generic\thoth\classes\api;

use PKP\core\PKPRequest;
use PKP\plugins\interfaces\HasAuthorizationPolicy;
use PKP\security\authorization\PolicySet;
use PKP\security\authorization\RoleBasedHandlerOperationPolicy;
use PKP\security\authorization\StageRolePolicy;
use PKP\security\authorization\SubmissionAccessPolicy;
use PKP\security\Role;

class ThothRegistrationAuthorization implements HasAuthorizationPolicy
{
    public const MANAGER_ROLES = [Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER];
    private const DELEGATED_ROLES = [Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_ASSISTANT];
    public const ROLES = [...self::MANAGER_ROLES, ...self::DELEGATED_ROLES];

    public function getPolicies(PKPRequest $request, array &$args, array $roleAssignments): array
    {
        return [new SubmissionAccessPolicy($request, $args, $roleAssignments), self::stagePolicy($request)];
    }

    public static function stagePolicy(PKPRequest $request): PolicySet
    {
        $policy = new PolicySet(PolicySet::COMBINING_PERMIT_OVERRIDES);
        $policy->addPolicy(new RoleBasedHandlerOperationPolicy($request, self::MANAGER_ROLES, ['register']));
        $policy->addPolicy(new StageRolePolicy(self::DELEGATED_ROLES, WORKFLOW_STAGE_ID_PRODUCTION, false));

        return $policy;
    }
}
