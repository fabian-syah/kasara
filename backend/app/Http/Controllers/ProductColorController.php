<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductColor;
use App\Models\ProductDetail;
use App\Models\ProductType;
use Illuminate\Http\Request;

class ProductColorController extends Controller
{
    public function index(Request $request)
    {
        $query = ProductColor::with(['productType.brand'])
            ->whereHas('productType', function ($q) {
                $q->whereIn('category', ['imei', 'HP / Gadget']);
            });

        if ($request->filled('product_type_id')) {
            $query->where('product_type_id', $request->product_type_id);
        }

        if ($request->filled('condition')) {
            $query->where('condition', $request->condition);
        }

        if ($request->filled('search')) {
            $search = strtolower(trim((string) $request->search));
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(color) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw("LOWER(COALESCE(ram, '')) LIKE ?", ["%{$search}%"])
                    ->orWhereRaw("LOWER(COALESCE(storage, '')) LIKE ?", ["%{$search}%"])
                    ->orWhereHas('productType', function ($ptq) use ($search) {
                        $ptq->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                            ->orWhereRaw("LOWER(COALESCE(storage, '')) LIKE ?", ["%{$search}%"])
                            ->orWhereRaw("LOWER(COALESCE(ram, '')) LIKE ?", ["%{$search}%"])
                            ->orWhereHas('brand', function ($bq) use ($search) {
                                $bq->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"]);
                            });
                    });
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->latest()->get(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'product_type_id' => 'required|exists:product_types,id',
            'condition' => 'required|in:new,second,ex_ibox',
            'ram' => 'nullable|string|max:50',
            'storage' => 'nullable|string|max:50',
            'color' => 'required|string|max:100',
        ]);

        $productType = ProductType::findOrFail($validated['product_type_id']);
        if (!in_array($productType->category, ['imei', 'HP / Gadget'], true)) {
            return response()->json([
                'message' => 'Tambah warna hanya berlaku untuk tipe produk IMEI / HP.'
            ], 422);
        }

        $validated['ram'] = $this->normalizeNullable($validated['ram'] ?? null);
        $validated['storage'] = $this->normalizeNullable($validated['storage'] ?? null);
        $validated['color'] = trim($validated['color']);

        if ($validated['color'] === '') {
            return response()->json(['message' => 'Warna tidak boleh kosong.'], 422);
        }

        if ($this->colorExists(
            (int) $validated['product_type_id'],
            $validated['condition'],
            $validated['ram'],
            $validated['storage'],
            $validated['color']
        )) {
            return response()->json([
                'message' => 'Warna untuk tipe, kapasitas, dan kondisi ini sudah ada.'
            ], 422);
        }

        $productColor = ProductColor::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Warna berhasil ditambahkan.',
            'data' => $productColor->load('productType.brand'),
        ], 201);
    }

    public function update(Request $request, ProductColor $productColor)
    {
        $validated = $request->validate([
            'product_type_id' => 'sometimes|required|exists:product_types,id',
            'condition' => 'sometimes|required|in:new,second,ex_ibox',
            'ram' => 'nullable|string|max:50',
            'storage' => 'nullable|string|max:50',
            'color' => 'required|string|max:100',
        ]);

        $typeId = (int) ($validated['product_type_id'] ?? $productColor->product_type_id);
        $condition = $validated['condition'] ?? $productColor->condition;
        $ram = array_key_exists('ram', $validated)
            ? $this->normalizeNullable($validated['ram'])
            : $productColor->ram;
        $storage = array_key_exists('storage', $validated)
            ? $this->normalizeNullable($validated['storage'])
            : $productColor->storage;
        $color = trim($validated['color']);

        if ($color === '') {
            return response()->json(['message' => 'Warna tidak boleh kosong.'], 422);
        }

        if ($this->colorExists($typeId, $condition, $ram, $storage, $color, $productColor->id)) {
            return response()->json([
                'message' => 'Warna untuk tipe, kapasitas, dan kondisi ini sudah ada.'
            ], 422);
        }

        $productColor->update([
            'product_type_id' => $typeId,
            'condition' => $condition,
            'ram' => $ram,
            'storage' => $storage,
            'color' => $color,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Warna berhasil diperbarui.',
            'data' => $productColor->load('productType.brand'),
        ]);
    }

    public function destroy(ProductColor $productColor)
    {
        $productColor->delete();

        return response()->json([
            'success' => true,
            'message' => 'Warna berhasil dihapus.',
        ]);
    }

    /**
     * Combine saved master colors (product_colors) and edited unit colors (product_details.color)
     * so StockIn and Inventory edit can suggest/offer all known colors for a model.
     */
    public function options(Request $request)
    {
        $productTypeId = $request->input('product_type_id');
        $productId = $request->input('product_id');
        $brandId = $request->input('brand_id');
        $typeName = $this->normalizeNullable($request->input('type_name'));
        $condition = $this->normalizeNullable($request->input('condition'));
        $ram = $this->normalizeNullable($request->input('ram'));
        $storage = $this->normalizeNullable($request->input('storage'));

        $typeIds = collect();
        $productIds = collect();
        $brandName = null;

        if ($productTypeId) {
            $pt = ProductType::with('brand')->find($productTypeId);
            if ($pt) {
                $siblingTypeIds = ProductType::where('brand_id', $pt->brand_id)
                    ->whereRaw('LOWER(name) = ?', [strtolower($pt->name)])
                    ->pluck('id');
                $typeIds = $typeIds->merge($siblingTypeIds);
                $typeName = $typeName ?? $pt->name;
                $brandId = $brandId ?? $pt->brand_id;
                $brandName = $pt->brand?->name;
            }
        } elseif ($brandId && $typeName) {
            $typeIds = ProductType::where('brand_id', $brandId)
                ->whereRaw('LOWER(name) = ?', [strtolower($typeName)])
                ->pluck('id');
            $brandName = \App\Models\Brand::where('id', $brandId)->value('name');
        }

        if ($productId) {
            $productIds->push((int) $productId);
            $prod = Product::find($productId);
            if ($prod) {
                $typeName = $typeName ?? $prod->name;
                $brandId = $brandId ?? $prod->brand_id;
                $brandName = $brandName ?? $prod->brand;
            }
        }

        if (!$brandName && $brandId) {
            $brandName = \App\Models\Brand::where('id', $brandId)->value('name');
        }

        if ($typeName) {
            $matchingProducts = Product::whereRaw('LOWER(name) = ?', [strtolower($typeName)])
                ->when($brandId || $brandName, function ($q) use ($brandId, $brandName) {
                    $q->where(function ($sq) use ($brandId, $brandName) {
                        if ($brandId) {
                            $sq->where('brand_id', $brandId);
                        }
                        if ($brandName) {
                            $sq->orWhereRaw("LOWER(COALESCE(brand, '')) = ?", [strtolower($brandName)]);
                        }
                    });
                })
                ->pluck('id');
            $productIds = $productIds->merge($matchingProducts);

            if ($typeIds->isEmpty()) {
                $typeIds = ProductType::whereRaw('LOWER(name) = ?', [strtolower($typeName)])
                    ->when($brandId || $brandName, function ($q) use ($brandId, $brandName) {
                        $q->where(function ($sq) use ($brandId, $brandName) {
                            if ($brandId) {
                                $sq->where('brand_id', $brandId);
                            }
                            if ($brandName) {
                                $sq->orWhereHas('brand', fn($bq) => $bq->whereRaw('LOWER(name) = ?', [strtolower($brandName)]));
                            }
                        });
                    })
                    ->pluck('id');
            }
        }

        $typeIds = $typeIds->unique()->filter()->values();
        $productIds = $productIds->unique()->filter()->values();

        $exactColors = [];
        $modelColors = [];

        // 1. Colors from Master Data (Tambah Warna)
        if ($typeIds->isNotEmpty()) {
            $masterColors = ProductColor::whereIn('product_type_id', $typeIds)->get();
            foreach ($masterColors as $row) {
                $val = trim((string) $row->color);
                if ($val === '') {
                    continue;
                }
                if ($this->matchesVariant($row->condition, $row->ram, $row->storage, $condition, $ram, $storage)) {
                    $exactColors[] = $val;
                } else {
                    $modelColors[] = $val;
                }
            }
        } elseif (!$productId && !$typeName) {
            $exactColors = ProductColor::whereNotNull('color')
                ->pluck('color')
                ->map(fn($c) => trim((string) $c))
                ->filter()
                ->values()
                ->all();
        }

        // 2. Colors already edited/saved in Inventory (product_details)
        if ($productIds->isNotEmpty()) {
            $detailRows = ProductDetail::whereIn('product_id', $productIds)
                ->whereNotNull('color')
                ->whereRaw("TRIM(color) != ''")
                ->select('color', 'condition', 'ram', 'storage')
                ->distinct()
                ->get();

            foreach ($detailRows as $row) {
                $val = trim((string) $row->color);
                if ($val === '') {
                    continue;
                }
                if ($this->matchesVariant($row->condition, $row->ram, $row->storage, $condition, $ram, $storage)) {
                    $exactColors[] = $val;
                } else {
                    $modelColors[] = $val;
                }
            }
        }

        // Preserve exact-variant matches first, then model-wide fallbacks, deduplicated case-insensitively
        $seen = [];
        $merged = [];
        foreach (array_merge($exactColors, $modelColors) as $color) {
            $key = strtolower($color);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $merged[] = $color;
            }
        }

        return response()->json([
            'success' => true,
            'data' => $merged,
        ]);
    }

    private function normalizeNullable(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        return $trimmed === '' ? null : $trimmed;
    }

    private function matchesVariant(
        ?string $rowCondition,
        ?string $rowRam,
        ?string $rowStorage,
        ?string $condition,
        ?string $ram,
        ?string $storage
    ): bool {
        if ($condition && strtolower((string) $rowCondition) !== strtolower($condition)) {
            return false;
        }
        if ($ram !== null && strtolower(trim((string) $rowRam)) !== strtolower($ram)) {
            return false;
        }
        if ($storage !== null && strtolower(trim((string) $rowStorage)) !== strtolower($storage)) {
            return false;
        }
        return true;
    }

    private function colorExists(
        int $typeId,
        string $condition,
        ?string $ram,
        ?string $storage,
        string $color,
        ?int $ignoreId = null
    ): bool {
        $query = ProductColor::where('product_type_id', $typeId)
            ->where('condition', $condition)
            ->whereRaw('LOWER(TRIM(color)) = ?', [strtolower(trim($color))]);

        if ($ram !== null) {
            $query->whereRaw('LOWER(TRIM(ram)) = ?', [strtolower($ram)]);
        } else {
            $query->where(fn($q) => $q->whereNull('ram')->orWhereRaw("TRIM(ram) = ''"));
        }

        if ($storage !== null) {
            $query->whereRaw('LOWER(TRIM(storage)) = ?', [strtolower($storage)]);
        } else {
            $query->where(fn($q) => $q->whereNull('storage')->orWhereRaw("TRIM(storage) = ''"));
        }

        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }

        return $query->exists();
    }
}
