<?php

namespace App\Http\Controllers;

use App\Models\Inventory\Category;
use App\Models\Inventory\Item;
use App\Models\Inventory\Movement;
use App\Models\InventoryLocation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class InventoryController extends Controller
{
    public function index()
    {
        $companyId = (int) auth()->user()->company_id;
        $loginLocationId = session('location_id') ? (int) session('location_id') : null;
        $currentBranchId = session('branch_id') ?: auth()->user()->branch_id;
        $cacheKey = "inventory:hub:{$companyId}:".($loginLocationId ?: 'all').':'.($currentBranchId ?: 'nob');

        $counts = Cache::remember($cacheKey, now()->addMinutes(2), function () use ($companyId, $loginLocationId, $currentBranchId) {
            $categoriesCount = Category::forCompany($companyId)->count();
            $itemsCount = Item::where('company_id', $companyId)->count();
            $locationsCount = $currentBranchId
                ? InventoryLocation::where('branch_id', $currentBranchId)->count()
                : InventoryLocation::where('company_id', $companyId)->count();

            $typeRows = DB::table('inventory_movements as im')
                ->join('inventory_items as ii', 'im.item_id', '=', 'ii.id')
                ->where('ii.company_id', $companyId)
                ->selectRaw('im.movement_type, COUNT(*) as cnt')
                ->groupBy('im.movement_type')
                ->pluck('cnt', 'movement_type');

            $movementsCount = (int) $typeRows->sum();
            $adjustmentsCount = (int) ($typeRows['adjustment_in'] ?? 0) + (int) ($typeRows['adjustment_out'] ?? 0);

            if ($loginLocationId) {
                $locRows = DB::table('inventory_movements as im')
                    ->join('inventory_items as ii', 'im.item_id', '=', 'ii.id')
                    ->where('ii.company_id', $companyId)
                    ->where('im.location_id', $loginLocationId)
                    ->whereIn('im.movement_type', ['transfer_in', 'transfer_out', 'write_off'])
                    ->selectRaw('im.movement_type, COUNT(*) as cnt')
                    ->groupBy('im.movement_type')
                    ->pluck('cnt', 'movement_type');
                $transfersCount = (int) ($locRows['transfer_in'] ?? 0) + (int) ($locRows['transfer_out'] ?? 0);
                $writeOffsCount = (int) ($locRows['write_off'] ?? 0);
            } else {
                $transfersCount = (int) ($typeRows['transfer_in'] ?? 0) + (int) ($typeRows['transfer_out'] ?? 0);
                $writeOffsCount = (int) ($typeRows['write_off'] ?? 0);
            }

            $countSessionsCount = \App\Models\Inventory\CountSession::forCompany($companyId)
                ->whereIn('status', ['draft', 'frozen', 'counting', 'completed'])
                ->count();

            return compact(
                'categoriesCount',
                'itemsCount',
                'locationsCount',
                'movementsCount',
                'adjustmentsCount',
                'transfersCount',
                'writeOffsCount',
                'countSessionsCount'
            );
        });

        $recentMovementsQuery = Movement::with(['item:id,name,code', 'user:id,name'])
            ->whereHas('item', fn ($q) => $q->where('company_id', $companyId));

        if ($loginLocationId) {
            $recentMovementsQuery->where(function ($q) use ($loginLocationId, $companyId) {
                $q->where('location_id', $loginLocationId)
                    ->orWhere(function ($oq) use ($loginLocationId, $companyId) {
                        $oq->where('movement_type', 'opening_balance')
                            ->whereExists(function ($sub) use ($loginLocationId, $companyId) {
                                $sub->from('inventory_opening_balances as ob')
                                    ->whereColumn('ob.item_id', 'inventory_movements.item_id')
                                    ->whereColumn('ob.opened_at', 'inventory_movements.movement_date')
                                    ->where('ob.inventory_location_id', $loginLocationId)
                                    ->where('ob.company_id', $companyId);
                            });
                    });
            });
        }

        $recentMovements = $recentMovementsQuery->latest('id')->limit(5)->get();

        return view('inventory.index', array_merge($counts, compact('recentMovements')));
    }
}
