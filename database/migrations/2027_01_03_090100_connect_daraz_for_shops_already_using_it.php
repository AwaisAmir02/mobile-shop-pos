<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Daraz is now connected in Settings › Integrations, and its link shows only
 * then. A shop that has already brought Daraz files in was using it: it stays
 * connected. A row made only by opening the Daraz page is left unconnected.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('store_connections')
            ->where('driver', 'daraz')
            ->whereNull('removed_at')
            ->whereNull('connected_at')
            ->where(fn ($query) => $query
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('store_orders')->whereColumn('store_orders.store_connection_id', 'store_connections.id'))
                ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('marketplace_imports')->whereColumn('marketplace_imports.store_connection_id', 'store_connections.id')))
            ->update(['connected_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        // Nothing to undo: the connection itself is unchanged.
    }
};
