<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KuisionerJawabanDetail extends Model
{
    protected $table = 'kuisioner_jawaban_details';

    protected $fillable = [
        'kuisioner_jawaban_id',
        'kuisioner_pertanyaan_id',
        'skor',
    ];

    protected $casts = [
        'skor' => 'integer',
    ];

    public function jawaban(): BelongsTo
    {
        return $this->belongsTo(KuisionerJawaban::class, 'kuisioner_jawaban_id');
    }

    public function pertanyaan(): BelongsTo
    {
        return $this->belongsTo(KuisionerPertanyaan::class, 'kuisioner_pertanyaan_id');
    }
}
