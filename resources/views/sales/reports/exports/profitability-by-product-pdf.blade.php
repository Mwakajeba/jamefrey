<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Profitability by Product</title>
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
        $totalRevenue = $pdfTotals['total_revenue'] ?? $productProfitability->sum('total_revenue');
        $totalCogs = $pdfTotals['total_cogs'] ?? $productProfitability->sum('total_cogs');
        $totalGrossProfit = $pdfTotals['total_gross_profit'] ?? $productProfitability->sum('gross_profit');
        $totalQuantity = $pdfTotals['total_quantity'] ?? $productProfitability->sum('total_quantity');
        $averageMarginPercentage = $totalRevenue > 0 ? ($totalGrossProfit / $totalRevenue) * 100 : 0;
    @endphp
    <h1>Profitability by Product Report</h1>
    <div class="meta">
        @if(!empty($company)){{ $company->name }} | @endif
        {{ $dateFrom->format('Y-m-d') }} to {{ $dateTo->format('Y-m-d') }} |
        @if(!empty($branch)) Branch: {{ $branch->name }} | @endif
        Generated {{ now()->format('Y-m-d H:i') }}
    </div>
    @if(!empty($pdfRowMeta['truncated']))
        <div class="note">Showing top {{ $pdfRowMeta['shown_count'] }} of {{ $pdfRowMeta['total_count'] }} products. Totals below are for ALL products. Use Excel export for the full list.</div>
    @endif

    @if($productProfitability->count() > 0)
        <table>
            <thead>
                <tr>
                    <th>Product</th>
                    <th class="n">Qty</th>
                    <th class="n">Revenue</th>
                    <th class="n">COGS</th>
                    <th class="n">Gross Profit</th>
                    <th class="n">Margin%</th>
                    <th class="n">Avg Price</th>
                </tr>
            </thead>
            <tbody>
                @foreach($productProfitability as $product)
                    @php
                        $marginPercentage = $product->total_revenue > 0 ? ($product->gross_profit / $product->total_revenue) * 100 : 0;
                    @endphp
                    <tr>
                        <td>{{ $product->inventoryItem->name ?? 'Unknown' }}</td>
                        <td class="n">{{ number_format($product->total_quantity, 0) }}</td>
                        <td class="n">{{ number_format($product->total_revenue, 2) }}</td>
                        <td class="n">{{ number_format($product->total_cogs, 2) }}</td>
                        <td class="n">{{ number_format($product->gross_profit, 2) }}</td>
                        <td class="n">{{ number_format($marginPercentage, 1) }}</td>
                        <td class="n">{{ number_format($product->avg_unit_price ?? 0, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td>Total (all {{ $pdfRowMeta['total_count'] ?? $productProfitability->count() }})</td>
                    <td class="n">{{ number_format($totalQuantity, 0) }}</td>
                    <td class="n">{{ number_format($totalRevenue, 2) }}</td>
                    <td class="n">{{ number_format($totalCogs, 2) }}</td>
                    <td class="n">{{ number_format($totalGrossProfit, 2) }}</td>
                    <td class="n">{{ number_format($averageMarginPercentage, 1) }}</td>
                    <td></td>
                </tr>
            </tfoot>
        </table>
    @else
        <p>No profitability data found for the selected criteria.</p>
    @endif
</body>
</html>
