<?php

namespace App\Models;

use App\Enums\CertificateKind;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A leaving or character certificate issued to a student, numbered per school (LC-0001, CC-0001). */
class StudentCertificate extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'student_id', 'kind', 'number', 'issued_on', 'conduct', 'details', 'user_id'];

    protected function casts(): array
    {
        return ['kind' => CertificateKind::class, 'issued_on' => 'date', 'details' => 'array'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
