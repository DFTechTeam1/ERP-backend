<?php

namespace Modules\Production\Models;

use App\Enums\Production\EventType;
use App\Enums\Production\ProjectLeadStatus;
use App\Models\User;
use App\Traits\LogDescriptionDefiner;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Company\Models\City;
use Modules\Company\Models\ProjectClass;
use Modules\Hrd\Models\Employee;
use Modules\Production\Database\Factories\ProjectLeadFactory;
use Modules\Production\Observers\ProjectLeadObserver;

#[ObservedBy(ProjectLeadObserver::class)]
class ProjectLead extends Model
{
    use HasFactory, LogDescriptionDefiner;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'uid',
        'name',
        'customer_phone',
        'project_date',
        'event_type',
        'venue',
        'city_id',
        'pic_id',
        'collaboration',
        'note',
        'total_led',
        'lead_detail',
        'project_class_id',
        'created_by',
        'updated_by',
        'is_final',
        'cell_options',
        'skip_check',
        'project_deal_id',
        'status',
        'cancel_reason',
        'cancel_at',
        'cancel_by',
    ];

    protected static function newFactory(): ProjectLeadFactory
    {
        return ProjectLeadFactory::new();
    }

    protected function casts()
    {
        return [
            'event_type' => EventType::class,
            'status' => ProjectLeadStatus::class,
        ];
    }

    public function picId(): Attribute
    {
        return Attribute::make(
            get: fn($value) => $value ? json_decode($value, true) : [],
            set: fn($value) => $value ? json_encode($value) : null
        );
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function followUps(): HasMany
    {
        return $this->hasMany(ProjectLeadFollowUp::class, 'project_lead_id');
    }

    public function projectClass(): BelongsTo
    {
        return $this->belongsTo(ProjectClass::class, 'project_class_id');
    }

    public function projectDeal(): BelongsTo
    {
        return $this->belongsTo(ProjectDeal::class, 'project_deal_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }

    public function cancelBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancel_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'updated_by');
    }
}
