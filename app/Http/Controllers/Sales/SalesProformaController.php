<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Sales\Concerns\ProvidesSalesItemSearch;
use App\Jobs\ProcessSalesProformaItemsJob;
use App\Models\Sales\SalesProforma;
use App\Models\Sales\SalesProformaItem;
use App\Models\Sales\SalesInvoice;
use App\Models\Customer;
use App\Models\Inventory\Item as InventoryItem;
use App\Models\SystemSetting;
use App\Services\FxTransactionRateService;
use App\Services\Sales\SalePriceEditGuard;
use App\Services\Sales\SalesProformaItemSyncService;
use App\Support\QueueWorkerStarter;
use App\Support\SalesDocumentJobDispatcher;
use App\Traits\GetsCurrenciesFromFxRates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Yajra\DataTables\Facades\DataTables;
use Vinkla\Hashids\Facades\Hashids;

class SalesProformaController extends Controller
{
    use GetsCurrenciesFromFxRates;
    use ProvidesSalesItemSearch;

    private function scopedProformaQuery($user, ?int $branchId = null)
    {
        $branchId = $branchId ?? session('branch_id') ?? $user->branch_id ?? null;

        return SalesProforma::query()
            ->forCompany($user->company_id)
            ->when($branchId, fn ($query) => $query->forBranch($branchId));
    }

    private function findExistingDeliveryForProforma(SalesProforma $proforma): ?\App\Models\Sales\Delivery
    {
        if (Schema::hasColumn('deliveries', 'sales_proforma_id')) {
            $delivery = \App\Models\Sales\Delivery::where('sales_proforma_id', $proforma->id)->first();
            if ($delivery) {
                return $delivery;
            }
        }

        $linkedOrder = \App\Models\Sales\SalesOrder::where('proforma_id', $proforma->id)->first();
        if ($linkedOrder) {
            $delivery = \App\Models\Sales\Delivery::where('sales_order_id', $linkedOrder->id)->first();
            if ($delivery) {
                if (Schema::hasColumn('deliveries', 'sales_proforma_id') && !$delivery->sales_proforma_id) {
                    $delivery->update(['sales_proforma_id' => $proforma->id]);
                }
                return $delivery;
            }
        }

        $delivery = \App\Models\Sales\Delivery::where('company_id', $proforma->company_id)
            ->where('notes', 'like', '%Converted from Proforma ' . $proforma->proforma_number . '%')
            ->first();

        if ($delivery && Schema::hasColumn('deliveries', 'sales_proforma_id') && !$delivery->sales_proforma_id) {
            $delivery->update(['sales_proforma_id' => $proforma->id]);
        }

        return $delivery;
    }

    private function buildProformaActions(SalesProforma $proforma): string
    {
        $encodedId = Hashids::encode($proforma->id);
        $convertableStatuses = ['draft', 'sent', 'accepted'];

        $actions = '<div class="d-flex gap-2">';
        $actions .= '<a href="' . route('sales.proformas.show', $encodedId) . '" class="btn btn-sm btn-outline-primary" title="View"><i class="bx bx-show"></i></a>';

        if ($proforma->status === 'draft') {
            $actions .= '<a href="' . route('sales.proformas.edit', $encodedId) . '" class="btn btn-sm btn-outline-warning" title="Edit"><i class="bx bx-edit"></i></a>';
            $actions .= '<button type="button" class="btn btn-sm btn-outline-danger" onclick="deleteProforma(\'' . $encodedId . '\', \'' . e($proforma->proforma_number) . '\')" title="Delete"><i class="bx bx-trash"></i></button>';
        }

        if (in_array($proforma->status, $convertableStatuses, true)) {
            $actions .= '<button type="button" class="btn btn-sm btn-outline-info" onclick="convertProforma(\'' . $encodedId . '\', \'' . e($proforma->proforma_number) . '\')" title="Convert"><i class="bx bx-transfer"></i></button>';
        }

        $actions .= '</div>';

        return $actions;
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $branchId = session('branch_id') ?? $user->branch_id ?? null;

        if ($request->ajax()) {
            $proformas = $this->scopedProformaQuery($user, $branchId)
                ->with(['customer:id,name']);

            return DataTables::of($proformas)
                ->addColumn('actions', fn ($proforma) => $this->buildProformaActions($proforma))
                ->addColumn('status_badge', function ($proforma) {
                    $colors = [
                        'draft' => 'secondary',
                        'sent' => 'info',
                        'accepted' => 'success',
                        'rejected' => 'danger',
                        'expired' => 'warning'
                    ];
                    $color = $colors[$proforma->status] ?? 'secondary';
                    return '<span class="badge bg-' . $color . '">' . strtoupper($proforma->status) . '</span>';
                })
                ->addColumn('formatted_date', function ($proforma) {
                    return format_date($proforma->proforma_date, 'M d, Y');
                })
                ->addColumn('formatted_valid_until', function ($proforma) {
                    return format_date($proforma->valid_until, 'M d, Y');
                })
                ->addColumn('formatted_total', function ($proforma) {
                    return 'TZS ' . number_format($proforma->total_amount, 2);
                })
                ->addColumn('customer_name', function ($proforma) {
                    return $proforma->customer->name ?? 'N/A';
                })
                ->addColumn('id', fn ($proforma) => Hashids::encode($proforma->id))
                ->filterColumn('customer_name', function ($query, $keyword) {
                    $query->whereHas('customer', fn ($q) => $q->where('name', 'like', "%{$keyword}%"));
                })
                ->filterColumn('formatted_date', function ($query, $keyword) {
                    $query->whereDate('proforma_date', 'like', "%{$keyword}%");
                })
                ->filterColumn('formatted_valid_until', function ($query, $keyword) {
                    $query->whereDate('valid_until', 'like', "%{$keyword}%");
                })
                ->orderColumn('formatted_date', 'proforma_date $1')
                ->orderColumn('formatted_valid_until', 'valid_until $1')
                ->orderColumn('formatted_total', 'total_amount $1')
                ->rawColumns(['actions', 'status_badge'])
                ->make(true);
        }

        $statRow = $this->scopedProformaQuery($user, $branchId)
            ->selectRaw("
                COUNT(*) as total,
                SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) as draft,
                SUM(CASE WHEN status = 'accepted' THEN 1 ELSE 0 END) as accepted
            ")
            ->first();

        $stats = [
            'total' => (int) ($statRow->total ?? 0),
            'draft' => (int) ($statRow->draft ?? 0),
            'accepted' => (int) ($statRow->accepted ?? 0),
        ];

        $bankAccounts = \App\Models\BankAccount::where('company_id', $user->company_id)
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('sales.proformas.index', compact('stats', 'bankAccounts'));
    }

