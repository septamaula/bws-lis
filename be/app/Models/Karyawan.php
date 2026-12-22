<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Karyawan extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'karyawan';

    protected $primaryKey = 'karyawan_id';

    protected $fillable = [
        'nik',
        'nama',
        'nama_panggilan',
        'jk',
        'email',
        'hp',
        'bank_name',
        'account_number',
        'account_name',
        'departemen',
        'direktorat',
        'unit',
        'jabatan',
        'kantor_cabang',
        'golongan',
        'st_kerja',
        'tgl_masuk',
        'foto',
        'role_name',
        'target_jam_pelatihan',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'target_jam_pelatihan' => 'integer',
        'tgl_masuk' => 'date',
    ];

    /**
     * Relasi ke User Akun Login terhubung (karyawan_id)
     */
    public function user()
    {
        return $this->hasOne(User::class, 'karyawan_id', 'karyawan_id');
    }

    /**
     * Relasi ke pendaftaran kelas / pelatihan
     */
    public function enrollments()
    {
        return $this->hasMany(ClassEnrollment::class, 'user_id', 'karyawan_id');
    }

    /**
     * Kompetensi aktual yang melekat pada karyawan
     */
    public function competencies()
    {
        return $this->hasMany(EmployeeCompetency::class, 'karyawan_id', 'karyawan_id');
    }

    /**
     * Riwayat perubahan / perolehan kompetensi karyawan
     */
    public function competencyHistories()
    {
        return $this->hasMany(EmployeeCompetencyHistory::class, 'karyawan_id', 'karyawan_id')
            ->orderByDesc('recorded_at');
    }
}
