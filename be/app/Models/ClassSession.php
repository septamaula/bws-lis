<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClassSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'training_class_id',
        'training_material_id',
        'material_code',
        'session_number',
        'session_name',
        'session_date',
        'start_time',
        'end_time',
        'duration_hours',
        'topic',
        'day',
        'trainer_name',
        'location_or_url',
        'material_file_name',
    ];

    protected $casts = [
        'training_material_id' => 'integer',
        'session_number' => 'integer',
        'day' => 'integer',
        'duration_hours' => 'float',
        'session_date' => 'date',
    ];

    public function trainingClass(): BelongsTo
    {
        return $this->belongsTo(TrainingClass::class, 'training_class_id');
    }

    public function trainingMaterial(): BelongsTo
    {
        return $this->belongsTo(TrainingMaterial::class, 'training_material_id');
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(ClassAttendance::class, 'class_session_id');
    }
}
