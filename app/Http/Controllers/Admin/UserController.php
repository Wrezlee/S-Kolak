<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Notifikasi;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserController extends Controller
{
    /**
     * Aturan format password: minimal 8 karakter, wajib ada huruf besar,
     * huruf kecil, angka, dan simbol.
     */
    private function passwordRule(): Password
    {
        return Password::min(8)->mixedCase()->numbers()->symbols();
    }

    /**
     * Tampilkan daftar pengguna dengan pencarian nama/ID dan filter role.
     */
    public function index(Request $request)
    {
        $users = User::query()
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->string('search');
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('login_id', 'like', "%{$search}%");
                });
            })
            ->when($request->filled('role'), fn ($query) => $query->where('role', $request->string('role')))
            ->orderBy('role', 'asc')
            ->orderBy('name', 'asc')
            ->paginate(10)
            ->withQueryString();

        return view('admin.manage-user', [
            'users'      => $users,
            'notifCount' => Notifikasi::where('user_id', $request->user()->id)
                ->where('dibaca', false)
                ->count(),
        ]);
    }

    /**
     * Simpan pengguna baru.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'login_id' => ['required', 'string', 'max:50', 'alpha_dash', 'unique:users,login_id'],
            'name'     => ['required', 'string', 'max:150'],
            'role'     => ['required', Rule::in(['admin', 'operator', 'verifikator'])],
            'password' => ['required', 'string', $this->passwordRule()],
        ]);

        $user = User::create([
            'login_id' => $validated['login_id'],
            'name'     => $validated['name'],
            'role'     => $validated['role'],
            'password' => Hash::make($validated['password']),
            'status'   => 'Aktif',
        ]);

        Notifikasi::kirim([$user->id], 'Akun Anda telah dibuat', "Akun Anda telah dibuat oleh admin dengan role {$validated['role']}. Selamat bergabung!");
        Notifikasi::kirim(User::where('role', 'admin')->pluck('id')->diff([$user->id]), 'Pengguna baru ditambahkan', "Akun {$user->name} ({$validated['role']}) telah dibuat.");

        return back()->with('status', 'Pengguna baru berhasil ditambahkan.');
    }

    /**
     * Perbarui data pengguna (nama, role, dan password jika diisi).
     * ID pengguna (login_id) tidak dapat diubah lewat form ini.
     */
    public function update(Request $request, User $user)
    {
        $validated = $request->validate([
            'name'     => ['required', 'string', 'max:150'],
            'role'     => ['required', Rule::in(['admin', 'operator', 'verifikator'])],
            'password' => ['nullable', 'string', $this->passwordRule()],
        ]);

        $roleLama = $user->role;
        $passwordDiubah = !empty($validated['password']);

        $user->name = $validated['name'];
        $user->role = $validated['role'];

        if ($passwordDiubah) {
            $user->password = Hash::make($validated['password']);
        }

        $user->save();

        // Beri tahu operator/verifikator yang bersangkutan jika ada perubahan
        // pada akun mereka (data diri, role, atau password).
        {
            $perubahan = [];

            if ($roleLama !== $validated['role']) {
                $perubahan[] = "role menjadi {$validated['role']}";
            }
            if ($passwordDiubah) {
                $perubahan[] = 'password';
            }

            $pesan = $perubahan
                ? 'Admin memperbarui akun Anda: ' . implode(' dan ', $perubahan) . '.'
                : 'Admin memperbarui data akun Anda.';

            Notifikasi::kirim([$user->id], 'Akun Anda diperbarui', $pesan);
            Notifikasi::kirim(User::where('role', 'admin')->pluck('id')->diff([$user->id]), 'Akun pengguna diperbarui', "Akun {$user->name} diperbarui.");
        }

        return back()->with('status', 'Data pengguna berhasil diperbarui.');
    }

    /**
     * Hapus pengguna.
     */
    public function destroy(User $user)
    {
        // Cegah admin menghapus akunnya sendiri secara tidak sengaja.
        if ($user->id === auth()->id()) {
            return back()->withErrors(['delete' => 'Anda tidak dapat menghapus akun Anda sendiri.']);
        }

        $user->delete();

        Notifikasi::kirim(User::where('role', 'admin')->pluck('id'), 'Pengguna dihapus', "Akun {$user->name} telah dihapus.");

        return back()->with('status', 'Pengguna berhasil dihapus.');
    }
}