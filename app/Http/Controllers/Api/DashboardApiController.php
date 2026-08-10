<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Komoditas;
use App\Models\NeracaPangan;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * API publik (tanpa token) untuk data dashboard Ketersediaan Stok Pangan.
 * Logikanya sengaja disamakan dengan App\Http\Controllers\DashboardPublikController
 * (hanya menampilkan data berstatus "valid"), supaya angka yang tampil di web
 * dan yang dikonsumsi lewat API selalu konsisten.
 */
class DashboardApiController extends Controller
{
    private const BULAN = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    /**
     * GET /api/dashboard/grafik
     * Grafik garis: tren nilai neraca kumulatif seluruh komoditas per periode bulan.
     * Query opsional: tahun_awal, bulan_awal, tahun_akhir, bulan_akhir, komoditas
     */
    public function grafik(Request $request)
    {
        $records = $this->filteredQuery($request)->orderBy('periode')->get();

        [$labels, $values] = $this->hitungTren($records);

        return response()->json([
            'labels' => $labels,
            'values' => $values,
        ]);
    }

    /**
     * GET /api/dashboard/bar-chart
     * Bar chart: nilai neraca TERBARU untuk setiap komoditas (kondisi stok terkini).
     */
    public function barChart(Request $request)
    {
        $latestPerKomoditas = NeracaPangan::with('komoditas')
            ->where('status', 'valid')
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
     * GET /api/dashboard/tabel
     * Tabel data neraca (status valid), dipaginasi. Query opsional: page, per_page,
     * tahun_awal, bulan_awal, tahun_akhir, bulan_akhir, komoditas
     */
    public function tabel(Request $request)
    {
        $perPage = (int) $request->input('per_page', 15);

        $page = $this->filteredQuery($request)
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
                'stok_awal' => (float) $item->stok_awal,
                'produksi' => (float) $item->produksi,
                'masuk' => (float) $item->masuk,
                'keluar' => (float) $item->keluar,
                'kebutuhan_rumah_tangga' => (float) $item->kebutuhan_rumah_tangga,
                'kebutuhan_non_rumah_tangga' => (float) $item->kebutuhan_non_rumah_tangga,
                'nilai_neraca' => $nilai,
                'status' => $this->statusStok($nilai, $item),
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
     * GET /api/dashboard/komoditas
     * Daftar komoditas — dipakai FE untuk mengisi dropdown filter.
     */
    public function komoditas()
    {
        return response()->json(Komoditas::orderBy('nama')->pluck('nama'));
    }

    private function filteredQuery(Request $request)
    {
        $query = NeracaPangan::with('komoditas')->where('status', 'valid');

        if ($request->filled('tahun_awal')) {
            $bulanAwal = $request->filled('bulan_awal') && $request->bulan_awal !== 'Semua'
                ? $request->bulan_awal
                : self::BULAN[1];
            $awal = $this->buatTanggalPeriode($request->tahun_awal, $bulanAwal);
            $query->whereDate('periode', '>=', $awal->startOfMonth());
        }

        if ($request->filled('tahun_akhir')) {
            $bulanAkhir = $request->filled('bulan_akhir') && $request->bulan_akhir !== 'Semua'
                ? $request->bulan_akhir
                : self::BULAN[12];
            $akhir = $this->buatTanggalPeriode($request->tahun_akhir, $bulanAkhir);
            $query->whereDate('periode', '<=', $akhir->endOfMonth());
        }

        if ($request->filled('komoditas') && $request->komoditas !== 'Semua') {
            $query->whereHas('komoditas', fn ($q) => $q->where('nama', $request->komoditas));
        }

        return $query;
    }

    private function buatTanggalPeriode(string $tahun, string $namaBulan): Carbon
    {
        $bulan = array_search($namaBulan, self::BULAN, true) ?: 1;

        return Carbon::createFromDate((int) $tahun, (int) $bulan, 1);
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