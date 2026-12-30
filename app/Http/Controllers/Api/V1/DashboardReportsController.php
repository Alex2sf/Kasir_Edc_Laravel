<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AccountMutation;
use App\Models\AgentTransaction;
use App\Models\CashAccount;
use App\Models\PhysicalSale;
use App\Services\SimpleXlsxWriter;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class DashboardReportsController
{
    private function formatRp(int $amount): string
    {
        return 'Rp '.number_format($amount, 0, ',', '.');
    }

    public function summary(): JsonResponse
    {
        $accounts = CashAccount::where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $totalBalance = (int) $accounts->sum('balance');
        $laci = $accounts->firstWhere('code', 'LACI_CASH');

        $now = Carbon::now('Asia/Jakarta');
        $todayStr = $now->format('Y-m-d');
        $monthPrefix = $now->format('Y-m');

        $monthStart = Carbon::parse("{$monthPrefix}-01", 'Asia/Jakarta')->startOfDay();
        $chartStart = $now->copy()->subDays(13)->startOfDay();
        $queryFrom = $monthStart->lt($chartStart) ? $monthStart : $chartStart;

        $agentTxs = AgentTransaction::where('status', 'COMPLETED')
            ->where('transacted_at', '>=', $queryFrom)
            ->get();

        $physicalSales = PhysicalSale::where('status', 'COMPLETED')
            ->where('sold_at', '>=', $queryFrom)
            ->get();

        $unpaidAgentDebts = AgentTransaction::where('status', 'COMPLETED')
            ->where('is_debt', true)
            ->where('debt_paid', false)
            ->get();

        $unpaidPhysicalDebts = PhysicalSale::where('status', 'COMPLETED')
            ->where('is_debt', true)
            ->where('debt_paid', false)
            ->get();

        $calcAgent = function ($list): array {
            return [
                'omzet' => (int) $list->sum('nominal'),
                'grossRevenue' => (int) $list->sum('gross_fee'),
                'adminBank' => (int) $list->sum('admin_bank'),
                'netProfit' => (int) $list->sum('net_profit'),
                'txCount' => $list->count(),
            ];
        };

        $calcPhysical = function ($list): array {
            return [
                'grossRevenue' => (int) $list->sum('subtotal'),
                'netProfit' => (int) $list->sum('total_profit'),
                'txCount' => $list->count(),
            ];
        };

        $wibDate = fn ($dt) => Carbon::parse($dt)->timezone('Asia/Jakarta')->format('Y-m-d');

        // Hanya biaya operasional yang mengurangi profit; belanja toko (OPERATIONAL_OUT) tidak.
        $expenses = AccountMutation::where('mutation_type', 'OPERATIONAL_EXPENSE')
            ->where('mutated_at', '>=', $monthStart)
            ->get();

        $agentTodayList = $agentTxs->filter(fn ($t) => $wibDate($t->transacted_at) === $todayStr);
        $agentMonthList = $agentTxs->filter(fn ($t) => str_starts_with($wibDate($t->transacted_at), $monthPrefix));
        $physicalTodayList = $physicalSales->filter(fn ($s) => $wibDate($s->sold_at) === $todayStr);
        $physicalMonthList = $physicalSales->filter(fn ($s) => str_starts_with($wibDate($s->sold_at), $monthPrefix));

        $debtValue = fn ($t) => $t->service_category === 'TARIK_TUNAI'
            ? (int) $t->gross_fee
            : (int) $t->customer_total;

        $agentUnpaidTotal = (int) $unpaidAgentDebts->sum($debtValue);
        $agentUnpaidToday = (int) $unpaidAgentDebts
            ->filter(fn ($t) => $wibDate($t->transacted_at) === $todayStr)
            ->sum($debtValue);

        $physicalUnpaidTotal = (int) $unpaidPhysicalDebts->sum('subtotal');
        $physicalUnpaidToday = (int) $unpaidPhysicalDebts
            ->filter(fn ($p) => $wibDate($p->sold_at) === $todayStr)
            ->sum('subtotal');

        $dailyMap = [];
        for ($i = 13; $i >= 0; $i--) {
            $key = $now->copy()->subDays($i)->format('Y-m-d');
            $dailyMap[$key] = [
                'date' => $key,
                'agentProfit' => 0,
                'physicalProfit' => 0,
                'omzet' => 0,
            ];
        }

        foreach ($agentTxs as $tx) {
            $key = $wibDate($tx->transacted_at);
            if (isset($dailyMap[$key])) {
                $dailyMap[$key]['agentProfit'] += (int) $tx->net_profit;
                $dailyMap[$key]['omzet'] += (int) $tx->nominal;
            }
        }

        foreach ($physicalSales as $sale) {
            $key = $wibDate($sale->sold_at);
            if (isset($dailyMap[$key])) {
                $dailyMap[$key]['physicalProfit'] += (int) $sale->total_profit;
                $dailyMap[$key]['omzet'] += (int) $sale->subtotal;
            }
        }

        return response()->json([
            'totalBalance' => $totalBalance,
            'drawerBalance' => $laci ? (int) $laci->balance : 0,
            'accounts' => $accounts->map(fn ($a) => [
                'id' => $a->id,
                'code' => $a->code,
                'name' => $a->name,
                'type' => $a->type,
                'balance' => (int) $a->balance,
            ])->values(),
            'agentStats' => [
                'today' => array_merge($calcAgent($agentTodayList), ['unpaidDebt' => $agentUnpaidToday]),
                'month' => array_merge($calcAgent($agentMonthList), ['unpaidDebt' => $agentUnpaidTotal]),
            ],
            'physicalStats' => [
                'today' => array_merge($calcPhysical($physicalTodayList), ['unpaidDebt' => $physicalUnpaidToday]),
                'month' => array_merge($calcPhysical($physicalMonthList), ['unpaidDebt' => $physicalUnpaidTotal]),
            ],
            'dailyChart' => array_values($dailyMap),
            'operationalExpense' => [
                'today' => (int) $expenses->filter(fn ($m) => $wibDate($m->mutated_at) === $todayStr)->sum('amount'),
                'month' => (int) $expenses->filter(fn ($m) => str_starts_with($wibDate($m->mutated_at), $monthPrefix))->sum('amount'),
            ],
        ]);
    }

    public function exportExcel(Request $request): Response
    {
        $now = Carbon::now('Asia/Jakarta');
        $todayStr = $now->format('Y-m-d');
        $startStr = (string) ($request->query('from') ?: $now->format('Y-m').'-01');
        $endStr = (string) ($request->query('to') ?: $todayStr);

        $startDt = Carbon::parse($startStr, 'Asia/Jakarta')->startOfDay();
        $endDt = Carbon::parse($endStr, 'Asia/Jakarta')->endOfDay();

        $accounts = CashAccount::where('is_active', true)->orderBy('sort_order')->get();
        $agentTxs = AgentTransaction::with([
            'serviceCatalog:id,name,category',
            'sourceAccount:id,name',
            'paymentAccount:id,name',
            'creator:id,name',
        ])->whereBetween('transacted_at', [$startDt, $endDt])->orderByDesc('transacted_at')->get();

        $physicalSales = PhysicalSale::with([
            'items',
            'paymentAccount:id,name',
            'creator:id,name',
        ])->whereBetween('sold_at', [$startDt, $endDt])->orderByDesc('sold_at')->get();

        $mutations = AccountMutation::with([
            'cashAccount:id,name',
            'creator:id,name',
        ])->whereBetween('mutated_at', [$startDt, $endDt])->orderByDesc('mutated_at')->get();

        $completedAgent = $agentTxs->where('status', 'COMPLETED');
        $completedPhysical = $physicalSales->where('status', 'COMPLETED');

        $writer = new SimpleXlsxWriter();

        $summaryRows = [
            ['Keterangan', 'Nilai'],
            ['Periode Laporan', "{$startStr} s.d. {$endStr}"],
            ['Total Saldo Semua Akun', (int) $accounts->sum('balance')],
            ['Omzet Transaksi Agen', (int) $completedAgent->sum('nominal')],
            ['Admin Bank / Provider', (int) $completedAgent->sum('admin_bank')],
            ['Profit Bersih Agen', (int) $completedAgent->sum('net_profit')],
            ['Omzet Penjualan Fisik', (int) $completedPhysical->sum('subtotal')],
            ['Profit Bersih Kasir Fisik', (int) $completedPhysical->sum('total_profit')],
            ['Biaya Operasional', (int) $mutations->where('mutation_type', 'OPERATIONAL_EXPENSE')->sum('amount')],
            ['Profit Setelah Operasional', (int) $completedAgent->sum('net_profit')
                + (int) $completedPhysical->sum('total_profit')
                - (int) $mutations->where('mutation_type', 'OPERATIONAL_EXPENSE')->sum('amount')],
            ['', ''],
            ['POSISI SALDO AKUN SAAT INI', ''],
        ];
        foreach ($accounts as $acc) {
            $summaryRows[] = ["{$acc->name} ({$acc->type})", (int) $acc->balance];
        }
        $writer->addSheet('Ringkasan', [36, 24], $summaryRows);

        $agentRows = [[
            'No Invoice', 'Waktu', 'Layanan', 'Akun Sumber', 'Nominal',
            'Admin Bank', 'Admin Agen', 'Total Pelanggan', 'Status Hutang',
            'Pelanggan', 'Status', 'Kasir',
        ]];
        foreach ($agentTxs as $t) {
            $agentRows[] = [
                $t->invoice_no,
                Carbon::parse($t->transacted_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i'),
                $t->serviceCatalog?->name ?? $t->service_category,
                $t->sourceAccount?->name ?? '-',
                (int) $t->nominal,
                (int) $t->admin_bank,
                (int) $t->admin_agent,
                (int) $t->customer_total,
                $t->is_debt ? ($t->debt_paid ? 'Hutang Lunas' : 'Belum Lunas') : 'Lunas',
                $t->customer_name ?? '-',
                $t->status,
                $t->creator?->name ?? '-',
            ];
        }
        $writer->addSheet('Transaksi Agen', [22, 18, 22, 16, 16, 14, 14, 16, 16, 18, 12, 18], $agentRows);

        $physicalRows = [[
            'No Invoice', 'Waktu', 'Item Terjual', 'Total Jual',
            'Total HPP', 'Profit', 'Pembayaran', 'Status Hutang', 'Status',
        ]];
        foreach ($physicalSales as $p) {
            $itemSummary = $p->items->map(fn ($i) => "{$i->product_name} x{$i->qty}")->implode(', ');
            $physicalRows[] = [
                $p->invoice_no,
                Carbon::parse($p->sold_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i'),
                $itemSummary,
                (int) $p->subtotal,
                (int) $p->total_hpp,
                (int) $p->total_profit,
                $p->paymentAccount?->name ?? ($p->is_debt ? 'Hutang' : '-'),
                $p->is_debt ? ($p->debt_paid ? 'Hutang Lunas' : 'Belum Lunas') : 'Lunas',
                $p->status,
            ];
        }
        $writer->addSheet('Penjualan Fisik', [22, 18, 38, 16, 16, 16, 16, 16, 12], $physicalRows);

        $mutationRows = [[
            'Waktu', 'Akun', 'Arah', 'Jenis', 'Nominal',
            'Saldo Sebelum', 'Saldo Sesudah', 'Keterangan', 'Oleh',
        ]];
        foreach ($mutations as $m) {
            $mutationRows[] = [
                Carbon::parse($m->mutated_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i'),
                $m->cashAccount?->name ?? '-',
                $m->direction,
                $m->mutation_type,
                (int) $m->amount,
                (int) $m->balance_before,
                (int) $m->balance_after,
                $m->description,
                $m->creator?->name ?? '-',
            ];
        }
        $writer->addSheet('Arus Kas & Operasional', [18, 18, 10, 20, 16, 16, 16, 38, 18], $mutationRows);

        $binary = $writer->toBinary();
        $filename = "Laporan-ShantiBasriCell-{$todayStr}.xlsx";

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    public function whatsappSummary(Request $request): JsonResponse
    {
        $targetDate = (string) ($request->query('date') ?: Carbon::now('Asia/Jakarta')->format('Y-m-d'));
        $startDt = Carbon::parse($targetDate, 'Asia/Jakarta')->startOfDay();
        $endDt = Carbon::parse($targetDate, 'Asia/Jakarta')->endOfDay();

        $accounts = CashAccount::where('is_active', true)->orderBy('sort_order')->get();
        $agentTxs = AgentTransaction::where('status', 'COMPLETED')
            ->whereBetween('transacted_at', [$startDt, $endDt])
            ->get();
        $physicalSales = PhysicalSale::where('status', 'COMPLETED')
            ->whereBetween('sold_at', [$startDt, $endDt])
            ->get();
        $unpaidAgent = AgentTransaction::where('status', 'COMPLETED')
            ->where('is_debt', true)
            ->where('debt_paid', false)
            ->get();
        $unpaidPhysical = PhysicalSale::where('status', 'COMPLETED')
            ->where('is_debt', true)
            ->where('debt_paid', false)
            ->get();

        $totalSaldo = (int) $accounts->sum('balance');
        $omzetAgen = (int) $agentTxs->sum('nominal');
        $adminBank = (int) $agentTxs->sum('admin_bank');
        $profitAgen = (int) $agentTxs->sum('net_profit');
        $omzetFisik = (int) $physicalSales->sum('subtotal');
        $profitFisik = (int) $physicalSales->sum('total_profit');

        $biayaOperasional = (int) AccountMutation::where('mutation_type', 'OPERATIONAL_EXPENSE')
            ->whereBetween('mutated_at', [$startDt, $endDt])
            ->sum('amount');

        $totalHutang = (int) $unpaidAgent->sum(fn ($t) => $t->service_category === 'TARIK_TUNAI'
            ? (int) $t->gross_fee
            : (int) $t->customer_total
        ) + (int) $unpaidPhysical->sum('subtotal');

        $lines = [
            '*LAPORAN HARIAN SHANTI BASRI CELL*',
            "Tanggal: {$targetDate}",
            '',
            "*1. RINGKASAN TRANSAKSI AGEN ({$agentTxs->count()} trx)*",
            '- Omzet: '.$this->formatRp($omzetAgen),
            '- Admin Bank/Provider: '.$this->formatRp($adminBank),
            '- Profit Bersih Agen: '.$this->formatRp($profitAgen),
            '',
            "*2. KASIR FISIK ({$physicalSales->count()} nota)*",
            '- Penjualan Barang: '.$this->formatRp($omzetFisik),
            '- Profit Barang: '.$this->formatRp($profitFisik),
            '',
            'Biaya Operasional: '.$this->formatRp($biayaOperasional),
            '*TOTAL PROFIT BERSIH HARI INI: '.$this->formatRp($profitAgen + $profitFisik - $biayaOperasional).'*',
            'Hutang Belum Lunas (Aktif): '.$this->formatRp($totalHutang),
            '',
            '*3. POSISI SALDO AKUN*',
        ];

        foreach ($accounts as $a) {
            $lines[] = "- {$a->name}: ".$this->formatRp((int) $a->balance);
        }
        $lines[] = '*Total Semua Saldo: '.$this->formatRp($totalSaldo).'*';

        return response()->json([
            'date' => $targetDate,
            'text' => implode("\n", $lines),
        ]);
    }
}
