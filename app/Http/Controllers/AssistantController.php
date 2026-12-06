<?php

namespace App\Http\Controllers;

use App\Ai\Agents\HospitalAssistant;
use Illuminate\Http\Request;
use Laravel\Ai\Vercel\Vercel;
use Modules\Admin\Services\AiProviderService;
use Symfony\Component\HttpFoundation\Response;

class AssistantController extends Controller
{
    public function __invoke(Request $request, AiProviderService $providers): Response
    {
        abort_unless($providers->active() !== null, 422, 'لم يتم إعداد مزوّد ذكاء اصطناعي بعد. اضبطه من إعدادات المساعد.');

        $chat = Vercel::chat($request);

        return (new HospitalAssistant)
            ->withMessages($chat->history())
            ->stream($chat)
            ->usingProtocol($chat->protocol())
            ->toResponse($request);
    }
}
