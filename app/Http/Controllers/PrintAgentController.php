<?php

namespace App\Http\Controllers;

use App\Actions\PrintAgents;
use App\Actions\PrintJobs;
use App\Models\PrintJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The print agent's two calls (Food group P2, docs/print-agent.md). The agent
 * calls out to us every few seconds with its bearer token; nothing ever
 * calls the agent. No session, cookie or CSRF: the token is the only key,
 * and it reaches only its own shop's jobs.
 */
class PrintAgentController extends Controller
{
    /** Takes up to five waiting jobs: where to send each, and the bytes. */
    public function claim(Request $request): JsonResponse
    {
        $agent = PrintAgents::authenticate($request->bearerToken(), $request->input('version'));

        if ($agent === null) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        return response()->json([
            'jobs' => PrintJobs::claim($agent)->map(fn (PrintJob $job) => [
                'id' => $job->id,
                'connection' => $job->printer->connection->value,
                'address' => $job->printer->address,
                'data' => $job->payload,
            ])->values(),
        ]);
    }

    /** How a job went: {"printed": true} or {"printed": false, "error": "..."}. */
    public function result(Request $request, int $job): JsonResponse
    {
        $agent = PrintAgents::authenticate($request->bearerToken(), $request->input('version'));

        if ($agent === null) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        $data = $request->validate(['printed' => ['required', 'boolean'], 'error' => ['nullable', 'string', 'max:500']]);
        $updated = PrintJobs::report($agent, $job, (bool) $data['printed'], $data['error'] ?? null);

        return response()->json(['id' => $updated->id, 'status' => $updated->status->value]);
    }
}
