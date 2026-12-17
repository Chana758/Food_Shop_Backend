<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The demo accounts (demo-...@example.com) are shared and their passwords are public, so one
 * visitor must not be able to empty the shop, lock others out, read a database backup or send
 * emails. Their own cart, favourites, orders and reservations work as usual.
 */
class ProtectDemo
{
    /** Never, whatever the method */
    private const BLOCKED = ['api/admin/backups*', 'api/products/*/force-delete', 'api/categories/*/force-delete'];

    /** Only reading */
    private const READ_ONLY = [
        'api/admin/staff*', 'api/admin/customers*', 'api/admin/settings*', 'api/admin/notifications*',
        'api/admin/contacts*',
    ];

    /** Deleting is fine here: it is the visitor's own data */
    private const OWN = ['api/favorites/*', 'api/notifications/*', 'api/reviews/*'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->isDemo() && $this->blocked($request)) {
            return response()->json([
                'status'  => 'error',
                'code'    => 'demo_account',
                'message' => 'Demo accounts cannot do this.',
            ], 403);
        }

        return $next($request);
    }

    private function blocked(Request $request): bool
    {
        if ($request->is(self::BLOCKED) && ! ($request->isMethod('GET') && $request->is('api/admin/backups'))) {
            return true;
        }

        return (! $request->isMethodSafe() && $request->is(self::READ_ONLY))
            || ($request->isMethod('DELETE') && ! $request->is(self::OWN));
    }
}
