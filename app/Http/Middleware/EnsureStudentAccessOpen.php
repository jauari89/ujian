<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureStudentAccessOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()->role !== 'student' || ! config('exam_access.student_login_closed')) {
            return $next($request);
        }

        if ($request->hasSession() && Auth::guard('web')->check()) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => config('exam_access.student_login_message')], 403);
    }
}
