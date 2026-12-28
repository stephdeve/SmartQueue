<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Règlement d'un abonnement (FedaPay). */
class Payment extends Model
{
    protected $fillable = [
        'establishment_id',
        'user_id',
        'provider',
        'provider_transaction_id',
        'reference',
        'plan',
        'billing_cycle',
        'months',
        'amount',
        'currency',
        'status',
        'paid_at',
        'applied_at',
        'period_end',
        'meta',
    ];

    protected $casts = [
        'months' => 'integer',
        'amount' => 'integer',
        'paid_at' => 'datetime',
        'applied_at' => 'datetime',
        'period_end' => 'datetime',
        'meta' => 'array',
    ];

    public function establishment()
    {
        return $this->belongsTo(Establishment::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
