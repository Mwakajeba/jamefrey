<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Sales by Product</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #222; margin: 12px; }
        h1 { font-size: 16px; margin: 0 0 4px 0; }
        .meta { margin-bottom: 8px; font-size: 9px; }
        .note { margin: 6px 0 10px; font-size: 8px; color: #444; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #999; padding: 3px 4px; }
        th { background: #ddd; font-size: 8px; text-align: left; }
        .n { text-align: right; }
        tfoot td { font-weight: bold; background: #eee; }
    </style>
</head>
<body>
    @php
        $totalRevenue = $pdfTotals['total_revenue'] ?? $productSales->sum('total_revenue');
        $totalQuantity = $pdfTotals['total_quantity'] ?? $productSales->sum('total_quantity');
        $totalCost = $pdfTotals['total_cogs'] ?? $productSales->sum('total_cogs');
        $totalGrossProfit = $pdfTotals['total_gross_profit'] ?? $productSales->sum('gross_profit');
        $averageMargin = $totalRevenue > 0 ? ($totalGrossProfit / $totalRevenue) * 100 : 0;
    @endphp
    <h1>Sales by Product Report</h1>
    <div class="meta">
        @if(!empty($company)){{ $company->name }} | @endif
        {{ $dateFrom->format('Y-m-d') }} to {{ $dateTo->format('Y-m-d') }} |
        Branch: @if(($branchId ?? null) === 'all') All @elseif(!empty($branch)){{ $branch->name }}@else N/A @endif |
        Generated {{ now()->format('Y-m-d H:i') }}
    </div>
    @if(!empty($pdfRowMeta['truncated']))
        <div class="note">Showing top {{ $pdfRowMeta['shown_count'] }} of {{ $pdfRowMeta['total_count'] }} products. Totals below are for ALL products. Use Excel export for the full list.</div>
    @endif

    @if($productSales->count() > 0)
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>Product</th>
                    <th class="n">Qty</th>
                    <th class="n">Sales</th>
                    <th class="n">Cost</th>
                    <th class="n">Profit</th>
                    <th class="n">Margin%</th>
                    <th class="n">Contrib%</th>
                </tr>
            </thead>
            <tbody>
                @foreach($productSales as $index => $product)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>{{ $product->inventoryItem->name ?? 'Unknown' }} {{ !empty($product->inventoryItem->code) ? '(' . $product->inventoryItem->code . ')' : '' }}</td>
                    <td class="n">{{ number_format($product->total_quantity) }}</td>
                    <td class="n">{{ number_format($product->total_revenue, 2) }}</td>
                    <td class="n">{{ number_format($product->total_cogs, 2) }}</td>
                    <td class="n">{{ number_format($product->gross_profit, 2) }}</td>
                    <td class="n">{{ number_format($product->profit_margin_percentage ?? 0, 1) }}</td>
                    <td class="n">{{ number_format($product->contribution_percentage ?? 0, 1) }}</td>
                </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="2">Total (all {{ $pdfRowMeta['total_count'] ?? $productSales->count() }} products)</td>
                    <td class="n">{{ number_format($totalQuantity) }}</td>
                    <td class="n">{{ number_format($totalRevenue, 2) }}</td>
                    <td class="n">{{ number_format($totalCost, 2) }}</td>
                    <td class="n">{{ number_format($totalGrossProfit, 2) }}</td>
                    <td class="n">{{ number_format($averageMargin, 1) }}</td>
                    <td class="n">100.0</td>
                </tr>
            </tfoot>
        </table>
    @else
        <p>No sales data found for the selected criteria.</p>
    @endif
</body>
</html>
