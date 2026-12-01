@php
    $idr = fn ($value) => ($value < 0 ? '-' : '') . 'Rp ' . number_format(abs((float) $value), 0, ',', '.');
    $s = $summary['summary'];
    $emptyPeriod = $isEvent ? 'kegiatan ini.' : 'periode ini.';
    $incomeTotal = collect($summary['incomeByGroup'])->sum('amount');
    $expenseTotal = collect($summary['expensesByType'])->sum('amount');
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laporan Keuangan</title>
    <style>
        @page { margin: 28px 32px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #0f172a; }
        header { text-align: center; border-bottom: 1px solid #cbd5e1; padding-bottom: 12px; margin-bottom: 16px; }
        .eyebrow { font-size: 9px; font-weight: bold; letter-spacing: 2px; text-transform: uppercase; color: #64748b; margin: 0 0 6px; }
        h2 { font-size: 15px; margin: 0 0 4px; }
        h3 { font-size: 11px; text-transform: uppercase; letter-spacing: 1px; margin: 18px 0 6px; }
        .muted { color: #64748b; }
        .small { font-size: 9px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 5px 6px; border-bottom: 1px solid #e2e8f0; text-align: left; vertical-align: top; }
        th { background: #f8fafc; font-weight: bold; }
        .right { text-align: right; }
        .bold { font-weight: bold; }
        .total td { background: #f8fafc; font-weight: bold; }
        .negative { color: #e11d48; }
        .italic { font-style: italic; color: #94a3b8; }
    </style>
</head>
<body>
<header>
    <p class="eyebrow">Laporan Keuangan</p>
    @unless ($isEvent)
        <h2>PERIODE {{ $periodLabel }}</h2>
        <div class="muted">({{ $periodStart }} - {{ $periodEnd }})</div>
        <div style="margin-top: 8px;" class="bold">BENDAHARA</div>
        <div class="muted">{{ $tenant->name }}</div>
        <div class="muted small" style="margin-top: 6px;">Tanggal cetak: {{ $printDate }}</div>
    @else
        <h2>{{ $tenant->name }}</h2>
    @endunless
</header>

<h3>Ringkasan Keuangan @unless ($isEvent)<span class="small">(tanpa deposit)</span>@endunless</h3>
<table>
    <tr><td>Total Penerimaan</td><td class="right bold">{{ $idr($s['totalIncome']) }}</td></tr>
    <tr><td>Total Pengeluaran</td><td class="right bold">{{ $idr($s['totalExpense']) }}</td></tr>
    @unless ($isEvent)
        <tr>
            <td>Selisih Bulan Berjalan</td>
            <td class="right bold {{ $s['monthlyDifference'] < 0 ? 'negative' : '' }}">{{ $idr($s['monthlyDifference']) }}</td>
        </tr>
    @endunless
    <tr><td>Saldo Awal</td><td class="right bold">{{ $idr($s['openingBalance']) }}</td></tr>
    @if ($s['kasbon'] !== null)
        <tr><td>Kasbon</td><td class="right bold negative">{{ $idr($s['kasbon']) }}</td></tr>
    @endif
    <tr>
        <td class="bold">Saldo Akhir</td>
        <td class="right bold {{ $s['closingBalance'] < 0 ? 'negative' : '' }}">{{ $idr($s['closingBalance']) }}</td>
    </tr>
</table>

@if (!empty($summary['utangBelanja']))
    <h3>Utang Belanja</h3>
    <div class="muted small" style="margin-bottom: 4px;">Sisa utang per akhir periode.</div>
    <table>
        <tr><th>Partner</th><th class="right">Sisa Utang</th></tr>
        @foreach ($summary['utangBelanja']['rows'] as $row)
            <tr><td>{{ $row['partnerName'] }}</td><td class="right bold">{{ $idr($row['outstandingAmount']) }}</td></tr>
        @endforeach
        <tr class="total"><td>Total</td><td class="right negative">{{ $idr($summary['utangBelanja']['total']) }}</td></tr>
    </table>
@endif

@unless ($isEvent)
    <h3>Deposit</h3>
    <table>
        <tr><td>Penerimaan Deposit</td><td class="right bold">{{ $idr($s['totalDeposit']) }}</td></tr>
        <tr><td>Pengeluaran Deposit</td><td class="right bold">{{ $idr($s['totalDepositExpensed']) }}</td></tr>
        <tr><td>Saldo Awal Deposit</td><td class="right bold">{{ $idr($s['depositBalanceOpening']) }}</td></tr>
        <tr><td>Saldo Akhir Deposit</td><td class="right bold">{{ $idr($s['depositBalance']) }}</td></tr>
    </table>
@endunless

<h3>
    @if ($isEvent) Penerimaan Dana @else Penerimaan Iuran <span class="small">(disertai deposit)</span> @endif
</h3>
@unless ($isEvent)
    <div class="muted small" style="margin-bottom: 4px;">Berdasarkan tanggal pembayaran dalam periode, dikelompokkan per blok/grup anggota.</div>
@endunless
<table>
    <tr><th>{{ $isEvent ? 'Sumber Dana' : 'Blok / Grup' }}</th><th class="right">Jumlah</th></tr>
    @forelse ($summary['incomeByGroup'] as $row)
        <tr><td>{{ $row['groupName'] }}</td><td class="right">{{ $idr($row['amount']) }}</td></tr>
    @empty
        <tr><td colspan="2" class="italic">Tidak ada penerimaan pada {{ $emptyPeriod }}</td></tr>
    @endforelse
    <tr class="total"><td>Total</td><td class="right">{{ $idr($incomeTotal) }}</td></tr>
</table>

<h3>Pengeluaran Berdasarkan Kegiatan</h3>
<table>
    <tr><th>Kegiatan</th><th class="right">Jumlah</th></tr>
    @forelse ($summary['expensesByType'] as $row)
        <tr><td>{{ $row['type'] }}</td><td class="right">{{ $idr($row['amount']) }}</td></tr>
    @empty
        <tr><td colspan="2" class="italic">Tidak ada pengeluaran pada {{ $emptyPeriod }}</td></tr>
    @endforelse
    <tr class="total"><td>Total</td><td class="right">{{ $idr($expenseTotal) }}</td></tr>
</table>

@unless ($isEvent)
    <h3>Posisi Dana per Pos</h3>
    <div class="muted small" style="margin-bottom: 4px;">Saldo akhir setiap pos dana setelah transaksi dalam periode terpilih.</div>
    <table>
        <tr><th>Pos Dana</th><th class="right">Saldo</th></tr>
        @foreach ($summary['closingBalancesByAccount'] as $row)
            <tr>
                <td>{{ $row['fundsAccountName'] }}</td>
                <td class="right {{ $row['balance'] < 0 ? 'negative' : '' }}">{{ $idr($row['balance']) }}</td>
            </tr>
        @endforeach
        <tr class="total">
            <td>Total Kas</td>
            <td class="right {{ $s['closingBalance'] < 0 ? 'negative' : '' }}">{{ $idr($s['closingBalance']) }}</td>
        </tr>
    </table>
@endunless
</body>
</html>
