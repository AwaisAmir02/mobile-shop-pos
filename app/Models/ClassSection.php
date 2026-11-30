<?php

namespace App\Models;

use App\Enums\StudentStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A section of a class (5-A, Morning batch): the group a teacher marks
 * attendance for. A class with one group still has one section.
 */
class ClassSection extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'school_class_id', 'name'];

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    /** Who teaches it (Payroll employees). */
    public function teachers(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'class_section_teacher')->orderBy('name');
    }

    /** Its subjects and who teaches each (SectionSubject). */
    public function subjects(): HasMany
    {
        return $this->hasMany(SectionSubject::class)->orderBy('id');
    }

    public function students(): HasMany
    {
        return $this->hasMany(Student::class)->where('status', StudentStatus::Active->value)->orderByRaw('roll_no IS NULL, roll_no + 0, roll_no')->orderBy('name');
    }

    /** "Class 5 - A", or just the class when its only section has no name of its own. */
    public function label(): string
    {
        $class = $this->schoolClass?->name ?? '';

        return $this->name === '' || $this->name === $class ? $class : trim($class.' - '.$this->name, ' -');
    }
}
