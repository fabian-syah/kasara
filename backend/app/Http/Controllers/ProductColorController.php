<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\MasterColor;
use App\Models\Product;
use App\Models\ProductColor;
use App\Models\ProductDetail;
use App\Models\ProductType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductColorController extends Controller
{
    public function masterIndex()
    {
        return response()->json([
            'success' => true,
            'data' => MasterColor::orderBy('name')->get(['id', 'name', 'created_at', 'updated_at']),
        ]);
    }

    /**
     * Add comma-separated preset colors (e.g. "hitam, putih, pink") into master_colors.
     * Normalized to lowercase and deduplicated case-insensitively (e.g. "Putih, putih" -> "putih").
     */
    public function masterStore(Request $request)
    {
        $validated = $request->validate([
            'names' => 'required|string|max:2000',
        ]);

        $rawParts = explode(',', $validated['names']);
        $normalized = [];
        foreach ($rawParts as $part) {
            $clean = $this->normalizeColorName($part);
            if ($clean !== '') {
                $normalized[$clean] = $clean;
            }
        }

        $candidates = array_values($normalized);
        if (empty($candidates)) {
            return response()->json([
                'message' => 'Masukkan minimal satu nama warna yang valid (pisahkan dengan koma).',
            ], 422);
        }

        $existing = MasterColor::pluck('name')
            ->map(fn($n) => $this->normalizeColorName((string) $n))
            ->filter()
            ->flip()
            ->all();

        $added = [];
        $skipped = [];

        foreach ($candidates as $colorName) {
            if (isset($existing[$colorName])) {
                $skipped[] = $colorName;
                continue;
            }
            $created = MasterColor::create(['name' => $colorName]);
            $added[] = $created->name;
            $existing[$colorName] = true;
        }

        $message = count($added) > 0
            ? count($added) . ' warna berhasil ditambahkan ke daftar pilihan.'
            : 'Semua warna tersebut sudah ada di daftar pilihan.';

        return response()->json([
            'success' => true,
            'message' => $message,
            'added' => $added,
            'skipped' => $skipped,
            'data' => MasterColor::orderBy('name')->get(['id', 'name', 'created_at', 'updated_at']),
        ], count($added) > 0 ? 201 : 200);
    }

    public function masterDestroy(MasterColor $masterColor)
    {
        $masterColor->delete();

        return response()->json([
            'success' => true,
            'message' => 'Pilihan warna berhasil dihapus.',
        ]);
    }

    public function index(Request $request)
    {
        $query = ProductColor::with(['productType.brand'])
            ->whereHas('productType', function ($q) {
                $q->whereIn('category', ['imei', 'HP / Gadget']);
            });

        if ($request->filled('product_type_id')) {
            $query->where('product_type_id', $request->product_type_id);
        }

        if ($request->filled('search')) {
            $search = strtolower(trim((string) $request->search));
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(color) LIKE ?', ["%{$search}%"])
                    ->orWhereHas('productType', function ($ptq) use ($search) {
                        $ptq->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                            ->orWhereHas('brand', function ($bq) use ($search) {
                                $bq->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"]);
                            });
                    });
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->latest('id')->get(),
        ]);
    }

    /**
     * Save or sync selected color chips for an IMEI product type.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'product_type_id' => 'required|exists:product_types,id',
            'colors' => 'nullable|array',
            'colors.*' => 'nullable|string|max:100',
            'color' => 'nullable|string|max:100',
            'sync' => 'nullable|boolean',
        ]);

        $typeId = (int) $validated['product_type_id'];
        $productType = ProductType::findOrFail($typeId);
        if (!in_array($productType->category, ['imei', 'HP / Gadget'], true)) {
            return response()->json([
                'message' => 'Tambah warna hanya berlaku untuk tipe produk IMEI / HP.',
            ], 422);
        }

        $rawList = [];
        if ($request->has('colors') && is_array($request->colors)) {
            $rawList = $request->colors;
        } elseif ($request->filled('color')) {
            $rawList = explode(',', (string) $request->color);
        }

        $normalizedColors = [];
        foreach ($rawList as $c) {
            $clean = $this->normalizeColorName((string) $c);
            if ($clean !== '') {
                $normalizedColors[$clean] = $clean;
            }
        }
        $normalizedColors = array_values($normalizedColors);

        if (empty($normalizedColors)) {
            return response()->json([
                'message' => 'Pilih minimal satu warna terlebih dahulu.',
            ], 422);
        }

        $shouldSync = $request->has('colors') && $request->boolean('sync', true);

        $savedRows = DB::transaction(function () use ($typeId, $normalizedColors, $shouldSync) {
            $existingRows = ProductColor::where('product_type_id', $typeId)->get();
            $existingMap = [];
            foreach ($existingRows as $row) {
                $norm = $this->normalizeColorName((string) $row->color);
                $existingMap[$norm] = $row;
            }

            if ($shouldSync) {
                $keepSet = array_flip($normalizedColors);
                foreach ($existingRows as $row) {
                    $norm = $this->normalizeColorName((string) $row->color);
                    if (!isset($keepSet[$norm])) {
                        $row->delete();
                    }
                }
            }

            foreach ($normalizedColors as $colorName) {
                if (!isset($existingMap[$colorName])) {
                    ProductColor::create([
                        'product_type_id' => $typeId,
                        'color' => $colorName,
                    ]);
                } elseif ($existingMap[$colorName]->color !== $colorName) {
                    $existingMap[$colorName]->update(['color' => $colorName]);
                }
            }

            return ProductColor::with(['productType.brand'])
                ->where('product_type_id', $typeId)
                ->orderBy('color')
                ->get();
        });

        return response()->json([
            'success' => true,
            'message' => 'Warna produk berhasil disimpan.',
            'data' => $savedRows,
        ], 201);
    }

    public function update(Request $request, ProductColor $productColor)
    {
        $validated = $request->validate([
            'product_type_id' => 'sometimes|required|exists:product_types,id',
            'color' => 'required|string|max:100',
        ]);

        $typeId = (int) ($validated['product_type_id'] ?? $productColor->product_type_id);
        $color = $this->normalizeColorName((string) $validated['color']);

        if ($color === '') {
            return response()->json(['message' => 'Warna tidak boleh kosong.'], 422);
        }

        $duplicate = ProductColor::where('product_type_id', $typeId)
            ->whereRaw('LOWER(TRIM(color)) = ?', [$color])
            ->where('id', '!=', $productColor->id)
            ->exists();

        if ($duplicate) {
            return response()->json([
                'message' => 'Warna tersebut sudah terdaftar untuk tipe produk ini.',
            ], 422);
        }

        $productColor->update([
            'product_type_id' => $typeId,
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

    public function destroyByType(int $productTypeId)
    {
        ProductColor::where('product_type_id', $productTypeId)->delete();

        return response()->json([
            'success' => true,
            'message' => 'Semua warna untuk tipe produk ini berhasil dihapus.',
        ]);
    }

    /**
     * Combine saved master product colors (product_colors) and edited unit colors (product_details.color)
     * so StockIn and Inventory edit offer all known colors for a model.
     */
    public function options(Request $request)
    {
        $productTypeId = $request->input('product_type_id');
        $productId = $request->input('product_id');
        $brandId = $request->input('brand_id');
        $typeName = $this->normalizeNullable($request->input('type_name'));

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
            $brandName = Brand::where('id', $brandId)->value('name');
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
            $brandName = Brand::where('id', $brandId)->value('name');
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

        $candidates = [];

        // 1. Colors from Tambah Warna (product_colors)
        if ($typeIds->isNotEmpty()) {
            $masterColors = ProductColor::whereIn('product_type_id', $typeIds)
                ->orderBy('color')
                ->pluck('color');
            foreach ($masterColors as $c) {
                $clean = $this->normalizeColorName((string) $c);
                if ($clean !== '') {
                    $candidates[] = $clean;
                }
            }
        } elseif (!$productId && !$typeName) {
            $all = ProductColor::orderBy('color')->pluck('color');
            foreach ($all as $c) {
                $clean = $this->normalizeColorName((string) $c);
                if ($clean !== '') {
                    $candidates[] = $clean;
                }
            }
        }

        // 2. Colors already edited/saved in Inventory (product_details)
        if ($productIds->isNotEmpty()) {
            $detailColors = ProductDetail::whereIn('product_id', $productIds)
                ->whereNotNull('color')
                ->whereRaw("TRIM(color) != ''")
                ->distinct()
                ->pluck('color');

            foreach ($detailColors as $c) {
                $clean = $this->normalizeColorName((string) $c);
                if ($clean !== '') {
                    $candidates[] = $clean;
                }
            }
        }

        $merged = array_values(array_unique($candidates));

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

    private function normalizeColorName(string $value): string
    {
        $collapsed = preg_replace('/\s+/', ' ', trim($value));
        return mb_strtolower((string) $collapsed, 'UTF-8');
    }
}
