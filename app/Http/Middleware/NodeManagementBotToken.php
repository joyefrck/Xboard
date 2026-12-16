<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class NodeManagementBotToken
{
    public function handle(Request $request, Closure $next)
    {
        $digest = (string) config('node_management_bot.token_sha256');
        if (!preg_match('/^[a-f0-9]{64}$/D', $digest)
            || in_array($digest, [config('node_automation.bot_token_sha256'), config('ticket_bot.token_sha256')], true)) {
            return response()->json(['message' => '节点管理 Bot 未配置独立凭据'], 403);
        }

        $token = $request->bearerToken();
        if (!$token || !hash_equals($digest, hash('sha256', $token))) {
            return response()->json(['message' => '节点管理 Bot 凭据无效'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
