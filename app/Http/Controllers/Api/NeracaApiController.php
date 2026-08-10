<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\NeracaPangan;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * API neraca pangan yang dibatasi (auth:sanctum) & scoped sesuai role user:
 * - admin       -> semua data
 * - operator    -> hanya data milik sendiri (diinput_oleh)
 * - verifikator -> hanya data yang sudah diajukan (status != draft)
 * Sama seperti pola scoping di Admin\DataNeracaController / Operator\LaporanController,
 * cuma di sini keluarannya JSON untuk konsumsi grafik/tabel/bar chart.
 */
class NeracaApiController extends Controller
{
    private const BULAN = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    /**
     * GET /api/neraca/grafik
     * Tren nilai neraca kumulatif per periode, sudah di-scope sesuai role.
     */
    public function grafik(Request $request)
    {
        $records = $this->scopedQuery($request)->orderBy('periode')->get();

        [$labels, $values] = $this->hitungTren($records);

        return response()->json([
            'labels' => $labels,
            'values' => $values,
        ]);
    }

    /**
     * GET /api/neraca/bar-chart
     * Nilai neraca terbaru per komoditas, sudah di-scope sesuai role.
     */
    public function barChart(Request $request)
    {
        $latestPerKomoditas = $this->scopedQuery($request)
            ->orderByDesc('periode')
            ->get()
            ->unique('komoditas_id')
            ->values()
            ->map(function (NeracaPangan $item) {
                $nilai = $this->hitungNilaiNeraca($item);

                return [
                    'komoditas' => $item->komoditas->nama,
                    'nilai_neraca' => $nilai,
                    'status' => $this->statusStok($nilai, $item),
                ];
            });

        return response()->json([
            'labels' => $latestPerKomoditas->pluck('komoditas'),
            'values' => $latestPerKomoditas->pluck('nilai_neraca'),
            'data' => $latestPerKomoditas,
        ]);
    }

    /**
     * GET /api/neraca/tabel
     * Tabel data neraca, sudah di-scope sesuai role. Query opsional:
     * page, per_page, tahun, bulan, komoditas_id, search
     */
    public function tabel(Request $request)
    {
        $perPage = (int) $request->input('per_page', 15);

        $page = $this->scopedQuery($request)
            ->orderBy('periode')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();

        $offset = $page->firstItem() ?? 1;

        $rows = $page->getCollection()->values()->map(function (NeracaPangan $item, int $index) use ($offset) {
            $nilai = $this->hitungNilaiNeraca($item);

            return [
                'no' => $offset + $index,
                'periode' => $this->formatPeriode($item->periode),
                'komoditas' => $item->komoditas->nama,
                'diinput_oleh' => $item->operator->name ?? '-',
                'stok_awal' => (float) $item->stok_awal,
                'produksi' => (float) $item->produksi,
                'masuk' => (float) $item->masuk,
                'keluar' => (float) $item->keluar,
                'kebutuhan_rumah_tangga' => (float) $item->kebutuhan_rumah_tangga,
                'kebutuhan_non_rumah_tangga' => (float) $item->kebutuhan_non_rumah_tangga,
                'nilai_neraca' => $nilai,
                'status' => $item->status,
                'status_neraca' => $this->statusStok($nilai, $item),
            ];
        });

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Query dasar + filter tahun/bulan/komoditas/search, di-scope sesuai role user login.
     */
    private function scopedQuery(Request $request)
    {
        /** @var User $user */
        $user = $request->user();

        $query = NeracaPangan::with(['komoditas', 'operator']);

        match ($user->role) {
            'operator' => $query->where('diinput_oleh', $user->id),
            'verifikator' => $query->where('status', '!=', 'draft'),
            default => null, // admin: tanpa batasan tambahan
        };

        if ($request->filled('tahun')) {
            $query->whereYear('periode', $request->input('tahun'));
        }

        if ($request->filled('bulan')) {
            $bulan = array_search($request->input('bulan'), self::BULAN, true);
            if ($bulan) {
                $query->whereMonth('periode', $bulan);
            }
        }

        if ($request->filled('komoditas_id')) {
            $query->where('komoditas_id', $request->input('komoditas_id'));
        }

        if ($request->filled('search')) {
            $search = $request->string('search');
            $query->whereHas('komoditas', fn ($q) => $q->where('nama', 'like', "%{$search}%"));
        }

        return $query;
    }

    private function formatPeriode(string|Carbon $tanggal): string
    {
        $tanggal = $tanggal instanceof Carbon ? $tanggal : Carbon::parse($tanggal);

        return self::BULAN[$tanggal->month] . ' ' . $tanggal->year;
    }

    private function hitungNilaiNeraca(NeracaPangan $item): float
    {
        return (float) $item->stok_awal
            + (float) $item->produksi
            + (float) $item->masuk
            - (float) $item->keluar
            - (float) $item->kebutuhan_rumah_tangga
            - (float) $item->kebutuhan_non_rumah_tangga;
    }

    private function statusStok(float $nilaiNeraca, NeracaPangan $item): string
    {
        $totalKebutuhan = (float) $item->kebutuhan_rumah_tangga + (float) $item->kebutuhan_non_rumah_tangga;

        if ($totalKebutuhan <= 0) {
            return $nilaiNeraca >= 0 ? 'Aman' : 'Rentan';
        }

        $rasio = $nilaiNeraca / $totalKebutuhan;

        if ($rasio >= 0.2) {
            return 'Aman';
        }

        if ($rasio >= 0) {
            return 'Waspada';
        }

        return 'Rentan';
    }

    private function hitungTren($records): array
    {
        $perBulan = $records
            ->groupBy(fn (NeracaPangan $item) => Carbon::parse($item->periode)->format('Y-m'))
            ->sortKeys()
            ->map(fn ($group) => $group->avg(fn (NeracaPangan $item) => $this->hitungNilaiNeraca($item)));

        $labels = [];
        $values = [];
        $kumulatif = 0;

        foreach ($perBulan as $key => $totalBulanIni) {
            $tanggal = Carbon::createFromFormat('Y-m', $key);
            $labels[] = self::BULAN[$tanggal->month] . ' ' . $tanggal->year;

            $kumulatif += $totalBulanIni;
            $values[] = round($kumulatif, 2);
        }

        return [$labels, $values];
    }
}