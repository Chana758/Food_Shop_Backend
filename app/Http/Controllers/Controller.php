<?php

namespace App\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class Controller extends BaseController
{
    use AuthorizesRequests, ValidatesRequests;

    /** Rows per page from ?per_page=, between 1 and 1000. */
    protected function perPage(Request $request, int $default = 15): int
    {
        return min(1000, max(1, $request->integer('per_page', $default)));
    }

    /**
     * Answer for an unexpected error: logged in full, while the client only gets a general message
     * (SQL and file paths stay private). "Not found", validation and 4xx errors keep their own answer.
     */
    protected function fail(\Throwable $e, string $message = 'Something went wrong. Please try again.'): JsonResponse
    {
        if (
            $e instanceof ModelNotFoundException
            || $e instanceof ValidationException
            || $e instanceof AuthorizationException
            || $e instanceof HttpExceptionInterface
        ) {
            throw $e;
        }

        report($e);

        return response()->json(array_filter([
            'status'  => 'error',
            'message' => $message,
            'debug'   => config('app.debug') ? $e->getMessage() : null,
        ]), 500);
    }

    /**
     * Real-time event after the data is saved. If Reverb is off, the order or payment is still
     * fine: the dashboard also refreshes by itself. $makeEvent returns the event.
     */
    protected function broadcastSafely(\Closure $makeEvent): void
    {
        DB::afterCommit(function () use ($makeEvent) {
            try {
                event($makeEvent());
            } catch (\Throwable $e) {
                Log::warning('Broadcast failed: ' . $e->getMessage());
            }
        });
    }
}
