<?php

use App\Mcp\Servers\HospitalServer;
use Laravel\Mcp\Facades\Mcp;

/*
 * The hospital assistant's tools for Claude (Claude Code / Claude Desktop),
 * authenticated with a personal access token from Settings → المساعد الذكي.
 */
Mcp::web('/mcp/hospital', HospitalServer::class)
    ->middleware(['auth:sanctum', 'can:assistant.use', 'throttle:60,1'])
    ->name('mcp.hospital');
