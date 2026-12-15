<?php

namespace App\Support;

use App\Models\Category;
use App\Models\PriceTier;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Subcategory;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Cache;

/**
 * Menyimpan data cache dalam bentuk array skalar agar aman dipakai bersama
 * pengaturan serializable_classes=false pada store database.
 */
final class StorefrontCache
{
    /**
     * @return EloquentCollection<int, Category>
     */
    public static function navCategories(): EloquentCollection
    {
        /** @var array<int, array<string, mixed>> $cached */
        $cached = Cache::remember(
            CacheKeys::NAV_CATEGORIES,
            CacheKeys::TTL_NAV_CATEGORIES,
            static function (): array {
                return Category::active()
                    ->with(['subcategories' => fn ($query) => $query->active()])
                    ->get()
                    ->map(static fn (Category $category): array => [
                        'attributes' => $category->getAttributes(),
                        'subcategories' => $category->subcategories
                            ->map(static fn (Subcategory $sub): array => $sub->getAttributes())
                            ->values()
                            ->all(),
                    ])
                    ->values()
                    ->all();
            },
        );

        $categories = array_map(static function (array $row): Category {
            /** @var Category $category */
            $category = (new Category)->newFromBuilder($row['attributes']);
            $subcategories = array_map(
                static fn (array $subRow): Subcategory => (new Subcategory)->newFromBuilder($subRow),
                $row['subcategories'],
            );
            $category->setRelation('subcategories', (new Subcategory)->newCollection($subcategories));

            return $category;
        }, $cached);

        return (new Category)->newCollection($categories);
    }

    /**
     * @return array<string, string|null>
     */
    public static function siteSettingsArray(): array
    {
        /** @var array<string, string|null> $settings */
        $settings = Cache::remember(
            CacheKeys::SITE_SETTINGS,
            CacheKeys::TTL_SITE_SETTINGS,
            static fn (): array => Setting::query()->pluck('value', 'key')->all(),
        );

        return $settings;
    }

    /**
     * @return SupportCollection<string, string|null>
     */
    public static function siteSettings(): SupportCollection
    {
        return collect(self::siteSettingsArray());
    }

    /**
     * @return array{categories: EloquentCollection<int, Category>, featuredProducts: EloquentCollection<int, Product>}
     */
    public static function homeData(): array
    {
        /** @var array{categories: array<int, array<string, mixed>>, featuredProducts: array<int, array<string, mixed>>} $cached */
        $cached = Cache::remember(
            CacheKeys::HOME_PRODUCTS,
            CacheKeys::TTL_PRODUCTS,
            static function (): array {
                $categories = Category::active()
                    ->with([
                        'subcategories' => fn ($query) => $query->active(),
                        'products' => fn ($query) => $query->active()
                            ->with(['priceTiers', 'category'])
                            ->orderBy('sort_order'),
                    ])
                    ->get();

                $featuredProducts = Product::active()
                    ->where('is_featured', true)
                    ->with(['category', 'priceTiers'])
                    ->orderByDesc('sold_count')
                    ->limit(10)
                    ->get();

                return [
                    'categories' => $categories
                        ->map(static fn (Category $category): array => [
                            'attributes' => $category->getAttributes(),
                            'subcategories' => $category->subcategories
                                ->map(static fn (Subcategory $sub): array => $sub->getAttributes())
                                ->values()
                                ->all(),
                            'products' => $category->products
                                ->map(static fn (Product $product): array => self::serializeProduct($product))
                                ->values()
                                ->all(),
                        ])
                        ->values()
                        ->all(),
                    'featuredProducts' => $featuredProducts
                        ->map(static fn (Product $product): array => self::serializeProduct($product))
                        ->values()
                        ->all(),
                ];
            },
        );

        $categories = array_map(static function (array $row): Category {
            /** @var Category $category */
            $category = (new Category)->newFromBuilder($row['attributes']);
            $subcategories = array_map(
                static fn (array $subRow): Subcategory => (new Subcategory)->newFromBuilder($subRow),
                $row['subcategories'],
            );
            $products = array_map(
                static fn (array $productRow): Product => self::hydrateProduct($productRow),
                $row['products'],
            );

            $category->setRelation('subcategories', (new Subcategory)->newCollection($subcategories));
            $category->setRelation('products', (new Product)->newCollection($products));

            return $category;
        }, $cached['categories']);

        $featuredProducts = array_map(
            static fn (array $productRow): Product => self::hydrateProduct($productRow),
            $cached['featuredProducts'],
        );

        return [
            'categories' => (new Category)->newCollection($categories),
            'featuredProducts' => (new Product)->newCollection($featuredProducts),
        ];
    }

    /**
     * @return EloquentCollection<int, Product>
     */
    public static function catalogProducts(): EloquentCollection
    {
        /** @var array<int, array<string, mixed>> $cached */
        $cached = Cache::remember(
            CacheKeys::CATALOG_PRODUCTS,
            CacheKeys::TTL_PRODUCTS,
            static function (): array {
                return Product::active()
                    ->with(['category', 'subcategory', 'priceTiers'])
                    ->orderBy('id')
                    ->get()
                    ->map(static fn (Product $product): array => self::serializeProduct($product))
                    ->values()
                    ->all();
            },
        );

        $products = array_map(
            static fn (array $row): Product => self::hydrateProduct($row),
            $cached,
        );

        return (new Product)->newCollection($products);
    }

    /**
     * @return array<string, mixed>
     */
    private static function serializeProduct(Product $product): array
    {
        return [
            'attributes' => $product->getAttributes(),
            'category' => $product->relationLoaded('category') && $product->category
                ? $product->category->getAttributes()
                : null,
            'subcategory' => $product->relationLoaded('subcategory') && $product->subcategory
                ? $product->subcategory->getAttributes()
                : null,
            'price_tiers' => $product->relationLoaded('priceTiers')
                ? $product->priceTiers->map(static fn (PriceTier $tier): array => $tier->getAttributes())->values()->all()
                : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function hydrateProduct(array $row): Product
    {
        /** @var Product $product */
        $product = (new Product)->newFromBuilder($row['attributes']);

        $product->setRelation(
            'category',
            $row['category'] !== null ? (new Category)->newFromBuilder($row['category']) : null,
        );

        if (array_key_exists('subcategory', $row)) {
            $product->setRelation(
                'subcategory',
                $row['subcategory'] !== null ? (new Subcategory)->newFromBuilder($row['subcategory']) : null,
            );
        }

        $tiers = array_map(
            static fn (array $tierRow): PriceTier => (new PriceTier)->newFromBuilder($tierRow),
            $row['price_tiers'],
        );
        $product->setRelation('priceTiers', (new PriceTier)->newCollection($tiers));

        return $product;
    }
}
