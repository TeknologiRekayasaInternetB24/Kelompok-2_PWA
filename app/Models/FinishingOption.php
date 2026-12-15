<?php

namespace App\Models;

use App\Support\CacheKeys;
use Database\Factories\FinishingOptionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinishingOption extends Model
{
    /** @use HasFactory<FinishingOptionFactory> */
    use HasFactory;

    protected $fillable = [
        'product_id',
        'group_name',
        'name',
        'price_type',
        'price',
        'is_default',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'is_default' => 'boolean',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saved(static fn () => CacheKeys::forgetProducts());
        static::deleted(static fn () => CacheKeys::forgetProducts());
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
