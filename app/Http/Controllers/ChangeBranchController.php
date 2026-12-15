<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\Branch;
use App\Models\InventoryLocation;
use Illuminate\Support\Facades\DB;

class ChangeBranchController extends Controller
{
    public function show()
    {
        $user = Auth::user();
        // Show ONLY active branches assigned to the user via pivot
        $assignedBranchIds = method_exists($user, 'branches') ? $user->branches()->pluck('branches.id')->toArray() : [];

        $branches = Branch::whereIn('id', $assignedBranchIds)
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        $activeBranchIds = $branches->pluck('id')->all();

        // Provide only locations for active assigned branches
        $locations = $user->locations()
            ->whereIn('inventory_locations.branch_id', $activeBranchIds ?: [0])
            ->select('inventory_locations.*')
            ->get();

        \Log::info('User branches', [
            'user_id' => $user->id,
            'user_company_id' => $user->company_id,
            'assigned_branch_ids' => $assignedBranchIds,
            'active_branch_ids' => $activeBranchIds,
            'branches_count' => $branches->count(),
            'branches' => $branches->pluck('name', 'id')->toArray()
        ]);

        return view('auth.change-branch', compact('branches', 'locations'));
    }

    public function change(Request $request)
    {
        $user = Auth::user();
        $request->validate([
            'branch_id' => 'nullable|integer',
            'location_id' => 'nullable|integer',
        ]);

        // Determine allowed ACTIVE branches for this user via pivot
        $assignedActiveBranchIds = method_exists($user, 'branches')
            ? $user->branches()
                ->where('branches.status', 'active')
                ->pluck('branches.id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        // Select branch: prefer requested if assigned and active; otherwise first active assigned
        $requestedBranchId = (int) ($request->branch_id ?? 0);
        if ($requestedBranchId && in_array($requestedBranchId, $assignedActiveBranchIds, true)) {
            $selectedBranchId = $requestedBranchId;
        } else {
            $selectedBranchId = (int) (reset($assignedActiveBranchIds) ?: 0);
        }

        // Guard: if no assigned active branch found, deny
        if (!$selectedBranchId) {
            return back()->with('error', 'No active branch assigned to your account. Contact administrator.');
        }

        $selectedBranch = Branch::find($selectedBranchId);
        if (!$selectedBranch || $selectedBranch->status !== 'active') {
            return back()->with('error', 'Selected branch is inactive and cannot be used.');
        }

        // Store selected branch in session for filtering (do not persist on users table)
        session(['branch_id' => $selectedBranchId]);

        // If a location is provided, ensure it is ASSIGNED to the user and matches the selected branch
        if ($request->filled('location_id')) {
            $locationId = (int) $request->location_id;
            $validLocationId = $user->locations()
                ->where('inventory_locations.branch_id', $selectedBranchId)
                ->where('inventory_locations.id', $locationId)
                ->value('inventory_locations.id');

            if ($validLocationId) {
                session(['location_id' => $validLocationId]);
            } else {
                // Fallback: pick any location in the selected branch
                $fallbackLocationId = \App\Models\InventoryLocation::where('branch_id', $selectedBranchId)
                    ->orderBy('name')
                    ->value('id');
                if ($fallbackLocationId) {
                    session(['location_id' => $fallbackLocationId]);
                } else {
                    // Clear any stale session location if truly none exist
                    session()->forget('location_id');
                }
            }
        } else {
            // No location selected: try assign a default location for the selected branch
            $defaultLocationId = $user->locations()
                ->where('inventory_locations.branch_id', $selectedBranchId)
                ->orderBy('inventory_locations.name')
                ->value('inventory_locations.id');

            if ($defaultLocationId) {
                session(['location_id' => $defaultLocationId]);
            } else {
                // Fallback: pick any location in the selected branch
                $fallbackLocationId = \App\Models\InventoryLocation::where('branch_id', $selectedBranchId)
                    ->orderBy('name')
                    ->value('id');
                if ($fallbackLocationId) {
                    session(['location_id' => $fallbackLocationId]);
                } else {
                    session()->forget('location_id');
                }
            }
        }
        // Handle AJAX vs normal request and ensure redirect target exists
        $target = \Route::has('dashboard') ? route('dashboard') : url('/');
        if ($request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Branch changed successfully!',
                'redirect_url' => $target,
            ]);
        }
        return redirect()->intended($target)->with('success', 'Branch changed successfully!');
    }

    public function locations(Request $request)
    {
        $user = Auth::user();
        $request->validate([
            'branch_id' => 'required|integer|exists:branches,id',
        ]);
        $branchId = (int) $request->query('branch_id');

        $branch = Branch::find($branchId);
        if (!$branch || $branch->status !== 'active') {
            return response()->json([
                'message' => 'Selected branch is inactive and cannot be used.',
            ], 422);
        }

        $isAssigned = method_exists($user, 'branches')
            && $user->branches()->where('branches.id', $branchId)->exists();

        if (!$isAssigned) {
            return response()->json([
                'message' => 'You are not assigned to this branch.',
            ], 403);
        }

        $locations = $user->locations()
            ->where('inventory_locations.branch_id', $branchId)
            ->select('inventory_locations.id', 'inventory_locations.name', 'inventory_locations.branch_id')
            ->orderBy('inventory_locations.name')
            ->get();

        return response()->json($locations);
    }
}
