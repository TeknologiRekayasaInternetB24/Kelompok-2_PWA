<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminProductFilterRequest;
use App\Http\Requests\Admin\SaveProductRequest;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ProductController extends Controller
{
    public function index(AdminProductFilterRequest $request): View
    {
        $filters = $request->validated();
        $search = trim((string) ($filters['q'] ?? ''));
        $categoryId = isset($filters['category_id']) ? (int) $filters['category_id'] : null;

        $query = Product::with(['category', 'subcategory'])
            ->withCount(['variants', 'priceTiers']);

        if ($categoryId) {
            $query->where('category_id', $categoryId);
        }

        if ($search !== '') {
            $like = "%{$search}%";
            $query->where(function (Builder $builder) use ($like): void {
                $builder->where('name', 'like', $like)->orWhere('sku', 'like', $like);
            });
        }

        $products = $query->orderBy('sort_order')->orderByDesc('id')->paginate(10)->withQueryString();
        $categories = Category::orderBy('sort_order')->get();

        return view('admin.products.index', [
            'products' => $products,
            'categories' => $categories,
            'search' => $search,
            'categoryId' => $categoryId,
        ]);
    }

    public function create(): View
    {
        return $this->renderForm(new Product([
            'pricing_type' => Product::PRICING_SATUAN,
            'unit_label' => 'pcs',
            'min_order' => 1,
            'lead_time_days' => 1,
            'is_active' => true,
        ]));
    }

    public function store(SaveProductRequest $request): RedirectResponse
    {
        $product = DB::transaction(fn (): Product => $this->persistProduct(new Product, $request));

        return redirect()
            ->route('admin.products.edit', $product)
            ->with('success', "Produk {$product->name} berhasil ditambahkan.");
    }

    public function edit(Product $product): View
    {
        $product->load(['variants', 'priceTiers', 'finishingOptions']);

        return $this->renderForm($product);
    }

    public function update(SaveProductRequest $request, Product $product): RedirectResponse
    {
        DB::transaction(fn (): Product => $this->persistProduct($product, $request));

        return redirect()
            ->route('admin.products.edit', $product)
            ->with('success', "Produk {$product->name} berhasil diperbarui.");
    }

    public function destroy(Product $product): RedirectResponse
    {
        $this->deletePublicUpload($product->thumbnail);
        foreach ((array) $product->gallery as $img) {
            $this->deletePublicUpload($img);
        }

        $name = $product->name;
        $product->delete();

        return redirect()
            ->route('admin.products.index')
            ->with('success', "Produk {$name} telah dihapus.");
    }

    private function renderForm(Product $product): View
    {
        $categories = Category::with('subcategories')->orderBy('sort_order')->get();

        return view('admin.products.form', [
            'product' => $product,
            'categories' => $categories,
        ]);
    }

    private function persistProduct(Product $product, SaveProductRequest $request): Product
    {
        $data = $request->validated();

        $slug = trim((string) ($data['slug'] ?? ''));
        $slug = $slug !== '' ? Str::slug($slug) : $this->uniqueSlug($data['name'], $product->id);

        $thumbnail = $product->thumbnail;
        if ($request->hasFile('thumbnail_file')) {
            $this->deletePublicUpload($product->thumbnail);
            $thumbnail = '/storage/'.$request->file('thumbnail_file')->store('products', 'public');
        }

        $gallery = collect((array) $product->gallery)
            ->reject(function (string $path) use ($data): bool {
                $removed = in_array($path, (array) ($data['remove_gallery'] ?? []), true);
                if ($removed) {
                    $this->deletePublicUpload($path);
                }

                return $removed;
            })
            ->values()
            ->all();

        foreach ((array) $request->file('gallery_files', []) as $file) {
            $gallery[] = '/storage/'.$file->store('products/gallery', 'public');
        }

        if ($thumbnail && ! in_array($thumbnail, $gallery, true)) {
            array_unshift($gallery, $thumbnail);
        }

        $isMeteran = $data['pricing_type'] === Product::PRICING_METERAN;

        $product->fill([
            'category_id' => (int) $data['category_id'],
            'subcategory_id' => ! empty($data['subcategory_id']) ? (int) $data['subcategory_id'] : null,
            'name' => $data['name'],
            'slug' => $slug,
            'sku' => $data['sku'],
            'short_description' => $data['short_description'] ?? null,
            'description' => $data['description'],
            'pricing_type' => $data['pricing_type'],
            'unit_label' => $data['unit_label'],
            'base_price' => (int) $data['base_price'],
            'min_order' => (int) $data['min_order'],
            'min_length' => $isMeteran ? (float) ($data['min_length'] ?? 0.5) : null,
            'min_width' => $isMeteran ? (float) ($data['min_width'] ?? 0.5) : null,
            'min_area' => $isMeteran ? (float) ($data['min_area'] ?? 1.0) : null,
            'lead_time_days' => (int) $data['lead_time_days'],
            'thumbnail' => $thumbnail ?: '/images/products/product-card.svg',
            'gallery' => $gallery !== [] ? array_values($gallery) : ['/images/products/product-card.svg'],
            'file_guidelines' => $data['file_guidelines'] ?? null,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_featured' => $request->boolean('is_featured'),
            'is_partner_made' => $request->boolean('is_partner_made'),
            'requires_design_file' => $request->boolean('requires_design_file'),
            'counts_pdf_pages' => $request->boolean('counts_pdf_pages'),
            'is_active' => $request->boolean('is_active'),
        ])->save();

        $this->syncVariants($product, (array) ($data['variants'] ?? []));
        $this->syncPriceTiers($product, (array) ($data['price_tiers'] ?? []));
        $this->syncFinishingOptions($product, (array) ($data['finishing_options'] ?? []));

        return $product;
    }

    /**
     * @param  array<int, array<string, mixed>>  $variants
     */
    private function syncVariants(Product $product, array $variants): void
    {
        $rows = collect($variants)
            ->filter(fn (array $v): bool => trim((string) ($v['name'] ?? '')) !== '')
            ->values();

        if ($rows->isEmpty()) {
            $product->variants()->get()->each->delete();

            return;
        }

        $keptIds = [];
        $hasDefault = $rows->contains(fn (array $v): bool => ! empty($v['is_default']));

        foreach ($rows as $index => $row) {
            $payload = [
                'name' => trim((string) $row['name']),
                'sku_suffix' => ! empty($row['sku_suffix']) ? trim((string) $row['sku_suffix']) : null,
                'price_delta' => (int) ($row['price_delta'] ?? 0),
                'is_default' => $hasDefault ? ! empty($row['is_default']) : $index === 0,
                'sort_order' => $index + 1,
                'is_active' => array_key_exists('is_active', $row) ? (bool) $row['is_active'] : true,
            ];

            $existing = ! empty($row['id']) ? $product->variants()->find((int) $row['id']) : null;
            if ($existing) {
                $existing->update($payload);
                $keptIds[] = $existing->id;
            } else {
                $created = $product->variants()->create($payload);
                $keptIds[] = $created->id;
            }
        }

        $product->variants()->whereNotIn('id', $keptIds)->get()->each->delete();
    }

    /**
     * @param  array<int, array<string, mixed>>  $tiers
     */
    private function syncPriceTiers(Product $product, array $tiers): void
    {
        $product->priceTiers()->get()->each->delete();

        $rows = collect($tiers)
            ->filter(fn (array $t): bool => isset($t['min_qty'], $t['unit_price']) && $t['min_qty'] !== '')
            ->sortBy(fn (array $t): int => (int) $t['min_qty']);

        foreach ($rows as $tier) {
            $product->priceTiers()->create([
                'min_qty' => (int) $tier['min_qty'],
                'max_qty' => ! empty($tier['max_qty']) ? (int) $tier['max_qty'] : null,
                'unit_price' => (int) $tier['unit_price'],
            ]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $options
     */
    private function syncFinishingOptions(Product $product, array $options): void
    {
        $product->finishingOptions()->get()->each->delete();

        $rows = collect($options)
            ->filter(fn (array $o): bool => trim((string) ($o['name'] ?? '')) !== '')
            ->values();

        foreach ($rows as $index => $option) {
            $product->finishingOptions()->create([
                'group_name' => trim((string) ($option['group_name'] ?? 'Finishing')) ?: 'Finishing',
                'name' => trim((string) $option['name']),
                'price_type' => $option['price_type'] ?? 'per_unit',
                'price' => (int) ($option['price'] ?? 0),
                'is_default' => ! empty($option['is_default']),
                'sort_order' => $index + 1,
                'is_active' => true,
            ]);
        }
    }

    private function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'produk';
        $slug = $base;
        $counter = 2;

        while (Product::where('slug', $slug)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists()) {
            $slug = "{$base}-{$counter}";
            $counter++;
        }

        return $slug;
    }

    private function deletePublicUpload(?string $path): void
    {
        if ($path && str_starts_with($path, '/storage/')) {
            $relative = substr($path, strlen('/storage/'));
            if (Storage::disk('public')->exists($relative)) {
                Storage::disk('public')->delete($relative);
            }
        }
    }
}
