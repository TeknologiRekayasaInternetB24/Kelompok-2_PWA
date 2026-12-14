<?php

namespace App\Http\Controllers;

use App\Http\Requests\CatalogFilterRequest;
use App\Models\Category;
use App\Models\Product;
use App\Support\StorefrontCache;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

class CategoryController extends Controller
{
    public function index(CatalogFilterRequest $request): View
    {
        return $this->renderListing($request, null);
    }

    public function show(CatalogFilterRequest $request, Category $category): View
    {
        if (! $category->is_active) {
            abort(404);
        }

        return $this->renderListing($request, $category);
    }

    private function renderListing(CatalogFilterRequest $request, ?Category $category): View
    {
        $filters = $request->validated();
        $sort = $filters['sort'] ?? 'terkait';

        $categories = StorefrontCache::navCategories();

        if ($category !== null) {
            $category->setRelation(
                'subcategories',
                $categories->firstWhere('id', $category->id)?->subcategories ?? $category->subcategories()->active()->get(),
            );
        }

        $items = StorefrontCache::catalogProducts();

        if ($category !== null) {
            $items = $items->where('category_id', $category->id);
        }

        if (! empty($filters['sub'])) {
            $subSlug = $filters['sub'];
            $items = $items->filter(fn (Product $product): bool => $product->subcategory?->slug === $subSlug);
        }

        if (! empty($filters['type'])) {
            $items = $items->where('pricing_type', $filters['type']);
        }

        if (isset($filters['min_price'])) {
            $minPrice = (int) $filters['min_price'];
            $items = $items->filter(fn (Product $product): bool => $product->base_price >= $minPrice);
        }

        if (isset($filters['max_price'])) {
            $maxPrice = (int) $filters['max_price'];
            $items = $items->filter(fn (Product $product): bool => $product->base_price <= $maxPrice);
        }

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $items = $items->filter(static function (Product $product) use ($search): bool {
                return mb_stripos((string) $product->name, $search) !== false
                    || mb_stripos((string) $product->short_description, $search) !== false
                    || mb_stripos((string) $product->sku, $search) !== false;
            });
        }

        $sorted = match ($sort) {
            'terbaru' => $items->sortBy([['id', 'desc']]),
            'terlaris' => $items->sortBy([['sold_count', 'desc'], ['id', 'asc']]),
            'harga_asc' => $items->sortBy([['base_price', 'asc'], ['id', 'asc']]),
            'harga_desc' => $items->sortBy([['base_price', 'desc'], ['id', 'asc']]),
            default => $items->sortBy([['is_featured', 'desc'], ['sort_order', 'asc'], ['id', 'asc']]),
        };

        $perPage = 12;
        $page = LengthAwarePaginator::resolveCurrentPage('page');
        $products = (new LengthAwarePaginator(
            $sorted->forPage($page, $perPage)->values(),
            $sorted->count(),
            $perPage,
            $page,
            [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'pageName' => 'page',
            ],
        ))->withQueryString();

        $activeSubcategory = null;
        if (! empty($filters['sub']) && $category) {
            $activeSubcategory = $category->subcategories->firstWhere('slug', $filters['sub']);
        }

        return view('storefront.category', [
            'category' => $category,
            'activeSubcategory' => $activeSubcategory,
            'categories' => $categories,
            'products' => $products,
            'filters' => [
                'q' => $filters['q'] ?? '',
                'sub' => $filters['sub'] ?? '',
                'type' => $filters['type'] ?? '',
                'min_price' => $filters['min_price'] ?? '',
                'max_price' => $filters['max_price'] ?? '',
                'sort' => $sort,
            ],
        ]);
    }
}
