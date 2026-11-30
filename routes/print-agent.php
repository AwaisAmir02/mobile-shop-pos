<?php

use App\Http\Controllers\PrintAgentController;
use Illuminate\Support\Facades\Route;

/*
 * The print agent (Food group P2, docs/print-agent.md): it calls out to us,
 * stateless, with its bearer token; nothing calls the agent. PrintAgents::authenticate
 * scopes every request to the agent's own shop.
 */
Route::prefix('print-agent/v1')->middleware('throttle:120,1')->group(function () {
    Route::post('claim', [PrintAgentController::class, 'claim'])->name('print-agent.claim');
    Route::post('jobs/{job}/result', [PrintAgentController::class, 'result'])->whereNumber('job')->name('print-agent.result');
});
