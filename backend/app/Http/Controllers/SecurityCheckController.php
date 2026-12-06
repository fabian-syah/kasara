<?php

namespace App\Http\Controllers;

use App\Models\SecurityCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SecurityCheckController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'receipt_id' => 'required|string',
            'security_name' => 'required|string',
            'inventory_user_id' => 'nullable|integer',
            'notes' => 'required|string',
            'answers' => 'nullable|array',
            'answers.*.question_id' => 'required|exists:questions,id',
            'answers.*.answer' => 'required|boolean',
            'checked_items' => 'nullable|array',
            'checked_items.*.is_present' => 'required|boolean',
            'checked_items.*.product_name' => 'nullable|string',
            'checked_items.*.brand' => 'nullable|string',
            'excess_items' => 'nullable|array',
            'excess_items.*.brand' => 'nullable|string',
            'excess_items.*.type' => 'nullable|string',
            'excess_items.*.storage' => 'nullable|string',
            'excess_items.*.excess_qty' => 'required|integer|min:1',
            'excess_items.*.notes' => 'nullable|string',
            'excess_items.*.photos' => 'nullable|array',
            'excess_items.*.photos.*' => 'string',
        ]);

        try {
            DB::beginTransaction();

            $securityCheck = SecurityCheck::create([
                'receipt_id' => $validated['receipt_id'],
                'security_name' => $validated['security_name'],
                'inventory_user_id' => $validated['inventory_user_id'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'checked_items' => $validated['checked_items'] ?? null,
            ]);

            if (!empty($validated['answers'])) {
                foreach ($validated['answers'] as $ans) {
                    $securityCheck->answers()->create([
                        'question_id' => $ans['question_id'],
                        'answer' => $ans['answer'],
                    ]);
                }
            }

            if (!empty($validated['excess_items'])) {
                foreach ($validated['excess_items'] as $item) {
                    $savedPhotos = [];
                    if (!empty($item['photos'])) {
                        foreach ($item['photos'] as $photoData) {
                            if (preg_match('/^data:image\/(\w+);base64,/', $photoData, $type)) {
                                $data = substr($photoData, strpos($photoData, ',') + 1);
                                $type = strtolower($type[1]);
                                if (!in_array($type, ['jpg', 'jpeg', 'png', 'webp'])) {
                                    continue;
                                }
                                $data = base64_decode($data);
                                $fileName = 'excess_' . time() . '_' . uniqid() . '.' . $type;
                                \Illuminate\Support\Facades\Storage::disk('public')->put('security_excess_photos/' . $fileName, $data);
                                $savedPhotos[] = 'storage/security_excess_photos/' . $fileName;
                            }
                        }
                    }

                    $securityCheck->excessItems()->create([
                        'brand' => $item['brand'] ?? null,
                        'type' => $item['type'] ?? null,
                        'storage' => $item['storage'] ?? null,
                        'excess_qty' => $item['excess_qty'],
                        'notes' => $item['notes'] ?? null,
                        'photos' => empty($savedPhotos) ? null : json_encode($savedPhotos),
                    ]);
                }
            }

            DB::commit();

            \App\Support\RealtimeBroadcaster::emit('security', 'created', [], ['id' => $securityCheck->id]);

            return response()->json([
                'status' => 'success',
                'message' => 'Security check saved successfully.',
                'data' => $securityCheck->load(['answers', 'excessItems']),
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to save security check: ' . $e->getMessage()
            ], 500);
        }
    }

    public function history(Request $request)
    {
        $query = SecurityCheck::with([
            'stockOut.items.product',
            'stockOut.nonHpDetails.product',
            'stockOut.branch',
            'stockOut.warehouse',
            'stockOut.onlineShop',
            'stockOut.destination',
            'inventoryUser',
            'excessItems'
        ])->orderBy('created_at', 'desc');

        if ($request->has('q')) {
            $q = $request->q;
            $query->where('receipt_id', 'like', "%{$q}%")
                ->orWhere('security_name', 'like', "%{$q}%");
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->paginate(20)
        ]);
    }

    public function destroy($id)
    {
        try {
            $securityCheck = SecurityCheck::findOrFail($id);
            $securityCheck->delete();

            \App\Support\RealtimeBroadcaster::emit('security', 'deleted', [], ['id' => $id]);

            return response()->json([
                'status' => 'success',
                'message' => 'Security check deleted successfully.'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete security check: ' . $e->getMessage()
            ], 500);
        }
    }
}
