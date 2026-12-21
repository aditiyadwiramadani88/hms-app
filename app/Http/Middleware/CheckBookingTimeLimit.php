<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckBookingTimeLimit
{
    public function handle(Request $request, Closure $next, string $action): Response
    {
        $booking = $request->route('booking');
        $user = auth()->user();

        if (!$booking || !$user) {
            abort(403);
        }

        $roleNames = $user->getRoleNames()->map(fn ($r) => strtolower(trim((string) $r)))->all();
        $isAdmin = !empty(array_intersect($roleNames, ['admin', 'super admin', 'super-admin', 'super_admin']));

        // Edit booking is strictly Admin-only
        if ($action === 'edit') {
            if ($isAdmin) {
                return $next($request);
            }

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['error' => 'Hanya Admin yang dapat mengedit booking.'], 403);
            }
            abort(403, 'Hanya Admin yang dapat mengedit booking.');
        }

        if ($isAdmin || $user->hasPermissionTo("bookings.{$action}.unlimited")) {
            return $next($request);
        }

        if ($user->hasPermissionTo("bookings.{$action}")) {
            if ($booking->created_at->diffInHours(now()) < 24) {
                return $next($request);
            }

            if ($request->wantsJson()) {
                return response()->json(['error' => 'Waktu hapus sudah habis (24 jam).'], 403);
            }
            return back()->with('error', 'Waktu hapus sudah habis (24 jam). Hubungi admin.');
        }

        abort(403);
    }
}
