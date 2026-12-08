<?php

namespace App\Ai\Tools\Concerns;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Shared permission and error handling for the assistant tools.
 */
trait AuthorizesTool
{
    public function allowedFor(?Authenticatable $user): bool
    {
        if ($user === null) {
            return false;
        }

        foreach ($this->permissions() as $permission) {
            if ($user->can($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The JSON error to return when the current user may not run this tool,
     * or null when they may.
     */
    protected function denied(): ?string
    {
        return $this->allowedFor(auth()->user())
            ? null
            : $this->error('ليس لديك صلاحية لتنفيذ هذا الطلب.');
    }

    /**
     * Whether the current user holds the given permission.
     */
    protected function userCan(string $permission): bool
    {
        return auth()->user()?->can($permission) === true;
    }

    protected function error(string $message): string
    {
        return json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Turn a failure into a JSON error: validation messages pass through, anything
     * unexpected is logged and replaced by a generic message — raw exception
     * text (SQL, paths) never reaches the model or the user.
     */
    protected function failed(Throwable $exception, string $message = 'تعذّر تنفيذ الطلب. حاول مرة أخرى أو راجع البيانات المدخلة.'): string
    {
        // Business-rule rejections carry messages written for the user.
        if ($exception instanceof ValidationException) {
            return $this->error(collect($exception->errors())->flatten()->implode(' '));
        }

        report($exception);

        return $this->error($message);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function json(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE);
    }
}
