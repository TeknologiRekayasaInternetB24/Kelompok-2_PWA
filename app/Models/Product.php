<?php

namespace App\Models;

use App\Support\CacheKeys;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    public const PRICING_SATUAN = 'satuan';

    public const PRICING_METERAN = 'meteran';

    protected $fillable = [
        'category_id',
        'subcategory_id',
        'name',
        'slug',
        'sku',
        'short_description',
        'description',
        'pricing_type',
        'unit_label',
        'base_price',
        'min_order',
        'min_width',
        'min_length',
        'min_area',
        'lead_time_days',
        'is_partner_made',
        'requires_design_file',
        'counts_pdf_pages',
        'weight_grams',
        'thumbnail',
        'gallery',
        'file_guidelines',
        'is_featured',
        'sold_count',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'base_price' => 'integer',
            'min_order' => 'integer',
            'min_width' => 'float',
            'min_length' => 'float',
            'min_area' => 'float',
            'lead_time_days' => 'integer',
            'weight_grams' => 'integer',
            'gallery' => 'array',
            'is_featured' => 'boolean',
            'is_partner_made' => 'boolean',
            'requires_design_file' => 'boolean',
            'counts_pdf_pages' => 'boolean',
            'sold_count' => 'integer',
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
        return $query->where('is_active', true);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(Subcategory::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('sort_order');
    }

    public function priceTiers(): HasMany
    {
        return $this->hasMany(PriceTier::class)->orderBy('min_qty');
    }

    public function finishingOptions(): HasMany
    {
        return $this->hasMany(FinishingOption::class)->orderBy('sort_order');
    }

    public function isMeteran(): bool
    {
        return $this->pricing_type === self::PRICING_METERAN;
    }

    public function hasWholesaleTiers(): bool
    {
        return $this->priceTiers->count() > 1;
    }

    public function startingPrice(): int
    {
        $minTierPrice = $this->priceTiers->min('unit_price');

        return $minTierPrice !== null ? (int) $minTierPrice : (int) $this->base_price;
    }

    /**
     * Label waktu pengerjaan untuk ditampilkan ke pembeli.
     * 0 hari berarti pesanan bisa ditunggu di toko (print, fotokopi).
     */
    public function leadTimeLabel(): string
    {
        return $this->lead_time_days < 1
            ? 'Bisa ditunggu'
            : 'Sekitar '.$this->lead_time_days.' hari kerja';
    }
}
