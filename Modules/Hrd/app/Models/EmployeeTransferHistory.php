<?php

namespace Modules\Hrd\Models;

use App\Enums\Employee\TransferHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Company\Models\PositionBackup;
use Modules\Hrd\Database\Factories\EmployeeTransferHistoryFactory;
use Override;

// use Modules\Hrd\Database\Factories\EmployeeTransferHistoryFactory;

class EmployeeTransferHistory extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'employee_id',
        'from_position_id',
        'from_position_name',
        'to_position_id',
        'to_position_name',
        'transfer_type',
        'from_work_location_id',
        'from_work_location_name',
        'to_work_location_id',
        'to_work_location_name',
        'from_cost_center_id',
        'from_cost_center_name',
        'to_cost_center_id',
        'to_cost_center_name',
        'to_boss_id',
        'to_boss_name',
        'from_boss_id',
        'from_boss_name',
        'to_employment_status_name',
        'to_employment_status_id',
        'from_employment_status_name',
        'from_employment_status_id',
        'status',
        'effective_date',
        'transferred_by',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'transfer_type' => TransferHistory::class
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function toPosition(): BelongsTo
    {
        return $this->belongsTo(PositionBackup::class, 'to_position_id');
    }

    public function toWorkLocation(): BelongsTo
    {
        return $this->belongsTo(GreatdayWorkLocation::class, 'to_work_location_id');
    }

    public function fromWorkLocation(): BelongsTo
    {
        return $this->belongsTo(GreatdayWorkLocation::class, 'from_work_location_id');
    }

    public function toCostCenter(): BelongsTo
    {
        return $this->belongsTo(GreatdayCostCenter::class, 'to_cost_center_id');
    }

    public function fromCostCenter(): BelongsTo
    {
        return $this->belongsTo(GreatdayCostCenter::class, 'from_cost_center_id');
    }

    public function toEmploymentStatus(): BelongsTo
    {
        return $this->belongsTo(EmploymentStatus::class, 'to_employment_status_id');
    }

    public function fromEmploymentStatus(): BelongsTo
    {
        return $this->belongsTo(EmploymentStatus::class, 'from_employment_status_id');
    }

    public function toBoss(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'to_boss_id');
    }

    protected static function newFactory(): EmployeeTransferHistoryFactory
    {
        return EmployeeTransferHistoryFactory::new();
    }

    protected function scopePendingHistories(Builder $builder): void
    {
        $nowDate = date('Y-m-d');
        $builder->whereNot('transfer_type', 'termination')
            ->whereDate('effective_date', '<=', $nowDate)
            ->where('status', 'pending');
    }

    protected function scopePendingHistoriesRelation(Builder $builder): void
    {
        $builder->with([
            'employee:id,nickname,employee_id,name,email'
        ]);
    }

    protected function scopePendingResign(Builder $builder): void
    {
        $nowDate = date('Y-m-d', strtotime('+1 day'));
        $builder->where('transfer_type', 'termination')
            ->whereDate('effective_date', '<=', $nowDate)
            ->where('status', 'pending');
    }
}
