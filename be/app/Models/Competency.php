<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Competency extends Model
{
    use SoftDeletes;

    public const LEVEL_LABELS = [
        1 => 'Level 1 - Dasar',
        2 => 'Level 2 - Menengah',
        3 => 'Level 3 - Lanjutan',
        4 => 'Level 4 - Ahli',
    ];

    protected $fillable = [
        'code',
        'name',
        'level',
        'level_label',
        'cluster',
        'description',
        'is_active',
    ];

    protected $casts = [
        'level' => 'integer',
        'is_active' => 'boolean',
    ];

    public static function resolveLevelLabel(int $level): string
    {
        return self::LEVEL_LABELS[$level] ?? "Level {$level}";
    }
}
