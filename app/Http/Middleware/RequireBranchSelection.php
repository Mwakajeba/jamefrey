<?php

namespace App\Http\Middleware;

use App\Models\Branch;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequireBranchSelection
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::check()) {
            // Honor explicit branch selection from request (dashboard branch filter uses GET).
            if ($request->has('branch_id')) {
                $requested = trim((string) $request->query('branch_id'));
                if ($requested !== '' && strtolower($requested) !== 'all' && strtolower($requested) !== 'null') {
                    $requestedBranchId = (int) $requested;
                    if ($this->isUsableBranch($requestedBranchId)) {
                        session(['branch_id' => $requestedBranchId]);
                    }
                }
            }

            // Require branch selection via session context, fallback to user's branch_id
            $branchId = session('branch_id') ?: Auth::user()->branch_id;

            if ($branchId && !$this->isUsableBranch((int) $branchId)) {
                session()->forget(['branch_id', 'location_id']);
                $branchId = null;
            }

            if (!$branchId) {
                // For AJAX requests, return JSON error instead of redirect
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Branch selection is required. Please select an active branch first.',
                        'redirect' => route('change-branch')
                    ], 403);
                }
                return redirect()->route('change-branch');
            }

            // If we have user branch but no session branch, set the session branch
            if (!session('branch_id') && Auth::user()->branch_id && $this->isUsableBranch((int) Auth::user()->branch_id)) {
                session(['branch_id' => Auth::user()->branch_id]);
            }
        }

        return $next($request);
    }

    private function isUsableBranch(int $branchId): bool
    {
        if ($branchId <= 0) {
            return false;
        }

        return Branch::where('id', $branchId)
            ->where('status', 'active')
            ->exists();
    }
}
