<?php

namespace Modules\Admin\Services;

use Illuminate\Support\Facades\DB;
use Laravel\Ai\Ai;
use Modules\Admin\Models\AiProvider;

class AiProviderService
{
    /**
     * The runtime provider name the assistant resolves through Ai::build().
     */
    public const RUNTIME = 'hospital_assistant';

    /**
     * Supported drivers and their Arabic labels for the settings screen.
     *
     * @var array<string, string>
     */
    public const DRIVERS = [
        'openai' => 'OpenAI',
        'anthropic' => 'Anthropic (Claude)',
        'gemini' => 'Google Gemini',
        'groq' => 'Groq',
        'deepseek' => 'DeepSeek',
        'mistral' => 'Mistral',
        'xai' => 'xAI (Grok)',
        'openrouter' => 'OpenRouter',
        'ollama' => 'Ollama (محلي)',
        'openai-compatible' => 'متوافق مع OpenAI',
    ];

    public function active(): ?AiProvider
    {
        return AiProvider::query()
            ->where('is_active', true)
            ->latest('updated_at')
            ->first();
    }

    public function activate(AiProvider $provider): AiProvider
    {
        return DB::transaction(function () use ($provider): AiProvider {
            AiProvider::query()->whereKeyNot($provider->getKey())->update(['is_active' => false]);

            $provider->forceFill(['is_active' => true])->save();

            return $provider->refresh();
        });
    }

    /**
     * Build the active database provider into the AI manager and return its runtime name.
     */
    public function buildActive(): ?string
    {
        $provider = $this->active();

        if ($provider === null) {
            return null;
        }

        $this->build($provider);

        return self::RUNTIME;
    }

    /**
     * Register a database provider with the AI manager as an on-demand provider.
     */
    public function build(AiProvider $provider): string
    {
        $config = [
            'name' => self::RUNTIME,
            'driver' => $provider->driver,
            'key' => $provider->api_key,
        ];

        if (filled($provider->base_url)) {
            $config['url'] = $provider->base_url;
        }

        Ai::build($config);

        return self::RUNTIME;
    }

    public function providerNameForActive(): ?string
    {
        return $this->active() === null ? null : self::RUNTIME;
    }

    public function modelForActive(): ?string
    {
        $model = $this->active()?->model;

        return filled($model) ? $model : null;
    }
}