    /**
     * Show the form for creating a new proforma (Sales Quote) from a sales invoice (Copy To).
     */
    public function createFromInvoice($invoiceEncodedId)
    {
        $invoiceId = Hashids::decode($invoiceEncodedId)[0] ?? null;
        if (!$invoiceId) {
            abort(404);
        }
        $user = Auth::user();
        $invoice = SalesInvoice::with(['customer', 'items.inventoryItem'])
            ->where('company_id', $user->company_id)
            ->when($user->branch_id, fn ($q) => $q->where('branch_id', $user->branch_id))
            ->findOrFail($invoiceId);

        $customers = Customer::whereHas('branch', function ($query) use ($user) {
            $query->where('company_id', $user->company_id);
        })
            ->when($user->branch_id, function ($query) use ($user) {
                return $query->where('branch_id', $user->branch_id);
            })
            ->orderBy('name')
            ->get();

        $picker = $this->emptySalesItemPickerContext();
        $inventoryItems = $picker['inventoryItems'];
        $items = $picker['items'];
        $itemSearchUrl = $picker['itemSearchUrl'];
        $loginLocationId = $picker['loginLocationId'];
        $copyFromInvoice = [
            'customer' => ['id' => $invoice->customer_id],
            'proforma_date' => $invoice->invoice_date?->format('Y-m-d') ?? date('Y-m-d'),
            'valid_until' => date('Y-m-d', strtotime('+30 days')),
            'currency' => $invoice->currency,
            'exchange_rate' => (float) ($invoice->exchange_rate ?? 1.000000),
            'notes' => $invoice->notes ?? '',
            'terms_conditions' => $invoice->terms_conditions ?? '',
            'items' => $invoice->items->map(function ($line) {
                return [
                    'inventory_item_id' => $line->inventory_item_id,
                    'item_name' => $line->item_name,
                    'item_code' => $line->item_code ?? '',
                    'quantity' => (float) $line->quantity,
                    'unit_price' => (float) $line->unit_price,
                    'vat_type' => $line->vat_type ?? 'no_vat',
                    'vat_rate' => (float) ($line->vat_rate ?? 0),
                    'vat_amount' => (float) ($line->vat_amount ?? 0),
                    'line_total' => (float) ($line->line_total ?? 0),
                ];
            })->values()->all(),
        ];

        $currencies = $this->getCurrenciesFromFxRates($user->company_id);

        return view('sales.proformas.create', compact('customers', 'inventoryItems', 'itemSearchUrl', 'invoice', 'copyFromInvoice', 'currencies'))->with('items', $inventoryItems);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        $user = Auth::user();
        
        $customers = Customer::whereHas('branch', function ($query) use ($user) {
            $query->where('company_id', $user->company_id);
        })
        ->when($user->branch_id, function ($query) use ($user) {
            return $query->where('branch_id', $user->branch_id);
        })
        ->orderBy('name')
        ->get();

        $picker = $this->emptySalesItemPickerContext();
        $inventoryItems = $picker['inventoryItems'];
        $items = $picker['items'];
        $itemSearchUrl = $picker['itemSearchUrl'];
        $loginLocationId = $picker['loginLocationId'];
        $functionalCurrency = SystemSetting::getValue('functional_currency', $user->company->functional_currency ?? 'TZS');
        $currencies = $this->getCurrenciesFromFxRates($user->company_id);

        $copyFromInvoice = null;
        if ($request->filled('copy_from_invoice')) {
            $sourceId = Hashids::decode($request->copy_from_invoice)[0] ?? null;
            if ($sourceId) {
                $source = \App\Models\Sales\SalesInvoice::with(['customer', 'items'])->where('company_id', $user->company_id)->find($sourceId);
                if ($source) {
                    $vatType = fn($v) => $v === 'exclusive' ? 'vat_exclusive' : ($v === 'no_vat' ? 'no_vat' : 'vat_inclusive');
                    $copyFromInvoice = [
                        'customer' => ['id' => $source->customer_id],
                        'proforma_date' => $source->invoice_date ? $source->invoice_date->format('Y-m-d') : now()->format('Y-m-d'),
                        'valid_until' => $source->due_date ? $source->due_date->format('Y-m-d') : now()->addDays(30)->format('Y-m-d'),
                        'currency' => $source->currency ?? $functionalCurrency,
                        'exchange_rate' => (float) ($source->exchange_rate ?? 1.000000),
                        'notes' => $source->notes ?? '',
                        'terms_conditions' => $source->terms_conditions ?? '',
                        'items' => $source->items->map(function ($item) use ($vatType) {
                            return [
                                'inventory_item_id' => $item->inventory_item_id,
                                'item_name' => $item->item_name ?? '',
                                'item_code' => $item->item_code ?? '',
                                'quantity' => (float) $item->quantity,
                                'unit_price' => (float) $item->unit_price,
                                'vat_type' => $vatType($item->vat_type ?? 'inclusive'),
                                'vat_rate' => (float) ($item->vat_rate ?? 0),
                                'vat_amount' => (float) ($item->vat_amount ?? 0),
                                'line_total' => (float) $item->line_total,
                            ];
                        })->values()->all(),
                    ];
                }
            }
        }

        return view('sales.proformas.create', compact('customers', 'inventoryItems', 'itemSearchUrl', 'copyFromInvoice', 'currencies'))->with('items', $inventoryItems);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        @set_time_limit(180);
        $this->mergeProformaItemsFromRequest($request);

        $itemsCount = count((array) $request->input('items', []));
        $validator = Validator::make($request->all(), $this->proformaValidationRules($itemsCount));

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        SalePriceEditGuard::enforceCatalogPricesOnRequest($request);

        try {
            DB::beginTransaction();

            $user = Auth::user();
            $branchId = session('branch_id') ?? $user->branch_id ?? null;
            $functionalCurrency = SystemSetting::getValue('functional_currency', $user->company->functional_currency ?? 'TZS');
            $proformaCurrency = $request->currency ?? $functionalCurrency;
            $fxTransactionRateService = app(FxTransactionRateService::class);
            $userProvidedRate = $request->filled('exchange_rate') ? (float) $request->exchange_rate : null;
            $rateResult = $fxTransactionRateService->getTransactionRate(
                $proformaCurrency,
                $functionalCurrency,
                $request->proforma_date,
                $user->company_id,
                $userProvidedRate
            );
            $exchangeRate = $rateResult['rate'];

            // Handle attachment upload
            $attachmentPath = null;
            if ($request->hasFile('attachment')) {
                $file = $request->file('attachment');
                $fileName = time() . '_' . \Illuminate\Support\Str::random(10) . '.' . $file->getClientOriginalExtension();
                $attachmentPath = $file->storeAs('sales-proforma-attachments', $fileName, 'public');
            }

            $proformaData = [
                'customer_id' => $request->customer_id,
                'proforma_date' => $request->proforma_date,
                'valid_until' => $request->valid_until,
                'user_id' => $user->id,
                'proforma_number' => 'PF-' . date('Ymd') . str_pad(SalesProforma::whereDate('created_at', now()->toDateString())->count() + 1, 4, '0', STR_PAD_LEFT),
                'status' => 'draft',
                'subtotal' => $request->subtotal ?? 0,
                'vat_type' => $request->vat_type ?? 'no_vat',
                'vat_rate' => 0,
                'vat_amount' => $request->vat_amount ?? 0,
                'tax_amount' => $request->tax_amount ?? 0, // Additional tax (separate from VAT)
                'discount_type' => $request->discount_type ?? 'percentage',
                'discount_rate' => $request->discount_rate ?? 0,
                'discount_amount' => $request->discount_amount ?? 0,
                'total_amount' => $request->total_amount ?? 0,
                'notes' => $request->notes,
                'terms_conditions' => $request->terms_conditions,
                'attachment' => $attachmentPath,
                'branch_id' => $branchId,
                'company_id' => $user->company_id,
                'created_by' => $user->id,
            ];

            // Backward compatibility for databases where this migration is not yet applied.
            if (Schema::hasColumn('sales_proformas', 'currency')) {
                $proformaData['currency'] = $proformaCurrency;
            }
            if (Schema::hasColumn('sales_proformas', 'exchange_rate')) {
                $proformaData['exchange_rate'] = $exchangeRate;
            }

            $proforma = SalesProforma::create($proformaData);

            $items = (array) $request->items;
            $taxAmount = (float) ($request->tax_amount ?? 0);
            $headerDiscount = (float) ($request->discount_amount ?? 0);
            $jobThreshold = (int) config('queue.sales_proforma_job_threshold', 50);
            $useJob = count($items) >= $jobThreshold;

            if ($useJob) {
                $this->dispatchProformaItemsJob($proforma, $items, $taxAmount, $headerDiscount);
                DB::commit();

                return response()->json([
                    'success' => true,
                    'processing' => true,
                    'message' => 'Proforma created. ' . count($items) . ' items are being saved in the background. Please wait a moment and refresh if totals are still updating.',
                    'proforma_id' => $proforma->id,
                    'items_count' => count($items),
                    'redirect_url' => route('sales.proformas.show', Hashids::encode($proforma->id)),
                ]);
            }

            $computedTotals = app(SalesProformaItemSyncService::class)
                ->sync($proforma, $items, $taxAmount, $headerDiscount);
            $proforma->update($computedTotals);

            DB::commit();

            return response()->json([
                'success' => true,
                'processing' => false,
                'message' => 'Proforma created successfully',
                'proforma_id' => $proforma->id,
                'redirect_url' => route('sales.proformas.show', Hashids::encode($proforma->id))
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Error creating proforma: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $user = Auth::user();
        
        $decodedId = Hashids::decode($id)[0] ?? null;
        if (!$decodedId) {
            abort(404);
        }
        
        $proforma = SalesProforma::with(['customer', 'items.inventoryItem', 'createdBy'])
            ->whereHas('customer', function ($query) use ($user) {
                $query->whereHas('branch', function ($q) use ($user) {
                    $q->where('company_id', $user->company_id);
                });
            })
            ->when($user->branch_id, function ($query) use ($user) {
                return $query->where('branch_id', $user->branch_id);
            })
            ->findOrFail($decodedId);

        $bankAccounts = \App\Models\BankAccount::where('company_id', $user->company_id)
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('sales.proformas.show', compact('proforma', 'bankAccounts'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $user = Auth::user();
        
        $decodedId = Hashids::decode($id)[0] ?? null;
        if (!$decodedId) {
            abort(404);
        }
        
        $proforma = SalesProforma::with(['customer', 'items.inventoryItem', 'createdBy'])
            ->whereHas('customer', function ($query) use ($user) {
                $query->whereHas('branch', function ($q) use ($user) {
                    $q->where('company_id', $user->company_id);
                });
            })
            ->when($user->branch_id, function ($query) use ($user) {
                return $query->where('branch_id', $user->branch_id);
            })
            ->findOrFail($decodedId);

        // Only allow editing if status is draft
        if ($proforma->status !== 'draft') {
            return redirect()->route('sales.proformas.show', $proforma->id)
                ->with('error', 'Only draft proformas can be edited.');
        }

        $customers = Customer::whereHas('branch', function ($query) use ($user) {
            $query->where('company_id', $user->company_id);
        })
        ->when($user->branch_id, function ($query) use ($user) {
            return $query->where('branch_id', $user->branch_id);
        })
        ->orderBy('name')
        ->get();

        $picker = $this->emptySalesItemPickerContext();
        $inventoryItems = $picker['inventoryItems'];
        $items = $picker['items'];
        $itemSearchUrl = $picker['itemSearchUrl'];
        $loginLocationId = $picker['loginLocationId'];
        $currencies = $this->getCurrenciesFromFxRates($user->company_id);

        return view('sales.proformas.edit', compact('proforma', 'customers', 'inventoryItems', 'itemSearchUrl', 'currencies'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $user = Auth::user();
        
        $decodedId = Hashids::decode($id)[0] ?? null;
        if (!$decodedId) {
            abort(404);
        }
        
        $proforma = SalesProforma::whereHas('customer', function ($query) use ($user) {
            $query->whereHas('branch', function ($q) use ($user) {
                $q->where('company_id', $user->company_id);
            });
        })
        ->when($user->branch_id, function ($query) use ($user) {
            return $query->where('branch_id', $user->branch_id);
        })
        ->findOrFail($decodedId);

        // Only allow updating if status is draft
        if ($proforma->status !== 'draft') {
            return response()->json([
                'success' => false,
                'message' => 'Only draft proformas can be updated.'
            ], 422);
        }

        @set_time_limit(180);
        $this->mergeProformaItemsFromRequest($request);

        $itemsCount = count((array) $request->input('items', []));
        $validator = Validator::make($request->all(), $this->proformaValidationRules($itemsCount));

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        SalePriceEditGuard::enforceCatalogPricesOnRequest($request);

        try {
            DB::beginTransaction();
            $functionalCurrency = SystemSetting::getValue('functional_currency', $user->company->functional_currency ?? 'TZS');
            $proformaCurrency = $request->currency ?? $functionalCurrency;
            $fxTransactionRateService = app(FxTransactionRateService::class);
            $userProvidedRate = $request->filled('exchange_rate') ? (float) $request->exchange_rate : null;
            $rateResult = $fxTransactionRateService->getTransactionRate(
                $proformaCurrency,
                $functionalCurrency,
                $request->proforma_date,
                $user->company_id,
                $userProvidedRate
            );
            $exchangeRate = $rateResult['rate'];

            $updateData = [
                'customer_id' => $request->customer_id,
                'proforma_date' => $request->proforma_date,
                'valid_until' => $request->valid_until,
                'vat_type' => $request->vat_type ?? 'no_vat',
                'tax_amount' => $request->tax_amount ?? 0,
                'discount_type' => $request->discount_type ?? 'percentage',
                'discount_rate' => $request->discount_rate ?? 0,
                'discount_amount' => $request->discount_amount ?? 0,
                'notes' => $request->notes,
                'terms_conditions' => $request->terms_conditions,
            ];

            // Backward compatibility for databases where this migration is not yet applied.
            if (Schema::hasColumn('sales_proformas', 'currency')) {
                $updateData['currency'] = $proformaCurrency;
            }
            if (Schema::hasColumn('sales_proformas', 'exchange_rate')) {
                $updateData['exchange_rate'] = $exchangeRate;
            }

            // Handle attachment upload
            if ($request->hasFile('attachment')) {
                if ($proforma->attachment && \Storage::disk('public')->exists($proforma->attachment)) {
                    \Storage::disk('public')->delete($proforma->attachment);
                }
                $file = $request->file('attachment');
                $fileName = time() . '_' . \Illuminate\Support\Str::random(10) . '.' . $file->getClientOriginalExtension();
                $updateData['attachment'] = $file->storeAs('sales-proforma-attachments', $fileName, 'public');
            }

            $proforma->update($updateData);

            $items = (array) $request->items;
            $taxAmount = (float) ($request->tax_amount ?? 0);
            $headerDiscount = (float) ($request->discount_amount ?? 0);
            $jobThreshold = (int) config('queue.sales_proforma_job_threshold', 50);
            $useJob = count($items) >= $jobThreshold;

            if ($useJob) {
                $this->dispatchProformaItemsJob($proforma, $items, $taxAmount, $headerDiscount);
                DB::commit();

                return response()->json([
                    'success' => true,
                    'processing' => true,
                    'message' => 'Proforma updated. ' . count($items) . ' items are being saved in the background. Please wait a moment and refresh if totals are still updating.',
                    'proforma_id' => $proforma->id,
                    'items_count' => count($items),
                    'redirect_url' => route('sales.proformas.show', Hashids::encode($proforma->id)),
                ]);
            }

            $computedTotals = app(SalesProformaItemSyncService::class)
                ->sync($proforma, $items, $taxAmount, $headerDiscount);
            $proforma->update($computedTotals);

            DB::commit();

            return response()->json([
                'success' => true,
                'processing' => false,
                'message' => 'Proforma updated successfully',
                'redirect_url' => route('sales.proformas.show', Hashids::encode($proforma->id))
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Error updating proforma: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $user = Auth::user();
        
        $decodedId = Hashids::decode($id)[0] ?? null;
        if (!$decodedId) {
            abort(404);
        }
        
        $proforma = SalesProforma::whereHas('customer', function ($query) use ($user) {
            $query->whereHas('branch', function ($q) use ($user) {
                $q->where('company_id', $user->company_id);
            });
        })
        ->when($user->branch_id, function ($query) use ($user) {
            return $query->where('branch_id', $user->branch_id);
        })
        ->findOrFail($decodedId);

        // Only allow deletion if status is draft
        if ($proforma->status !== 'draft') {
            return response()->json([
                'success' => false,
                'message' => 'Only draft proformas can be deleted.'
            ], 422);
        }

        try {
            DB::beginTransaction();
            
            // Permanently delete proforma items first (if any)
            try {
                foreach ($proforma->items as $item) {
                    $item->forceDelete();
                }
            } catch (\Throwable $e) {
                // Fallback to bulk delete if forceDelete not supported on items
                $proforma->items()->delete();
            }

            // Permanently delete the proforma (no soft delete)
            $proforma->forceDelete();
            
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Proforma deleted successfully'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Error deleting proforma: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get item details for AJAX request
     */
    public function getItemDetails($id)
    {
        $user = Auth::user();
        
        $item = InventoryItem::where('company_id', $user->company_id)
            ->active()
            ->findOrFail($id);

        $branchId = session('branch_id') ?? ($user->branch_id ?? null);
        $locationId = session('location_id');

        return response()->json([
            'success' => true,
            'item' => [
                'id' => $item->id,
                'name' => $item->name,
                'code' => $item->code,
                'unit_price' => $item->getUnitPriceForBranchOrLocation($branchId, $locationId),
                'unit_of_measure' => $item->unit_of_measure,
                'current_stock' => $item->current_stock,
                'description' => $item->description,
            ]
        ]);
    }

    /**
     * Update proforma status
     */
    public function updateStatus(Request $request, $id)
    {
        $user = Auth::user();
        
        $decodedId = Hashids::decode($id)[0] ?? null;
        if (!$decodedId) {
            abort(404);
        }
        
        $proforma = SalesProforma::whereHas('customer', function ($query) use ($user) {
            $query->whereHas('branch', function ($q) use ($user) {
                $q->where('company_id', $user->company_id);
            });
        })
        ->when($user->branch_id, function ($query) use ($user) {
            return $query->where('branch_id', $user->branch_id);
        })
        ->findOrFail($decodedId);

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:draft,sent,accepted,rejected,expired'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid status'
            ], 422);
        }

        $proforma->update(['status' => $request->status]);

        return response()->json([
            'success' => true,
            'message' => 'Proforma status updated successfully'
        ]);
    }

    /**
     * Convert proforma to different document types
     */
    public function convertToDocument(Request $request, $id)
    {
        $user = Auth::user();

        $decodedId = Hashids::decode($id)[0] ?? null;
        if (!$decodedId) {
            abort(404);
        }

        $proforma = $this->scopedProformaQuery($user)
            ->with(['customer', 'items'])
            ->findOrFail($decodedId);

        $validator = Validator::make($request->all(), [
            'document_type' => 'required|in:order,invoice,cash_sale,delivery',
            'delivery_type' => 'nullable|in:delivery,shipping',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid document type'
            ], 422);
        }

        if (!in_array($proforma->status, ['draft', 'sent', 'accepted'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Only draft, sent, or accepted proformas can be converted.'
            ], 422);
        }

        try {
            DB::beginTransaction();

            if ($proforma->status !== 'accepted') {
                $proforma->update(['status' => 'accepted']);
            }

            $documentType = $request->document_type;
            $redirectUrl = '';
            $responseMessage = null;
            $queued = false;
            $queuedCount = 0;

            switch ($documentType) {
                case 'order':
                    // Create sales order
                    $order = \App\Models\Sales\SalesOrder::create([
                        'customer_id' => $proforma->customer_id,
                        'order_date' => now(),
                        'expected_delivery_date' => $proforma->valid_until,
                        'status' => 'draft',
                        'subtotal' => $proforma->subtotal,
                        'vat_type' => $proforma->vat_type,
                        'vat_rate' => $proforma->vat_rate,
                        'vat_amount' => $proforma->vat_amount,
                        'tax_amount' => $proforma->tax_amount,
                        'discount_type' => $proforma->discount_type,
                        'discount_rate' => $proforma->discount_rate,
                        'discount_amount' => $proforma->discount_amount,
                        'total_amount' => $proforma->total_amount,
                        'notes' => $proforma->notes,
                        'terms_conditions' => $proforma->terms_conditions,
                        'branch_id' => $proforma->branch_id,
                        'company_id' => $proforma->company_id,
                        'created_by' => $user->id,
                        'proforma_id' => $proforma->id
                    ]);

                    $orderRows = $this->proformaLinePayload($proforma);
                    if (count($orderRows) >= (int) config('queue.sales_order_job_threshold', 50)) {
                        SalesDocumentJobDispatcher::dispatch('order', $order->id, $orderRows, [
                            'replace' => false,
                            'user_id' => $user->id,
                            'branch_id' => $proforma->branch_id,
                            'location_id' => session('location_id'),
                        ]);
                        $queued = true;
                        $queuedCount = count($orderRows);
                        $redirectUrl = route('sales.orders.show', Hashids::encode($order->id));
                        break;
                    }

                    // Create order items
                    foreach ($proforma->items as $item) {
                        // Get the inventory item to get additional details
                        $inventoryItem = \App\Models\Inventory\Item::find($item->inventory_item_id);
                        
                        \App\Models\Sales\SalesOrderItem::create([
                            'sales_order_id' => $order->id,
                            'inventory_item_id' => $item->inventory_item_id,
                            'item_name' => $item->item_name,
                            'item_code' => $item->item_code,
                            'quantity' => $item->quantity,
                            'unit_price' => $item->unit_price,
                            'unit_of_measure' => $inventoryItem ? $inventoryItem->unit_of_measure : 'each',
                            'available_stock' => $inventoryItem ? $inventoryItem->current_stock : 0,
                            'reserved_stock' => 0,
                            'stock_available' => $inventoryItem ? ($inventoryItem->current_stock >= $item->quantity) : false,
                            'vat_type' => $item->vat_type,
                            'vat_rate' => $item->vat_rate,
                            'vat_amount' => $item->vat_amount,
                            'discount_type' => $item->discount_type,
                            'discount_rate' => $item->discount_rate,
                            'discount_amount' => $item->discount_amount,
                            'line_total' => $item->line_total,
                            'notes' => null
                        ]);
                    }

                    $redirectUrl = route('sales.orders.show', Hashids::encode($order->id));
                    break;

                case 'invoice':
                    // Create sales invoice from proforma
                    $invoice = \App\Models\Sales\SalesInvoice::create([
                        'invoice_number' => $this->generateInvoiceNumber(),
                        'sales_order_id' => null,
                        'customer_id' => $proforma->customer_id,
                        'invoice_date' => now()->toDateString(),
                        'due_date' => $proforma->valid_until,
                        'status' => 'draft',
                        // Provide sensible defaults to satisfy NOT NULL constraints
                        'payment_terms' => 'net_30',
                        'payment_days' => 30,
                        'subtotal' => $proforma->subtotal,
                        'vat_amount' => $proforma->vat_amount,
                        'discount_amount' => $proforma->discount_amount,
                        'total_amount' => $proforma->total_amount,
                        'paid_amount' => 0,
                        'balance_due' => $proforma->total_amount,
                        'currency' => $proforma->currency ?? 'TZS',
                        'exchange_rate' => $proforma->exchange_rate ?? 1.000000,
                        'withholding_tax_amount' => 0,
                        'withholding_tax_rate' => 0,
                        'withholding_tax_type' => 'percentage',
                        'notes' => $proforma->notes,
                        'terms_conditions' => $proforma->terms_conditions,
                        'branch_id' => $proforma->branch_id,
                        'company_id' => $proforma->company_id,
                        'created_by' => $user->id,
                    ]);

                    $invoiceRows = $proforma->items->map(function ($item) {
                        $inventoryItem = \App\Models\Inventory\Item::find($item->inventory_item_id);
                        return [
                            'inventory_item_id' => $item->inventory_item_id,
                            'item_name' => $item->item_name,
                            'item_code' => $item->item_code,
                            'description' => $inventoryItem->description ?? null,
                            'unit_of_measure' => $inventoryItem->unit_of_measure ?? 'each',
                            'quantity' => $item->quantity,
                            'unit_price' => $item->unit_price,
                            'vat_type' => $item->vat_type ?? 'no_vat',
                            'vat_rate' => $item->vat_rate ?? 0,
                            'vat_amount' => $item->vat_amount ?? 0,
                            'discount_type' => $item->discount_type ?? 'percentage',
                            'discount_rate' => $item->discount_rate ?? 0,
                            'discount_amount' => $item->discount_amount ?? 0,
                            'line_total' => $item->line_total,
                            'available_stock' => $inventoryItem->current_stock ?? 0,
                            'reserved_stock' => 0,
                            'stock_available' => isset($inventoryItem->current_stock) ? ($inventoryItem->current_stock >= $item->quantity) : true,
                        ];
                    })->all();

                    if (count($invoiceRows) >= (int) config('queue.sales_invoice_job_threshold', 50)) {
                        SalesDocumentJobDispatcher::dispatch('invoice', $invoice->id, $invoiceRows, [
                            'mode' => 'copy',
                            'user_id' => $user->id,
                            'branch_id' => $proforma->branch_id,
                            'location_id' => session('location_id'),
                        ]);
                        $queued = true;
                        $queuedCount = count($invoiceRows);
                        $redirectUrl = route('sales.invoices.show', Hashids::encode($invoice->id));
                        break;
                    }

                    // Create invoice items
                    foreach ($proforma->items as $item) {
                        $inventoryItem = \App\Models\Inventory\Item::find($item->inventory_item_id);
                        \App\Models\Sales\SalesInvoiceItem::create([
                            'sales_invoice_id' => $invoice->id,
                            'inventory_item_id' => $item->inventory_item_id,
                            'item_name' => $item->item_name,
                            'item_code' => $item->item_code,
                            'description' => $inventoryItem->description ?? null,
                            'unit_of_measure' => $inventoryItem->unit_of_measure ?? 'each',
                            'quantity' => $item->quantity,
                            'unit_price' => $item->unit_price,
                            'vat_type' => $item->vat_type ?? 'no_vat',
                            'vat_rate' => $item->vat_rate ?? 0,
                            'vat_amount' => $item->vat_amount ?? 0,
                            'discount_type' => $item->discount_type ?? 'percentage',
                            'discount_rate' => $item->discount_rate ?? 0,
                            'discount_amount' => $item->discount_amount ?? 0,
                            'line_total' => $item->line_total,
                            'available_stock' => $inventoryItem->current_stock ?? 0,
                            'reserved_stock' => 0,
                            'stock_available' => isset($inventoryItem->current_stock) ? ($inventoryItem->current_stock >= $item->quantity) : true,
                            'notes' => null,
                        ]);
                    }

                    $redirectUrl = route('sales.invoices.show', Hashids::encode($invoice->id));
                    break;

                case 'cash_sale':
                    // Create cash sale from proforma
                    // Resolve a bank account: system default -> any active bank account -> null (fail)
                    $requestedBankId = $request->input('bank_account_id');
                    $defaultBankAccountId = $requestedBankId ?: \App\Models\SystemSetting::where('key', 'default_bank_account_id')->value('value');
                    if (!$defaultBankAccountId) {
                        $defaultBankAccountId = \App\Models\BankAccount::where('company_id', $proforma->company_id)
                            ->orderBy('name')
                            ->value('id');
                    }
                    if (!$defaultBankAccountId) {
                        throw new \Exception('No bank account available for cash sale. Please configure a default bank account.');
                    }

                    $cashSale = \App\Models\Sales\CashSale::create([
                        'sale_number' => \App\Models\Sales\CashSale::generateSaleNumber(),
                        'customer_id' => $proforma->customer_id,
                        'sale_date' => now()->toDateString(),
                        'payment_method' => 'bank',
                        'bank_account_id' => $defaultBankAccountId,
                        'cash_deposit_id' => null,
                        'subtotal' => $proforma->subtotal,
                        'vat_amount' => $proforma->vat_amount,
                        'discount_amount' => $proforma->discount_amount,
                        'total_amount' => $proforma->total_amount,
                        'paid_amount' => $proforma->total_amount,
                        'currency' => $proforma->currency ?? 'TZS',
                        'exchange_rate' => $proforma->exchange_rate ?? 1.000000,
                        'vat_rate' => $proforma->vat_rate ?? 0,
                        'withholding_tax_amount' => 0,
                        'withholding_tax_rate' => 0,
                        'withholding_tax_type' => 'percentage',
                        'notes' => $proforma->notes,
                        'terms_conditions' => $proforma->terms_conditions,
                        'branch_id' => $proforma->branch_id,
                        'company_id' => $proforma->company_id,
                        'created_by' => $user->id,
                    ]);

                    $cashRows = [];
                    if (class_exists(\App\Models\Sales\CashSaleItem::class)) {
                        $cashRows = $proforma->items->map(function ($item) {
                            $inventoryItem = \App\Models\Inventory\Item::find($item->inventory_item_id);
                            return [
                                'inventory_item_id' => $item->inventory_item_id,
                                'item_name' => $item->item_name,
                                'item_code' => $item->item_code,
                                'unit_of_measure' => $inventoryItem->unit_of_measure ?? 'each',
                                'quantity' => $item->quantity,
                                'unit_price' => $item->unit_price,
                                'vat_type' => $item->vat_type ?? 'no_vat',
                                'vat_rate' => $item->vat_rate ?? 0,
                                'vat_amount' => $item->vat_amount ?? 0,
                                'discount_type' => $item->discount_type ?? 'percentage',
                                'discount_rate' => $item->discount_rate ?? 0,
                                'discount_amount' => $item->discount_amount ?? 0,
                                'line_total' => $item->line_total,
                            ];
                        })->all();
                    }

                    if (count($cashRows) >= (int) config('queue.sales_cash_sale_job_threshold', 50)) {
                        SalesDocumentJobDispatcher::dispatch('cash_sale', $cashSale->id, $cashRows, [
                            'mode' => 'from_proforma',
                            'user_id' => $user->id,
                            'branch_id' => $proforma->branch_id,
                            'location_id' => session('location_id'),
                        ]);
                        $queued = true;
                        $queuedCount = count($cashRows);
                        $redirectUrl = route('sales.cash-sales.show', Hashids::encode($cashSale->id));
                        break;
                    }

                    // Optionally create cash sale items if model exists
                    if (class_exists(\App\Models\Sales\CashSaleItem::class)) {
                        foreach ($proforma->items as $item) {
                            $inventoryItem = \App\Models\Inventory\Item::find($item->inventory_item_id);
                            \App\Models\Sales\CashSaleItem::create([
                                'cash_sale_id' => $cashSale->id,
                                'inventory_item_id' => $item->inventory_item_id,
                                'item_name' => $item->item_name,
                                'item_code' => $item->item_code,
                                'unit_of_measure' => $inventoryItem->unit_of_measure ?? 'each',
                                'quantity' => $item->quantity,
                                'unit_price' => $item->unit_price,
                                'vat_type' => $item->vat_type ?? 'no_vat',
                                'vat_rate' => $item->vat_rate ?? 0,
                                'vat_amount' => $item->vat_amount ?? 0,
                                'discount_type' => $item->discount_type ?? 'percentage',
                                'discount_rate' => $item->discount_rate ?? 0,
                                'discount_amount' => $item->discount_amount ?? 0,
                                'line_total' => $item->line_total,
                            ]);
                        }
                    }

                    // Create GL transactions for the cash sale
                    $cashSale->load('items');
                    $cashSale->updateTotals();
                    $cashSale->createDoubleEntryTransactions();

                    $redirectUrl = route('sales.cash-sales.show', Hashids::encode($cashSale->id));
                    break;

                case 'delivery':
                    $existingDelivery = $this->findExistingDeliveryForProforma($proforma);
                    if ($existingDelivery) {
                        $redirectUrl = route('sales.deliveries.show', Hashids::encode($existingDelivery->id));
                        $responseMessage = 'Delivery note ' . $existingDelivery->delivery_number . ' already exists for this proforma. Opening it now.';
                        break;
                    }

                    $linkedOrder = \App\Models\Sales\SalesOrder::where('proforma_id', $proforma->id)->first();
                    $deliveryType = $request->input('delivery_type', 'delivery');
                    $totalQuantity = 0;
                    $totalWeight = 0;

                    $deliveryData = [
                        'sales_order_id' => $linkedOrder?->id,
                        'customer_id' => $proforma->customer_id,
                        'delivery_date' => now()->toDateString(),
                        'status' => 'draft',
                        'delivery_type' => $deliveryType,
                        'delivery_address' => $proforma->customer->address ?? null,
                        'contact_person' => $proforma->customer->name ?? null,
                        'contact_phone' => $proforma->customer->phone ?? null,
                        'notes' => trim(($proforma->notes ? $proforma->notes . "\n" : '') . 'Converted from Proforma ' . $proforma->proforma_number),
                        'branch_id' => $proforma->branch_id,
                        'company_id' => $proforma->company_id,
                        'created_by' => $user->id,
                    ];

                    if (Schema::hasColumn('deliveries', 'sales_proforma_id')) {
                        $deliveryData['sales_proforma_id'] = $proforma->id;
                    }

                    $delivery = \App\Models\Sales\Delivery::create($deliveryData);

                    $deliveryRows = $this->proformaLinePayload($proforma);
                    if (count($deliveryRows) >= (int) config('queue.sales_delivery_job_threshold', 50)) {
                        SalesDocumentJobDispatcher::dispatch('delivery', $delivery->id, $deliveryRows, [
                            'replace' => false,
                            'user_id' => $user->id,
                            'branch_id' => $proforma->branch_id,
                            'location_id' => session('location_id'),
                            'linked_order_id' => $linkedOrder?->id,
                        ]);
                        $queued = true;
                        $queuedCount = count($deliveryRows);
                        $redirectUrl = route('sales.deliveries.show', Hashids::encode($delivery->id));
                        break;
                    }

                    foreach ($proforma->items as $item) {
                        $inventoryItem = \App\Models\Inventory\Item::find($item->inventory_item_id);
                        $unitWeight = $inventoryItem->unit_weight ?? 0;
                        $totalQuantity += $item->quantity;
                        $totalWeight += $item->quantity * $unitWeight;

                        $orderItem = $linkedOrder
                            ? \App\Models\Sales\SalesOrderItem::where('sales_order_id', $linkedOrder->id)
                                ->where('inventory_item_id', $item->inventory_item_id)
                                ->first()
                            : null;

                        \App\Models\Sales\DeliveryItem::create([
                            'delivery_id' => $delivery->id,
                            'sales_order_item_id' => $orderItem?->id,
                            'inventory_item_id' => $item->inventory_item_id,
                            'item_name' => $item->item_name,
                            'item_code' => $item->item_code,
                            'quantity' => $item->quantity,
                            'unit_of_measure' => $inventoryItem->unit_of_measure ?? 'PCS',
                            'unit_price' => $item->unit_price,
                            'vat_type' => $item->vat_type ?? 'no_vat',
                            'vat_rate' => $item->vat_rate ?? 0,
                            'vat_amount' => $item->vat_amount ?? 0,
                            'line_total' => $item->line_total,
                            'unit_weight' => $unitWeight,
                        ]);
                    }

                    $delivery->update([
                        'total_quantity' => $totalQuantity,
                        'total_weight' => $totalWeight,
                    ]);

                    if (method_exists($proforma, 'logActivity')) {
                        $proforma->logActivity('update', "Converted Proforma {$proforma->proforma_number} to Delivery {$delivery->delivery_number}", [
                            'Proforma Number' => $proforma->proforma_number,
                            'Delivery Number' => $delivery->delivery_number,
                            'Delivery Type' => $deliveryType,
                            'Converted By' => $user->name,
                        ]);
                    }

                    $redirectUrl = route('sales.deliveries.show', Hashids::encode($delivery->id));
                    break;
            }

            DB::commit();

            if ($queued) {
                $documentLabels = [
                    'order' => 'sales order',
                    'invoice' => 'sales invoice',
                    'cash_sale' => 'cash sale',
                    'delivery' => 'delivery / shipment',
                ];

                return SalesDocumentJobDispatcher::processingResponse(
                    $responseMessage ?? ('Proforma converted to ' . ($documentLabels[$documentType] ?? str_replace('_', ' ', $documentType)) . '. ' . $queuedCount . ' items are being saved in the background. Please wait a moment and refresh if totals are still updating.'),
                    $redirectUrl,
                    $queuedCount
                );
            }

            $documentLabels = [
                'order' => 'sales order',
                'invoice' => 'sales invoice',
                'cash_sale' => 'cash sale',
                'delivery' => 'delivery / shipment',
            ];

            return response()->json([
                'success' => true,
                'message' => $responseMessage ?? ('Proforma converted to ' . ($documentLabels[$documentType] ?? str_replace('_', ' ', $documentType)) . ' successfully'),
                'redirect_url' => $redirectUrl,
                'existing_document' => (bool) $responseMessage,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Error converting proforma: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Accept items as a JSON payload so large proformas are not truncated by max_input_vars.
     */
    private function mergeProformaItemsFromRequest(Request $request): void
    {
        $items = $request->input('items', []);
        if ($request->filled('items_json')) {
            $decoded = json_decode($request->input('items_json'), true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $items = $decoded;
            }
        }

        $normalized = [];
        foreach ((array) $items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $normalized[] = $item;
        }

        $request->merge(['items' => $normalized]);
    }

    private function proformaValidationRules(int $itemsCount = 0): array
    {
        $jobThreshold = (int) config('queue.sales_proforma_job_threshold', 50);
        // Avoid N× exists queries on large batches; the job/service validates IDs via whereIn.
        $itemIdRule = $itemsCount >= $jobThreshold
            ? 'required|integer'
            : 'required|integer|exists:inventory_items,id';

        return [
            'customer_id' => 'required|exists:customers,id',
            'proforma_date' => 'required|date',
            'valid_until' => 'required|date|after_or_equal:proforma_date',
            'currency' => 'nullable|string|max:3',
            'exchange_rate' => 'nullable|numeric|min:0.000001',
            'items' => 'required|array|min:1|max:500',
            'items.*.inventory_item_id' => $itemIdRule,
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.vat_rate' => 'nullable|numeric|min:0|max:100',
            'items.*.discount_rate' => 'nullable|numeric|min:0',
            'items.*.discount_amount' => 'nullable|numeric|min:0',
            'subtotal' => 'nullable|numeric|min:0',
            'vat_amount' => 'nullable|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'total_amount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:1000',
            'terms_conditions' => 'nullable|string|max:2000',
            'attachment' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ];
    }

    private function proformaLinePayload(SalesProforma $proforma): array
    {
        return $proforma->items->map(function ($item) {
            return [
                'inventory_item_id' => $item->inventory_item_id,
                'item_name' => $item->item_name,
                'item_code' => $item->item_code,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'vat_type' => $item->vat_type,
                'vat_rate' => $item->vat_rate,
                'vat_amount' => $item->vat_amount,
                'discount_type' => $item->discount_type,
                'discount_rate' => $item->discount_rate,
                'discount_amount' => $item->discount_amount,
                'line_total' => $item->line_total,
            ];
        })->all();
    }

    private function dispatchProformaItemsJob(SalesProforma $proforma, array $items, float $taxAmount, float $headerDiscount): void
    {
        $payloadPath = 'sales-proforma-jobs/' . $proforma->id . '_' . uniqid('', true) . '.json';
        Storage::disk('local')->put($payloadPath, json_encode(array_values($items)));

        Cache::put(ProcessSalesProformaItemsJob::cacheKey($proforma->id), [
            'status' => 'queued',
            'expected' => count($items),
            'processed' => 0,
            'message' => 'Queued for background processing…',
            'updated_at' => now()->toIso8601String(),
        ], now()->addHours(2));

        ProcessSalesProformaItemsJob::dispatch(
            $proforma->id,
            $payloadPath,
            $taxAmount,
            $headerDiscount,
            count($items)
        );

        QueueWorkerStarter::kick('sales-proforma');
    }

    /**
     * Poll background item sync status for large proformas.
     */
    public function itemsSyncStatus(string $id)
    {
        $user = Auth::user();
        $decodedId = Hashids::decode($id)[0] ?? null;
        if (!$decodedId) {
            abort(404);
        }

        $proforma = $this->scopedProformaQuery($user)
            ->findOrFail($decodedId);

        $jobState = Cache::get(ProcessSalesProformaItemsJob::cacheKey($proforma->id), [
            'status' => 'unknown',
            'expected' => 0,
            'processed' => $proforma->items()->count(),
            'message' => null,
        ]);

        $itemsCount = $proforma->items()->count();
        if (($jobState['status'] ?? '') === 'unknown' && $itemsCount > 0) {
            $jobState['status'] = 'completed';
            $jobState['processed'] = $itemsCount;
        }

        return response()->json([
            'success' => true,
            'proforma_id' => $proforma->id,
            'items_count' => $itemsCount,
            'subtotal' => $proforma->subtotal,
            'vat_amount' => $proforma->vat_amount,
            'total_amount' => $proforma->total_amount,
            'job' => $jobState,
        ]);
    }

    private function syncProformaItems(SalesProforma $proforma, array $items, $taxAmount = 0, $headerDiscount = 0): array
    {
        return app(SalesProformaItemSyncService::class)->sync($proforma, $items, $taxAmount, $headerDiscount);
    }

    /**
     * Generate invoice number
     */
    private function generateInvoiceNumber()
    {
        // TODO: Implement when SalesInvoice model is created
        return 'INV-' . date('Ymd') . '000001';
    }

    /**
     * Generate cash sale number
     */
    private function generateCashSaleNumber()
    {
        // TODO: Implement when CashSale model is created
        return 'CS-' . date('Ymd') . '000001';
    }

    /**
     * Export Proforma to PDF
     */
    public function exportPdf(string $id)
    {
        $user = Auth::user();
        $decodedId = \Vinkla\Hashids\Facades\Hashids::decode($id)[0] ?? null;
        if (!$decodedId) abort(404);

        $proforma = SalesProforma::with(['customer', 'items', 'createdBy'])
            ->where('company_id', $user->company_id)
            ->when($user->branch_id, fn($q)=>$q->where('branch_id', $user->branch_id))
            ->findOrFail($decodedId);

        $company = \App\Models\Company::find($user->company_id);
        $branch = $user->branch_id ? \App\Models\Branch::find($user->branch_id) : null;

        $pdf = \PDF::loadView('sales.proformas.export-pdf', compact('proforma', 'company', 'branch'));
        $filename = $proforma->proforma_number . '.pdf';
        return $pdf->download($filename);
    }
}
