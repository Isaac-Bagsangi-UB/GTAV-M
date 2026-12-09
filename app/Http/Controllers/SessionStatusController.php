<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Who this browser is signed in as, right now. The page asks when the browser restores it from its back-forward
 * cache, and reloads (so the server can redirect to login) if the answer is no longer the account it was built for.
 * It reveals nothing beyond the caller's own account ID.
 */
class SessionStatusController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([
            'authenticated' => $request->user() !== null,
            'user_id' => $request->user()?->id,
        ]);
    }
}
