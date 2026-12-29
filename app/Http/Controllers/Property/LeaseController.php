<?php

namespace App\Http\Controllers\Property;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Property\Lease;
use App\Models\Hotel\Property;
use App\Models\Hotel\Room;
use App\Models\Property\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Yajra\DataTables\Facades\DataTables;

class LeaseController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('view rooms'); // reuse permission or create a specific one later

        if ($request->ajax()) {
            $leases = Lease::with(['property', 'room', 'tenant.customer'])
                ->where('branch_id', $this->branchId())
                ->select('leases.*');

            return DataTables::of($leases)
                ->addColumn('lease_number', fn($l) => $l->lease_number ?? ('#' . $l->id))
                ->addColumn('rental_unit', function ($l) {
                    if ($l->room) {
                        return ($l->property->name ?? 'Property') . ' - Room ' . ($l->room->room_number ?? 'N/A');
                    }
                    return $l->property->name ?? 'N/A';
                })
                ->addColumn('tenant_name', fn($l) => $l->tenant?->customer?->name ?? $l->tenant?->full_name ?? 'N/A')
                ->addColumn('period', function ($l) {
                    $start = $l->start_date ? $l->start_date->format('M d, Y') : 'N/A';
                    $end = $l->end_date ? $l->end_date->format('M d, Y') : 'N/A';
                    return "$start - $end";
                })
                ->addColumn('monthly_rent_formatted', fn($l) => 'TSh ' . number_format($l->monthly_rent ?? 0, 0))
                ->addColumn('status_badge', function ($l) {
                    $map = [
                        'active' => 'success',
                        'expired' => 'danger',
                        'terminated' => 'secondary',
                        'renewed' => 'info'
                    ];
                    $color = $map[$l->status] ?? 'light';
                    return '<span class="badge bg-' . $color . '">' . ucfirst($l->status ?? 'unknown') . '</span>';
                })
                ->addColumn('payment_status_badge', function ($l) {
                    $map = [
                        'current' => 'success',
                        'due' => 'warning',
                        'overdue' => 'danger',
                    ];
                    $color = $map[$l->payment_status] ?? 'light';
                    return '<span class="badge bg-' . $color . '">' . ucfirst($l->payment_status ?? 'unknown') . '</span>';
                })
                ->addColumn('actions', function ($l) {
                    $actions = '<div class="btn-group" role="group">';
                    $actions .= '<a href="' . route('leases.show', $l->id) . '" class="btn btn-sm btn-outline-primary" title="View"><i class="bx bx-show"></i></a>';
                    $actions .= '<a href="' . route('leases.edit', $l->id) . '" class="btn btn-sm btn-outline-secondary" title="Edit"><i class="bx bx-edit"></i></a>';
                    $actions .= '</div>';
                    return $actions;
                })
                ->rawColumns(['status_badge', 'payment_status_badge', 'actions'])
                ->make(true);
        }

        $branchId = $this->branchId();
        $totalLeases = Lease::where('branch_id', $branchId)->count();
        $activeLeases = Lease::where('branch_id', $branchId)->where('status', 'active')->count();
        $expiredLeases = Lease::where('branch_id', $branchId)->where('status', 'expired')->count();
        $overdueLeases = Lease::where('branch_id', $branchId)->where('payment_status', 'overdue')->count();

        return view('property.leases.index', compact('totalLeases', 'activeLeases', 'expiredLeases', 'overdueLeases'));
    }

    public function create()
    {
        $this->authorize('create room'); // reuse until dedicated permission exists

        $properties = Property::orderBy('name')->get();
        $rooms = Room::orderBy('room_number')->get();
        $customers = Customer::where('company_id', Auth::user()->company_id)
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        return view('property.leases.create', compact('properties', 'rooms', 'customers'));
    }

    public function store(Request $request)
    {
        $this->authorize('create room');

        $request->validate([
            'property_id' => 'required|exists:properties,id',
            'room_id' => 'nullable|exists:rooms,id',
            'customer_id' => 'required|exists:customers,id',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after:start_date',
            'monthly_rent' => 'required|numeric|min:0',
            'security_deposit' => 'nullable|numeric|min:0',
            'rent_due_day' => 'required|integer|min:1|max:31',
            'late_fee_amount' => 'nullable|numeric|min:0',
            'late_fee_grace_days' => 'nullable|integer|min:0',
            'terms_conditions' => 'nullable|string',
            'special_conditions' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        $customer = Customer::where('company_id', Auth::user()->company_id)
            ->findOrFail($request->customer_id);
        $tenant = Tenant::findOrCreateFromCustomer($customer);

        $lease = Lease::create([
            'lease_number' => (new Lease())->generateLeaseNumber(),
            'property_id' => $request->property_id,
            'room_id' => $request->room_id,
            'tenant_id' => $tenant->id,
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'monthly_rent' => $request->monthly_rent,
            'security_deposit' => $request->security_deposit ?? 0,
            'paid_deposit' => 0,
            'deposit_balance' => ($request->security_deposit ?? 0),
            'late_fee_amount' => $request->late_fee_amount ?? 0,
            'late_fee_grace_days' => $request->late_fee_grace_days ?? 0,
            'rent_due_day' => $request->rent_due_day,
            'status' => 'active',
            'payment_status' => 'current',
            'terms_conditions' => $request->terms_conditions,
            'special_conditions' => $request->special_conditions,
            'notes' => $request->notes,
            'branch_id' => $this->branchId(),
            'company_id' => Auth::user()->company_id,
            'created_by' => Auth::id(),
        ]);

        return redirect()->route('leases.index')->with('success', 'Lease created successfully.');
    }

    public function show(Lease $lease)
    {
        $this->authorize('view rooms');

        $lease->load(['property', 'room', 'tenant.customer', 'branch', 'createdBy']);

        return view('property.leases.show', compact('lease'));
    }

    public function edit(Lease $lease)
    {
        $this->authorize('edit room');

        $lease->load(['tenant.customer']);
        $properties = Property::orderBy('name')->get();
        $rooms = Room::orderBy('room_number')->get();
        $selectedCustomerId = $lease->tenant?->customer_id;
        $customers = Customer::where('company_id', Auth::user()->company_id)
            ->where(function ($query) use ($selectedCustomerId) {
                $query->where('status', 'active');
                if ($selectedCustomerId) {
                    $query->orWhere('id', $selectedCustomerId);
                }
            })
            ->orderBy('name')
            ->get();

        return view('property.leases.edit', compact('lease', 'properties', 'rooms', 'customers', 'selectedCustomerId'));
    }

    public function update(Request $request, Lease $lease)
    {
        $this->authorize('edit room');

        $request->validate([
            'property_id' => 'required|exists:properties,id',
            'room_id' => 'nullable|exists:rooms,id',
            'customer_id' => 'required|exists:customers,id',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after:start_date',
            'monthly_rent' => 'required|numeric|min:0',
            'security_deposit' => 'nullable|numeric|min:0',
            'rent_due_day' => 'required|integer|min:1|max:31',
            'late_fee_amount' => 'nullable|numeric|min:0',
            'late_fee_grace_days' => 'nullable|integer|min:0',
            'status' => 'required|in:draft,active,expired,terminated,renewed',
            'payment_status' => 'required|in:current,overdue,partial',
            'terms_conditions' => 'nullable|string',
            'special_conditions' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        $customer = Customer::where('company_id', Auth::user()->company_id)
            ->findOrFail($request->customer_id);
        $tenant = Tenant::findOrCreateFromCustomer($customer);
        $securityDeposit = $request->security_deposit ?? 0;

        $lease->update([
            'property_id' => $request->property_id,
            'room_id' => $request->room_id,
            'tenant_id' => $tenant->id,
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'monthly_rent' => $request->monthly_rent,
            'security_deposit' => $securityDeposit,
            'deposit_balance' => $securityDeposit - ($lease->paid_deposit ?? 0),
            'late_fee_amount' => $request->late_fee_amount ?? 0,
            'late_fee_grace_days' => $request->late_fee_grace_days ?? 0,
            'rent_due_day' => $request->rent_due_day,
            'status' => $request->status,
            'payment_status' => $request->payment_status,
            'terms_conditions' => $request->terms_conditions,
            'special_conditions' => $request->special_conditions,
            'notes' => $request->notes,
        ]);

        return redirect()->route('leases.index')->with('success', 'Lease updated successfully.');
    }

    public function destroy(Lease $lease)
    {
        $this->authorize('delete room'); // reuse permission
        // Block deletion if there are dependent financial records (placeholder; expand when integrated)
        $hasPayments = method_exists($lease, 'payments') ? $lease->payments()->exists() : false;
        $hasInvoices = method_exists($lease, 'invoices') ? $lease->invoices()->exists() : false;
        if ($hasPayments || $hasInvoices) {
            return redirect()->back()->with('error', 'Cannot delete lease: it has related financial records.');
        }
        $lease->delete();
        return redirect()->route('leases.index')->with('success', 'Lease deleted successfully.');
    }

    private function branchId(): int
    {
        return (int) (session('branch_id') ?? current_branch_id() ?? Auth::user()->branch_id ?? 1);
    }
}


