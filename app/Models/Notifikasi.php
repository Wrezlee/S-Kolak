<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Notifikasi extends Model
{
    protected $table = 'notifikasi';

    protected $fillable = [
        'user_id',
        'judul',
        'pesan',
        'dibaca',
        'dibaca_pada',
    ];

    protected $casts = [
        'dibaca' => 'boolean',
        'dibaca_pada' => 'datetime',
    ];

    /**
     * Kirim satu notifikasi ke setiap id user (duplikat & null diabaikan).
     * Satu pintu untuk semua pengirim, supaya tidak ada penerima yang terlewat.
     */
    public static function kirim(iterable $userIds, string $judul, string $pesan): void
    {
        foreach (collect($userIds)->filter()->unique() as $id) {
            static::create(['user_id' => $id, 'judul' => $judul, 'pesan' => $pesan, 'dibaca' => false]);
        }
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}