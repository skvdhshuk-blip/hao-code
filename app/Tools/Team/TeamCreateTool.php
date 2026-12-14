<?php

namespace HaoCode\Tools\Team;

use HaoCode\Tools\BaseTool;

class TeamCreateTool extends BaseTool
{
    use TeamCreateToolConstructConcern;

    public function isReadOnly(array $input): bool
    {
        return false;
    }

    public function userFacingName(array $input): string
    {
        return 'Create team ' . ($input['name'] ?? 'agents');
    }
}
