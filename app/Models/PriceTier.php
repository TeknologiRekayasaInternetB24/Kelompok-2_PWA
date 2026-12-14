<?php

namespace App\Models;

use App\Support\CacheKeys;
use Database\Factories\PriceTierFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PriceTier extends Model
{
    /** @use HasFactory<PriceTierFactory> */
    use HasFactory;

    protected $fillable = [
        'product_id',
        'min_qty',
        'max_qty',
        'unit_price',
    ];

    protected function casts(): array
    {
        return [
            'min_qty' => 'integer',
            'max_qty' => 'integer',
            'unit_price' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saved(static fn () => CacheKeys::forgetProducts());
        static::deleted(static fn () => CacheKeys::forgetProducts());
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
