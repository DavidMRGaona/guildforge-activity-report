<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Application\Authorization;

/**
 * The module's permissions, as the core stores them (`<module>:<name>`). Suggested for no role:
 * an administrator gives it to the roles of the board in the role editor.
 */
final class ActivityReportPermissions
{
    /** See, create, edit and delete the activity reports: seeing them needs it too */
    public const string MANAGE = 'activity-report:activity-report.manage';
}
