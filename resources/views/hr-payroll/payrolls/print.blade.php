<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payroll Slip - {{ $employee->employee->full_name ?? $employee->employee_name ?? 'N/A' }}</title>
    <link rel="icon" href="{{ asset('logo.jpeg') }}" type="image/jpeg" />
    <style>
        @php
            $docPageSize = \App\Models\SystemSetting::getValue('document_page_size', 'A5');
            $docOrientation = \App\Models\SystemSetting::getValue('document_orientation', 'portrait');
            $docMarginTop = \App\Models\SystemSetting::getValue('document_margin_top', '1.4cm');
            $docMarginRight = \App\Models\SystemSetting::getValue('document_margin_right', '1.4cm');
            $docMarginBottom = \App\Models\SystemSetting::getValue('document_margin_bottom', '1.4cm');
            $docMarginLeft = \App\Models\SystemSetting::getValue('document_margin_left', '1.4cm');
            $docFontFamily = \App\Models\SystemSetting::getValue('document_font_family', 'DejaVu Sans');
            $docLineHeight = \App\Models\SystemSetting::getValue('document_line_height', '1.4');
            $pageSizeCss = $docPageSize . ' ' . $docOrientation;
            $periodLabel = ($payroll->month_name ?? \Carbon\Carbon::parse($payroll->period_end ?? now())->format('F')) . ' ' . ($payroll->year ?? \Carbon\Carbon::parse($payroll->period_end ?? now())->format('Y'));
            $employeeName = $employee->employee->full_name ?? $employee->employee_name ?? 'N/A';
            $employeeNumber = $employee->employee->employee_number ?? $employee->employee_number ?? 'N/A';
            $departmentName = $employee->employee->department->name ?? 'N/A';
            $positionTitle = $employee->employee->position->title ?? $employee->designation ?? 'N/A';
        @endphp
        @page {
            size: {{ $pageSizeCss }};
            margin: 0;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        :root {
            --jf-navy: #183060;
            --jf-navy-dark: #102448;
            --jf-gold: #a07830;
            --jf-gold-soft: #f4ead2;
            --jf-cream: #f7f3ea;
            --jf-line: #d9d0bf;
            --jf-text: #1c2430;
            --jf-muted: #5c6570;
        }

        html, body {
            background: #ece7dc;
            color: var(--jf-text);
            font-family: '{{ $docFontFamily }}', "Segoe UI", Arial, sans-serif;
            line-height: {{ $docLineHeight }};
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        body {
            min-height: 100vh;
            padding: 18px 12px 28px;
        }

        .screen-bar {
            max-width: 820px;
            margin: 0 auto 12px;
            display: flex;
            justify-content: flex-end;
        }

        .screen-bar button {
            background: var(--jf-navy);
            color: #fff;
            border: 0;
            border-bottom: 3px solid var(--jf-gold);
            padding: 8px 16px;
            font-size: 13px;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            cursor: pointer;
        }

        .sheet {
            max-width: 820px;
            margin: 0 auto;
            background: #fff;
            border-top: 8px solid var(--jf-navy);
            box-shadow: 0 10px 28px rgba(24, 48, 96, 0.14);
            padding: 22px 26px 18px;
        }

        .letterhead {
            display: flex;
            align-items: center;
            gap: 16px;
        }

        .letterhead img {
            width: 78px;
            height: 78px;
            object-fit: contain;
        }

        .letterhead-copy {
            flex: 1;
            text-align: right;
        }

        .company-name {
            color: var(--jf-navy);
            font-size: 20px;
            font-weight: 800;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }

        .company-details {
            margin-top: 4px;
            color: var(--jf-muted);
            font-size: 11px;
            line-height: 1.45;
        }

        .gold-rule {
            height: 4px;
            margin: 12px 0 14px;
            background: var(--jf-gold);
        }

        .doc-head {
            text-align: center;
            margin-bottom: 14px;
        }

        .doc-kicker {
            color: var(--jf-gold);
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.18em;
            text-transform: uppercase;
        }

        .doc-title {
            color: var(--jf-navy);
            font-size: 18px;
            font-weight: 800;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            margin-top: 2px;
        }

        .doc-period {
            display: inline-block;
            margin-top: 6px;
            background: var(--jf-navy);
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            padding: 4px 12px;
        }

        .meta {
            display: flex;
            gap: 12px;
            margin-bottom: 14px;
        }

        .meta-card {
            flex: 1;
            border: 1px solid var(--jf-line);
            background: var(--jf-cream);
        }

        .meta-card h2 {
            background: var(--jf-navy);
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            padding: 6px 10px;
        }

        .meta-row {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            padding: 5px 10px;
            border-top: 1px solid #eadfcb;
            font-size: 11px;
        }

        .meta-row span:first-child {
            color: var(--jf-gold);
            font-weight: 700;
            white-space: nowrap;
        }

        .meta-row span:last-child {
            color: var(--jf-navy);
            font-weight: 600;
            text-align: right;
        }

        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
        }

        .items-table th,
        .items-table td {
            border: 1px solid var(--jf-navy);
            padding: 6px 8px;
            font-size: 11px;
            vertical-align: middle;
        }

        .items-table th {
            background: var(--jf-navy);
            color: #fff;
            font-weight: 700;
            text-align: center;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }

        .items-table tbody tr:nth-child(even) td {
            background: var(--jf-cream);
        }

        .items-table tfoot td {
            background: var(--jf-gold-soft);
            color: var(--jf-navy);
            font-weight: 800;
        }

        .text-right {
            text-align: right;
        }

        .contrib {
            margin-bottom: 12px;
            border: 1px solid var(--jf-navy);
        }

        .contrib h2 {
            background: var(--jf-navy);
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            padding: 6px 10px;
        }

        .contrib table {
            width: 100%;
            border-collapse: collapse;
        }

        .contrib td {
            padding: 5px 10px;
            font-size: 11px;
            border-top: 1px solid var(--jf-line);
        }

        .contrib tr.total td {
            background: var(--jf-gold-soft);
            color: var(--jf-navy);
            font-weight: 800;
        }

        .summary {
            display: flex;
            gap: 8px;
            margin-bottom: 16px;
        }

        .summary-box {
            flex: 1;
            border: 1px solid var(--jf-navy);
            padding: 8px 10px;
            background: #fff;
        }

        .summary-box .label {
            color: var(--jf-muted);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }

        .summary-box .value {
            color: var(--jf-navy);
            font-size: 13px;
            font-weight: 800;
            margin-top: 2px;
        }

        .summary-box.net {
            background: var(--jf-navy);
            border-color: var(--jf-navy);
            border-bottom: 4px solid var(--jf-gold);
        }

        .summary-box.net .label,
        .summary-box.net .value {
            color: #fff;
        }

        .summary-box.net .value {
            color: #f0d48a;
            font-size: 16px;
        }

        .signatures {
            display: flex;
            gap: 28px;
            margin: 8px 0 14px;
        }

        .sign {
            flex: 1;
        }

        .sign .line {
            border-bottom: 1px solid var(--jf-navy);
            height: 28px;
            margin-bottom: 4px;
        }

        .sign .caption {
            color: var(--jf-navy);
            font-size: 11px;
            font-weight: 700;
        }

        .footer {
            border-top: 3px solid var(--jf-gold);
            padding-top: 8px;
            text-align: center;
            color: var(--jf-navy);
            font-size: 10px;
            line-height: 1.5;
        }

        .footer strong {
            color: var(--jf-gold);
        }

        @media print {
            @page {
                size: {{ $pageSizeCss }};
                margin: 0;
            }

            html, body {
                background: #fff !important;
                padding: 0 !important;
            }

            .screen-bar {
                display: none !important;
            }

            .sheet {
                max-width: none;
                margin: 0;
                box-shadow: none;
                padding: 14mm;
                border-top: 0;
            }
        }
    </style>
</head>
<body>
    <div class="screen-bar">
        <button type="button" onclick="window.print()">Print Payslip</button>
    </div>

    <div class="sheet">
        <div class="letterhead">
            <img src="{{ asset('logo.jpeg') }}" alt="Jamefrey">
            <div class="letterhead-copy">
                <div class="company-name">{{ $company->name ?? 'SAFCO FINTECH LTD' }}</div>
                <div class="company-details">
                    @if($company->address ?? false)
                        <div>{{ $company->address }}</div>
                    @endif
                    @if($company->phone ?? false)
                        <div>Phone: {{ $company->phone }}</div>
                    @endif
                    @if($company->email ?? false)
                        <div>Email: {{ $company->email }}</div>
                    @endif
                </div>
            </div>
        </div>

        <div class="gold-rule"></div>

        <div class="doc-head">
            <div class="doc-kicker">Payroll</div>
            <div class="doc-title">Employee Payslip</div>
            <div class="doc-period">{{ $periodLabel }}</div>
        </div>

        <div class="meta">
            <div class="meta-card">
                <h2>Employee</h2>
                <div class="meta-row"><span>Name</span><span>{{ $employeeName }}</span></div>
                <div class="meta-row"><span>Employee No.</span><span>{{ $employeeNumber }}</span></div>
                <div class="meta-row"><span>Department</span><span>{{ $departmentName }}</span></div>
                <div class="meta-row"><span>Position</span><span>{{ $positionTitle }}</span></div>
            </div>
            <div class="meta-card">
                <h2>Payroll</h2>
                <div class="meta-row"><span>Reference</span><span>{{ $payroll->reference ?? 'N/A' }}</span></div>
                <div class="meta-row">
                    <span>Pay Period</span>
                    <span>
                        @if($payroll->period_start && $payroll->period_end)
                            {{ \Carbon\Carbon::parse($payroll->period_start)->format('d/m/Y') }} - {{ \Carbon\Carbon::parse($payroll->period_end)->format('d/m/Y') }}
                        @else
                            {{ $periodLabel }}
                        @endif
                    </span>
                </div>
                <div class="meta-row"><span>Prepared</span><span>{{ $payroll->created_at->format('d/m/Y') }}</span></div>
                <div class="meta-row"><span>Status</span><span>{{ ucfirst($payroll->status ?? 'N/A') }}</span></div>
            </div>
        </div>

        @php
            $totalEarnings = 0;
            $earnings = [];
            
            // Basic Salary
            $basicSalary = $employee->basic_salary ?? 0;
            if ($basicSalary > 0) {
                $earnings['Basic Salary'] = $basicSalary;
                $totalEarnings += $basicSalary;
            }
            
            // Allowances
            $allowance = $employee->allowance ?? 0;
            if ($allowance > 0) {
                $earnings['Allowances'] = $allowance;
                $totalEarnings += $allowance;
            }
            
            // Other Allowances
            $otherAllowances = $employee->other_allowances ?? 0;
            if ($otherAllowances > 0) {
                $earnings['Other Allowances'] = $otherAllowances;
                $totalEarnings += $otherAllowances;
            }
            
            // Overtime
            $overtime = $employee->overtime ?? 0;
            if ($overtime > 0) {
                $earnings['Overtime'] = $overtime;
                $totalEarnings += $overtime;
            }
            
            $totalDeductions = 0;
            $deductions = [];
            
            // Common deduction fields (excluding WCF and SDL as they are employer contributions)
            $deductionFields = [
                'paye' => 'PAYE Tax',
                'pension' => 'Pension',
                'insurance' => 'NHIF',
                'salary_advance' => 'Salary Advance',
                'trade_union' => 'Trade Union',
                'heslb' => 'HESLB',
            ];
            
            foreach ($deductionFields as $field => $label) {
                $value = $employee->$field ?? 0;
                // Only display if > 0.01 to avoid floating point precision issues and hide zero values
                if ($value > 0.01) {
                    $deductions[$label] = $value;
                    $totalDeductions += $value;
                }
            }
            
            // Get breakdown of other deductions from salary structure
            $otherDeductionsBreakdown = [];
            $totalOtherDeductions = 0;
            
            if ($employee->employee && ($employee->other_deductions ?? 0) > 0) {
                try {
                    // Get salary structure for the payroll period
                    $payrollDate = \Carbon\Carbon::create($payroll->year, $payroll->month, 1);
                    $salaryStructure = \App\Models\Hr\EmployeeSalaryStructure::getStructureForDate(
                        $employee->employee->id, 
                        $payrollDate
                    );
                    
                    if ($salaryStructure && $salaryStructure->isNotEmpty()) {
                        $grossSalary = $employee->gross_salary ?? 0;
                        
                        // Get deduction components from salary structure
                        $deductionComponents = $salaryStructure->filter(function($structure) {
                            return $structure->component->component_type == \App\Models\Hr\SalaryComponent::TYPE_DEDUCTION 
                                && $structure->component->is_active;
                        });
                        
                        foreach ($deductionComponents as $structure) {
                            $component = $structure->component;
                            $componentCode = strtolower($component->component_code ?? '');
                            
                            // Skip trade union (it's shown separately)
                            $isTradeUnion = str_contains($componentCode, 'trade_union') || 
                                           str_contains($componentCode, 'union');
                            
                            if (!$isTradeUnion) {
                                // Calculate the deduction amount
                                $amount = $component->calculateAmount($grossSalary, $structure);
                                
                                if ($amount > 0) {
                                    $componentName = $component->component_name;
                                    $otherDeductionsBreakdown[$componentName] = ($otherDeductionsBreakdown[$componentName] ?? 0) + $amount;
                                    $totalOtherDeductions += $amount;
                                }
                            }
                        }
                    }
                } catch (\Exception $e) {
                    // Silently fail and fall back to showing total
                }
                
                // If no breakdown found but other_deductions exists, show as single item
                if (empty($otherDeductionsBreakdown)) {
                    $otherDeductionsBreakdown['Other Deductions'] = $employee->other_deductions;
                    $totalOtherDeductions = $employee->other_deductions;
                }
            }
            
            // Add other deductions breakdown to deductions array (only if > 0)
            if (!empty($otherDeductionsBreakdown)) {
                foreach ($otherDeductionsBreakdown as $componentName => $amount) {
                    if ($amount > 0.01) {
                        $deductions[$componentName] = $amount;
                    }
                }
            }
            
            // Calculate loans by institution
            $loansByInstitution = [];
            $totalLoansDeduction = 0;
            $payrollDate = \Carbon\Carbon::create($payroll->year, $payroll->month, 1)->endOfMonth();
            
            if ($employee->employee) {
                // Get all active external loans for this employee in this payroll period
                $activeLoans = \App\Models\Hr\ExternalLoan::where('employee_id', $employee->employee->id)
                    ->where('company_id', $payroll->company_id)
                    ->where('is_active', true)
                    ->where('date', '<=', $payrollDate)
                    ->where(function ($q) use ($payrollDate) {
                        $q->whereNull('date_end_of_loan')
                          ->orWhere('date_end_of_loan', '>=', $payrollDate);
                    })
                    ->with('externalLoanInstitution')
                    ->get();
                
                // Get basic salary for percentage calculations
                $basicSalary = $employee->basic_salary ?? 0;
                
                foreach ($activeLoans as $loan) {
                    $deductionType = $loan->deduction_type ?? 'fixed';
                    $loanDeduction = 0;
                    
                    if ($deductionType === 'percentage') {
                        // Calculate percentage of basic salary
                        if ($basicSalary > 0) {
                            $percentage = (float) $loan->monthly_deduction;
                            $loanDeduction = $basicSalary * ($percentage / 100);
                        }
                    } else {
                        // Fixed amount
                        $loanDeduction = (float) $loan->monthly_deduction;
                    }
                    
                    if ($loanDeduction > 0) {
                        // Get institution name
                        $institutionName = 'N/A';
                        if ($loan->relationLoaded('externalLoanInstitution') && $loan->externalLoanInstitution) {
                            $institutionName = $loan->externalLoanInstitution->name;
                        } elseif (!empty($loan->institution_name)) {
                            $institutionName = $loan->institution_name;
                        }
                        
                        // Group by institution
                        if (!isset($loansByInstitution[$institutionName])) {
                            $loansByInstitution[$institutionName] = 0;
                        }
                        $loansByInstitution[$institutionName] += $loanDeduction;
                        $totalLoansDeduction += $loanDeduction;
                    }
                }
            }
            
            // Add loans grouped by institution to deductions (only if > 0)
            if (!empty($loansByInstitution)) {
                foreach ($loansByInstitution as $institutionName => $amount) {
                    if ($amount > 0.01) {
                        $deductions['Loans: ' . $institutionName] = $amount;
                    }
                }
            } elseif (($employee->loans ?? 0) > 0.01) {
                // Fallback: if we couldn't calculate by institution, show total loans
                $deductions['Loans'] = $employee->loans;
            }
            
        // Update total deductions
        $totalDeductions += $totalLoansDeduction + $totalOtherDeductions;

            // Calculate employer contributions for this employee
            $employerContributions = [];
            $totalEmployerContributions = 0;
            
            try {
                $attendanceService = new \App\Services\Hr\AttendanceService();
                $payrollCalculationService = new \App\Services\Hr\PayrollCalculationService($attendanceService);
                
                $result = $payrollCalculationService->calculateEmployeePayroll(
                    $employee->employee,
                    $payroll->year,
                    $payroll->month,
                    $payroll->company_id
                );
                
                if (isset($result['employer_contributions'])) {
                    $empContrib = $result['employer_contributions'];
                    
                    // NHIF (Employer) - only display if > 0
                    $nhifEmployer = $empContrib['nhif_employer'] ?? 0;
                    if ($nhifEmployer > 0.01) {
                        $employerContributions['NHIF (Employer)'] = $nhifEmployer;
                        $totalEmployerContributions += $nhifEmployer;
                    }
                    
                    // Pension (Employer) - only display if > 0
                    $pensionEmployer = $empContrib['pension_employer'] ?? 0;
                    if ($pensionEmployer > 0.01) {
                        $employerContributions['Pension (Employer)'] = $pensionEmployer;
                        $totalEmployerContributions += $pensionEmployer;
                    }
                    
                    // WCF - only display if > 0
                    $wcf = $empContrib['wcf'] ?? 0;
                    if ($wcf > 0.01) {
                        $employerContributions['WCF'] = $wcf;
                        $totalEmployerContributions += $wcf;
                    }
                    
                    // SDL - only display if > 0
                    $sdl = $empContrib['sdl'] ?? 0;
                    if ($sdl > 0.01) {
                        $employerContributions['SDL'] = $sdl;
                        $totalEmployerContributions += $sdl;
                    }
                }
            } catch (\Exception $e) {
                // If calculation fails, use stored values from payroll employee
                $wcf = $employee->wcf ?? 0;
                $sdl = $employee->sdl ?? 0;
                
                // Only display if > 0.01 to avoid floating point precision issues
                if ($wcf > 0.01) {
                    $employerContributions['WCF'] = $wcf;
                    $totalEmployerContributions += $wcf;
                }
                if ($sdl > 0.01) {
                    $employerContributions['SDL'] = $sdl;
                    $totalEmployerContributions += $sdl;
                }
            }
        @endphp

        <table class="items-table">
            <thead>
                <tr>
                    <th style="width: 32%;">Earnings</th>
                    <th style="width: 18%;">Amount</th>
                    <th style="width: 32%;">Deductions</th>
                    <th style="width: 18%;">Amount</th>
                </tr>
            </thead>
            <tbody>
                @php
                    $maxRows = max(count($earnings), count($deductions), 1);
                    $earningsArray = array_values($earnings);
                    $deductionsArray = array_values($deductions);
                    $earningsKeys = array_keys($earnings);
                    $deductionsKeys = array_keys($deductions);
                @endphp
                @for($i = 0; $i < $maxRows; $i++)
                <tr>
                    <td>{{ isset($earningsKeys[$i]) ? $earningsKeys[$i] : '' }}</td>
                    <td class="text-right">{{ isset($earningsArray[$i]) ? number_format($earningsArray[$i], 2) : '' }}</td>
                    <td>{{ isset($deductionsKeys[$i]) ? $deductionsKeys[$i] : '' }}</td>
                    <td class="text-right">{{ isset($deductionsArray[$i]) ? number_format($deductionsArray[$i], 2) : '' }}</td>
                </tr>
                @endfor
            </tbody>
            <tfoot>
                <tr>
                    <td>Total Earnings</td>
                    <td class="text-right">{{ number_format($totalEarnings, 2) }}</td>
                    <td>Total Deductions</td>
                    <td class="text-right">{{ number_format($totalDeductions, 2) }}</td>
                </tr>
            </tfoot>
        </table>

        @if(count($employerContributions) > 0)
        <div class="contrib">
            <h2>Employer Contributions</h2>
            <table>
                <tbody>
                    @foreach($employerContributions as $label => $amount)
                    <tr>
                        <td>{{ $label }}</td>
                        <td class="text-right">TZS {{ number_format($amount, 2) }}</td>
                    </tr>
                    @endforeach
                    <tr class="total">
                        <td>Total Employer Contributions</td>
                        <td class="text-right">TZS {{ number_format($totalEmployerContributions, 2) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        @endif

        <div class="summary">
            <div class="summary-box">
                <div class="label">Total Earnings</div>
                <div class="value">TZS {{ number_format($totalEarnings, 2) }}</div>
            </div>
            <div class="summary-box">
                <div class="label">Total Deductions</div>
                <div class="value">TZS {{ number_format($totalDeductions, 2) }}</div>
            </div>
            <div class="summary-box net">
                <div class="label">Net Salary</div>
                <div class="value">TZS {{ number_format($employee->net_salary ?? 0, 2) }}</div>
            </div>
        </div>

        <div class="signatures">
            <div class="sign">
                <div class="line"></div>
                <div class="caption">Employee Signature</div>
            </div>
            <div class="sign">
                <div class="line"></div>
                <div class="caption">HR Signature</div>
            </div>
        </div>

        <div class="footer">
            <div>{{ $company->name ?? 'SAFCO FINTECH LTD' }} · {{ $periodLabel }} · {{ $employeeName }}</div>
            <div>Generated on {{ now()->format('d/m/Y h:i A') }} · <strong>Confidential</strong></div>
        </div>
    </div>

    <script nonce="{{ $cspNonce ?? '' }}">
        window.onload = function() {
            window.print();
        }
    </script>
</body>
</html>
