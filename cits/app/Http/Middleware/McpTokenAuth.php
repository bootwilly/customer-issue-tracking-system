<?php

namespace App\Http\Middleware;

use App\Services\ApiTokenService;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class McpTokenAuth
{
    private const MAX_PER_MINUTE = 60;

    /** Failed bearer tokens per client IP per minute. */
    private const MAX_FAILURES_PER_MINUTE = 20;

    public function __construct(private ApiTokenService $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $limiter = new RateLimiter(Cache::store(app()->environment('testing') ? 'array' : 'file'));
        $failKey = 'mcp-fail:'.$request->ip();
        if ($limiter->tooManyAttempts($failKey, self::MAX_FAILURES_PER_MINUTE)) {
            return response()->json(['message' => '驗證失敗次數過多，請稍後再試。'], 429)
                ->header('Retry-After', (string) $limiter->availableIn($failKey));
        }
        $plain = (string) $request->bearerToken();
        $token = $plain === '' ? null : $this->tokens->authenticate($plain);

        if (! $token) {
            $limiter->hit($failKey, 60);

            return response()->json(['message' => '未授權：權杖無效、已撤銷或已過期。'], 401)
                ->header('WWW-Authenticate', 'Bearer realm="mcp", error="invalid_token"');
        }

        $key = 'mcp-token:'.$token->id;
        if ($limiter->tooManyAttempts($key, self::MAX_PER_MINUTE)) {
            return response()->json(['message' => '請求過於頻繁，請稍後再試。'], 429)
                ->header('Retry-After', (string) $limiter->availableIn($key));
        }
        $limiter->hit($key, 60);

        // Stateless: no session is written, user lives for this request only.
        $auth = Auth::getFacadeRoot();
        $previous = $auth->userResolver();
        $auth->resolveUsersUsing(fn () => $token->user);
        try {
            return $next($request);
        } finally {
            $auth->resolveUsersUsing($previous);
        }
    }
}
