<?php

namespace App\Mcp\Tools;

use App\Ai\Tools\Contracts\RequiresPermission;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool as AssistantTool;
use Laravel\Ai\Tools\Request as AssistantToolRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * Exposes one of the in-app assistant's tools over MCP, so Claude and the
 * built-in assistant run exactly the same code, permission checks included.
 * Tools that change data are flagged destructive, so the MCP client asks the
 * user to confirm before calling them.
 */
class BridgedTool extends Tool
{
    public function __construct(private readonly AssistantTool $tool) {}

    public function name(): string
    {
        return Str::snake(class_basename($this->tool));
    }

    public function title(): string
    {
        return Str::headline(class_basename($this->tool));
    }

    public function description(): string
    {
        return (string) $this->tool->description();
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->tool->schema($schema);
    }

    /**
     * @return array<string, bool>
     */
    public function annotations(): array
    {
        return $this->changesData()
            ? ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false]
            : ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    /** Hidden from the tool list of a user who may not run it. */
    public function shouldRegister(): bool
    {
        return ! $this->tool instanceof RequiresPermission || $this->tool->allowedFor(auth()->user());
    }

    public function handle(Request $request): Response
    {
        try {
            $result = (string) $this->tool->handle(new AssistantToolRequest($request->all()));
        } catch (ValidationException $e) {
            return Response::error(collect($e->errors())->flatten()->implode(' '));
        }

        $decoded = json_decode($result, true);

        if (is_array($decoded) && isset($decoded['error']) && count($decoded) === 1) {
            return Response::error((string) $decoded['error']);
        }

        return Response::text($result);
    }

    public function assistantTool(): AssistantTool
    {
        return $this->tool;
    }

    private function changesData(): bool
    {
        return $this->tool instanceof Approvable;
    }
}
