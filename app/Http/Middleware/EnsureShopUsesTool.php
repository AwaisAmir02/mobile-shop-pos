<?php

namespace App\Http\Middleware;

use App\Enums\CompanyTool;
use App\Enums\CourierTool;
use App\Enums\HealthTool;
use App\Enums\EducationTool;
use App\Enums\FoodTool;
use App\Enums\OnlineTool;
use App\Enums\RetailTool;
use App\Enums\ServiceTradeTool;
use App\Enums\SharedTool;
use App\Enums\WholesaleTool;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A screen behind one of a trade's tools (shop.tool:cheques, shop.tool:settlements):
 * not found unless the shop's trade uses it (BusinessCategory::wholesaleTools /
 * onlineTools / serviceTradeTools / educationTools / foodTools / companyTools / courierTools).
 * Several tools (shop.tool:production,manufacturing) open the screen when the
 * shop uses any one of them: one Production screen serves a bakery and a
 * factory. Goes after shop.access, so a user without the screen still gets 403
 * first. Tool values are unique across the nine enums (SharedTool: tools several groups use).
 */
class EnsureShopUsesTool
{
    public function handle(Request $request, Closure $next, string ...$tools): Response
    {
        $shop = $request->user()?->shop;

        abort_unless($shop !== null && collect($tools)->contains(fn (string $tool) => $shop->usesTool(self::tool($tool))), 404);

        return $next($request);
    }

    public static function tool(string $value): WholesaleTool|RetailTool|OnlineTool|ServiceTradeTool|EducationTool|FoodTool|CompanyTool|CourierTool|SharedTool|HealthTool
    {
        return WholesaleTool::tryFrom($value)
            ?? RetailTool::tryFrom($value)
            ?? OnlineTool::tryFrom($value)
            ?? ServiceTradeTool::tryFrom($value)
            ?? EducationTool::tryFrom($value)
            ?? FoodTool::tryFrom($value)
            ?? CompanyTool::tryFrom($value)
            ?? CourierTool::tryFrom($value)
            ?? HealthTool::tryFrom($value)
            ?? SharedTool::tryFrom($value)
            ?? throw new \InvalidArgumentException("No shop tool is called \"{$value}\".");
    }
}
