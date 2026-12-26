<?php

namespace App\Ai\Tools\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A tool that only users holding one of its permissions may run. The agent and
 * the MCP server both hide it from users without access, and the tool checks
 * again when it runs.
 */
interface RequiresPermission
{
    /**
     * The permissions that grant access — holding any one of them is enough.
     *
     * @return list<string>
     */
    public function permissions(): array;

    public function allowedFor(?Authenticatable $user): bool;
}
