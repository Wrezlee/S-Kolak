<?php

namespace App\Http\Controllers\Operator;

use App\Http\Controllers\Admin\DataNeracaController;
use App\Http\Controllers\Controller;
use App\Models\Komoditas;
use App\Models\NeracaPangan;
use App\Models\Notifikasi;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class NeracaPanganController extends Controller
{
    public function index(Request $request)
    {
        $operatorId = $request->user()->id;

        $baseQuery = NeracaPangan::where('diinput_oleh', $operatorId)
            ->where('status', '!=', 'draft');

        $items = (clone $baseQuery)
            ->with(['komoditas', 'verifikator'])
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->string('search');
                $query->whereHas('komoditas', fn ($q) => $q->where('nama', 'like', "%{$search}%"));
            })
            // Data "Perlu Revisi" selalu dinaikkan ke paling atas supaya langsung terlihat operator.
            ->orderByRaw("CASE WHEN status = 'revisi' THEN 0 ELSE 1 END")
            ->orderBy('periode')
            ->orderBy('id')
            ->paginate(10)
            ->withQueryString();

        return view('operator.data-neraca', [
            'items'        => $items,
            'jumlahRevisi' => (clone $baseQuery)->where('status', 'revisi')->count(),
            'notifCount'   => Notifikasi::where('user_id', $operatorId)
                ->where('dibaca', false)
                ->count(),
        ]);
    }

    /**
     * Tampilkan form input neraca pangan.
     */
    public function create(Request $request)
    {
        $operatorId = $request->user()->id;

        return view('operator.input-neraca', [
            'komoditasList' => Komoditas::where('status', 'Aktif')->orderBy('nama')->get(),
            'totalEntri' => NeracaPangan::where('diinput_oleh', $operatorId)->count(),
            'notifCount' => Notifikasi::where('user_id', $operatorId)
                ->where('dibaca', false)
                ->count(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'tahun'                      => ['required', 'integer', 'min:2000', 'max:2100'],
            'bulan'                      => ['required', 'integer', 'min:1', 'max:12'],
            'komoditas_id'               => ['required', 'exists:komoditas,id'],
            'stok_awal'                  => ['required', 'numeric'],
            'produksi'                   => ['required', 'numeric', 'min:0'],
            'masuk'                      => ['required', 'numeric', 'min:0'],
            'keluar'                     => ['required', 'numeric', 'min:0'],
            'kebutuhan_rumah_tangga'     => ['required', 'numeric', 'min:0'],
            'kebutuhan_non_rumah_tangga' => ['required', 'numeric', 'min:0'],
        ], [], [
            'komoditas_id' => 'komoditas',
        ]);

        $this->pastikanNilaiNeracaTidakMinus($validated);

        $periode = Carbon::create($validated['tahun'], $validated['bulan'], 1);

        $sudahAda = NeracaPangan::where('komoditas_id', $validated['komoditas_id'])
            ->whereYear('periode', $periode->year)
            ->whereMonth('periode', $periode->month)
            ->exists();

        if ($sudahAda) {
            return back()->withInput()->withErrors([
                'komoditas_id' => 'Data neraca untuk komoditas dan periode ini sudah pernah diinput.',
            ]);
        }

        $neracaPangan = NeracaPangan::create([
            'komoditas_id'               => $validated['komoditas_id'],
            'periode'                    => $periode,
            'stok_awal'                  => $validated['stok_awal'],
            'produksi'                   => $validated['produksi'],
            'masuk'                      => $validated['masuk'],
            'keluar'                     => $validated['keluar'],
            'kebutuhan_rumah_tangga'     => $validated['kebutuhan_rumah_tangga'],
            'kebutuhan_non_rumah_tangga' => $validated['kebutuhan_non_rumah_tangga'],
            'status'                     => 'menunggu',
            'diinput_oleh'               => $request->user()->id,
            'diajukan_pada'              => now(),
        ]);

        $this->notifikasiPengajuanBaru($neracaPangan, $request->user()->name);

        return redirect()->route('operator.input')
            ->with('justSubmitted', true);
    }


    private function notifikasiPengajuanBaru(NeracaPangan $neracaPangan, string $namaOperator): void
    {
        $komoditasNama = $neracaPangan->komoditas->nama ?? optional(Komoditas::find($neracaPangan->komoditas_id))->nama ?? 'data neraca pangan';

        $penerimaIds = User::whereIn('role', ['verifikator', 'admin'])->pluck('id');

        foreach ($penerimaIds as $userId) {
            Notifikasi::create([
                'user_id' => $userId,
                'judul'   => 'Data baru menunggu verifikasi',
                'pesan'   => "{$namaOperator} mengirim data {$komoditasNama} untuk diverifikasi.",
                'dibaca'  => false,
            ]);
        }
    }


    public function update(Request $request, NeracaPangan $neracaPangan)
    {
        abort_unless($neracaPangan->diinput_oleh === $request->user()->id, 403);

        if ($neracaPangan->status !== 'revisi') {
            return back()->with('status', 'Hanya data berstatus "Perlu Revisi" yang dapat diperbaiki.');
        }

        $validated = $request->validate([
            'stok_awal'                  => ['required', 'numeric'],
            'produksi'                   => ['required', 'numeric', 'min:0'],
            'masuk'                      => ['required', 'numeric', 'min:0'],
            'keluar'                     => ['required', 'numeric', 'min:0'],
            'kebutuhan_rumah_tangga'     => ['required', 'numeric', 'min:0'],
            'kebutuhan_non_rumah_tangga' => ['required', 'numeric', 'min:0'],
        ]);

        $this->pastikanNilaiNeracaTidakMinus($validated);

        $neracaPangan->update([
            'stok_awal'                  => $validated['stok_awal'],
            'produksi'                   => $validated['produksi'],
            'masuk'                      => $validated['masuk'],
            'keluar'                     => $validated['keluar'],
            'kebutuhan_rumah_tangga'     => $validated['kebutuhan_rumah_tangga'],
            'kebutuhan_non_rumah_tangga' => $validated['kebutuhan_non_rumah_tangga'],
            'status'                     => 'menunggu',
            'diajukan_pada'              => now(),
            'diverifikasi_oleh'          => null,
            'diverifikasi_pada'          => null,
        ]);

        $this->notifikasiPengajuanBaru($neracaPangan, $request->user()->name);

        return redirect()->route('operator.data')
            ->with('status', 'Data berhasil diperbaiki dan dikirim ulang untuk verifikasi.');
    }


    /**
     * Tolak data bila hasil neraca (stok awal + produksi + masuk - keluar - kebutuhan RT - kebutuhan non-RT) minus.
     * Rumusnya sama dengan NeracaPangan::getNilaiNeracaAttribute().
     */
    private function pastikanNilaiNeracaTidakMinus(array $data): void
    {
        $nilai = round(
            (float) $data['stok_awal']
            + (float) $data['produksi']
            + (float) $data['masuk']
            - (float) $data['keluar']
            - (float) $data['kebutuhan_rumah_tangga']
            - (float) $data['kebutuhan_non_rumah_tangga'],
            2
        );

        if ($nilai < 0) {
            throw ValidationException::withMessages([
                'nilai_neraca' => 'Nilai neraca pangan tidak boleh minus (hasil perhitungan: '
                    . number_format($nilai, 2, ',', '.')
                    . '). Periksa kembali Barang Keluar dan Kebutuhan, atau tambah Stok Awal, Produksi, atau Barang Masuk.',
            ]);
        }
    }

    public function stokAwal(Request $request)
    {
        $validated = $request->validate([
            'komoditas_id' => ['required', 'integer'],
            'tahun'        => ['required', 'integer'],
            'bulan'        => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $periodeSebelumnya = Carbon::create($validated['tahun'], $validated['bulan'], 1)->subMonth();

        $dataSebelumnya = NeracaPangan::where('komoditas_id', $validated['komoditas_id'])
            ->whereYear('periode', $periodeSebelumnya->year)
            ->whereMonth('periode', $periodeSebelumnya->month)
            ->first();

        if (! $dataSebelumnya) {
            return response()->json(['found' => false]);
        }

        return response()->json([
            'found'     => true,
            'stok_awal' => (DataNeracaController::hitungNilaiNeraca($dataSebelumnya)),
            'periode'   => DataNeracaController::formatPeriode($dataSebelumnya->periode),
        ]);
    }
}