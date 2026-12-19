<?php

namespace App\Actions;

use App\Enums\PrinterConnection;
use App\Models\KitchenStation;
use App\Models\PrintAgent;
use App\Models\Printer;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Print agents and printers (Food group P2). An agent gets a token once,
 * shown once and stored only as its hash, the store-API token pattern. A
 * printer is reached by the agent: by IP and port on the network, or by its
 * Windows name for a USB printer.
 */
class PrintAgents
{
    /** @return array{agent: PrintAgent, token: string} */
    public static function create(int $shopId, string $name, ?int $userId): array
    {
        $name = trim($name);

        if ($name === '') {
            throw ValidationException::withMessages(['agentName' => 'Name the computer it runs on, like Kitchen PC.']);
        }

        $token = 'hpa_'.Str::random(40);
        $agent = PrintAgent::create(['shop_id' => $shopId, 'name' => mb_substr($name, 0, 60), 'token_hash' => hash('sha256', $token), 'token_prefix' => substr($token, 0, 12), 'created_by' => $userId]);

        return ['agent' => $agent, 'token' => $token];
    }

    public static function revoke(PrintAgent $agent): void
    {
        $agent->update(['revoked_at' => now()]);
    }

    /** The agent a request's bearer token belongs to, or null. Notes that it called in. */
    public static function authenticate(?string $token, ?string $version = null): ?PrintAgent
    {
        if (! is_string($token) || ! str_starts_with($token, 'hpa_')) {
            return null;
        }

        $agent = PrintAgent::withoutGlobalScopes()->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->first();

        // A closed shop's agent is refused like a revoked one, and comes back on reopen (App\Enums\ShopStatus).
        if ($agent !== null && \App\Models\Shop::whereKey($agent->shop_id)->closed()->exists()) {
            return null;
        }
        $agent?->forceFill(['last_seen_at' => now(), 'version' => $version !== null ? mb_substr($version, 0, 20) : $agent->version])->save();

        return $agent;
    }

    /** @param  array{name?: ?string, connection?: ?string, address?: ?string, paper_mm?: mixed, kitchen_station_id?: mixed, prints_tickets?: bool, prints_receipts?: bool, is_active?: bool}  $data */
    public static function savePrinter(int $shopId, array $data, ?Printer $printer = null): Printer
    {
        $name = trim((string) ($data['name'] ?? ''));
        $connection = PrinterConnection::tryFrom((string) ($data['connection'] ?? ''));
        $address = trim((string) ($data['address'] ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages(['printerName' => 'Name the printer, like Grill printer.']);
        }

        if ($connection === null) {
            throw ValidationException::withMessages(['printerConnection' => 'Choose how the agent reaches it.']);
        }

        if ($connection === PrinterConnection::Network) {
            if (! preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}|[A-Za-z0-9.-]+)(?::(\d{1,5}))?$/', $address, $m)) {
                throw ValidationException::withMessages(['printerAddress' => 'Enter its IP address, like 192.168.1.50 (port 9100 is assumed).']);
            }

            $address = $m[1].':'.($m[2] ?? '9100');
        } elseif ($address === '') {
            throw ValidationException::withMessages(['printerAddress' => 'Enter the printer\'s name exactly as Windows shows it.']);
        }

        $stationId = filled($data['kitchen_station_id'] ?? null)
            ? (KitchenStation::withoutGlobalScopes()->where('shop_id', $shopId)->whereKey((int) $data['kitchen_station_id'])->value('id') ?? throw ValidationException::withMessages(['printerStation' => 'Choose one of your stations.']))
            : null;

        $attributes = [
            'shop_id' => $shopId,
            'name' => mb_substr($name, 0, 60),
            'connection' => $connection,
            'address' => mb_substr($address, 0, 120),
            'paper_mm' => (int) ($data['paper_mm'] ?? 80) <= 58 ? 58 : 80,
            'kitchen_station_id' => $stationId,
            'prints_tickets' => (bool) ($data['prints_tickets'] ?? true),
            'prints_receipts' => (bool) ($data['prints_receipts'] ?? false),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        return $printer ? tap($printer)->update($attributes) : Printer::create($attributes);
    }
}
