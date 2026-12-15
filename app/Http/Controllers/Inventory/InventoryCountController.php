<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Inventory\CountPeriod;
use App\Models\Inventory\CountSession;
use App\Models\Inventory\CountEntry;
use App\Models\Inventory\CountTeam;
use App\Models\Inventory\CountVariance;
use App\Models\Inventory\CountAdjustment;
use App\Models\Inventory\CountAdjustmentApproval;
use App\Models\Inventory\Item;
use App\Models\InventoryLocation;
use App\Models\Branch;
use App\Models\Inventory\StockLevel;
use App\Models\Inventory\Movement;
use App\Models\Journal;
use App\Models\JournalItem;
use App\Models\ChartAccount;
use App\Models\InventoryCostLayer;
use App\Models\SystemSetting;
use App\Services\InventoryCostService;
use App\Services\InventoryStockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Vinkla\Hashids\Facades\Hashids;
use Carbon\Carbon;
use Yajra\DataTables\Facades\DataTables;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;

class InventoryCountController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:create count session')->only([
            'createSession',
            'storeSession',
            'createSessionForPeriod',
            'storeSessionForPeriod',
        ]);
    }

    /**
     * Allow long-running count create / import / complete requests.
     */
    private function extendCountRequestLimits(): void
    {
        ignore_user_abort(true);
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');
        @ini_set('memory_limit', '512M');
    }

    /**
     * Display a listing of count periods and sessions
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $companyId = $user->company_id;

        if ($request->ajax()) {
            // Check if requesting periods data
            if ($request->get('type') === 'periods') {
                $query = CountPeriod::with(['location', 'responsibleStaff', 'sessions'])
                    ->forCompany($companyId);

                return DataTables::of($query)
                    ->addIndexColumn()
                    ->addColumn('period_name_link', function ($period) {
                        return '<a href="' . route('inventory.counts.periods.show', $period->encoded_id) . '" class="text-primary fw-bold">' . $period->period_name . '</a>';
                    })
                    ->addColumn('count_type_formatted', function ($period) {
                        return ucfirst(str_replace('_', ' ', $period->count_type));
                    })
                    ->addColumn('count_start_date_formatted', function ($period) {
                        return $period->count_start_date->format('M d, Y');
                    })
                    ->addColumn('count_end_date_formatted', function ($period) {
                        return $period->count_end_date->format('M d, Y');
                    })
                    ->addColumn('location_name', function ($period) {
                        return $period->location ? $period->location->name : 'All Locations';
                    })
                    ->addColumn('sessions_count', function ($period) {
                        return '<span class="badge bg-info">' . $period->sessions->count() . '</span>';
                    })
                    ->addColumn('status_badge', function ($period) {
                        $colors = [
                            'draft' => 'secondary',
                            'in_progress' => 'warning',
                            'completed' => 'success',
                            'cancelled' => 'danger',
                        ];
                        $color = $colors[$period->status] ?? 'secondary';
                        return '<span class="badge bg-' . $color . '">' . ucfirst($period->status) . '</span>';
                    })
                    ->addColumn('actions', function ($period) {
                        $encodedId = $period->encoded_id;
                        $actions = '<div class="btn-group" role="group">';
                        $actions .= '<a href="' . route('inventory.counts.periods.show', $encodedId) . '" class="btn btn-sm btn-info" title="View"><i class="bx bx-show"></i></a>';
                        if ($period->status === 'draft' && $this->userCanCreateCountSession()) {
                            $actions .= '<a href="' . route('inventory.counts.sessions.create-for-period', $encodedId) . '" class="btn btn-sm btn-primary" title="Create Session"><i class="bx bx-plus"></i></a>';
                        }
                        $actions .= '</div>';
                        return $actions;
                    })
                    ->rawColumns(['period_name_link', 'sessions_count', 'status_badge', 'actions'])
                    ->make(true);
            }

            // Default: return sessions data
            $query = CountSession::with(['period', 'location', 'createdBy'])
                ->forCompany($companyId);

            // Filter by period_id if provided
            if ($request->has('period_id') && $request->period_id) {
                $query->where('count_period_id', $request->period_id);
            }

            return DataTables::of($query)
                ->addIndexColumn()
                ->addColumn('session_number_link', function ($session) {
                    return '<a href="' . route('inventory.counts.sessions.show', $session->encoded_id) . '" class="text-primary fw-bold">' . $session->session_number . '</a>';
                })
                ->addColumn('period_name', function ($session) {
                    return $session->period ? $session->period->period_name : 'N/A';
                })
                ->addColumn('session_name', function ($session) {
                    return $session->period ? $session->period->period_name : ($session->notes ?: $session->session_number);
                })
                ->addColumn('location_name', function ($session) {
                    return $session->location ? $session->location->name : 'N/A';
                })
                ->addColumn('status_badge', function ($session) {
                    $colors = [
                        'draft' => 'secondary',
                        'frozen' => 'info',
                        'counting' => 'warning',
                        'completed' => 'success',
                        'cancelled' => 'danger',
                    ];
                    $color = $colors[$session->status] ?? 'secondary';
                    return '<span class="badge bg-' . $color . '">' . ucfirst($session->status) . '</span>';
                })
                ->addColumn('snapshot_date_formatted', function ($session) {
                    return $session->snapshot_date ? $session->snapshot_date->format('M d, Y H:i') : 'N/A';
                })
                ->addColumn('created_by_name', function ($session) {
                    return $session->createdBy ? $session->createdBy->name : 'N/A';
                })
                ->addColumn('actions', function ($session) {
                    $encodedId = $session->encoded_id;
                    $actions = '<div class="btn-group" role="group">';
                    $label = $session->status === 'counting' ? 'Continue' : (in_array($session->status, ['frozen', 'draft']) ? 'Open' : 'View');
                    $actions .= '<a href="' . route('inventory.counts.sessions.show', $encodedId) . '" class="btn btn-sm btn-primary" title="' . $label . '"><i class="bx bx-show"></i> ' . $label . '</a>';
                    $actions .= '</div>';
                    return $actions;
                })
                ->rawColumns(['session_number_link', 'status_badge', 'actions'])
                ->make(true);
        }

        // Get summary statistics
        $totalSessions = CountSession::forCompany($companyId)->count();
        $activeSessions = CountSession::forCompany($companyId)->whereIn('status', ['frozen', 'counting'])->count();
        $completedSessions = CountSession::forCompany($companyId)->where('status', 'completed')->count();
        $pendingAdjustments = CountAdjustment::whereHas('session', function($q) use ($companyId) {
            $q->forCompany($companyId);
        })->where('status', 'pending_approval')->count();

        $locations = InventoryLocation::where('company_id', $companyId)->orderBy('name')->get();

        return view('inventory.counts.index', compact(
            'totalSessions',
            'activeSessions',
            'completedSessions',
            'pendingAdjustments',
            'locations'
        ));
    }

    /**
     * Show the form for creating a new count period
     */
    public function createPeriod()
    {
        $user = Auth::user();
        $companyId = $user->company_id;

        $branches = \App\Models\Branch::where('company_id', $companyId)->orderBy('name')->get();
        $locations = InventoryLocation::with('branch')->where('company_id', $companyId)->orderBy('name')->get();
        $users = \App\Models\User::where('company_id', $companyId)->orderBy('name')->get();

        return view('inventory.counts.periods.create', compact('branches', 'locations', 'users'));
    }

    /**
     * Store a newly created count period
     */
    public function storePeriod(Request $request)
    {
        $validated = $request->validate([
            'period_name' => 'required|string|max:255',
            'count_type' => 'required|in:cycle,year_end,ad_hoc',
            'frequency' => 'nullable|in:daily,weekly,monthly,quarterly,yearly,ad_hoc',
            'count_start_date' => 'required|date',
            'count_end_date' => 'required|date|after_or_equal:count_start_date',
            'inventory_location_id' => 'nullable|exists:inventory_locations,id',
            'responsible_staff_id' => 'nullable|exists:users,id',
            'notes' => 'nullable|string',
        ]);

        $user = Auth::user();
        $validated['company_id'] = $user->company_id;
        $validated['branch_id'] = $request->branch_id ?? session('branch_id') ?? $user->branch_id;
        $validated['status'] = 'draft';

        $period = CountPeriod::create($validated);

        return redirect()->route('inventory.counts.periods.show', $period->encoded_id)
            ->with('success', 'Count period created successfully.');
    }

    /**
     * Show count period details
     */
    public function showPeriod($encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $period = CountPeriod::with([
            'sessions.location',
            'sessions.createdBy',
            'location.branch',
            'responsibleStaff',
            'branch'
        ])->findOrFail($id);

        if ($period->company_id != Auth::user()->company_id) {
            abort(403);
        }

        return view('inventory.counts.periods.show', compact('period'));
    }

    /**
     * Show the simplified create-session form (no period step).
     */
    public function createSession()
    {
        $this->authorizeCountSessionCreate();

        $user = Auth::user();
        $branches = Branch::where('company_id', $user->company_id)
            ->active()
            ->orderBy('name')
            ->get(['id', 'name']);
        $selectedBranchId = old('branch_id', session('branch_id') ?? $user->branch_id);
        $defaultLocationId = old('inventory_location_id', session('location_id'));

        return view('inventory.counts.sessions.create', compact(
            'branches',
            'selectedBranchId',
            'defaultLocationId'
        ));
    }

    /**
     * Create a count session, auto-create a hidden period, and open it for counting.
     */
    public function storeSession(Request $request)
    {
        $this->authorizeCountSessionCreate();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'branch_id' => 'required|exists:branches,id',
            'inventory_location_id' => 'required|exists:inventory_locations,id',
            'count_date' => 'required|date',
            'notes' => 'nullable|string',
        ], [
            'branch_id.required' => 'Please select a branch.',
            'inventory_location_id.required' => 'Please select a location.',
        ]);

        $user = Auth::user();
        $branch = Branch::where('company_id', $user->company_id)
            ->findOrFail($validated['branch_id']);
        $location = InventoryLocation::where('company_id', $user->company_id)
            ->where('branch_id', $branch->id)
            ->findOrFail($validated['inventory_location_id']);

        try {
            $this->extendCountRequestLimits();
            DB::beginTransaction();

            $countDate = Carbon::parse($validated['count_date']);

            $period = CountPeriod::create([
                'company_id' => $user->company_id,
                'branch_id' => $location->branch_id ?? session('branch_id') ?? $user->branch_id,
                'period_name' => $validated['name'],
                'count_type' => 'ad_hoc',
                'frequency' => 'ad_hoc',
                'count_start_date' => $countDate->toDateString(),
                'count_end_date' => $countDate->toDateString(),
                'inventory_location_id' => $location->id,
                'responsible_staff_id' => $user->id,
                'status' => 'in_progress',
                'notes' => $validated['notes'] ?? null,
            ]);

            $sessionNumber = 'CNT-' . date('Ymd') . '-' . str_pad(
                CountSession::whereDate('created_at', today())->count() + 1,
                4,
                '0',
                STR_PAD_LEFT
            );

            $session = CountSession::create([
                'count_period_id' => $period->id,
                'company_id' => $user->company_id,
                'inventory_location_id' => $location->id,
                'session_number' => $sessionNumber,
                'snapshot_date' => $countDate->copy()->setTimeFrom(now()),
                'count_start_time' => now(),
                'status' => 'counting',
                'is_blind_count' => false,
                'created_by' => $user->id,
                'notes' => $validated['notes'] ?? null,
            ]);

            $this->generateCountingSheets($session);

            DB::commit();

            return redirect()->route('inventory.counts.sessions.show', $session->encoded_id)
                ->with('success', 'Count session created. Enter physical quantities below or import Excel.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withInput()->with('error', 'Failed to create count session: ' . $e->getMessage());
        }
    }

    /**
     * Create a new count session from an existing period (legacy).
     */
    public function createSessionForPeriod(Request $request, $periodEncodedId)
    {
        $this->authorizeCountSessionCreate();

        $periodId = Hashids::decode($periodEncodedId)[0] ?? null;
        if (!$periodId) {
            abort(404);
        }

        $period = CountPeriod::findOrFail($periodId);
        if ($period->company_id != Auth::user()->company_id) {
            abort(403);
        }

        $locations = InventoryLocation::with('branch')->where('company_id', $period->company_id)->orderBy('name')->get();
        $users = \App\Models\User::where('company_id', $period->company_id)->orderBy('name')->get();

        return view('inventory.counts.sessions.create-for-period', compact('period', 'locations', 'users'));
    }

    /**
     * Store a count session against an existing period (legacy).
     */
    public function storeSessionForPeriod(Request $request, $periodEncodedId)
    {
        $this->authorizeCountSessionCreate();

        $periodId = Hashids::decode($periodEncodedId)[0] ?? null;
        if (!$periodId) {
            abort(404);
        }

        $period = CountPeriod::findOrFail($periodId);
        if ($period->company_id != Auth::user()->company_id) {
            abort(403);
        }

        $validated = $request->validate([
            'inventory_location_id' => 'required|exists:inventory_locations,id',
            'is_blind_count' => 'boolean',
            'notes' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            $sessionNumber = 'CNT-' . date('Ymd') . '-' . str_pad(CountSession::whereDate('created_at', today())->count() + 1, 4, '0', STR_PAD_LEFT);

            $validated['count_period_id'] = $period->id;
            $validated['company_id'] = $period->company_id;
            $validated['session_number'] = $sessionNumber;
            $validated['snapshot_date'] = now();
            $validated['status'] = 'draft';
            $validated['created_by'] = Auth::id();
            $validated['is_blind_count'] = $request->has('is_blind_count');

            $session = CountSession::create($validated);

            $this->generateCountingSheets($session);

            DB::commit();

            return redirect()->route('inventory.counts.sessions.show', $session->encoded_id)
                ->with('success', 'Count session created successfully. Counting sheets generated.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withInput()->with('error', 'Failed to create count session: ' . $e->getMessage());
        }
    }

    /**
     * Generate counting sheets for a session
     */
    private function generateCountingSheets(CountSession $session)
    {
        $locationId = $session->inventory_location_id;
        $companyId = $session->company_id;

        // Only active, stock-tracked items for this company
        $items = Item::where('company_id', $companyId)
            ->active()
            ->where('track_stock', true)
            ->where(function ($query) {
                $query->where('is_service', false)->orWhereNull('is_service');
            })
            ->select('id')
            ->get();

        $stockService = new InventoryStockService();
        $stockMap = $stockService->getStockMapForItemsAtLocation(
            $locationId,
            $items->pluck('id')->all()
        );

        $now = now();
        $rows = [];

        foreach ($items as $item) {
            // Movement ledger is source of truth. Do NOT fall back to opening balance /
            // stale stock_levels when live stock is 0 — that caused false shortages and negatives.
            $systemQuantity = (float) ($stockMap[$item->id] ?? 0);

            if (!$session->is_blind_count || $systemQuantity > 0) {
                $rows[] = [
                    'count_session_id' => $session->id,
                    'item_id' => $item->id,
                    'inventory_location_id' => $locationId,
                    'bin_location' => null,
                    'system_quantity' => $systemQuantity,
                    'status' => 'pending',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            CountEntry::insert($chunk);
        }
    }

    /**
     * Show count session details
     */
    public function showSession($encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $session = CountSession::with(['period', 'location', 'createdBy', 'teams.user', 'approval.approver'])
            ->findOrFail($id);

        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        $activeEntriesQuery = $session->entries()->whereHas('item', function ($query) {
            $query->active();
        });
        $totalEntries = (clone $activeEntriesQuery)->count();
        $countedEntries = (clone $activeEntriesQuery)->where('status', '!=', 'pending')->count();
        $varianceStats = CountVariance::query()
            ->join('inventory_count_entries', 'inventory_count_entries.id', '=', 'inventory_count_variances.count_entry_id')
            ->where('inventory_count_entries.count_session_id', $id)
            ->selectRaw("SUM(CASE WHEN inventory_count_variances.variance_type = 'positive' THEN 1 ELSE 0 END) as positive")
            ->selectRaw("SUM(CASE WHEN inventory_count_variances.variance_type = 'negative' THEN 1 ELSE 0 END) as negative")
            ->selectRaw("SUM(CASE WHEN inventory_count_variances.variance_type = 'zero' THEN 1 ELSE 0 END) as zero")
            ->selectRaw("SUM(CASE WHEN inventory_count_variances.is_high_value = 1 THEN 1 ELSE 0 END) as high_value")
            ->selectRaw("COALESCE(SUM(inventory_count_variances.variance_value), 0) as total_value")
            ->selectRaw("COALESCE(SUM(CASE WHEN inventory_count_variances.variance_type = 'positive' THEN inventory_count_variances.variance_value ELSE 0 END), 0) as positive_value")
            ->selectRaw("COALESCE(SUM(CASE WHEN inventory_count_variances.variance_type = 'negative' THEN inventory_count_variances.variance_value ELSE 0 END), 0) as negative_value")
            ->first();

        $positiveVariances = (int) ($varianceStats->positive ?? 0);
        $negativeVariances = (int) ($varianceStats->negative ?? 0);
        $zeroVariances = (int) ($varianceStats->zero ?? 0);
        $totalVariances = $positiveVariances + $negativeVariances;
        $highValueVariances = (int) ($varianceStats->high_value ?? 0);
        $totalVarianceValue = (float) ($varianceStats->total_value ?? 0);
        $totalPositiveValue = (float) ($varianceStats->positive_value ?? 0);
        $totalNegativeValue = (float) ($varianceStats->negative_value ?? 0);

        $adjustmentSummary = CountAdjustment::where('count_session_id', $id)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'pending_approval' THEN 1 ELSE 0 END) as pending")
            ->selectRaw("SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved")
            ->selectRaw("SUM(CASE WHEN status = 'posted' THEN 1 ELSE 0 END) as posted")
            ->selectRaw('COALESCE(SUM(adjustment_value), 0) as total_value')
            ->first();

        return view('inventory.counts.sessions.show', compact(
            'session', 
            'totalEntries', 
            'countedEntries', 
            'adjustmentSummary',
            'totalVariances',
            'positiveVariances',
            'negativeVariances',
            'zeroVariances',
            'highValueVariances',
            'totalVarianceValue',
            'totalPositiveValue',
            'totalNegativeValue'
        ));
    }

    /**
     * AJAX DataTable of counting entries for a session.
     */
    public function sessionEntries(Request $request, $encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $session = CountSession::findOrFail($id);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        $canEdit = in_array($session->status, ['frozen', 'counting']);

        $query = CountEntry::with(['item', 'variance'])
            ->where('count_session_id', $session->id)
            ->whereHas('item', function ($q) {
                $q->active();
            });

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('item_code', function ($entry) {
                return e($entry->item->code ?? 'N/A');
            })
            ->addColumn('item_name', function ($entry) {
                return e($entry->item->name ?? 'N/A');
            })
            ->addColumn('uom', function ($entry) {
                return e($entry->item->unit_of_measure ?? 'N/A');
            })
            ->addColumn('system_qty', function ($entry) {
                return number_format((float) $entry->system_quantity, 2);
            })
            ->addColumn('physical_qty', function ($entry) use ($canEdit) {
                if ($canEdit) {
                    $value = $entry->physical_quantity !== null ? (float) $entry->physical_quantity : '';
                    return '<input type="number" step="0.01" min="0" class="form-control form-control-sm physical-qty-input" data-entry-id="' . e($entry->encoded_id) . '" data-system-qty="' . e($entry->system_quantity) . '" value="' . e($value) . '" placeholder="Enter qty" autocomplete="off">';
                }

                return $entry->physical_quantity !== null ? number_format((float) $entry->physical_quantity, 2) : '-';
            })
            ->addColumn('variance', function ($entry) {
                if ($entry->physical_quantity === null) {
                    return '<span class="badge bg-secondary">-</span>';
                }
                $variance = (float) $entry->physical_quantity - (float) $entry->system_quantity;
                $color = $variance > 0 ? 'success' : ($variance < 0 ? 'danger' : 'secondary');
                return '<span class="badge bg-' . $color . '">' . number_format($variance, 2) . '</span>';
            })
            ->addColumn('status_badge', function ($entry) {
                $color = $entry->status === 'verified' ? 'success' : ($entry->status === 'counted' ? 'info' : 'secondary');
                return '<span class="badge bg-' . $color . '">' . e(ucfirst($entry->status)) . '</span>';
            })
            ->filterColumn('item_code', function ($query, $keyword) {
                $query->whereHas('item', function ($q) use ($keyword) {
                    $q->where('code', 'like', "%{$keyword}%");
                });
            })
            ->filterColumn('item_name', function ($query, $keyword) {
                $query->whereHas('item', function ($q) use ($keyword) {
                    $q->where('name', 'like', "%{$keyword}%");
                });
            })
            ->orderColumn('item_code', function ($query, $order) {
                $query->orderBy(
                    Item::select('code')->whereColumn('inventory_items.id', 'inventory_count_entries.item_id'),
                    $order
                );
            })
            ->orderColumn('item_name', function ($query, $order) {
                $query->orderBy(
                    Item::select('name')->whereColumn('inventory_items.id', 'inventory_count_entries.item_id'),
                    $order
                );
            })
            ->rawColumns(['physical_qty', 'variance', 'status_badge'])
            ->make(true);
    }

    /**
     * Freeze stock movements (soft freeze)
     */
    public function freezeSession($encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $session = CountSession::with('entries.item')->findOrFail($id);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        if ($session->status !== 'draft') {
            return back()->with('error', 'Only draft sessions can be frozen.');
        }

        try {
            DB::beginTransaction();

            // Update snapshot date to current time
            $session->snapshot_date = now();
            $session->status = 'frozen';
            $session->count_start_time = now();
            $session->save();

            // Update current system quantities for active items only
            foreach ($session->entries as $entry) {
                if (!$entry->item || !$entry->item->is_active) {
                    continue;
                }

                $entry->system_quantity = (float) $entry->item->getStockAtLocation($session->inventory_location_id);
                $entry->save();
            }

            DB::commit();

            return back()->with('success', 'Count session frozen. Stock movements can continue but will be marked as post-count transactions.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to freeze session: ' . $e->getMessage());
        }
    }

    /**
     * Start counting
     */
    public function startCounting($encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $session = CountSession::findOrFail($id);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        if ($session->status !== 'frozen') {
            return back()->with('error', 'Session must be frozen before counting can start.');
        }

        $session->status = 'counting';
        $session->save();

        return back()->with('success', 'Counting started.');
    }

    /**
     * Save counted quantities without completing so the user can continue later.
     */
    public function saveDraft(Request $request, $encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            return response()->json(['success' => false, 'message' => 'Invalid session'], 404);
        }

        $session = CountSession::findOrFail($id);
        if ($session->company_id != Auth::user()->company_id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        if (!in_array($session->status, ['frozen', 'counting'])) {
            return response()->json(['success' => false, 'message' => 'This session can no longer be saved as a draft.'], 400);
        }

        $validated = $request->validate([
            'entries' => 'nullable|array',
            'entries.*.id' => 'required|string',
            'entries.*.physical_quantity' => 'required|numeric|min:0',
        ]);

        $saved = 0;

        try {
            $this->extendCountRequestLimits();
            DB::beginTransaction();

            foreach ($validated['entries'] ?? [] as $row) {
                $entryId = Hashids::decode($row['id'])[0] ?? null;
                if (!$entryId) {
                    continue;
                }

                $entry = CountEntry::where('count_session_id', $session->id)
                    ->where('id', $entryId)
                    ->first();

                if (!$entry) {
                    continue;
                }

                $entry->physical_quantity = $row['physical_quantity'];
                $entry->counted_by = Auth::id();
                $entry->counted_at = now();
                $entry->status = 'counted';
                $entry->save();
                $saved++;
            }

            if ($session->status !== 'counting') {
                $session->status = 'counting';
                $session->save();
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'saved' => $saved,
                'message' => $saved > 0
                    ? "Saved {$saved} item(s) as draft. You can continue later."
                    : 'Progress saved. You can continue later.',
                'redirect' => route('inventory.counts.index'),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to save count session draft: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Failed to save draft.'], 500);
        }
    }

    /**
     * Complete counting
     */
    public function completeCounting($encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $session = CountSession::findOrFail($id);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        if ($session->status !== 'counting') {
            return back()->with('error', 'Session must be in counting status.');
        }

        try {
            $this->extendCountRequestLimits();
            DB::beginTransaction();

            $session->load(['entries.item', 'period']);

            $session->status = 'completed';
            $session->count_end_time = now();
            $session->save();

            $this->calculateVariances($session);
            $this->detectBatchLotMismatches($session);

            \App\Models\Inventory\CountSessionApproval::updateOrCreate(
                ['count_session_id' => $session->id],
                [
                    'status' => 'approved',
                    'comments' => 'Auto-approved on complete',
                    'approver_id' => Auth::id(),
                    'approved_at' => now(),
                ]
            );

            $postedCount = $this->autoAdjustAndPostSession($session);

            if ($session->period && $session->period->status !== 'completed') {
                $session->period->status = 'completed';
                $session->period->save();
            }

            DB::commit();

            $message = 'Counting completed.';
            if ($postedCount > 0) {
                $message .= " {$postedCount} stock difference(s) adjusted and posted to GL.";
            } else {
                $message .= ' No stock differences to post.';
            }

            return back()->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to complete counting: ' . $e->getMessage());
        }
    }

    /**
     * Approve completed count session
     */
    public function approveCountSession(Request $request, $encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $session = CountSession::with('approval')->findOrFail($id);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        if (!$session->isPendingApproval()) {
            return back()->with('error', 'Session is not pending approval.');
        }

        $validated = $request->validate([
            'comments' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            $approval = $session->approval;
            if (!$approval) {
                $approval = \App\Models\Inventory\CountSessionApproval::create([
                    'count_session_id' => $session->id,
                    'status' => 'approved',
                    'comments' => $validated['comments'] ?? null,
                    'approved_at' => now(),
                    'approver_id' => Auth::id(),
                ]);
            } else {
                $approval->approve($validated['comments'] ?? null);
            }

            DB::commit();

            return back()->with('success', 'Count session approved successfully. You can now create adjustments.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to approve: ' . $e->getMessage());
        }
    }

    /**
     * Reject completed count session
     */
    public function rejectCountSession(Request $request, $encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $session = CountSession::with('approval')->findOrFail($id);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        if (!$session->isPendingApproval()) {
            return back()->with('error', 'Session is not pending approval.');
        }

        $validated = $request->validate([
            'rejection_reason' => 'required|string|min:10',
        ]);

        try {
            DB::beginTransaction();

            $approval = $session->approval;
            if (!$approval) {
                $approval = \App\Models\Inventory\CountSessionApproval::create([
                    'count_session_id' => $session->id,
                    'status' => 'rejected',
                    'rejection_reason' => $validated['rejection_reason'],
                    'rejected_at' => now(),
                    'approver_id' => Auth::id(),
                ]);
            } else {
                $approval->reject($validated['rejection_reason']);
            }

            DB::commit();

            return back()->with('success', 'Count session rejected. You may need to recount.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to reject: ' . $e->getMessage());
        }
    }

    /**
     * Get unit cost from cost layers based on costing method (FIFO or AVCO)
     */
    private function getUnitCostFromCostLayers($itemId)
    {
        $costMethod = SystemSetting::where('key', 'inventory_cost_method')->value('value') ?? 'fifo';
        
        if ($costMethod === 'fifo') {
            // FIFO: Use the oldest cost layer's unit_cost
            $oldestLayer = InventoryCostLayer::where('item_id', $itemId)
                ->where('remaining_quantity', '>', 0)
                ->where('is_consumed', false)
                ->orderBy('transaction_date')
                ->orderBy('id')
                ->first();
            
            if ($oldestLayer) {
                return $oldestLayer->unit_cost;
            }
        } else {
            // AVCO/Weighted Average: Calculate weighted average from all available cost layers
            $costLayers = InventoryCostLayer::where('item_id', $itemId)
                ->where('remaining_quantity', '>', 0)
                ->where('is_consumed', false)
                ->get();
            
            $totalQuantity = $costLayers->sum('remaining_quantity');
            $totalValue = $costLayers->sum(function ($layer) {
                return $layer->remaining_quantity * $layer->unit_cost;
            });
            
            if ($totalQuantity > 0) {
                return $totalValue / $totalQuantity;
            }
        }
        
        // Fallback to item's cost_price or average_cost if no cost layers found
        $item = Item::find($itemId);
        return $item->cost_price ?? $item->average_cost ?? 0;
    }

    /**
     * Calculate variances for a session
     */
    private function calculateVariances(CountSession $session)
    {
        $varianceValueThreshold = (float) (SystemSetting::where('key', 'inventory_variance_value_threshold')->value('value') ?? 50000);
        $variancePercentageThreshold = (float) (SystemSetting::where('key', 'inventory_variance_percentage_threshold')->value('value') ?? 5);
        $costMethod = SystemSetting::where('key', 'inventory_cost_method')->value('value') ?? 'fifo';

        $countedEntries = $session->entries->filter(function ($entry) {
            return $entry->physical_quantity !== null
                && $entry->item
                && $entry->item->is_active;
        });

        $itemIds = $countedEntries->pluck('item_id')->unique()->values();
        $layersByItem = $itemIds->isEmpty()
            ? collect()
            : InventoryCostLayer::whereIn('item_id', $itemIds)
                ->where('remaining_quantity', '>', 0)
                ->where('is_consumed', false)
                ->orderBy('transaction_date')
                ->orderBy('id')
                ->get()
                ->groupBy('item_id');

        foreach ($countedEntries as $entry) {
            $systemQuantity = (float) $entry->system_quantity;
            $varianceQty = (float) $entry->physical_quantity - $systemQuantity;
            $variancePct = $systemQuantity > 0
                ? ($varianceQty / $systemQuantity) * 100
                : ((float) $entry->physical_quantity > 0 ? 100 : 0);

            $variancePct = max(min(round($variancePct, 2), 999.99), -999.99);
            $unitCost = $this->unitCostFromPrefetchedLayers(
                $entry->item,
                $layersByItem->get($entry->item_id, collect()),
                $costMethod
            );
            $varianceValue = abs($varianceQty * $unitCost);

            $varianceType = 'zero';
            if ($varianceQty > 0) {
                $varianceType = 'positive';
            } elseif ($varianceQty < 0) {
                $varianceType = 'negative';
            }

            $isHighValue = $varianceValue >= $varianceValueThreshold || abs($variancePct) >= $variancePercentageThreshold;

            CountVariance::updateOrCreate(
                ['count_entry_id' => $entry->id],
                [
                    'item_id' => $entry->item_id,
                    'system_quantity' => $systemQuantity,
                    'physical_quantity' => $entry->physical_quantity,
                    'variance_quantity' => $varianceQty,
                    'variance_percentage' => $variancePct,
                    'unit_cost' => $unitCost,
                    'variance_value' => $varianceValue,
                    'variance_type' => $varianceType,
                    'is_high_value' => $isHighValue,
                    'requires_recount' => $isHighValue,
                    'recount_tolerance_percentage' => $variancePercentageThreshold,
                    'recount_tolerance_value' => $varianceValueThreshold,
                    'status' => $isHighValue ? 'pending' : 'resolved',
                ]
            );
        }
    }

    private function unitCostFromPrefetchedLayers(Item $item, $layers, string $costMethod): float
    {
        if ($layers->isNotEmpty()) {
            if ($costMethod === 'fifo') {
                return (float) $layers->first()->unit_cost;
            }

            $totalQuantity = $layers->sum('remaining_quantity');
            $totalValue = $layers->sum(function ($layer) {
                return $layer->remaining_quantity * $layer->unit_cost;
            });

            if ($totalQuantity > 0) {
                return $totalValue / $totalQuantity;
            }
        }

        return (float) ($item->cost_price ?? $item->average_cost ?? 0);
    }

    /**
     * Create and post GL/stock adjustments for counted non-zero variances.
     */
    private function autoAdjustAndPostSession(CountSession $session): int
    {
        $variances = CountVariance::whereHas('entry', function ($q) use ($session) {
            $q->where('count_session_id', $session->id)
                ->whereNotNull('physical_quantity');
        })
            ->with(['entry', 'adjustment', 'item'])
            ->where('variance_type', '!=', 'zero')
            ->get();

        $posted = 0;
        $baseAdjustmentNumber = CountAdjustment::whereDate('created_at', today())->count();
        $accounts = $this->resolveCountAdjustmentAccounts();
        $costService = new InventoryCostService();
        $stockService = new InventoryStockService();
        $journalSequence = (int) Journal::max('id');
        $recalcPairs = [];
        $wasSuppressed = Movement::$suppressBalanceRecalculation;
        Movement::$suppressBalanceRecalculation = true;

        try {
            foreach ($variances as $index => $variance) {
                if ($variance->adjustment && $variance->adjustment->journal_id) {
                    continue;
                }

                $locationId = (int) $variance->entry->inventory_location_id;
                $physicalQty = (float) $variance->entry->physical_quantity;
                // Post to the live ledger, not the frozen sheet system qty. Soft-freeze sales
                // (and any bad system-qty fallback) must not create false shortages/negatives.
                $liveStock = (float) $stockService->getItemStockAtLocation($variance->item_id, $locationId);
                $delta = round($physicalQty - $liveStock, 2);
                if (abs($delta) < 0.0001) {
                    continue;
                }

                $unitCost = $physicalQty != 0
                    ? abs((float) $variance->variance_value / max(abs((float) $variance->variance_quantity), 0.0001))
                    : (float) ($variance->unit_cost ?? 0);
                $adjustmentQuantity = abs($delta);
                $adjustmentValue = round($adjustmentQuantity * $unitCost, 2);
                $adjustmentType = $delta > 0 ? 'surplus' : 'shortage';

                $adjustment = $variance->adjustment;
                if (!$adjustment) {
                    $adjustmentNumber = 'ADJ-' . date('Ymd') . '-' . str_pad($baseAdjustmentNumber + $index + 1, 4, '0', STR_PAD_LEFT);
                    $reasonCode = $adjustmentType === 'surplus' ? 'unrecorded_receipt' : 'unrecorded_issue';
                    $reasonDescription = $adjustmentType === 'surplus'
                        ? 'Count surplus auto-posted on complete'
                        : 'Count shortage auto-posted on complete';

                    $adjustment = CountAdjustment::create([
                        'count_session_id' => $session->id,
                        'variance_id' => $variance->id,
                        'item_id' => $variance->item_id,
                        'inventory_location_id' => $locationId,
                        'adjustment_number' => $adjustmentNumber,
                        'adjustment_quantity' => $delta,
                        'adjustment_value' => $adjustmentValue,
                        'adjustment_type' => $adjustmentType,
                        'reason_code' => $reasonCode,
                        'reason_description' => $reasonDescription,
                        'status' => 'approved',
                        'created_by' => Auth::id(),
                        'approved_by' => Auth::id(),
                        'approved_at' => now(),
                    ]);
                    $adjustment->setRelation('item', $variance->item);
                    $adjustment->setRelation('session', $session);
                    $adjustment->setRelation('variance', $variance);
                } else {
                    $adjustment->adjustment_quantity = $delta;
                    $adjustment->adjustment_value = $adjustmentValue;
                    $adjustment->adjustment_type = $adjustmentType;
                    $adjustment->status = 'approved';
                    $adjustment->approved_by = Auth::id();
                    $adjustment->approved_at = now();
                    $adjustment->save();
                }

                $this->postCountAdjustmentToGl($adjustment, $accounts, $costService, $stockService, $journalSequence);
                $recalcPairs[$adjustment->item_id . ':' . $adjustment->inventory_location_id] = [
                    (int) $adjustment->item_id,
                    (int) $adjustment->inventory_location_id,
                ];
                $posted++;
            }

            Movement::$suppressBalanceRecalculation = $wasSuppressed;
            foreach ($recalcPairs as [$itemId, $locationId]) {
                $stockService->recalculateMovementBalances($itemId, $locationId);
            }
        } finally {
            Movement::$suppressBalanceRecalculation = $wasSuppressed;
        }

        return $posted;
    }

    /**
     * Post a single count adjustment to stock and GL. Caller must wrap in a transaction.
     */
    private function postCountAdjustmentToGl(
        CountAdjustment $adjustment,
        ?array $accounts = null,
        ?InventoryCostService $costService = null,
        ?InventoryStockService $stockService = null,
        ?int &$journalSequence = null
    ): void {
        $adjustment->loadMissing(['session.period', 'item', 'location']);

        if ($adjustment->journal_id) {
            return;
        }

        $user = Auth::user();
        $branchId = $adjustment->session->period->branch_id ?? session('branch_id') ?? $user->branch_id;
        $locationId = $adjustment->inventory_location_id;
        $costService = $costService ?? new InventoryCostService();
        $stockService = $stockService ?? new InventoryStockService();

        $adjustment->loadMissing(['variance.entry.item', 'item']);
        $entry = $adjustment->variance?->entry;
        if ($entry && $entry->physical_quantity !== null) {
            $liveStock = (float) $stockService->getItemStockAtLocation($adjustment->item_id, $locationId);
            $delta = round((float) $entry->physical_quantity - $liveStock, 2);
            if (abs($delta) < 0.0001) {
                return;
            }

            $previousAbsQty = abs((float) $adjustment->adjustment_quantity);
            $unit = $previousAbsQty > 0
                ? ((float) $adjustment->adjustment_value / $previousAbsQty)
                : (float) ($adjustment->item->cost_price ?? $adjustment->item->average_cost ?? 0);

            $adjustment->adjustment_quantity = $delta;
            $adjustment->adjustment_type = $delta > 0 ? 'surplus' : 'shortage';
            $adjustment->adjustment_value = round(abs($delta) * $unit, 2);
        }

        $adjustmentQuantity = abs((float) $adjustment->adjustment_quantity);
        if ($adjustmentQuantity == 0) {
            return;
        }

        $accounts = $accounts ?? $this->resolveCountAdjustmentAccounts();
        $inventoryAccount = $accounts['inventory'];
        $lossAccount = $accounts['loss'];
        $gainAccount = $accounts['gain'];
        $unitCost = $adjustmentQuantity > 0 ? ((float) $adjustment->adjustment_value / $adjustmentQuantity) : 0;
        $actualCost = (float) $adjustment->adjustment_value;

        if ($adjustment->adjustment_type === 'shortage') {
            $costInfo = $costService->removeInventory(
                $adjustment->item_id,
                $adjustmentQuantity,
                'adjustment_out',
                $adjustment->adjustment_number,
                now()->toDateString()
            );
            $actualCost = $costInfo['total_cost'];
            $unitCost = $costInfo['average_unit_cost'] ?? ($adjustmentQuantity > 0 ? ($actualCost / $adjustmentQuantity) : 0);
        } else {
            $costService->addInventory(
                $adjustment->item_id,
                $adjustmentQuantity,
                $unitCost,
                'adjustment_in',
                $adjustment->adjustment_number,
                now()->toDateString()
            );
        }

        $balanceBefore = $stockService->getItemStockAtLocation($adjustment->item_id, $locationId);
        $balanceAfter = $adjustment->adjustment_type === 'shortage'
            ? $balanceBefore - $adjustmentQuantity
            : $balanceBefore + $adjustmentQuantity;

        $movementType = $adjustment->adjustment_type === 'shortage' ? 'adjustment_out' : 'adjustment_in';
        $movement = Movement::create([
            'branch_id' => $branchId,
            'location_id' => $locationId,
            'item_id' => $adjustment->item_id,
            'user_id' => $user->id,
            'movement_type' => $movementType,
            'quantity' => $adjustmentQuantity,
            'unit_cost' => $unitCost,
            'total_cost' => $actualCost,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'reference_type' => 'inventory_count_adjustment',
            'reference_id' => $adjustment->id,
            'reference_number' => $adjustment->adjustment_number,
            'reason' => $adjustment->reason_description,
            'movement_date' => now(),
        ]);

        $stockLevel = StockLevel::where('item_id', $adjustment->item_id)
            ->where('inventory_location_id', $locationId)
            ->first();

        if ($stockLevel) {
            if ($adjustment->adjustment_type === 'shortage') {
                $stockLevel->quantity -= $adjustmentQuantity;
            } else {
                $stockLevel->quantity += $adjustmentQuantity;
            }
            $stockLevel->save();
        } elseif ($adjustment->adjustment_type === 'surplus') {
            StockLevel::create([
                'item_id' => $adjustment->item_id,
                'inventory_location_id' => $locationId,
                'quantity' => $adjustmentQuantity,
            ]);
        }

        if ($journalSequence === null) {
            $journalSequence = (int) Journal::max('id');
        }
        $journalSequence++;
        $reference = 'ADJ-' . str_pad($journalSequence, 6, '0', STR_PAD_LEFT);

        $journal = Journal::create([
            'date' => now()->toDateString(),
            'description' => 'Inventory Count Adjustment: ' . $adjustment->adjustment_number,
            'branch_id' => $branchId,
            'user_id' => $user->id,
            'reference_type' => 'Inventory Count Adjustment',
            'reference' => $reference,
            'approved' => true,
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);

        if ($adjustment->adjustment_type === 'shortage') {
            JournalItem::create([
                'journal_id' => $journal->id,
                'chart_account_id' => $lossAccount->id ?? $inventoryAccount->id,
                'amount' => $actualCost,
                'nature' => 'debit',
                'description' => 'Inventory Shortage - ' . ($adjustment->item->name ?? ''),
            ]);
            JournalItem::create([
                'journal_id' => $journal->id,
                'chart_account_id' => $inventoryAccount->id,
                'amount' => $actualCost,
                'nature' => 'credit',
                'description' => 'Inventory Shortage - ' . ($adjustment->item->name ?? ''),
            ]);
        } else {
            JournalItem::create([
                'journal_id' => $journal->id,
                'chart_account_id' => $inventoryAccount->id,
                'amount' => $actualCost,
                'nature' => 'debit',
                'description' => 'Inventory Surplus - ' . ($adjustment->item->name ?? ''),
            ]);
            JournalItem::create([
                'journal_id' => $journal->id,
                'chart_account_id' => $gainAccount->id ?? $inventoryAccount->id,
                'amount' => $actualCost,
                'nature' => 'credit',
                'description' => 'Inventory Surplus - ' . ($adjustment->item->name ?? ''),
            ]);
        }

        $journal->setRelation('user', $user);
        $journal->load('items');
        $journal->createGlTransactions();

        $adjustment->status = 'posted';
        $adjustment->posted_by = $user->id;
        $adjustment->posted_at = now();
        $adjustment->journal_id = $journal->id;
        $adjustment->movement_id = $movement->id;
        $adjustment->save();
    }

    /**
     * Resolve inventory / loss / gain accounts for count adjustments.
     */
    private function resolveCountAdjustmentAccounts(): array
    {
        $inventoryAccountId = SystemSetting::where('key', 'inventory_default_inventory_account')->value('value');
        $inventoryAccount = $inventoryAccountId ? ChartAccount::find($inventoryAccountId) : null;

        if (!$inventoryAccount) {
            throw new \Exception('Inventory account not found. Please configure it in Inventory Settings.');
        }

        $lossAccountId = SystemSetting::where('key', 'inventory_loss_expense_account')->value('value');
        $gainAccountId = SystemSetting::where('key', 'inventory_gain_income_account')->value('value');

        $lossAccount = $lossAccountId ? ChartAccount::find($lossAccountId) : null;
        $gainAccount = $gainAccountId ? ChartAccount::find($gainAccountId) : null;

        if (!$lossAccount) {
            $lossAccount = ChartAccount::where('account_name', 'LIKE', '%inventory loss%')
                ->orWhere('account_name', 'LIKE', '%stock loss%')
                ->orWhere('account_name', 'LIKE', '%Inventory Loss Expense%')
                ->first() ?? $inventoryAccount;
        }

        if (!$gainAccount) {
            $gainAccount = ChartAccount::where('account_name', 'LIKE', '%inventory gain%')
                ->orWhere('account_name', 'LIKE', '%stock gain%')
                ->orWhere('account_name', 'LIKE', '%Inventory Gain Income%')
                ->first() ?? $inventoryAccount;
        }

        return [
            'inventory' => $inventoryAccount,
            'loss' => $lossAccount,
            'gain' => $gainAccount,
        ];
    }

    /**
     * Export counting sheets to PDF
     */
    /**
     * Export completed session adjustments to PDF.
     */
    public function exportSessionPdf($encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $session = CountSession::with([
            'company',
            'location',
            'period.branch',
            'createdBy',
            'adjustments.item',
            'adjustments.variance',
        ])->findOrFail($id);

        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        if ($session->status !== 'completed') {
            return redirect()->route('inventory.counts.sessions.show', $session->encoded_id)
                ->with('error', 'Export PDF is available after the count session is completed.');
        }

        $adjustments = $session->adjustments
            ->sortBy(function ($adjustment) {
                return $adjustment->item->code ?? $adjustment->adjustment_number;
            })
            ->values();

        if ($adjustments->isEmpty()) {
            $variances = CountVariance::whereHas('entry', function ($q) use ($session) {
                $q->where('count_session_id', $session->id)
                    ->whereNotNull('physical_quantity');
            })
                ->with('item')
                ->where('variance_type', '!=', 'zero')
                ->get();

            $adjustments = $variances->map(function ($variance) {
                return (object) [
                    'adjustment_number' => '—',
                    'item' => $variance->item,
                    'variance' => $variance,
                    'adjustment_quantity' => $variance->variance_quantity,
                    'adjustment_type' => $variance->variance_type === 'positive' ? 'surplus' : 'shortage',
                    'adjustment_value' => abs((float) $variance->variance_value),
                    'status' => 'variance',
                ];
            })->sortBy(function ($row) {
                return $row->item->code ?? '';
            })->values();
        }

        $company = $session->company;
        $branch = optional($session->period)->branch;

        $pdf = Pdf::loadView('inventory.counts.sessions.export.adjustments-pdf', compact(
            'session',
            'adjustments',
            'company',
            'branch'
        ));
        $pdf->setPaper('A4', 'landscape');

        $safeNumber = preg_replace('/[^a-zA-Z0-9_-]/', '_', $session->session_number);

        return $pdf->download("Count-Adjustments-{$safeNumber}.pdf");
    }

    public function exportCountingSheetsPdf($encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $session = CountSession::with([
            'entries' => function ($query) {
                $query->whereHas('item', function ($itemQuery) {
                    $itemQuery->active();
                });
            },
            'entries.item',
            'location',
        ])->findOrFail($id);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        $pdf = Pdf::loadView('inventory.counts.sessions.export.counting-sheets-pdf', compact('session'));
        return $pdf->download('counting-sheets-' . $session->session_number . '.pdf');
    }

    /**
     * Export counting sheets to Excel
     */
    public function exportCountingSheetsExcel($encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $session = CountSession::with(['entries.item', 'location'])->findOrFail($id);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        return Excel::download(new \App\Exports\InventoryCountSheetsExport($session), 'counting-sheets-' . $session->session_number . '.xlsx');
    }

    /**
     * Update physical quantity for an entry
     */
    public function updatePhysicalQuantity(Request $request, $encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            return response()->json(['success' => false, 'message' => 'Invalid entry ID'], 404);
        }

        $entry = CountEntry::with('session')->findOrFail($id);
        if ($entry->session->company_id != Auth::user()->company_id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        if (!in_array($entry->session->status, ['frozen', 'counting'])) {
            return response()->json(['success' => false, 'message' => 'Session is not in counting mode'], 400);
        }

        $validated = $request->validate([
            'physical_quantity' => 'required|numeric|min:0',
        ]);

        try {
            DB::beginTransaction();

            $entry->physical_quantity = $validated['physical_quantity'];
            $entry->counted_by = Auth::id();
            $entry->counted_at = now();
            $entry->status = 'counted';
            $entry->save();

            DB::commit();

            return response()->json(['success' => true, 'message' => 'Physical quantity updated']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Failed to update: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Show entry details
     */
    public function showEntry($encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $entry = CountEntry::with(['item', 'location', 'session', 'variance', 'countedBy', 'recountedBy', 'verifiedBy'])
            ->findOrFail($id);

        if ($entry->session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        // Movement ledger is the live system quantity (no opening-balance fallback).
        $entry->system_quantity = (float) $entry->item->getStockAtLocation($entry->inventory_location_id);

        return view('inventory.counts.entries.show', compact('entry'))->render();
    }

    /**
     * Request recount for an entry
     */
    public function requestRecount(Request $request, $encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            return response()->json(['success' => false, 'message' => 'Invalid entry ID'], 404);
        }

        $entry = CountEntry::with('session')->findOrFail($id);
        if ($entry->session->company_id != Auth::user()->company_id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'recount_quantity' => 'required|numeric|min:0',
            'remarks' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            $entry->recount_quantity = $validated['recount_quantity'];
            $entry->physical_quantity = $validated['recount_quantity']; // Update physical quantity with recount
            $entry->recounted_by = Auth::id();
            $entry->recounted_at = now();
            $entry->status = 'recounted';
            if ($validated['remarks']) {
                $entry->remarks = ($entry->remarks ? $entry->remarks . "\n" : '') . 'Recount: ' . $validated['remarks'];
            }
            $entry->save();

            // Update variance if exists
            if ($entry->variance) {
                $variance = $entry->variance;
                $varianceQty = $entry->physical_quantity - $entry->system_quantity;
                $variancePct = $entry->system_quantity > 0 
                    ? ($varianceQty / $entry->system_quantity) * 100 
                    : 0;

                // Clamp variance percentage to fit into DECIMAL(5,2) column range (-999.99 to 999.99)
                $variancePct = round($variancePct, 2);
                $variancePct = max(min($variancePct, 999.99), -999.99);
                // Get unit cost from cost layers (FIFO or AVCO)
                $unitCost = $this->getUnitCostFromCostLayers($entry->item_id);
                $varianceValue = abs($varianceQty * $unitCost);

                $varianceType = 'zero';
                if ($varianceQty > 0) {
                    $varianceType = 'positive';
                } elseif ($varianceQty < 0) {
                    $varianceType = 'negative';
                }

                // Get variance thresholds from settings
                $varianceValueThreshold = (float) (SystemSetting::where('key', 'inventory_variance_value_threshold')->value('value') ?? 50000);
                $variancePercentageThreshold = (float) (SystemSetting::where('key', 'inventory_variance_percentage_threshold')->value('value') ?? 5);

                $variance->update([
                    'physical_quantity' => $entry->physical_quantity,
                    'variance_quantity' => $varianceQty,
                    'variance_percentage' => $variancePct,
                    'variance_value' => $varianceValue,
                    'variance_type' => $varianceType,
                    'is_high_value' => $varianceValue >= $varianceValueThreshold || abs($variancePct) >= $variancePercentageThreshold,
                ]);
            }

            DB::commit();

            return response()->json(['success' => true, 'message' => 'Recount recorded']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Failed to record recount: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Verify an entry
     */
    public function verifyEntry(Request $request, $encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            return response()->json(['success' => false, 'message' => 'Invalid entry ID'], 404);
        }

        $entry = CountEntry::with('session')->findOrFail($id);
        if ($entry->session->company_id != Auth::user()->company_id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        try {
            DB::beginTransaction();

            $entry->verified_by = Auth::id();
            $entry->verified_at = now();
            $entry->status = 'verified';
            $entry->save();

            DB::commit();

            return response()->json(['success' => true, 'message' => 'Entry verified']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Failed to verify: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Show variance investigation page
     */
    public function showVariances($encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $session = CountSession::with(['entries.item', 'location'])->findOrFail($id);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        $variances = CountVariance::whereHas('entry', function($q) use ($id) {
            $q->where('count_session_id', $id);
        })->with(['entry.item', 'entry.location'])->get();

        return view('inventory.counts.sessions.variances', compact('session', 'variances'));
    }

    /**
     * Update variance investigation
     */
    public function updateVarianceInvestigation(Request $request, $encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            return response()->json(['success' => false, 'message' => 'Invalid variance ID'], 404);
        }

        $variance = CountVariance::with('entry.session')->findOrFail($id);
        if ($variance->entry->session->company_id != Auth::user()->company_id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'investigation_notes' => 'nullable|string',
            'status' => 'required|in:pending,investigating,resolved,approved',
        ]);

        try {
            $variance->update($validated);
            return response()->json(['success' => true, 'message' => 'Variance investigation updated']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to update: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Show form to create adjustment from variance
     */
    public function createAdjustmentForm($varianceId)
    {
        $variance = CountVariance::with(['entry.session', 'entry.item', 'entry.location'])->findOrFail($varianceId);
        if ($variance->entry->session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        // Check if session is approved
        if (!$variance->entry->session->isApproved()) {
            return back()->with('error', 'Count session must be approved before creating adjustments.');
        }

        return view('inventory.counts.adjustments.create', compact('variance'));
    }

    /**
     * Create adjustment from variance
     */
    public function createAdjustment(Request $request, $varianceId)
    {
        $variance = CountVariance::with(['entry.session', 'entry.item', 'entry.location'])->findOrFail($varianceId);
        if ($variance->entry->session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        // Check if session is approved
        if (!$variance->entry->session->isApproved()) {
            return back()->with('error', 'Count session must be approved before creating adjustments.');
        }

        $validated = $request->validate([
            'reason_code' => 'required|in:wrong_posting,theft,damage,expired,unrecorded_issue,unrecorded_receipt',
            'reason_description' => 'required|string',
            'supervisor_comments' => 'nullable|string',
            'finance_comments' => 'nullable|string',
            'supporting_documents' => 'nullable|array',
            'supporting_documents.*' => 'file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        // Handle file uploads
        $supportingDocs = [];
        if ($request->hasFile('supporting_documents')) {
            foreach ($request->file('supporting_documents') as $file) {
                $path = $file->store('inventory_count_adjustments', 'public');
                $supportingDocs[] = $path;
            }
        }

        try {
            DB::beginTransaction();

            // Generate adjustment number
            $adjustmentNumber = 'ADJ-' . date('Ymd') . '-' . str_pad(CountAdjustment::whereDate('created_at', today())->count() + 1, 4, '0', STR_PAD_LEFT);

            $adjustment = CountAdjustment::create([
                'count_session_id' => $variance->entry->session->id,
                'variance_id' => $variance->id,
                'item_id' => $variance->item_id,
                'inventory_location_id' => $variance->entry->inventory_location_id,
                'adjustment_number' => $adjustmentNumber,
                'adjustment_quantity' => $variance->variance_quantity,
                'adjustment_value' => abs($variance->variance_value),
                'adjustment_type' => $variance->variance_type === 'positive' ? 'surplus' : 'shortage',
                'reason_code' => $validated['reason_code'],
                'reason_description' => $validated['reason_description'],
                'supervisor_comments' => $validated['supervisor_comments'] ?? null,
                'finance_comments' => $validated['finance_comments'] ?? null,
                'supporting_documents' => !empty($supportingDocs) ? $supportingDocs : null,
                'status' => 'pending_approval',
                'created_by' => Auth::id(),
            ]);

            // Create multi-level approval records using settings from inventory settings
            $approvalSettings = \App\Models\Inventory\CountSessionApprovalSetting::getForCompany($variance->entry->session->company_id);
            $approvalLevels = (int) ($approvalSettings->approval_levels ?? 1);

            // Only create approval records for configured levels
            for ($level = 1; $level <= $approvalLevels; $level++) {
                // Check if this level is configured (has approval type set)
                $approvalType = $approvalSettings->getApprovalTypeForLevel($level);
                if (empty($approvalType) && $level > 1) {
                    // Skip unconfigured levels beyond level 1
                    break;
                }

                $levelName = $approvalSettings->getLevelName($level);
                if (empty($levelName)) {
                    $levelName = "Level {$level}";
                }

                CountAdjustmentApproval::create([
                    'count_adjustment_id' => $adjustment->id,
                    'approval_level' => $level,
                    'level_name' => $levelName,
                    'status' => 'pending',
                ]);
            }

            DB::commit();

            return redirect()->route('inventory.counts.sessions.show', $variance->entry->session->encoded_id)
                ->with('success', 'Adjustment created successfully. Awaiting approval.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withInput()->with('error', 'Failed to create adjustment: ' . $e->getMessage());
        }
    }

    /**
     * Bulk create adjustments from multiple variances
     */
    public function bulkCreateAdjustments(Request $request, $encodedId)
    {
        $sessionId = Hashids::decode($encodedId)[0] ?? null;
        if (!$sessionId) {
            abort(404);
        }

        $session = CountSession::findOrFail($sessionId);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        // Check if session is approved
        if (!$session->isApproved()) {
            return back()->with('error', 'Count session must be approved before creating adjustments.');
        }

        $validated = $request->validate([
            'variance_ids' => 'required|array|min:1',
            'variance_ids.*' => 'required|exists:inventory_count_variances,id',
            'reason_code' => 'required|in:wrong_posting,theft,damage,expired,unrecorded_issue,unrecorded_receipt',
            'reason_description' => 'required|string',
            'supervisor_comments' => 'nullable|string',
            'finance_comments' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            $variances = CountVariance::whereIn('id', $validated['variance_ids'])
                ->with(['entry.session', 'entry.item', 'entry.location'])
                ->get();

            // Verify all variances belong to the same session
            foreach ($variances as $variance) {
                if ($variance->entry->session->id != $sessionId) {
                    throw new \Exception('All variances must belong to the same count session.');
                }
                if ($variance->adjustment) {
                    throw new \Exception('One or more variances already have adjustments.');
                }
            }

            $createdAdjustments = [];
            $baseAdjustmentNumber = CountAdjustment::whereDate('created_at', today())->count();

            foreach ($variances as $index => $variance) {
                $adjustmentNumber = 'ADJ-' . date('Ymd') . '-' . str_pad($baseAdjustmentNumber + $index + 1, 4, '0', STR_PAD_LEFT);

                $adjustment = CountAdjustment::create([
                    'count_session_id' => $sessionId,
                    'variance_id' => $variance->id,
                    'item_id' => $variance->item_id,
                    'inventory_location_id' => $variance->entry->inventory_location_id,
                    'adjustment_number' => $adjustmentNumber,
                    'adjustment_quantity' => $variance->variance_quantity,
                    'adjustment_value' => abs($variance->variance_value),
                    'adjustment_type' => $variance->variance_type === 'positive' ? 'surplus' : 'shortage',
                    'reason_code' => $validated['reason_code'],
                    'reason_description' => $validated['reason_description'],
                    'supervisor_comments' => $validated['supervisor_comments'] ?? null,
                    'finance_comments' => $validated['finance_comments'] ?? null,
                    'status' => 'pending_approval',
                    'created_by' => Auth::id(),
                ]);

                // Create multi-level approval records using settings from inventory settings
                $approvalSettings = \App\Models\Inventory\CountSessionApprovalSetting::getForCompany($session->company_id);
                $approvalLevels = (int) ($approvalSettings->approval_levels ?? 1);

                // Only create approval records for configured levels
                for ($level = 1; $level <= $approvalLevels; $level++) {
                    // Check if this level is configured (has approval type set)
                    $approvalType = $approvalSettings->getApprovalTypeForLevel($level);
                    if (empty($approvalType) && $level > 1) {
                        // Skip unconfigured levels beyond level 1
                        break;
                    }

                    $levelName = $approvalSettings->getLevelName($level);
                    if (empty($levelName)) {
                        $levelName = "Level {$level}";
                    }

                    CountAdjustmentApproval::create([
                        'count_adjustment_id' => $adjustment->id,
                        'approval_level' => $level,
                        'level_name' => $levelName,
                        'status' => 'pending',
                    ]);
                }

                $createdAdjustments[] = $adjustment;
            }

            DB::commit();

            return redirect()->route('inventory.counts.sessions.show', $session->encoded_id)
                ->with('success', count($createdAdjustments) . ' adjustment(s) created successfully. Awaiting approval.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withInput()->with('error', 'Failed to create adjustments: ' . $e->getMessage());
        }
    }

    /**
     * Bulk post adjustments to GL
     */
    public function bulkPostAdjustmentsToGL(Request $request, $encodedId)
    {
        $sessionId = Hashids::decode($encodedId)[0] ?? null;
        if (!$sessionId) {
            abort(404);
        }

        $session = CountSession::findOrFail($sessionId);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        // Handle adjustment_ids - it might come as JSON string or array
        $adjustmentIds = $request->input('adjustment_ids');
        if (is_string($adjustmentIds)) {
            // Try to decode JSON string
            $decoded = json_decode($adjustmentIds, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $request->merge(['adjustment_ids' => $decoded]);
            } else {
                // If not JSON, try to split by comma or use as single value
                $request->merge(['adjustment_ids' => [$adjustmentIds]]);
            }
        }

        $validated = $request->validate([
            'adjustment_ids' => 'required|array|min:1',
            'adjustment_ids.*' => 'required|exists:inventory_count_adjustments,id',
        ]);

        try {
            $this->extendCountRequestLimits();
            DB::beginTransaction();

            $adjustments = CountAdjustment::whereIn('id', $validated['adjustment_ids'])
                ->with(['session', 'item', 'location', 'approvals'])
                ->get();

            // Verify all adjustments belong to the same session and are approved
            foreach ($adjustments as $adjustment) {
                if ($adjustment->count_session_id != $sessionId) {
                    throw new \Exception('All adjustments must belong to the same count session.');
                }
                if ($adjustment->status !== 'approved') {
                    throw new \Exception('All adjustments must be approved before posting to GL.');
                }
                if (!$adjustment->isFullyApproved()) {
                    throw new \Exception('All approval levels must be completed for all adjustments.');
                }
                if ($adjustment->journal_id) {
                    throw new \Exception('One or more adjustments have already been posted.');
                }
            }

            $user = Auth::user();
            $branchId = $session->period->branch_id ?? session('branch_id') ?? $user->branch_id;

            // Get inventory account from settings
            $inventoryAccountId = SystemSetting::where('key', 'inventory_default_inventory_account')->value('value');
            $inventoryAccount = $inventoryAccountId ? ChartAccount::find($inventoryAccountId) : null;

            if (!$inventoryAccount) {
                throw new \Exception('Inventory account not found. Please configure it in Inventory Settings.');
            }

            $lossAccountId = SystemSetting::where('key', 'inventory_loss_expense_account')->value('value');
            $gainAccountId = SystemSetting::where('key', 'inventory_gain_income_account')->value('value');
            
            $lossAccount = $lossAccountId ? ChartAccount::find($lossAccountId) : null;
            $gainAccount = $gainAccountId ? ChartAccount::find($gainAccountId) : null;
            
            if (!$lossAccount) {
                $lossAccount = ChartAccount::where('account_name', 'LIKE', '%inventory loss%')
                    ->orWhere('account_name', 'LIKE', '%stock loss%')
                    ->orWhere('account_name', 'LIKE', '%Inventory Loss Expense%')
                    ->first() ?? $inventoryAccount;
            }

            if (!$gainAccount) {
                $gainAccount = ChartAccount::where('account_name', 'LIKE', '%inventory gain%')
                    ->orWhere('account_name', 'LIKE', '%stock gain%')
                    ->orWhere('account_name', 'LIKE', '%Inventory Gain Income%')
                    ->first() ?? $inventoryAccount;
            }

            $costService = new InventoryCostService();
            $postedCount = 0;
            $errors = [];

            // Group adjustments by type for consolidated journal entry
            $shortages = [];
            $surpluses = [];
            $totalShortageValue = 0;
            $totalSurplusValue = 0;
            
            // Track items with both loss and gain to detect conflicts
            $itemsWithBothTypes = [];
            $itemAdjustments = [];
            
            // First pass: Check for items with both types
            foreach ($adjustments as $adjustment) {
                $itemKey = $adjustment->item_id . '_' . $adjustment->inventory_location_id;
                if (!isset($itemAdjustments[$itemKey])) {
                    $itemAdjustments[$itemKey] = [
                        'item_id' => $adjustment->item_id,
                        'location_id' => $adjustment->inventory_location_id,
                        'has_shortage' => false,
                        'has_surplus' => false,
                        'adjustments' => []
                    ];
                }
                
                if ($adjustment->adjustment_type === 'shortage') {
                    $itemAdjustments[$itemKey]['has_shortage'] = true;
                } else {
                    $itemAdjustments[$itemKey]['has_surplus'] = true;
                }
                
                $itemAdjustments[$itemKey]['adjustments'][] = [
                    'id' => $adjustment->id,
                    'number' => $adjustment->adjustment_number,
                    'type' => $adjustment->adjustment_type,
                    'quantity' => $adjustment->adjustment_quantity
                ];
                
                // Check if this item has both types
                if ($itemAdjustments[$itemKey]['has_shortage'] && $itemAdjustments[$itemKey]['has_surplus']) {
                    $itemsWithBothTypes[$itemKey] = $itemAdjustments[$itemKey];
                }
            }
            
            // Log items with both loss and gain
            if (!empty($itemsWithBothTypes)) {
                Log::warning('Bulk Post - Items with Both Loss and Gain', [
                    'items_count' => count($itemsWithBothTypes),
                    'items' => array_values($itemsWithBothTypes)
                ]);
            }
            
            // Second pass: Process adjustments
            foreach ($adjustments as $adjustment) {
                try {
                    $locationId = $adjustment->inventory_location_id;
                    $adjustmentQuantity = abs($adjustment->adjustment_quantity);
                    
                    // Skip adjustments with zero quantity
                    if ($adjustmentQuantity == 0) {
                        Log::warning('Bulk Post - Skipping adjustment with zero quantity', [
                            'adjustment_id' => $adjustment->id,
                            'adjustment_number' => $adjustment->adjustment_number,
                            'adjustment_value' => $adjustment->adjustment_value
                        ]);
                        $errors[] = "Adjustment {$adjustment->adjustment_number} has zero quantity and was skipped.";
                        continue;
                    }
                    
                    $unitCost = $adjustment->adjustment_value / $adjustmentQuantity;
                    $actualCost = $adjustment->adjustment_value;

                    // Update cost layers
                    if ($adjustment->adjustment_type === 'shortage') {
                        $costInfo = $costService->removeInventory(
                            $adjustment->item_id,
                            $adjustmentQuantity,
                            'adjustment_out',
                            $adjustment->adjustment_number,
                            now()->toDateString()
                        );
                        $actualCost = $costInfo['total_cost'];
                        $unitCost = $costInfo['average_unit_cost'] ?? ($adjustmentQuantity > 0 ? ($actualCost / $adjustmentQuantity) : 0);
                        $shortages[] = ['adjustment' => $adjustment, 'cost' => $actualCost, 'qty' => $adjustmentQuantity];
                        $totalShortageValue += $actualCost;
                        
                        Log::info('Bulk Post - Processing Shortage', [
                            'adjustment_id' => $adjustment->id,
                            'adjustment_number' => $adjustment->adjustment_number,
                            'quantity' => $adjustmentQuantity,
                            'actual_cost' => $actualCost,
                            'total_shortage_value' => $totalShortageValue
                        ]);
                    } else {
                        $costService->addInventory(
                            $adjustment->item_id,
                            $adjustmentQuantity,
                            $unitCost,
                            'adjustment_in',
                            $adjustment->adjustment_number,
                            now()->toDateString()
                        );
                        $surpluses[] = ['adjustment' => $adjustment, 'cost' => $actualCost, 'qty' => $adjustmentQuantity];
                        $totalSurplusValue += $actualCost;
                    }

                    // Get current stock balance before adjustment
                    $stockService = new InventoryStockService();
                    $balanceBefore = $stockService->getItemStockAtLocation($adjustment->item_id, $locationId);
                    
                    // Calculate balance after adjustment
                    $balanceAfter = $balanceBefore;
                    if ($adjustment->adjustment_type === 'shortage') {
                        $balanceAfter = $balanceBefore - $adjustmentQuantity;
                    } else {
                        $balanceAfter = $balanceBefore + $adjustmentQuantity;
                    }
                    
                    // Create movement - IMPORTANT: This creates the movement record that reduces inventory qty
                    $movementType = $adjustment->adjustment_type === 'shortage' ? 'adjustment_out' : 'adjustment_in';
                    $movement = Movement::create([
                        'branch_id' => $branchId,
                        'location_id' => $locationId,
                        'item_id' => $adjustment->item_id,
                        'user_id' => $user->id,
                        'movement_type' => $movementType,
                        'quantity' => $adjustmentQuantity,
                        'unit_cost' => $unitCost,
                        'total_cost' => $actualCost,
                        'balance_before' => $balanceBefore,
                        'balance_after' => $balanceAfter,
                        'reference_type' => 'inventory_count_adjustment',
                        'reference_id' => $adjustment->id,
                        'reference_number' => $adjustment->adjustment_number,
                        'reason' => $adjustment->reason_description,
                        'movement_date' => now(),
                    ]);
                    
                    Log::info('Bulk Post - Movement Created', [
                        'adjustment_id' => $adjustment->id,
                        'adjustment_type' => $adjustment->adjustment_type,
                        'movement_id' => $movement->id,
                        'movement_type' => $movementType,
                        'quantity' => $adjustmentQuantity
                    ]);

                    // Update stock level
                    $stockLevel = StockLevel::where('item_id', $adjustment->item_id)
                        ->where('inventory_location_id', $locationId)
                        ->first();

                    if ($stockLevel) {
                        if ($adjustment->adjustment_type === 'shortage') {
                            $stockLevel->quantity -= $adjustmentQuantity;
                        } else {
                            $stockLevel->quantity += $adjustmentQuantity;
                        }
                        $stockLevel->save();
                    } else {
                        if ($adjustment->adjustment_type === 'surplus') {
                            StockLevel::create([
                                'item_id' => $adjustment->item_id,
                                'inventory_location_id' => $locationId,
                                'quantity' => $adjustmentQuantity,
                            ]);
                        }
                    }

                    // Store for journal entry creation
                    $adjustment->movement_id = $movement->id;
                    $adjustment->save();

                } catch (\Exception $e) {
                    $errors[] = "Adjustment {$adjustment->adjustment_number}: " . $e->getMessage();
                }
            }

            // Create consolidated journal entry for all adjustments
            Log::info('Bulk Post - Summary Before Journal Creation', [
                'shortages_count' => count($shortages),
                'surpluses_count' => count($surpluses),
                'total_shortage_value' => $totalShortageValue,
                'total_surplus_value' => $totalSurplusValue,
                'total_adjustments' => $adjustments->count(),
                'items_with_both_types' => count($itemsWithBothTypes),
                'items_with_both_types_details' => !empty($itemsWithBothTypes) ? array_values($itemsWithBothTypes) : []
            ]);
            
            if (count($shortages) > 0 || count($surpluses) > 0) {
                $nextId = Journal::max('id') + 1;
                $reference = 'BULK-ADJ-' . str_pad($nextId, 6, '0', STR_PAD_LEFT);

                $journal = Journal::create([
                    'date' => now()->toDateString(),
                    'description' => 'Bulk Inventory Count Adjustments - ' . count($adjustments) . ' item(s)',
                    'branch_id' => $branchId,
                    'user_id' => $user->id,
                    'reference_type' => 'Inventory Count Adjustment (Bulk)',
                    'reference' => $reference,
                ]);
                
                Log::info('Bulk Post - Journal Created', [
                    'journal_id' => $journal->id,
                    'reference' => $reference
                ]);

                // Post shortages
                if ($totalShortageValue > 0) {
                    Log::info('Bulk Post - Creating Shortage Journal Items', [
                        'journal_id' => $journal->id,
                        'total_shortage_value' => $totalShortageValue,
                        'shortages_count' => count($shortages),
                        'loss_account_id' => $lossAccount->id,
                        'inventory_account_id' => $inventoryAccount->id
                    ]);
                    
                    JournalItem::create([
                        'journal_id' => $journal->id,
                        'chart_account_id' => $lossAccount->id,
                        'amount' => $totalShortageValue,
                        'nature' => 'debit',
                        'description' => 'Inventory Shortages - ' . count($shortages) . ' item(s)',
                    ]);

                    JournalItem::create([
                        'journal_id' => $journal->id,
                        'chart_account_id' => $inventoryAccount->id,
                        'amount' => $totalShortageValue,
                        'nature' => 'credit',
                        'description' => 'Inventory Shortages - ' . count($shortages) . ' item(s)',
                    ]);
                } else {
                    Log::warning('Bulk Post - No Shortage Value', [
                        'total_shortage_value' => $totalShortageValue,
                        'shortages_count' => count($shortages),
                        'adjustments_count' => $adjustments->count()
                    ]);
                }

                // Post surpluses
                if ($totalSurplusValue > 0) {
                    JournalItem::create([
                        'journal_id' => $journal->id,
                        'chart_account_id' => $inventoryAccount->id,
                        'amount' => $totalSurplusValue,
                        'nature' => 'debit',
                        'description' => 'Inventory Surpluses - ' . count($surpluses) . ' item(s)',
                    ]);

                    JournalItem::create([
                        'journal_id' => $journal->id,
                        'chart_account_id' => $gainAccount->id,
                        'amount' => $totalSurplusValue,
                        'nature' => 'credit',
                        'description' => 'Inventory Surpluses - ' . count($surpluses) . ' item(s)',
                    ]);
                }

                // Update all adjustments with journal reference
                foreach ($adjustments as $adjustment) {
                    $adjustment->status = 'posted';
                    $adjustment->posted_by = $user->id;
                    $adjustment->posted_at = now();
                    $adjustment->journal_id = $journal->id;
                    $adjustment->save();
                    $postedCount++;
                }

                // Reload journal with items before creating GL transactions
                $journal->load('items');
                
                // Initialize journal approval workflow
                $journal->initializeApprovalWorkflow();

                // Create GL transactions from journal items
                $journal->createGlTransactions();
            }

            DB::commit();

            $message = "Successfully posted {$postedCount} adjustment(s) to GL.";
            if (!empty($errors)) {
                $message .= " Errors: " . implode('; ', $errors);
            }

            return redirect()->route('inventory.counts.sessions.show', $session->encoded_id)
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to post adjustments: ' . $e->getMessage());
        }
    }

    /**
     * Show adjustments for a count session
     */
    public function showAdjustments($encodedId)
    {
        $sessionId = Hashids::decode($encodedId)[0] ?? null;
        if (!$sessionId) {
            abort(404);
        }

        $session = CountSession::with(['period', 'location', 'approval.approver'])
            ->findOrFail($sessionId);

        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        $stats = CountAdjustment::where('count_session_id', $sessionId)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'pending_approval' THEN 1 ELSE 0 END) as pending")
            ->selectRaw("SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved")
            ->selectRaw("SUM(CASE WHEN status = 'posted' THEN 1 ELSE 0 END) as posted")
            ->selectRaw("SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected")
            ->selectRaw('COALESCE(SUM(adjustment_value), 0) as total_value')
            ->selectRaw("COALESCE(SUM(CASE WHEN adjustment_type = 'shortage' THEN adjustment_value ELSE 0 END), 0) as shortage_value")
            ->selectRaw("COALESCE(SUM(CASE WHEN adjustment_type = 'surplus' THEN adjustment_value ELSE 0 END), 0) as surplus_value")
            ->selectRaw("SUM(CASE WHEN status = 'approved' AND journal_id IS NULL THEN 1 ELSE 0 END) as approved_unposted")
            ->first();

        $totalAdjustments = (int) ($stats->total ?? 0);
        $pendingApproval = (int) ($stats->pending ?? 0);
        $approved = (int) ($stats->approved ?? 0);
        $posted = (int) ($stats->posted ?? 0);
        $rejected = (int) ($stats->rejected ?? 0);
        $totalValue = (float) ($stats->total_value ?? 0);
        $totalShortageValue = (float) ($stats->shortage_value ?? 0);
        $totalSurplusValue = (float) ($stats->surplus_value ?? 0);
        $canBulkPost = ((int) ($stats->approved_unposted ?? 0)) > 0;
        $canBulkApprove = $pendingApproval > 0;

        return view('inventory.counts.sessions.adjustments', compact(
            'session',
            'totalAdjustments',
            'pendingApproval',
            'approved',
            'posted',
            'rejected',
            'totalValue',
            'totalShortageValue',
            'totalSurplusValue',
            'canBulkApprove',
            'canBulkPost'
        ));
    }

    /**
     * AJAX DataTable of count adjustments for a session.
     */
    public function sessionAdjustments(Request $request, $encodedId)
    {
        $sessionId = Hashids::decode($encodedId)[0] ?? null;
        if (!$sessionId) {
            abort(404);
        }

        $session = CountSession::findOrFail($sessionId);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        $query = CountAdjustment::with(['item', 'createdBy'])
            ->where('count_session_id', $session->id);

        return DataTables::of($query)
            ->addColumn('checkbox', function ($adjustment) {
                $selectable = $adjustment->status === 'pending_approval'
                    || ($adjustment->status === 'approved' && !$adjustment->journal_id);
                if (!$selectable) {
                    return '';
                }
                return '<input type="checkbox" class="adjustment-checkbox" name="adjustment_ids[]" value="' . e($adjustment->id) . '" data-adjustment-id="' . e($adjustment->id) . '" data-adjustment-status="' . e($adjustment->status) . '">';
            })
            ->addColumn('adjustment_number_link', function ($adjustment) {
                $url = route('inventory.counts.adjustments.show', $adjustment->encoded_id);
                return '<a href="' . $url . '" class="text-primary fw-bold">' . e($adjustment->adjustment_number) . '</a>';
            })
            ->addColumn('item_details', function ($adjustment) {
                $name = e($adjustment->item->name ?? 'N/A');
                $code = e($adjustment->item->code ?? '');
                return $name . ($code !== '' ? '<br><small class="text-muted">' . $code . '</small>' : '');
            })
            ->addColumn('type_badge', function ($adjustment) {
                $color = $adjustment->adjustment_type === 'surplus' ? 'success' : 'danger';
                return '<span class="badge bg-' . $color . '">' . e(ucfirst($adjustment->adjustment_type)) . '</span>';
            })
            ->addColumn('quantity_formatted', function ($adjustment) {
                return number_format((float) $adjustment->adjustment_quantity, 2);
            })
            ->addColumn('value_formatted', function ($adjustment) {
                return '<strong>TZS ' . number_format((float) $adjustment->adjustment_value, 2) . '</strong>';
            })
            ->addColumn('status_badge', function ($adjustment) {
                $colors = [
                    'posted' => 'success',
                    'approved' => 'info',
                    'pending_approval' => 'warning',
                    'rejected' => 'danger',
                ];
                $color = $colors[$adjustment->status] ?? 'secondary';
                return '<span class="badge bg-' . $color . '">' . e(ucfirst(str_replace('_', ' ', $adjustment->status))) . '</span>';
            })
            ->addColumn('created_by_name', function ($adjustment) {
                return e($adjustment->createdBy->name ?? 'N/A');
            })
            ->addColumn('created_at_formatted', function ($adjustment) {
                return $adjustment->created_at ? $adjustment->created_at->format('M d, Y H:i') : '';
            })
            ->addColumn('actions', function ($adjustment) {
                $showUrl = route('inventory.counts.adjustments.show', $adjustment->encoded_id);
                $html = '<div class="d-flex gap-1"><a href="' . $showUrl . '" class="btn btn-sm btn-info" title="View Details"><i class="bx bx-show"></i></a>';
                if ($adjustment->status === 'approved' && !$adjustment->journal_id) {
                    $postUrl = route('inventory.counts.adjustments.post-to-gl', $adjustment->encoded_id);
                    $html .= '<form action="' . $postUrl . '" method="POST" class="d-inline" onsubmit="return confirm(\'Are you sure you want to post this adjustment to GL?\');">';
                    $html .= csrf_field();
                    $html .= '<button type="submit" class="btn btn-sm btn-success" title="Post to GL"><i class="bx bx-upload"></i></button></form>';
                }
                $html .= '</div>';
                return $html;
            })
            ->filterColumn('item_details', function ($query, $keyword) {
                $query->whereHas('item', function ($q) use ($keyword) {
                    $q->where('name', 'like', "%{$keyword}%")
                        ->orWhere('code', 'like', "%{$keyword}%");
                });
            })
            ->filterColumn('created_by_name', function ($query, $keyword) {
                $query->whereHas('createdBy', function ($q) use ($keyword) {
                    $q->where('name', 'like', "%{$keyword}%");
                });
            })
            ->orderColumn('item_details', function ($query, $order) {
                $query->orderBy(
                    Item::select('name')->whereColumn('inventory_items.id', 'inventory_count_adjustments.item_id'),
                    $order
                );
            })
            ->orderColumn('created_by_name', function ($query, $order) {
                $query->orderBy(
                    \App\Models\User::select('name')->whereColumn('users.id', 'inventory_count_adjustments.created_by'),
                    $order
                );
            })
            ->rawColumns(['checkbox', 'adjustment_number_link', 'item_details', 'type_badge', 'value_formatted', 'status_badge', 'actions'])
            ->make(true);
    }

    /**
     * Show adjustment details
     */
    public function showAdjustment($encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $adjustment = CountAdjustment::with(['session', 'variance', 'item', 'location', 'createdBy', 'approvedBy', 'postedBy', 'approvals.approver'])
            ->findOrFail($id);

        if ($adjustment->session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        // Get current approval level
        $currentApprovalLevel = $adjustment->getCurrentApprovalLevel();
        $currentApproval = $currentApprovalLevel 
            ? $adjustment->approvals()->where('approval_level', $currentApprovalLevel)->first()
            : null;

        return view('inventory.counts.adjustments.show', compact('adjustment', 'currentApprovalLevel', 'currentApproval'));
    }

    /**
     * Approve adjustment (multi-level)
     */
    public function approveAdjustment(Request $request, $encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $adjustment = CountAdjustment::with(['session', 'approvals'])->findOrFail($id);
        if ($adjustment->session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        if ($adjustment->status !== 'pending_approval') {
            return back()->with('error', 'Adjustment is not pending approval.');
        }

        $validated = $request->validate([
            'comments' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            // Ensure session and approvals are loaded
            if (!$adjustment->relationLoaded('session')) {
                $adjustment->load('session');
            }
            if (!$adjustment->relationLoaded('approvals')) {
                $adjustment->load('approvals');
            }

            // Get approval settings
            $approvalSettings = \App\Models\Inventory\CountSessionApprovalSetting::getForCompany($adjustment->session->company_id);
            $configuredLevels = (int) ($approvalSettings->approval_levels ?? 1);
            $user = Auth::user();

            // Debug logging
            \Log::info('Approval Attempt', [
                'adjustment_id' => $adjustment->id,
                'adjustment_number' => $adjustment->adjustment_number,
                'status' => $adjustment->status,
                'user_id' => $user->id,
                'user_name' => $user->name,
                'configured_levels' => $configuredLevels,
                'all_approvals' => $adjustment->approvals->map(function($a) {
                    return [
                        'level' => $a->approval_level,
                        'status' => $a->status,
                        'level_name' => $a->level_name
                    ];
                })->toArray()
            ]);

            // Get current approval level (only within configured levels)
            $currentLevel = $adjustment->getCurrentApprovalLevel();
            
            \Log::info('Current Approval Level', [
                'current_level' => $currentLevel,
                'pending_approvals_count' => $adjustment->approvals()->where('status', 'pending')->count(),
                'pending_within_configured' => $adjustment->approvals()->where('status', 'pending')->where('approval_level', '<=', $configuredLevels)->count()
            ]);

            if (!$currentLevel) {
                // Check if there are any pending approvals at all
                $allPending = $adjustment->approvals()->where('status', 'pending')->count();
                $pendingWithinConfigured = $adjustment->approvals()->where('status', 'pending')->where('approval_level', '<=', $configuredLevels)->count();
                
                \Log::warning('No Current Approval Level Found', [
                    'all_pending' => $allPending,
                    'pending_within_configured' => $pendingWithinConfigured,
                    'configured_levels' => $configuredLevels
                ]);
                
                if ($allPending > 0 && $pendingWithinConfigured == 0) {
                    return back()->with('error', "Found {$allPending} pending approval(s) but none within configured {$configuredLevels} level(s). Please check your approval settings.");
                }
                return back()->with('error', 'No pending approval level found.');
            }

            // Check if user can approve at this level based on settings
            $canApprove = $approvalSettings->canUserApproveAtLevel($user, $currentLevel);
            
            \Log::info('Permission Check', [
                'current_level' => $currentLevel,
                'can_approve' => $canApprove,
                'approval_type' => $approvalSettings->getApprovalTypeForLevel($currentLevel),
                'approvers' => $approvalSettings->getApproversForLevel($currentLevel)
            ]);
            
            if (!$canApprove) {
                return back()->with('error', 'You do not have permission to approve at level ' . $currentLevel . '. Please check your approval settings.');
            }

            // Approve current level - ensure we're getting the right one within configured levels
            $approval = $adjustment->approvals()
                ->where('approval_level', $currentLevel)
                ->where('status', 'pending')
                ->first();

            if (!$approval) {
                \Log::warning('Approval Record Not Found', [
                    'current_level' => $currentLevel,
                    'all_approvals_at_level' => $adjustment->approvals()->where('approval_level', $currentLevel)->get()->map(function($a) {
                        return ['id' => $a->id, 'status' => $a->status];
                    })->toArray()
                ]);
                return back()->with('error', 'Approval level ' . $currentLevel . ' not found or already processed.');
            }

            $approval->approve($validated['comments'] ?? null);
            $approval->approver_id = Auth::id();
            $approval->save();

            \Log::info('Approval Record Updated', [
                'approval_id' => $approval->id,
                'approval_level' => $approval->approval_level,
                'new_status' => $approval->status
            ]);

            // Reload approvals to get fresh data
            $adjustment->load('approvals');
            
            // Check if all approvals are complete
            $isFullyApproved = $adjustment->isFullyApproved();
            
            \Log::info('Fully Approved Check', [
                'is_fully_approved' => $isFullyApproved,
                'configured_levels' => $configuredLevels,
                'approved_count' => $adjustment->approvals()->where('approval_level', '<=', $configuredLevels)->where('status', 'approved')->count(),
                'total_relevant' => $adjustment->approvals()->where('approval_level', '<=', $configuredLevels)->count()
            ]);
            
            if ($isFullyApproved) {
            $adjustment->status = 'approved';
            $adjustment->approved_by = Auth::id();
            $adjustment->approved_at = now();
            $adjustment->save();
                
                \Log::info('Adjustment Fully Approved', [
                    'adjustment_id' => $adjustment->id,
                    'adjustment_number' => $adjustment->adjustment_number
                ]);
            }

            DB::commit();

            $message = $isFullyApproved 
                ? 'All approvals complete. Adjustment is fully approved and ready for GL posting.'
                : 'Approval level ' . $currentLevel . ' approved. Awaiting next level approval.';

            \Log::info('Approval Success', ['message' => $message]);
            
            return back()->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Approval Failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'adjustment_id' => $adjustment->id ?? null
            ]);
            return back()->with('error', 'Failed to approve: ' . $e->getMessage());
        }
    }

    /**
     * Bulk approve adjustments
     */
    public function bulkApproveAdjustments(Request $request, $encodedId)
    {
        // Custom log file for debugging
        $logFile = storage_path('logs/bulk_approve_debug.log');
        $logMessage = function($msg) use ($logFile) {
            $timestamp = date('Y-m-d H:i:s');
            file_put_contents($logFile, "[{$timestamp}] {$msg}\n", FILE_APPEND);
        };
        
        // Log immediately at the start - use both Log and error_log
        $logMessage("=== BULK APPROVE START ===");
        $logMessage("Encoded ID: " . $encodedId);
        $logMessage("Request data: " . json_encode($request->all()));
        error_log("=== BULK APPROVE START ===");
        error_log("Encoded ID: " . $encodedId);
        error_log("Request data: " . json_encode($request->all()));
        
        Log::info('=== BULK APPROVE START ===', [
            'encoded_id' => $encodedId,
            'request_all' => $request->all(),
            'user_id' => Auth::id(),
            'user_name' => Auth::user()->name ?? 'Unknown'
        ]);

        $sessionId = Hashids::decode($encodedId)[0] ?? null;
        $logMessage("Decoded Session ID: " . ($sessionId ?? 'NULL'));
        error_log("Decoded Session ID: " . ($sessionId ?? 'NULL'));
        
        if (!$sessionId) {
            $logMessage("ERROR: Session ID is null after decoding");
            error_log("ERROR: Session ID is null after decoding");
            Log::error('Bulk Approve - Invalid encoded ID', ['encoded_id' => $encodedId]);
            abort(404);
        }

        $session = CountSession::findOrFail($sessionId);
        $logMessage("Session found: " . $session->id);
        error_log("Session found: " . $session->id);
        
        if ($session->company_id != Auth::user()->company_id) {
            $logMessage("ERROR: Company ID mismatch");
            error_log("ERROR: Company ID mismatch");
            abort(403);
        }

        try {
            // Handle adjustment_ids - it might come as JSON string or array
            $adjustmentIds = $request->input('adjustment_ids');
            if (is_string($adjustmentIds)) {
                // Try to decode JSON string
                $decoded = json_decode($adjustmentIds, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $request->merge(['adjustment_ids' => $decoded]);
                    $logMessage("Decoded JSON string to array: " . json_encode($decoded));
                } else {
                    // If not JSON, try to split by comma or use as single value
                    $logMessage("Failed to decode JSON, trying alternative parsing");
                    $request->merge(['adjustment_ids' => [$adjustmentIds]]);
                }
            }
            
            $validated = $request->validate([
                'adjustment_ids' => 'required|array|min:1',
                'adjustment_ids.*' => 'required|exists:inventory_count_adjustments,id',
                'comments' => 'nullable|string',
            ]);
            
            $logMessage("Validation passed. Adjustment IDs: " . json_encode($validated['adjustment_ids']));
            error_log("Validation passed. Adjustment IDs: " . json_encode($validated['adjustment_ids']));
        } catch (\Illuminate\Validation\ValidationException $e) {
            $logMessage("VALIDATION ERROR: " . json_encode($e->errors()));
            error_log("VALIDATION ERROR: " . json_encode($e->errors()));
            Log::error('Bulk Approve - Validation failed', ['errors' => $e->errors()]);
            throw $e;
        }

        Log::info('Bulk Approval Attempt', [
            'session_id' => $sessionId,
            'adjustment_ids' => $validated['adjustment_ids'],
            'user_id' => Auth::id(),
            'user_name' => Auth::user()->name
        ]);
        
        error_log("Starting bulk approval for " . count($validated['adjustment_ids']) . " adjustments");

        try {
            $this->extendCountRequestLimits();
            DB::beginTransaction();

            $adjustments = CountAdjustment::whereIn('id', $validated['adjustment_ids'])
                ->with(['session', 'approvals'])
                ->get();

            Log::info('Bulk Approval - Loaded Adjustments', [
                'count' => $adjustments->count(),
                'adjustment_numbers' => $adjustments->pluck('adjustment_number')->toArray()
            ]);

            // Verify all adjustments belong to the same session and are pending approval
            foreach ($adjustments as $adjustment) {
                if ($adjustment->count_session_id != $sessionId) {
                    throw new \Exception('All adjustments must belong to the same count session.');
                }
                if ($adjustment->status !== 'pending_approval') {
                    Log::warning('Bulk Approval - Adjustment not pending', [
                        'adjustment_id' => $adjustment->id,
                        'adjustment_number' => $adjustment->adjustment_number,
                        'status' => $adjustment->status
                    ]);
                    throw new \Exception('All adjustments must be pending approval.');
                }
            }

            // Get approval settings once for all adjustments
            $approvalSettings = \App\Models\Inventory\CountSessionApprovalSetting::getForCompany($session->company_id);
            $configuredLevels = (int) ($approvalSettings->approval_levels ?? 1);
            $user = Auth::user();

            Log::info('Bulk Approval - Settings', [
                'configured_levels' => $configuredLevels,
                'user_id' => $user->id
            ]);

            $approvedCount = 0;
            $fullyApprovedCount = 0;
            $errors = [];

            foreach ($adjustments as $adjustment) {
                try {
                    // Ensure session and approvals are loaded
                    if (!$adjustment->relationLoaded('session')) {
                        $adjustment->load('session');
                    }
                    if (!$adjustment->relationLoaded('approvals')) {
                        $adjustment->load('approvals');
                    }

                    Log::info('Bulk Approval - Processing Adjustment', [
                        'adjustment_id' => $adjustment->id,
                        'adjustment_number' => $adjustment->adjustment_number,
                        'status' => $adjustment->status,
                        'approvals_count' => $adjustment->approvals->count(),
                        'all_approvals' => $adjustment->approvals->map(function($a) {
                            return [
                                'level' => $a->approval_level,
                                'status' => $a->status,
                                'level_name' => $a->level_name
                            ];
                        })->toArray()
                    ]);

                    // Get current approval level (only within configured levels)
                    $currentLevel = $adjustment->getCurrentApprovalLevel();
                    
                    Log::info('Bulk Approval - Current Level', [
                        'adjustment_id' => $adjustment->id,
                        'current_level' => $currentLevel,
                        'pending_approvals_count' => $adjustment->approvals()->where('status', 'pending')->count(),
                        'pending_within_configured' => $adjustment->approvals()->where('status', 'pending')->where('approval_level', '<=', $configuredLevels)->count()
                    ]);

                    if (!$currentLevel) {
                        $allPending = $adjustment->approvals()->where('status', 'pending')->count();
                        $pendingWithinConfigured = $adjustment->approvals()->where('status', 'pending')->where('approval_level', '<=', $configuredLevels)->count();
                        
                        Log::warning('Bulk Approval - No Current Level Found', [
                            'adjustment_id' => $adjustment->id,
                            'adjustment_number' => $adjustment->adjustment_number,
                            'all_pending' => $allPending,
                            'pending_within_configured' => $pendingWithinConfigured,
                            'configured_levels' => $configuredLevels
                        ]);
                        
                        $errors[] = "Adjustment {$adjustment->adjustment_number}: No pending approval level found.";
                        continue;
                    }

                    // Check if user can approve at this level based on settings
                    $canApprove = $approvalSettings->canUserApproveAtLevel($user, $currentLevel);
                    
                    Log::info('Bulk Approval - Permission Check', [
                        'adjustment_id' => $adjustment->id,
                        'current_level' => $currentLevel,
                        'can_approve' => $canApprove,
                        'approval_type' => $approvalSettings->getApprovalTypeForLevel($currentLevel),
                        'approvers' => $approvalSettings->getApproversForLevel($currentLevel)
                    ]);
                    
                    if (!$canApprove) {
                        $errors[] = "Adjustment {$adjustment->adjustment_number}: You do not have permission to approve at level {$currentLevel}.";
                        continue;
                    }

                    // Approve current level - ensure we're getting the right one within configured levels
                    $approval = $adjustment->approvals()
                        ->where('approval_level', $currentLevel)
                        ->where('status', 'pending')
                        ->first();

                    if (!$approval) {
                        Log::warning('Bulk Approval - Approval Record Not Found', [
                            'adjustment_id' => $adjustment->id,
                            'current_level' => $currentLevel,
                            'all_approvals_at_level' => $adjustment->approvals()->where('approval_level', $currentLevel)->get()->map(function($a) {
                                return ['id' => $a->id, 'status' => $a->status];
                            })->toArray()
                        ]);
                        $errors[] = "Adjustment {$adjustment->adjustment_number}: Approval level {$currentLevel} not found or already processed.";
                        continue;
                    }

                    $logMessage("Before approve() call - Approval ID: {$approval->id}, Status: {$approval->status}");
                    error_log("Before approve() call - Approval ID: {$approval->id}, Status: {$approval->status}");
                    
                    $approval->approve($validated['comments'] ?? null);
                    $approval->approver_id = Auth::id();
                    
                    $logMessage("After approve() call - Status: {$approval->status}, Approver ID: {$approval->approver_id}");
                    error_log("After approve() call - Status: {$approval->status}, Approver ID: {$approval->approver_id}");
                    
                    $saved = $approval->save();
                    $logMessage("Approval save result: " . ($saved ? 'TRUE' : 'FALSE'));
                    $logMessage("Approval after save - ID: {$approval->id}, Status: {$approval->status}, Approver: {$approval->approver_id}");
                    error_log("Approval save result: " . ($saved ? 'TRUE' : 'FALSE'));
                    error_log("Approval after save - ID: {$approval->id}, Status: {$approval->status}, Approver: {$approval->approver_id}");
                    
                    // Verify the save by reloading from database
                    $reloadedApproval = \App\Models\Inventory\CountAdjustmentApproval::find($approval->id);
                    $logMessage("Reloaded approval from DB - Status: " . ($reloadedApproval->status ?? 'NULL') . ", Approver: " . ($reloadedApproval->approver_id ?? 'NULL'));
                    error_log("Reloaded approval from DB - Status: " . ($reloadedApproval->status ?? 'NULL') . ", Approver: " . ($reloadedApproval->approver_id ?? 'NULL'));

                    Log::info('Bulk Approval - Approval Record Updated', [
                        'adjustment_id' => $adjustment->id,
                        'approval_id' => $approval->id,
                        'approval_level' => $approval->approval_level,
                        'new_status' => $approval->status
                    ]);

                    $approvedCount++;

                    // Reload approvals to get fresh data
                    $adjustment->load('approvals');
                    
                    // Check if all approvals are complete
                    $isFullyApproved = $adjustment->isFullyApproved();
                    
                    Log::info('Bulk Approval - Fully Approved Check', [
                        'adjustment_id' => $adjustment->id,
                        'is_fully_approved' => $isFullyApproved,
                        'configured_levels' => $configuredLevels,
                        'approved_count' => $adjustment->approvals()->where('approval_level', '<=', $configuredLevels)->where('status', 'approved')->count(),
                        'total_relevant' => $adjustment->approvals()->where('approval_level', '<=', $configuredLevels)->count()
                    ]);
                    
                    if ($isFullyApproved) {
                        $logMessage("Adjustment {$adjustment->id} is fully approved. Updating status...");
                        error_log("Adjustment {$adjustment->id} is fully approved. Updating status...");
                        $adjustment->status = 'approved';
                        $adjustment->approved_by = Auth::id();
                        $adjustment->approved_at = now();
                        $saved = $adjustment->save();
                        $logMessage("Adjustment save result: " . ($saved ? 'TRUE' : 'FALSE'));
                        error_log("Adjustment save result: " . ($saved ? 'TRUE' : 'FALSE'));
                        
                        // Verify the save
                        $reloadedAdjustment = \App\Models\Inventory\CountAdjustment::find($adjustment->id);
                        $logMessage("Reloaded adjustment from DB - Status: " . ($reloadedAdjustment->status ?? 'NULL'));
                        error_log("Reloaded adjustment from DB - Status: " . ($reloadedAdjustment->status ?? 'NULL'));
                        
                        $fullyApprovedCount++;
                        $logMessage("Fully approved count incremented to: {$fullyApprovedCount}");
                        error_log("Fully approved count incremented to: {$fullyApprovedCount}");
                        
                        Log::info('Bulk Approval - Adjustment Fully Approved', [
                            'adjustment_id' => $adjustment->id,
                            'adjustment_number' => $adjustment->adjustment_number,
                            'saved' => $saved,
                            'reloaded_status' => $reloadedAdjustment->status ?? null
                        ]);
                    }
                } catch (\Exception $e) {
                    Log::error('Bulk Approval - Adjustment Error', [
                        'adjustment_id' => $adjustment->id ?? null,
                        'adjustment_number' => $adjustment->adjustment_number ?? 'unknown',
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString()
                    ]);
                    $errors[] = "Adjustment {$adjustment->adjustment_number}: " . $e->getMessage();
                }
            }

            $logMessage("=== BEFORE DB COMMIT ===");
            $logMessage("Approved count: {$approvedCount}");
            $logMessage("Fully approved count: {$fullyApprovedCount}");
            $logMessage("Errors count: " . count($errors));
            error_log("=== BEFORE DB COMMIT ===");
            error_log("Approved count: {$approvedCount}");
            error_log("Fully approved count: {$fullyApprovedCount}");
            error_log("Errors count: " . count($errors));
            
            DB::commit();
            $logMessage("=== AFTER DB COMMIT ===");
            error_log("=== AFTER DB COMMIT ===");

            Log::info('Bulk Approval - Success', [
                'approved_count' => $approvedCount,
                'fully_approved_count' => $fullyApprovedCount,
                'errors_count' => count($errors)
            ]);
            
            error_log("=== BULK APPROVE SUCCESS ===");

            $message = "Successfully approved {$approvedCount} adjustment(s).";
            if ($fullyApprovedCount > 0) {
                $message .= " {$fullyApprovedCount} adjustment(s) are now fully approved and ready for GL posting.";
            }
            if (!empty($errors)) {
                $message .= " Errors: " . implode('; ', array_slice($errors, 0, 5));
                if (count($errors) > 5) {
                    $message .= " and " . (count($errors) - 5) . " more errors.";
                }
            }

            return redirect()->route('inventory.counts.sessions.adjustments', $session->encoded_id)
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            $logMessage("=== BULK APPROVE EXCEPTION ===");
            $logMessage("Error: " . $e->getMessage());
            $logMessage("File: " . $e->getFile() . ":" . $e->getLine());
            $logMessage("Trace: " . $e->getTraceAsString());
            error_log("=== BULK APPROVE EXCEPTION ===");
            error_log("Error: " . $e->getMessage());
            error_log("File: " . $e->getFile() . ":" . $e->getLine());
            error_log("Trace: " . $e->getTraceAsString());
            
            Log::error('Bulk Approval - Failed', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
                'session_id' => $sessionId ?? null
            ]);
            
            error_log("=== END EXCEPTION ===");
            return back()->with('error', 'Failed to approve adjustments: ' . $e->getMessage());
        }
    }

    /**
     * Reject adjustment
     */
    public function rejectAdjustment(Request $request, $encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $adjustment = CountAdjustment::with(['session', 'approvals'])->findOrFail($id);
        if ($adjustment->session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        $validated = $request->validate([
            'rejection_reason' => 'required|string',
        ]);

        try {
            DB::beginTransaction();

            $currentLevel = $adjustment->getCurrentApprovalLevel();
            if (!$currentLevel) {
                return back()->with('error', 'No pending approval level found.');
            }

            $approval = $adjustment->approvals()
                ->where('approval_level', $currentLevel)
                ->where('status', 'pending')
                ->first();

            if (!$approval) {
                return back()->with('error', 'Approval level not found or already processed.');
            }

            $approval->reject($validated['rejection_reason']);
            $approval->approver_id = Auth::id();
            $approval->save();

            $adjustment->status = 'rejected';
            $adjustment->save();

            DB::commit();

            return back()->with('success', 'Adjustment rejected.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to reject: ' . $e->getMessage());
        }
    }

    /**
     * Post adjustment to GL
     */
    public function postAdjustmentToGL($encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $adjustment = CountAdjustment::with(['session', 'item', 'location'])->findOrFail($id);
        if ($adjustment->session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        if ($adjustment->status !== 'approved') {
            return back()->with('error', 'Adjustment must be fully approved before posting to GL.');
        }

        if (!$adjustment->isFullyApproved()) {
            return back()->with('error', 'All approval levels must be completed before posting to GL.');
        }

        try {
            DB::beginTransaction();

            $this->postCountAdjustmentToGl($adjustment);

            DB::commit();

            return back()->with('success', 'Adjustment posted to GL successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to post to GL: ' . $e->getMessage());
        }
    }

    /**
     * Assign team members to count session
     */
    public function assignTeam(Request $request, $encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $session = CountSession::findOrFail($id);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        $validated = $request->validate([
            'teams' => 'required|array',
            'teams.*.user_id' => 'required|exists:users,id',
            'teams.*.role' => 'required|in:counter,supervisor,verifier',
            'teams.*.assigned_area' => 'nullable|string|max:255',
        ]);

        try {
            DB::beginTransaction();

            // Delete existing team assignments
            CountTeam::where('count_session_id', $session->id)->delete();

            // Create new team assignments
            $primarySupervisor = null;
            foreach ($validated['teams'] as $teamData) {
                CountTeam::create([
                    'count_session_id' => $session->id,
                    'user_id' => $teamData['user_id'],
                    'role' => $teamData['role'],
                    'assigned_area' => $teamData['assigned_area'] ?? null,
                    'assigned_at' => now(),
                    'assigned_by' => Auth::id(),
                ]);

                // Auto-assign first supervisor as session supervisor
                if ($teamData['role'] === 'supervisor' && !$primarySupervisor) {
                    $primarySupervisor = $teamData['user_id'];
                }
            }

            // Update session supervisor if a supervisor was assigned in team
            if ($primarySupervisor) {
                $session->supervisor_id = $primarySupervisor;
                $session->save();
            }

            DB::commit();

            return redirect()->route('inventory.counts.sessions.show', $session->encoded_id)
                ->with('success', 'Team members assigned successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withInput()->with('error', 'Failed to assign team: ' . $e->getMessage());
        }
    }

    /**
     * Show team assignment form
     */
    public function showTeamAssignment($encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $session = CountSession::with(['teams.user', 'location'])->findOrFail($id);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        // Get all users in the company
        $users = \App\Models\User::where('company_id', $session->company_id)
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        return view('inventory.counts.sessions.assign-team', compact('session', 'users'));
    }

    /**
     * Upload Excel for offline counting
     */
    public function uploadCountingExcel(Request $request, $encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            return response()->json(['success' => false, 'message' => 'Invalid session ID'], 404);
        }

        $session = CountSession::with('entries.item')->findOrFail($id);
        if ($session->company_id != Auth::user()->company_id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        if (!in_array($session->status, ['frozen', 'counting'])) {
            return response()->json(['success' => false, 'message' => 'Session must be frozen or in counting status'], 400);
        }

        $validated = $request->validate([
            'excel_file' => 'required|file|mimes:xlsx,xls|max:10240',
        ]);

        try {
            $this->extendCountRequestLimits();
            DB::beginTransaction();

            $file = $request->file('excel_file');
            $data = Excel::toArray([], $file)[0];

            if (empty($data)) {
                throw new \Exception('The Excel file is empty.');
            }

            $columns = $this->resolveCountingExcelColumns($data[0] ?? []);
            $entriesByCode = $session->entries
                ->filter(fn ($entry) => $entry->item && $entry->item->is_active && $entry->item->code)
                ->keyBy(fn ($entry) => strtoupper(trim($entry->item->code)));

            $imported = 0;
            $errors = [];

            for ($i = 1; $i < count($data); $i++) {
                $row = $data[$i];
                $itemCode = trim((string) ($row[$columns['item_code']] ?? ''));
                if ($itemCode === '') {
                    continue;
                }

                $physicalQtyRaw = $row[$columns['physical_quantity']] ?? null;
                if ($physicalQtyRaw === null || $physicalQtyRaw === '' || (is_string($physicalQtyRaw) && trim($physicalQtyRaw) === '')) {
                    continue;
                }
                if (!is_numeric($physicalQtyRaw)) {
                    $errors[] = "Row " . ($i + 1) . ": Physical quantity for '{$itemCode}' is not a number";
                    continue;
                }

                $entry = $entriesByCode->get(strtoupper($itemCode));
                if (!$entry) {
                    $errors[] = "Row " . ($i + 1) . ": Item code '{$itemCode}' not found in session";
                    continue;
                }

                $entry->physical_quantity = $physicalQtyRaw;
                $entry->counted_by = Auth::id();
                $entry->counted_at = now();
                $entry->status = 'counted';
                $entry->save();

                $imported++;
            }

            if ($imported > 0 && $session->status !== 'counting') {
                $session->status = 'counting';
                $session->save();
            }

            DB::commit();

            $message = $imported > 0
                ? "Imported {$imported} physical quantity(ies) onto the count sheet. Review, then Save as Draft or Complete."
                : 'No physical quantities were imported. Fill the Physical Quantity column and try again.';
            if (!empty($errors)) {
                $message .= " Errors: " . implode('; ', array_slice($errors, 0, 10));
                if (count($errors) > 10) {
                    $message .= " and " . (count($errors) - 10) . " more errors.";
                }
            }

            return response()->json([
                'success' => $imported > 0,
                'message' => $message,
                'imported' => $imported,
                'errors' => $errors,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Failed to import: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Map counting Excel headers to column indexes.
     * Template: Item Code, Item Name, System Quantity, Physical Quantity
     */
    private function resolveCountingExcelColumns(array $headerRow): array
    {
        $normalized = [];
        foreach ($headerRow as $index => $heading) {
            $key = strtolower(trim((string) $heading));
            $key = preg_replace('/[^a-z0-9]+/', ' ', $key);
            $key = trim($key);
            if ($key !== '') {
                $normalized[$key] = $index;
            }
        }

        $itemCodeIndex = $normalized['item code'] ?? $normalized['code'] ?? 0;
        $hasSystemQty = isset($normalized['system quantity'])
            || isset($normalized['system qty'])
            || isset($normalized['system quantinty']);

        $physicalIndex = $normalized['physical quantity']
            ?? $normalized['physical qty']
            ?? $normalized['physical']
            ?? ($hasSystemQty ? 3 : 2);

        return [
            'item_code' => $itemCodeIndex,
            'physical_quantity' => $physicalIndex,
        ];
    }

    /**
     * Download Excel template for counting
     */
    public function downloadCountingTemplate($encodedId)
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        $session = CountSession::with(['entries.item', 'location'])->findOrFail($id);
        if ($session->company_id != Auth::user()->company_id) {
            abort(403);
        }

        $this->extendCountRequestLimits();

        $data = [];
        $data[] = ['Item Code', 'Item Name', 'System Quantity', 'Physical Quantity'];

        $entries = $session->entries()
            ->with('item')
            ->whereHas('item', function ($query) {
                $query->active();
            })
            ->get()
            ->sortBy(function ($entry) {
                return strtoupper($entry->item->code ?? '');
            });

        foreach ($entries as $entry) {
            $data[] = [
                $entry->item->code ?? '',
                $entry->item->name ?? '',
                $entry->system_quantity !== null ? (float) $entry->system_quantity : 0,
                $entry->physical_quantity !== null ? (float) $entry->physical_quantity : '',
            ];
        }

        return Excel::download(new \App\Exports\CountingTemplateExport($data), 'counting-template-' . $session->session_number . '.xlsx');
    }

    /**
     * Detect batch/lot mismatches
     */
    private function detectBatchLotMismatches(CountSession $session)
    {
        foreach ($session->entries as $entry) {
            if (!$entry->physical_quantity || !$entry->item) {
                continue;
            }
            if (!$entry->lot_number && !$entry->batch_number) {
                continue;
            }

            // Get system lot/batch from latest movement or stock level
            $latestMovement = \App\Models\Inventory\Movement::where('item_id', $entry->item_id)
                ->where('location_id', $entry->inventory_location_id)
                ->where('movement_type', 'in')
                ->orderBy('movement_date', 'desc')
                ->first();

            $systemLot = $latestMovement->lot_number ?? null;
            $systemBatch = $latestMovement->batch_number ?? null;

            $physicalLot = $entry->lot_number;
            $physicalBatch = $entry->batch_number;

            $hasMismatch = false;
            $mismatchDetails = [];

            if ($systemLot && $physicalLot && $systemLot !== $physicalLot) {
                $hasMismatch = true;
                $mismatchDetails[] = "Lot Number: System='{$systemLot}', Physical='{$physicalLot}'";
            }

            if ($systemBatch && $physicalBatch && $systemBatch !== $physicalBatch) {
                $hasMismatch = true;
                $mismatchDetails[] = "Batch Number: System='{$systemBatch}', Physical='{$physicalBatch}'";
            }

            if ($hasMismatch && $entry->variance) {
                $entry->variance->update([
                    'investigation_notes' => ($entry->variance->investigation_notes ? $entry->variance->investigation_notes . "\n" : '') . 
                        "BATCH/LOT MISMATCH DETECTED: " . implode('; ', $mismatchDetails)
                ]);
            }
        }
    }

    private function userCanCreateCountSession(): bool
    {
        $user = Auth::user();

        return $user && ($user->can('create count session') || $user->can('manage inventory counts'));
    }

    private function authorizeCountSessionCreate(): void
    {
        if (!$this->userCanCreateCountSession()) {
            abort(403, 'You do not have permission to create a count session.');
        }
    }

    /**
     * Locations for a branch, used by the count session create form.
     */
    public function getUserAssignedLocations(Request $request)
    {
        $user = Auth::user();
        $branchId = $request->integer('branch_id') ?: (session('branch_id') ?? $user->branch_id);

        if (!$branchId) {
            return response()->json([]);
        }

        $branch = Branch::where('id', $branchId)
            ->where('company_id', $user->company_id)
            ->first();

        if (!$branch) {
            return response()->json([]);
        }

        $locations = InventoryLocation::query()
            ->where('company_id', $user->company_id)
            ->where('branch_id', $branch->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'branch_id'])
            ->map(function (InventoryLocation $location) use ($branch) {
                return [
                    'id' => $location->id,
                    'name' => $location->name,
                    'branch_id' => $location->branch_id,
                    'branch_name' => $branch->name,
                ];
            })
            ->values();

        return response()->json($locations);
    }
}
