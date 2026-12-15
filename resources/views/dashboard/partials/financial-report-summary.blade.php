        <div class="row">
            <div class="col-12">
                <div class="card radius-10 border-0 shadow-sm">
                    <div class="card-header bg-transparent border-0">
                        <div class="d-flex align-items-center">
                            <div class="flex-grow-1">
                                <h5 class="mb-0 text-dark"><i class="bx bx-bar-chart me-2"></i>FINANCIAL REPORT SUMMARY</h5>
                                <small class="text-muted">
                                    Comprehensive financial overview as of {{ date('d-m-Y') }}
                                    @php
                                        $currentBranchName = null;
                                        if (!empty($selectedBranchId)) {
                                            $currentBranchName = optional($branches->firstWhere('id', $selectedBranchId))->name;
                                        }
                                    @endphp
                                    — {{ $currentBranchName ? ('Branch: ' . $currentBranchName) : 'All Branches' }}
                                </small>
                            </div>
                        </div>
                    </div>
                    <div class="card-body p-4">
                        <div class="row">
                            <!-- Balance Sheet Section -->
                            <div class="col-md-6">
                                <div class="financial-section">
                                    <div class="section-header bg-light p-3 rounded-top">
                                        <h4 class="mb-0 text-dark"><i class="bx bx-balance me-2"></i>BALANCE SHEET</h4>
                                        <small class="text-muted">As of {{ date('d-m-Y') }} vs {{ $previousYearData['year'] }}</small>
                                    </div>

                                    <!-- Assets Section -->
                                    <div class="section-content border rounded-bottom">
                                        <div class="section-title bg-light p-2 border-bottom">
                                            <h6 class="mb-0 text-dark"><i class="bx bx-trending-up me-1"></i>ASSETS</h6>
                                        </div>
                                        <div class="table-responsive">
                                            <table class="table table-striped table-hover mb-0" id="assets-table">
                                                <thead class="table-light">
                                                    <tr>
                                                        <th>Account</th>
                                                        <th class="text-end">Current Year</th>
                                                        <th class="text-end">Previous Year</th>
                                                        <th class="text-end">Change</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @php $sumAsset = 0; $sumAssetPrev = 0; @endphp
                                                    @foreach($financialReportData['chartAccountsAssets'] as $mainGroupName => $mainGroup)
                                                    @php 
                                                        $prevMainGroup = $previousYearData['chartAccountsAssets'][$mainGroupName] ?? null;
                                                        $prevMainGroupTotal = $prevMainGroup['total'] ?? 0;
                                                        $currentMainGroupTotal = $mainGroup['total'] ?? 0;
                                                    @endphp
                                                    @if($currentMainGroupTotal != 0 || $prevMainGroupTotal != 0)
                                                    @php 
                                                        $mainGroupId = 'asset-' . Str::slug($mainGroupName); 
                                                        $mainGroupChange = $currentMainGroupTotal - $prevMainGroupTotal;
                                                    @endphp
                                                    <tr class="table-primary parent-row clickable" data-bs-toggle="collapse" data-bs-target=".{{ $mainGroupId }}" aria-expanded="true">
                                                        <td class="fw-bold text-dark">
                                                            <i class="bx bx-chevron-down me-1 transition-icon"></i>
                                                            <i class="bx bx-folder me-1"></i>{{ $mainGroupName }}
                                                        </td>
                                                        <td class="text-end fw-bold text-dark">{{ number_format($currentMainGroupTotal, 2) }}</td>
                                                        <td class="text-end fw-bold text-dark">{{ number_format($prevMainGroupTotal, 2) }}</td>
                                                        <td class="text-end fw-bold text-dark">
                                                            {{ $mainGroupChange >= 0 ? '+' : '' }}{{ number_format($mainGroupChange, 2) }}
                                                        </td>
                                                    </tr>
                                                    @if(isset($mainGroup['fslis']))
                                                        @foreach($mainGroup['fslis'] as $fsliName => $fsli)
                                                        @php 
                                                            $prevFsli = $prevMainGroup['fslis'][$fsliName] ?? null;
                                                            $prevFsliTotal = $prevFsli['total'] ?? 0;
                                                            $currentFsliTotal = $fsli['total'] ?? 0;
                                                        @endphp
                                                        @if($currentFsliTotal != 0 || $prevFsliTotal != 0)
                                                        @php 
                                                            $fsliId = 'fsli-asset-' . Str::slug($fsliName); 
                                                            $fsliChange = $currentFsliTotal - $prevFsliTotal;
                                                        @endphp
                                                        <tr class="table-light collapse show {{ $mainGroupId }} fsli-row clickable" data-bs-toggle="collapse" data-bs-target=".{{ $fsliId }}" aria-expanded="false">
                                                            <td class="ps-4 fw-medium text-dark">
                                                                <i class="bx bx-chevron-right me-1 transition-icon"></i>
                                                                {{ $fsliName }}
                                                            </td>
                                                            <td class="text-end fw-medium text-dark">{{ number_format($currentFsliTotal, 2) }}</td>
                                                            <td class="text-end fw-medium text-dark">{{ number_format($prevFsliTotal, 2) }}</td>
                                                            <td class="text-end fw-medium text-dark">
                                                                {{ $fsliChange >= 0 ? '+' : '' }}{{ number_format($fsliChange, 2) }}
                                                            </td>
                                                        </tr>
                                                        @if(isset($fsli['accounts']))
                                                            @foreach($fsli['accounts'] as $chartAccountAsset)
                                                                @include('partials.dashboard-account-row', [
                                                                    'account' => $chartAccountAsset,
                                                                    'mainGroupName' => $mainGroupName,
                                                                    'fsliName' => $fsliName,
                                                                    'fsliId' => $fsliId,
                                                                    'previousYearData' => $previousYearData['chartAccountsAssets'],
                                                                    'depth' => 0
                                                                ])
                                                            @endforeach
                                                        @endif
                                                        @endif
                                                        @endforeach
                                                    @endif
                                                    @endif
                                                    @endforeach
                                                    @php 
                                                        $sumAsset = collect($financialReportData['chartAccountsAssets'])->sum('total');
                                                        $sumAssetPrev = collect($previousYearData['chartAccountsAssets'])->sum('total');
                                                    @endphp
                                                    <tr class="table-secondary fw-bold">
                                                        <td>TOTAL ASSETS</td>
                                                        <td class="text-end">{{ number_format($sumAsset,2) }}</td>
                                                        <td class="text-end">{{ number_format($sumAssetPrev,2) }}</td>
                                                        <td class="text-end">
                                                            @php $assetChange = $sumAsset - $sumAssetPrev; @endphp
                                                                {{ $assetChange >= 0 ? '+' : '' }}{{ number_format($assetChange,2) }}
                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>

                                        <!-- Equity Section -->
                                        <div class="section-title bg-light p-2 border-bottom mt-3">
                                            <h6 class="mb-0 text-dark"><i class="bx bx-user me-1"></i>EQUITY</h6>
                                        </div>
                                        <div class="table-responsive">
                                            <table class="table table-sm mb-0 table-hover" id="equity-table">
                                                <thead class="table-light">
                                                    <tr>
                                                        <th>Account</th>
                                                        <th class="text-end">Current Year</th>
                                                        <th class="text-end">Previous Year</th>
                                                        <th class="text-end">Change</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @php $sumEquity = 0; $sumEquityPrev = 0; @endphp
                                                    @foreach($financialReportData['chartAccountsEquitys'] as $mainGroupName => $mainGroup)
                                                    @php 
                                                        $prevMainGroup = $previousYearData['chartAccountsEquitys'][$mainGroupName] ?? null;
                                                        $prevMainGroupTotal = $prevMainGroup['total'] ?? 0;
                                                        $currentMainGroupTotal = $mainGroup['total'] ?? 0;
                                                    @endphp
                                                    @if($currentMainGroupTotal != 0 || $prevMainGroupTotal != 0)
                                                    @php 
                                                        $mainGroupId = 'equity-' . Str::slug($mainGroupName); 
                                                        $mainGroupChange = $currentMainGroupTotal - $prevMainGroupTotal;
                                                    @endphp
                                                    <tr class="table-primary parent-row clickable" data-bs-toggle="collapse" data-bs-target=".{{ $mainGroupId }}" aria-expanded="true">
                                                        <td class="fw-bold text-dark">
                                                            <i class="bx bx-chevron-down me-1 transition-icon"></i>
                                                            <i class="bx bx-folder me-1"></i>{{ $mainGroupName }}
                                                        </td>
                                                        <td class="text-end fw-bold text-dark">{{ number_format($currentMainGroupTotal, 2) }}</td>
                                                        <td class="text-end fw-bold text-dark">{{ number_format($prevMainGroupTotal, 2) }}</td>
                                                        <td class="text-end fw-bold text-dark">
                                                            {{ $mainGroupChange >= 0 ? '+' : '' }}{{ number_format($mainGroupChange, 2) }}
                                                        </td>
                                                    </tr>
                                                    @if(isset($mainGroup['fslis']))
                                                        @foreach($mainGroup['fslis'] as $fsliName => $fsli)
                                                        @php 
                                                            $prevFsli = $prevMainGroup['fslis'][$fsliName] ?? null;
                                                            $prevFsliTotal = $prevFsli['total'] ?? 0;
                                                            $currentFsliTotal = $fsli['total'] ?? 0;
                                                        @endphp
                                                        @if($currentFsliTotal != 0 || $prevFsliTotal != 0)
                                                        @php 
                                                            $fsliId = 'fsli-equity-' . Str::slug($fsliName); 
                                                            $fsliChange = $currentFsliTotal - $prevFsliTotal;
                                                        @endphp
                                                        <tr class="table-light collapse show {{ $mainGroupId }} fsli-row clickable" data-bs-toggle="collapse" data-bs-target=".{{ $fsliId }}" aria-expanded="false">
                                                            <td class="ps-4 fw-medium text-dark">
                                                                <i class="bx bx-chevron-right me-1 transition-icon"></i>
                                                                {{ $fsliName }}
                                                            </td>
                                                            <td class="text-end fw-medium text-dark">{{ number_format($currentFsliTotal, 2) }}</td>
                                                            <td class="text-end fw-medium text-dark">{{ number_format($prevFsliTotal, 2) }}</td>
                                                            <td class="text-end fw-medium text-dark">
                                                                {{ $fsliChange >= 0 ? '+' : '' }}{{ number_format($fsliChange, 2) }}
                                                            </td>
                                                        </tr>
                                                        @if(isset($fsli['accounts']))
                                                            @foreach($fsli['accounts'] as $chartAccountEquity)
                                                                @include('partials.dashboard-account-row', [
                                                                    'account' => $chartAccountEquity,
                                                                    'mainGroupName' => $mainGroupName,
                                                                    'fsliName' => $fsliName,
                                                                    'fsliId' => $fsliId,
                                                                    'previousYearData' => $previousYearData['chartAccountsEquitys'],
                                                                    'depth' => 0
                                                                ])
                                                            @endforeach
                                                        @endif
                                                        @endif
                                                        @endforeach
                                                    @endif
                                                    @endif
                                                    @endforeach
                                                    @php 
                                                        $sumEquity = collect($financialReportData['chartAccountsEquitys'])->sum('total');
                                                        $sumEquityPrev = collect($previousYearData['chartAccountsEquitys'])->sum('total');
                                                    @endphp
                                                    <tr class="table-info">
                                                        <td>Profit And Loss (YTD)</td>
                                                        <td class="text-end fw-bold">{{ number_format($cumulativeProfitLoss ?? 0,2) }}</td>
                                                        <td class="text-end text-dark">{{ number_format($previousYearData['profitLoss'],2) }}</td>
                                                        <td class="text-end">
                                                            @php $profitChange = ($cumulativeProfitLoss ?? 0) - $previousYearData['profitLoss']; @endphp
                                                                {{ $profitChange >= 0 ? '+' : '' }}{{ number_format($profitChange,2) }}
                                                        </td>
                                                    </tr>
                                                    <tr class="table-secondary fw-bold">
                                                        <td>TOTAL EQUITY</td>
                                                        <td class="text-end">{{ number_format($sumEquity + ($cumulativeProfitLoss ?? 0),2) }}</td>
                                                        <td class="text-end">{{ number_format($sumEquityPrev + $previousYearData['profitLoss'],2) }}</td>
                                                        <td class="text-end">
                                                            @php $equityChange = ($sumEquity + ($cumulativeProfitLoss ?? 0)) - ($sumEquityPrev + $previousYearData['profitLoss']); @endphp
                                                                {{ $equityChange >= 0 ? '+' : '' }}{{ number_format($equityChange,2) }}
                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>

                                        <!-- Liabilities Section -->
                                        <div class="section-title bg-light p-2 border-bottom mt-3">
                                            <h6 class="mb-0 text-dark"><i class="bx bx-trending-down me-1"></i>LIABILITIES</h6>
                                        </div>
                                        <div class="table-responsive">
                                            <table class="table table-sm mb-0 table-hover" id="liabilities-table">
                                                <thead class="table-light">
                                                    <tr>
                                                        <th>Account</th>
                                                        <th class="text-end">Current Year</th>
                                                        <th class="text-end">Previous Year</th>
                                                        <th class="text-end">Change</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @foreach($financialReportData['chartAccountsLiabilities'] as $mainGroupName => $mainGroup)
                                                    @php 
                                                        $prevMainGroup = $previousYearData['chartAccountsLiabilities'][$mainGroupName] ?? null;
                                                        $prevMainGroupTotal = $prevMainGroup['total'] ?? 0;
                                                        $currentMainGroupTotal = $mainGroup['total'] ?? 0;
                                                    @endphp
                                                    @if($currentMainGroupTotal != 0 || $prevMainGroupTotal != 0)
                                                    @php 
                                                        $mainGroupId = 'liability-' . Str::slug($mainGroupName); 
                                                        $mainGroupChange = $currentMainGroupTotal - $prevMainGroupTotal;
                                                    @endphp
                                                    <tr class="table-primary parent-row clickable" data-bs-toggle="collapse" data-bs-target=".{{ $mainGroupId }}" aria-expanded="true">
                                                        <td class="fw-bold text-dark">
                                                            <i class="bx bx-chevron-down me-1 transition-icon"></i>
                                                            <i class="bx bx-folder me-1"></i>{{ $mainGroupName }}
                                                        </td>
                                                        <td class="text-end fw-bold text-dark">{{ number_format($currentMainGroupTotal, 2) }}</td>
                                                        <td class="text-end fw-bold text-dark">{{ number_format($prevMainGroupTotal, 2) }}</td>
                                                        <td class="text-end fw-bold text-dark">
                                                            {{ $mainGroupChange >= 0 ? '+' : '' }}{{ number_format($mainGroupChange, 2) }}
                                                        </td>
                                                    </tr>
                                                    @if(isset($mainGroup['fslis']))
                                                        @foreach($mainGroup['fslis'] as $fsliName => $fsli)
                                                        @php 
                                                            $prevFsli = $prevMainGroup['fslis'][$fsliName] ?? null;
                                                            $prevFsliTotal = $prevFsli['total'] ?? 0;
                                                            $currentFsliTotal = $fsli['total'] ?? 0;
                                                        @endphp
                                                        @if($currentFsliTotal != 0 || $prevFsliTotal != 0)
                                                        @php 
                                                            $fsliId = 'fsli-liability-' . Str::slug($fsliName); 
                                                            $fsliChange = $currentFsliTotal - $prevFsliTotal;
                                                        @endphp
                                                        <tr class="table-light collapse show {{ $mainGroupId }} fsli-row clickable" data-bs-toggle="collapse" data-bs-target=".{{ $fsliId }}" aria-expanded="false">
                                                            <td class="ps-4 fw-medium text-dark">
                                                                <i class="bx bx-chevron-right me-1 transition-icon"></i>
                                                                {{ $fsliName }}
                                                            </td>
                                                            <td class="text-end fw-medium text-dark">{{ number_format($currentFsliTotal, 2) }}</td>
                                                            <td class="text-end fw-medium text-dark">{{ number_format($prevFsliTotal, 2) }}</td>
                                                            <td class="text-end fw-medium text-dark">
                                                                {{ $fsliChange >= 0 ? '+' : '' }}{{ number_format($fsliChange, 2) }}
                                                            </td>
                                                        </tr>
                                                        @if(isset($fsli['accounts']))
                                                            @foreach($fsli['accounts'] as $chartAccountLiability)
                                                                @include('partials.dashboard-account-row', [
                                                                    'account' => $chartAccountLiability,
                                                                    'mainGroupName' => $mainGroupName,
                                                                    'fsliName' => $fsliName,
                                                                    'fsliId' => $fsliId,
                                                                    'previousYearData' => $previousYearData['chartAccountsLiabilities'],
                                                                    'depth' => 0
                                                                ])
                                                            @endforeach
                                                        @endif
                                                        @endif
                                                        @endforeach
                                                    @endif
                                                    @endif
                                                    @endforeach
                                                    @php 
                                                        $sumLiability = collect($financialReportData['chartAccountsLiabilities'])->sum('total');
                                                        $sumLiabilityPrev = collect($previousYearData['chartAccountsLiabilities'])->sum('total');
                                                    @endphp
                                                    <tr class="fw-bold">
                                                        <td>TOTAL LIABILITIES</td>
                                                        <td class="text-end">{{ number_format($sumLiability,2) }}</td>
                                                        <td class="text-end">{{ number_format($sumLiabilityPrev, 2) }}</td>
                                                        <td class="text-end">
                                                            @php $liabilityChange = $sumLiability - $sumLiabilityPrev; @endphp
                                                                {{ $liabilityChange >= 0 ? '+' : '' }}{{ number_format(abs($liabilityChange),2) }}
                                                        </td>
                                                    </tr>
                                                    <tr class="table-secondary fw-bold">
                                                        <td>TOTAL EQUITY & LIABILITY</td>
                                                        <td class="text-end">{{ number_format($sumLiability + $sumEquity + ($cumulativeProfitLoss ?? 0),2) }}</td>
                                                        <td class="text-end">{{ number_format($sumLiabilityPrev + $sumEquityPrev + $previousYearData['profitLoss'],2) }}</td>
                                                        <td class="text-end">
                                                            @php $totalChange = ($sumLiability + $sumEquity + ($cumulativeProfitLoss ?? 0)) - ($sumLiabilityPrev + $sumEquityPrev + $previousYearData['profitLoss']); @endphp
                                                                {{ $totalChange >= 0 ? '+' : '' }}{{ number_format($totalChange,2) }}

                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Profit & Loss Section -->
                            <div class="col-md-6">
                                <div class="financial-section">
                                    <div class="section-header bg-light p-3 rounded-top">
                                        <h4 class="mb-0 text-dark"><i class="bx bx-line-chart me-2"></i>PROFIT & LOSS STATEMENT</h4>
                                        <small class="text-muted">From 01-01-{{date('Y')}} to {{ date('d-m-Y') }} vs {{ $previousYearData['year'] }}</small>
                                    </div>

                                    <div class="section-content border rounded-bottom">
                                        <!-- Revenue Section -->
                                        <div class="section-title bg-light p-2 border-bottom">
                                            <h6 class="mb-0 text-dark"><i class="bx bx-trending-up me-1"></i>INCOME</h6>
                                        </div>
                                        <div class="table-responsive">
                                            <table class="table table-striped">
                                                <thead class="table-secondary">
                                                    <tr>
                                                        <th>Account</th>
                                                        <th class="text-end">Current Year</th>
                                                        <th class="text-end">Previous Year</th>
                                                        <th class="text-end">Change</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @php 
                                                        $sumRevenue = collect($financialReportData['chartAccountsRevenues'])->sum('total');
                                                        $sumRevenuePrev = collect($previousYearData['chartAccountsRevenues'])->sum('total');
                                                    @endphp
                                                    @foreach($financialReportData['chartAccountsRevenues'] as $mainGroupName => $mainGroup)
                                                    @php 
                                                        $prevMainGroup = $previousYearData['chartAccountsRevenues'][$mainGroupName] ?? null;
                                                        $prevMainGroupTotal = $prevMainGroup['total'] ?? 0;
                                                        $currentMainGroupTotal = $mainGroup['total'] ?? 0;
                                                    @endphp
                                                    @if($currentMainGroupTotal != 0 || $prevMainGroupTotal != 0)
                                                    @php 
                                                        $mainGroupId = 'income-' . Str::slug($mainGroupName); 
                                                        $mainGroupChange = $currentMainGroupTotal - $prevMainGroupTotal;
                                                    @endphp
                                                    <tr class="table-primary parent-row clickable" data-bs-toggle="collapse" data-bs-target=".{{ $mainGroupId }}" aria-expanded="true">
                                                        <td class="fw-bold text-dark">
                                                            <i class="bx bx-chevron-down me-1 transition-icon"></i>
                                                            <i class="bx bx-folder me-1"></i>{{ $mainGroupName }}
                                                        </td>
                                                        <td class="text-end fw-bold text-dark">{{ number_format($currentMainGroupTotal, 2) }}</td>
                                                        <td class="text-end fw-bold text-dark">{{ number_format($prevMainGroupTotal, 2) }}</td>
                                                        <td class="text-end fw-bold text-dark">
                                                            {{ $mainGroupChange >= 0 ? '+' : '' }}{{ number_format($mainGroupChange, 2) }}
                                                        </td>
                                                    </tr>
                                                    @foreach($mainGroup['fslis'] as $fsliName => $fsli)
                                                        @php 
                                                            $prevFsli = $prevMainGroup['fslis'][$fsliName] ?? null;
                                                            $prevFsliTotal = $prevFsli['total'] ?? 0;
                                                        $currentFsliTotal = $fsli['total'] ?? 0;
                                                    @endphp
                                                    @if($currentFsliTotal != 0 || $prevFsliTotal != 0)
                                                        @php 
                                                            $fsliId = 'fsli-income-' . Str::slug($fsliName); 
                                                            $fsliChange = $currentFsliTotal - $prevFsliTotal;
                                                        @endphp
                                                        <tr class="table-light collapse show {{ $mainGroupId }} fsli-row clickable" data-bs-toggle="collapse" data-bs-target=".{{ $fsliId }}" aria-expanded="false">
                                                            <td class="ps-4 fw-medium text-dark">
                                                                <i class="bx bx-chevron-right me-1 transition-icon"></i>
                                                                {{ $fsliName }}
                                                            </td>
                                                            <td class="text-end fw-medium text-dark">{{ number_format($currentFsliTotal, 2) }}</td>
                                                            <td class="text-end fw-medium text-dark">{{ number_format($prevFsliTotal, 2) }}</td>
                                                            <td class="text-end fw-medium text-dark">
                                                                {{ $fsliChange >= 0 ? '+' : '' }}{{ number_format($fsliChange, 2) }}
                                                            </td>
                                                        </tr>
                                                        @if(isset($fsli['accounts']))
                                                            @foreach($fsli['accounts'] as $chartAccountRevenue)
                                                                @include('partials.dashboard-account-row', [
                                                                    'account' => $chartAccountRevenue,
                                                                    'mainGroupName' => $mainGroupName,
                                                                    'fsliName' => $fsliName,
                                                                    'fsliId' => $fsliId,
                                                                    'previousYearData' => $previousYearData['chartAccountsRevenues'],
                                                                    'depth' => 0
                                                                ])
                                                            @endforeach
                                                        @endif
                                                        @endif
                                                        @endforeach
                                                    @endif
                                                    @endforeach
                                                    <tr class="fw-bold">
                                                        <td>TOTAL INCOME</td>
                                                        <td class="text-end">{{ number_format($sumRevenue,2) }}</td>
                                                        <td class="text-end">{{ number_format($sumRevenuePrev,2) }}</td>
                                                        <td class="text-end">
                                                            @php $revenueChange = $sumRevenue - $sumRevenuePrev; @endphp

                                                                {{ $revenueChange >= 0 ? '+' : '' }}{{ number_format($revenueChange,2) }}

                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>

                                        <!-- Expenses Section -->
                                        <div class="section-title bg-light p-2 border-bottom mt-3">
                                            <h6 class="mb-0 text-dark"><i class="bx bx-trending-down me-1"></i>EXPENSES</h6>
                                        </div>
                                        <div class="table-responsive">
                                            <table class="table table-striped">
                                                <thead>
                                                    <tr>
                                                        <th>Account</th>
                                                        <th class="text-end">Current Year</th>
                                                        <th class="text-end">Previous Year</th>
                                                        <th class="text-end">Change</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @php 
                                                        $sumExpense = collect($financialReportData['chartAccountsExpense'])->sum('total');
                                                        $sumExpensePrev = collect($previousYearData['chartAccountsExpense'])->sum('total');
                                                    @endphp
                                                    @foreach($financialReportData['chartAccountsExpense'] as $mainGroupName => $mainGroup)
                                                    @php 
                                                        $prevMainGroup = $previousYearData['chartAccountsExpense'][$mainGroupName] ?? null;
                                                        $prevMainGroupTotal = $prevMainGroup['total'] ?? 0;
                                                        $currentMainGroupTotal = $mainGroup['total'] ?? 0;
                                                    @endphp
                                                    @if($currentMainGroupTotal != 0 || $prevMainGroupTotal != 0)
                                                    @php 
                                                        $mainGroupId = 'expense-' . Str::slug($mainGroupName); 
                                                        $mainGroupChange = $currentMainGroupTotal - $prevMainGroupTotal;
                                                    @endphp
                                                    <tr class="table-primary parent-row clickable" data-bs-toggle="collapse" data-bs-target=".{{ $mainGroupId }}" aria-expanded="true">
                                                        <td class="fw-bold text-dark">
                                                            <i class="bx bx-chevron-down me-1 transition-icon"></i>
                                                            <i class="bx bx-folder me-1"></i>{{ $mainGroupName }}
                                                        </td>
                                                        <td class="text-end fw-bold text-dark">{{ number_format($currentMainGroupTotal, 2) }}</td>
                                                        <td class="text-end fw-bold text-dark">{{ number_format($prevMainGroupTotal, 2) }}</td>
                                                        <td class="text-end fw-bold text-dark">
                                                            {{ $mainGroupChange >= 0 ? '+' : '' }}{{ number_format($mainGroupChange, 2) }}
                                                        </td>
                                                    </tr>
                                                    @foreach($mainGroup['fslis'] as $fsliName => $fsli)
                                                        @php 
                                                            $prevFsli = $prevMainGroup['fslis'][$fsliName] ?? null;
                                                            $prevFsliTotal = $prevFsli['total'] ?? 0;
                                                        $currentFsliTotal = $fsli['total'] ?? 0;
                                                    @endphp
                                                    @if($currentFsliTotal != 0 || $prevFsliTotal != 0)
                                                        @php 
                                                            $fsliId = 'fsli-expense-' . Str::slug($fsliName); 
                                                            $fsliChange = $currentFsliTotal - $prevFsliTotal;
                                                        @endphp
                                                        <tr class="table-light collapse show {{ $mainGroupId }} fsli-row clickable" data-bs-toggle="collapse" data-bs-target=".{{ $fsliId }}" aria-expanded="false">
                                                            <td class="ps-4 fw-medium text-dark">
                                                                <i class="bx bx-chevron-right me-1 transition-icon"></i>
                                                                {{ $fsliName }}
                                                            </td>
                                                            <td class="text-end fw-medium text-dark">{{ number_format($currentFsliTotal, 2) }}</td>
                                                            <td class="text-end fw-medium text-dark">{{ number_format($prevFsliTotal, 2) }}</td>
                                                            <td class="text-end fw-medium text-dark">
                                                                {{ $fsliChange >= 0 ? '+' : '' }}{{ number_format($fsliChange, 2) }}
                                                            </td>
                                                        </tr>
                                                        @if(isset($fsli['accounts']))
                                                            @foreach($fsli['accounts'] as $chartAccountExpense)
                                                                @include('partials.dashboard-account-row', [
                                                                    'account' => $chartAccountExpense,
                                                                    'mainGroupName' => $mainGroupName,
                                                                    'fsliName' => $fsliName,
                                                                    'fsliId' => $fsliId,
                                                                    'parentClasses' => $mainGroupId,
                                                                    'previousYearData' => $previousYearData['chartAccountsExpense'],
                                                                    'depth' => 0
                                                                ])
                                                            @endforeach
                                                        @endif
                                                        @endif
                                                        @endforeach
                                                    @endif
                                                    @endforeach
                                                    <tr class="table-secondary fw-bold">
                                                        <td>TOTAL EXPENSES</td>
                                                        <td class="text-end">{{ number_format($sumExpense,2) }}</td>
                                                        <td class="text-end">{{ number_format($sumExpensePrev,2) }}</td>
                                                        <td class="text-end">
                                                            @php $expenseChange = $sumExpense - $sumExpensePrev; @endphp

                                                                {{ $expenseChange >= 0 ? '+' : '' }}{{ number_format($expenseChange,2) }}

                                                        </td>
                                                    </tr>
                                                    <tr class="table-secondary">
                                                        <td>NET PROFIT/LOSS</td>
                                                        <td class="text-end">{{ number_format($sumRevenue - $sumExpense,2) }}</td>
                                                        <td class="text-end">{{ number_format($sumRevenuePrev - $sumExpensePrev,2) }}</td>
                                                        <td class="text-end">
                                                            @php $netProfitChange = ($sumRevenue - $sumExpense) - ($sumRevenuePrev - $sumExpensePrev); @endphp

                                                                {{ $netProfitChange >= 0 ? '+' : '' }}{{ number_format($netProfitChange,2) }}

                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
