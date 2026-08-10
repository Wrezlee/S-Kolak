<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Login via login_id + password, mengembalikan Sanctum personal access token.
     * Dipakai oleh konsumen API eksternal (mis. aplikasi mobile / sistem lain),
     * berbeda dari auth berbasis session yang dipakai di web (browser.bind).
     */
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'login_id' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('login_id', $credentials['login_id'])->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages([
                'login_id' => ['Login ID atau password salah.'],
            ]);
        }

        if ($user->status !== 'Aktif') {
            throw ValidationException::withMessages([
                'login_id' => ['Akun tidak aktif. Hubungi admin.'],
            ]);
        }

        // Hapus token lama dengan nama yang sama supaya tidak menumpuk setiap login.
        $user->tokens()->where('name', 'api-token')->delete();

        $token = $user->createToken('api-token')->plainTextToken;
        $user->forceFill(['last_login_at' => now()])->save();

        return response()->json([
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => [
                'id' => $user->id,
                'login_id' => $user->login_id,
                'name' => $user->name,
                'role' => $user->role,
            ],
        ]);
    }

    /**
     * Cabut token yang sedang dipakai request ini saja (logout dari 1 device).
     */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Berhasil logout.']);
    }

    /**
     * Info user yang sedang login (dipakai FE untuk cek role setelah login).
     */
    public function me(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'id' => $user->id,
            'login_id' => $user->login_id,
            'name' => $user->name,
            'role' => $user->role,
        ]);
    }
}