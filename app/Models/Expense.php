<?php

namespace App\Models;

use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HasCancellation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends Model
{
    use BelongsToShop, BelongsToBranch, HasCancellation;

    /** Set on a paid salary: this row belongs to its payslip and only changes through it. */
    public function payslip(): BelongsTo
    {
        return $this->belongsTo(Payslip::class);
    }

    protected $fillable = [
        'shop_id',
        'user_id',
        'payslip_id',
        'employee_advance_id',
        // What a partner courier kept from the COD it paid a courier (App\Actions\CodDeposits::fromPartner).
        'cod_deposit_id',
        // Paid to a franchise (App\Actions\Franchises).
        'franchise_id',
        'payment_method',
        'shop_account_id',
        'description',
        'amount',
        'expense_date',
        'status',
        'cancelled_at',
        // Company group P2: an agency's expense on a project, for its profit.
        'project_id',
        'retainer_id',
        // Spare parts used on a machine (App\Actions\MaintenanceJobs): no cash paid.
        'maintenance_job_id',
        'cancelled_by',
        'cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'expense_date' => 'date',
            'status' => RecordStatus::class,
            'cancelled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
