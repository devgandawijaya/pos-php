<?php

namespace App\Models;

use App\Traits\BelongsToStore;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StoreQrisMerchant extends Model
{
    use BelongsToStore, BelongsToTenant, HasFactory, HasUuids;

    protected $fillable = [
        'tenant_id',
        'store_id',
        'merchant_name',
        'merchant_city',
        'postal_code',
        'nmid',
        'sub_merchant_id',
        'gateway_provider',
        'static_qris_payload',
        'mdr_rate',
        'owner_name',
        'owner_nik',
        'business_type',
        'ktp_image_path',
        'store_photo_path',
        'bank_code',
        'bank_name',
        'bank_account_number',
        'bank_account_holder',
        'available_balance',
        'pending_balance',
        'total_settled',
        'status',
        'rejection_reason',
        'submitted_by',
        'verified_by',
        'submitted_at',
        'verified_at',
        'metadata',
    ];

    protected $casts = [
        'mdr_rate' => 'decimal:2',
        'available_balance' => 'decimal:2',
        'pending_balance' => 'decimal:2',
        'total_settled' => 'decimal:2',
        'submitted_at' => 'datetime',
        'verified_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(QrisTransaction::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(StoreSettlement::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
