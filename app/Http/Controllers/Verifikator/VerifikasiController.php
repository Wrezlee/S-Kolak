<?php

namespace App\Http\Controllers\Verifikator;

use App\Http\Controllers\Controller;
use App\Models\NeracaPangan;
use App\Models\Notifikasi;
use App\Models\RiwayatVerifikasiNeraca;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class VerifikasiController extends Controller
{
    /**
     * Daftar data neraca pangan yang berstatus "menunggu" verifikasi.
     * Bisa ditinjau oleh verifikator mana pun (tidak difilter per user).
     */
    public function index(Request $request)
    {
        $pending = NeracaPangan::with(['komoditas', 'operator'])
            ->where('status', 'menunggu')
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->string('search');
                $query->where(function ($q) use ($search) {
                    $q->whereHas('komoditas', fn ($q2) => $q2->where('nama', 'like', "%{$search}%"))
                      ->orWhereHas('operator', fn ($q2) => $q2->where('name', 'like', "%{$search}%"));
                });
            })
            ->filterUrut($request)
            ->paginate(10)
            ->withQueryString();

        return view('verifikator.data-menunggu-verif', [
            'pending'    => $pending,
            'notifCount' => Notifikasi::where('user_id', $request->user()->id)
                ->where('dibaca', false)
                ->count(),
        ]);
    }

    /**
     * Halaman detail satu data neraca pangan untuk ditinjau & diverifikasi.
     */
    public function show(Request $request, NeracaPangan $neracaPangan)
    {
        $neracaPangan->load(['komoditas', 'operator']);

        return view('verifikator.verifikasi-detail', [
            'item'         => $neracaPangan,
            'pendingCount' => NeracaPangan::where('status', 'menunggu')->count(),
            'notifCount'   => Notifikasi::where('user_id', $request->user()->id)
                ->where('dibaca', false)
                ->count(),
        ]);
    }

    /**
     * Daftar riwayat data neraca pangan yang sudah selesai diverifikasi
     * (valid maupun dikembalikan untuk revisi). Bisa dilihat oleh
     * verifikator mana pun, tidak difilter per user.
     */
    public function riwayat(Request $request)
    {
        $riwayat = NeracaPangan::with(['komoditas', 'operator'])
            ->sudahDiverifikasi()
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->string('search');
                $query->where(function ($q) use ($search) {
                    $q->whereHas('komoditas', fn ($q2) => $q2->where('nama', 'like', "%{$search}%"))
                      ->orWhereHas('operator', fn ($q2) => $q2->where('name', 'like', "%{$search}%"));
                });
            })
            ->filterUrut($request)
            ->paginate(10)
            ->withQueryString();

        return view('verifikator.riwayat', [
            'riwayat'    => $riwayat,
            'notifCount' => Notifikasi::where('user_id', $request->user()->id)
                ->where('dibaca', false)
                ->count(),
        ]);
    }

    /**
     * Halaman detail (read-only) satu riwayat verifikasi.
     */
    public function riwayatShow(Request $request, NeracaPangan $neracaPangan)
    {
        abort_unless(in_array($neracaPangan->status, ['valid', 'revisi']), 404);

        $neracaPangan->load(['komoditas', 'operator', 'verifikator']);

        return view('verifikator.riwayat-detail', [
            'item'       => $neracaPangan,
            'notifCount' => Notifikasi::where('user_id', $request->user()->id)
                ->where('dibaca', false)
                ->count(),
        ]);
    }

    /**
     * Proses hasil verifikasi: tandai valid atau kembalikan untuk revisi,
     * catat ke riwayat verifikasi, dan beri notifikasi ke operator terkait
     * serta ke seluruh admin (untuk pemantauan).
     */
    public function update(Request $request, NeracaPangan $neracaPangan)
    {
        $validated = $request->validate([
            'status'  => ['required', Rule::in(['valid', 'revisi'])],
            'catatan' => ['nullable', 'string', 'max:1000'],
        ]);

        $statusLama = $neracaPangan->status;

        $neracaPangan->update([
            'status'             => $validated['status'],
            'keterangan'         => $validated['catatan'] ?: $neracaPangan->keterangan,
            'diverifikasi_oleh'  => Auth::id(),
            'diverifikasi_pada'  => now(),
        ]);

        RiwayatVerifikasiNeraca::create([
            'neraca_pangan_id'    => $neracaPangan->id,
            'verifikator_id'      => Auth::id(),
            'status_lama'         => $statusLama,
            'status_baru'         => $validated['status'],
            'catatan'             => $validated['catatan'] ?? null,
            'tanggal_verifikasi'  => now(),
        ]);

        $valid = $validated['status'] === 'valid';
        $nama  = $neracaPangan->komoditas->nama;
        $judul = $valid ? 'Data divalidasi' : 'Data dikembalikan untuk revisi';

        $pesanOperator = $valid ? "Data {$nama} telah divalidasi oleh verifikator." : "Data {$nama} dikembalikan untuk revisi.";
        if (!empty($validated['catatan'])) {
            $pesanOperator .= " Catatan verifikator: \"{$validated['catatan']}\"";
        }
        Notifikasi::kirim([$neracaPangan->diinput_oleh], $judul, $pesanOperator);

        // Admin & seluruh verifikator (termasuk pelaku) ikut mendapat kabar.
        Notifikasi::kirim(
            User::whereIn('role', ['admin', 'verifikator'])->pluck('id')->diff([$neracaPangan->diinput_oleh]),
            $judul,
            $valid ? "{$request->user()->name} memvalidasi data {$nama}." : "{$request->user()->name} mengembalikan data {$nama} untuk revisi."
        );

        return redirect()
            ->route('verifikator.menunggu')
            ->with('status', $validated['status'] === 'valid'
                ? 'Data berhasil divalidasi.'
                : 'Data dikembalikan untuk revisi.');
    }
}