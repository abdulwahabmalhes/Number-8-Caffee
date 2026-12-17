<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminOnlyMiddleware
{
    /**
     * Manager portal: only Super Admin / Branch Manager (or emails in ADMIN_EMAILS).
     * Previously every staff account that was not Cashier/Barista got in.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user instanceof User || !$user->isManager()) {
            abort(403, 'عذراً، هذه الصفحة للإدارة فقط.');
        }

        return $next($request);
    }
}
