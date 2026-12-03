<?php

namespace App\Models;

use App\Traits\BelongsToStore;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QrisTransaction extends Model
{
    use BelongsToStore, BelongsToTenant, HasFactory, HasUuids;

    protected $fillable = [
        'tenant_id',
        'store_id',
        'store_qris_merchant_id',
        'order_id',
        'reference_id',
        'gateway_transaction_id',
        'qris_type',
        'qr_payload',
        'gross_amount',
        'mdr_rate',
        'mdr_fee',
        'net_amount',
        'issuer_name',
        'customer_pan',
        'rrn',
        'status',
        'expires_at',
        'paid_at',
        'metadata',
    ];

    protected $casts = [
        'gross_amount' => 'decimal:2',
        'mdr_rate' => 'decimal:2',
        'mdr_fee' => 'decimal:2',
        'net_amount' => 'decimal:2',
        'expires_at' => 'datetime',
        'paid_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(StoreQrisMerchant::class, 'store_qris_merchant_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function webhookLogs(): HasMany
    {
        return $this->hasMany(QrisWebhookLog::class);
    }
}
