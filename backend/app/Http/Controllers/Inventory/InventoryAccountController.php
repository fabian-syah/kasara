<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Traits\VerifiesPin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class InventoryAccountController extends Controller
{
    use VerifiesPin;

    public function createAccount(Request $request)
    {
        Log::info('Entering createAccount', ['user_id' => Auth::id(), 'request' => $request->all()]);

        $request->validate([
            'name' => 'required|string|max:50',
            'username' => 'nullable|string|max:50',
            'password' => 'nullable|string|min:4',
            'transaction_pin' => 'nullable|string|size:4'
        ]);

        /** @var \App\Models\User $user */
        $user = Auth::user();
        if ($user->hasRole('toko_offline')) {
            return response()->json(['message' => 'Akun Toko Offline tidak diizinkan membuat akun CS.'], 403);
        }
        if (!$user->branch_id && !$user->warehouse_id && !$user->online_shop_id && !$user->distributor_id && !$user->hasRole('super_admin')) {
            return response()->json(['message' => 'Anda tidak memiliki lokasi fisik untuk membuat akun inventory.'], 403);
        }

        if ($request->filled('username')) {
            $cleanUsername = strtolower(trim($request->username));
            $duplicate = User::whereRaw('LOWER(TRIM(username)) = ?', [$cleanUsername])->with(['roles', 'branch'])->first();
            if ($duplicate) {
                $roleName = $duplicate->roles->first()?->name ?? 'User';
                $roleDisplay = $roleName === 'inventory' ? 'CS' : ($roleName === 'toko_offline' ? 'Toko Offline' : $roleName);
                $loc = $duplicate->branch?->name ? " ({$duplicate->branch->name})" : "";
                $owner = ($duplicate->full_name ?: $duplicate->name) . " [{$roleDisplay}]{$loc}";
                return response()->json([
                    'success' => false,
                    'message' => "ID login '{$cleanUsername}' sudah digunakan oleh akun {$owner}. Gunakan ID login yang berbeda.",
                    'errors' => ['username' => ["ID login sudah digunakan oleh akun {$owner}."]]
                ], 422);
            }
            $username = $cleanUsername;
        } else {
            do {
                $username = 'inv.' . strtolower(Str::random(8)) . '.' . rand(100, 999);
            } while (User::whereRaw('LOWER(TRIM(username)) = ?', [$username])->exists());
        }

        $email = $username . '@apex-inventory.com';
        $password = $request->password ?: 'inventory123';

        DB::beginTransaction();
        try {
            $roleName = 'inventory';
            if (!\Spatie\Permission\Models\Role::where('name', $roleName)->exists()) {
                \Spatie\Permission\Models\Role::create(['name' => $roleName, 'guard_name' => 'web']);
            }

            $newUser = User::create([
                'name' => $request->name,
                'full_name' => $request->name,
                'username' => $username,
                'code_id' => 'INV-' . strtoupper(Str::random(10)),
                'email' => $email,
                'password' => $password,
                'branch_id' => $request->branch_id ?? $user->branch_id ?? ($user->getAccessibleBranchIds()[0] ?? null),
                'warehouse_id' => $request->warehouse_id ?? $user->warehouse_id,
                'online_shop_id' => $request->online_shop_id ?? $user->online_shop_id,
                'distributor_id' => $request->distributor_id ?? $user->distributor_id,
                'created_by' => $user->id,
                'is_active' => true,
                'theme_color' => 'default',
                'password_changed_at' => now(),
            ]);

            $newUser->assignRole($roleName);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Akun inventory berhasil dibuat.',
                'data' => $newUser
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Create Inventory Account Error: ' . $e->getMessage());
            Log::error($e->getTraceAsString());
            return response()->json(['message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

    public function updateAccount(Request $request, $id)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        $account = User::findOrFail($id);

        $unrestrictedRoles = ['super_admin', 'owner', 'admin_produk', 'analist'];
        $isUnrestricted = $user->hasAnyRole($unrestrictedRoles);
        $isSamePlacement = $this->hasPlacementAccess($request, $user, $account);

        if ($account->created_by !== $user->id && $account->id !== $user->id && !$isUnrestricted && !$isSamePlacement) {
            return response()->json(['message' => 'Unauthorized action. Hanya pembuat akun atau user di penempatan yang sama yang bisa mengedit.'], 403);
        }

        $request->validate([
            'name' => 'nullable|string|max:50',
            'username' => 'nullable|string|max:50',
            'password' => 'nullable|string|min:4',
            'transaction_pin' => 'nullable|string|size:4',
            'remove_pin' => 'nullable|string',
            'phone' => 'nullable|string|max:20',
            'branch_id' => 'nullable|integer',
            'warehouse_id' => 'nullable|integer',
            'online_shop_id' => 'nullable|integer',
            'distributor_id' => 'nullable|integer',
            'photo_inventory' => 'nullable|file|mimes:jpg,jpeg,png,gif,webp|max:10240',
            'photo' => 'nullable|file|mimes:jpg,jpeg,png,gif,webp|max:10240'
        ]);

        if ($request->has('branch_id'))
            $account->branch_id = $request->branch_id;
        if ($request->has('warehouse_id'))
            $account->warehouse_id = $request->warehouse_id;
        if ($request->has('online_shop_id'))
            $account->online_shop_id = $request->online_shop_id;
        if ($request->has('distributor_id'))
            $account->distributor_id = $request->distributor_id;

        if ($request->has('name')) {
            $account->name = $request->name;
            $account->full_name = $request->name;
        }

        if ($request->has('username')) {
            $rawUsername = trim((string)$request->username);
            if ($rawUsername !== '') {
                $cleanUsername = strtolower($rawUsername);
                $duplicate = User::whereRaw('LOWER(TRIM(username)) = ?', [$cleanUsername])
                    ->where('id', '!=', $id)
                    ->with(['roles', 'branch'])
                    ->first();
                if ($duplicate) {
                    $roleName = $duplicate->roles->first()?->name ?? 'User';
                    $roleDisplay = $roleName === 'inventory' ? 'CS' : ($roleName === 'toko_offline' ? 'Toko Offline' : $roleName);
                    $loc = $duplicate->branch?->name ? " ({$duplicate->branch->name})" : "";
                    $owner = ($duplicate->full_name ?: $duplicate->name) . " [{$roleDisplay}]{$loc}";
                    return response()->json([
                        'success' => false,
                        'message' => "ID login '{$cleanUsername}' sudah digunakan oleh akun {$owner}. Gunakan ID login yang berbeda.",
                        'errors' => ['username' => ["ID login sudah digunakan oleh akun {$owner}."]]
                    ], 422);
                }
                $account->username = $cleanUsername;
                if (!$account->email || str_ends_with($account->email, '@apex-inventory.com') || str_ends_with($account->email, '@apexpos.com')) {
                    $account->email = $cleanUsername . '@apex-inventory.com';
                }
            }
        }

        if ($request->filled('password')) {
            $account->password = Hash::make($request->password);
            $account->password_changed_at = now();
            // Revoke all existing tokens so the user is forced to re-login
            $account->tokens()->delete();
        }

        if ($request->has('transaction_pin') && !empty($request->transaction_pin)) {
            $account->transaction_pin = Hash::make($request->transaction_pin);
            $account->pin_enabled = true;
        } elseif ($request->has('remove_pin') && $request->remove_pin == 'true') {
            $account->transaction_pin = null;
            $account->pin_enabled = false;
        }

        $account->phone = $request->phone;

        $photoField = $request->hasFile('photo') ? 'photo' : ($request->hasFile('photo_inventory') ? 'photo_inventory' : null);

        if ($photoField) {
            $path = $request->file($photoField)->store('account-photos', 'public');

            if ($account->photo_inventory || $account->photo) {
                $account->pending_photo_inventory = $path;
            } else {
                $account->photo_inventory = $path;
                $account->photo = $path;
            }
        }

        $account->load(['roles', 'createdBy']);
        $account->save();

        return response()->json([
            'success' => true,
            'message' => 'Akun inventory berhasil diupdate.',
            'data' => $account
        ]);
    }

    public function togglePin(Request $request, $id)
    {
        return response()->json(['success' => false, 'message' => 'Not supported'], 400);
    }

    public function requestResetPin($id)
    {
        return response()->json(['success' => true, 'message' => 'Not supported'], 400);
    }

    public function getMyInventoryUsers(Request $request)
    {
        $syncNeeded = User::role('inventory')
            ->where(function ($q) {
                $q->where(function ($sq) {
                    $sq->whereNotNull('photo_inventory')->whereNull('photo');
                })->orWhere(function ($sq) {
                    $sq->whereNotNull('photo')->whereNull('photo_inventory');
                })->orWhereRaw('photo != photo_inventory');
            })->get();

        foreach ($syncNeeded as $u) {
            $u->photo = $u->photo_inventory ?: $u->photo;
            $u->photo_inventory = $u->photo;
            $u->save();
        }

        /** @var \App\Models\User $user */
        $user = Auth::user();
        $branchId = $request->branch_id ?? $request->header('X-Branch-ID');
        $onlineShopId = $request->online_shop_id ?? $request->header('X-Online-Shop-ID');
        $warehouseId = $request->warehouse_id ?? $request->header('X-Warehouse-ID');

        $query = User::role('inventory')
            ->with([
                'roles',
                'createdBy' => function ($q) {
                    $q->select('id', 'name', 'full_name');
                }
            ])
            ->where('is_active', true);

        if ($user->hasRole('inventory')) {
            $query->where('id', $user->id);
        } else {
            $query->where('id', '!=', $user->id);

            $unrestrictedRoles = ['super_admin', 'owner', 'admin_produk', 'analist'];
            $isUnrestrictedUser = $user->hasRole($unrestrictedRoles);

            if ($isUnrestrictedUser) {
                // Location filter for UNRESTRICTED users (Super Admin, etc)
                if ($branchId) {
                    $query->where('branch_id', $branchId);
                } elseif ($onlineShopId) {
                    $query->where('online_shop_id', $onlineShopId);
                } elseif ($warehouseId) {
                    $query->where('warehouse_id', $warehouseId);
                } else {
                    // Fallback for unrestricted users if no header passed
                    $query->where(function ($q) use ($user) {
                        $branchIds = $user->getAccessibleBranchIds();
                        if (!empty($branchIds)) $q->orWhereIn('branch_id', $branchIds);

                        $onlineShopIds = $user->getAccessibleOnlineShopIds();
                        if (!empty($onlineShopIds)) $q->orWhereIn('online_shop_id', $onlineShopIds);

                        $warehouseIds = $user->getAccessibleWarehouseIds();
                        if (!empty($warehouseIds)) $q->orWhereIn('warehouse_id', $warehouseIds);
                    });
                }
            } else {
                // For regular users (leader, sales/toko_offline, toko_online, audit, etc.):
                // Show CS accounts they created OR CS accounts in the same placement / accessible placements (e.g. created by Leader/Audit/Admin)
                $query->where(function ($q) use ($user, $branchId, $onlineShopId, $warehouseId) {
                    // 1. Akun buatan sendiri
                    $q->where('created_by', $user->id);

                    // 2. Akun di placement yang sama / accessible placements
                    $q->orWhere(function ($sub) use ($user, $branchId, $onlineShopId, $warehouseId) {
                        $hasLocation = false;

                        // Target branch IDs
                        $targetBranchIds = [];
                        if ($branchId) $targetBranchIds[] = (int) $branchId;
                        if ($user->branch_id) $targetBranchIds[] = (int) $user->branch_id;
                        if (method_exists($user, 'getAccessibleBranchIds')) {
                            $targetBranchIds = array_merge($targetBranchIds, array_map('intval', $user->getAccessibleBranchIds()));
                        }
                        $targetBranchIds = array_filter(array_unique($targetBranchIds));

                        // Target online shop IDs
                        $targetOnlineShopIds = [];
                        if ($onlineShopId) $targetOnlineShopIds[] = (int) $onlineShopId;
                        if ($user->online_shop_id) $targetOnlineShopIds[] = (int) $user->online_shop_id;
                        if (method_exists($user, 'getAccessibleOnlineShopIds')) {
                            $targetOnlineShopIds = array_merge($targetOnlineShopIds, array_map('intval', $user->getAccessibleOnlineShopIds()));
                        }
                        $targetOnlineShopIds = array_filter(array_unique($targetOnlineShopIds));

                        // Target warehouse IDs
                        $targetWarehouseIds = [];
                        if ($warehouseId) $targetWarehouseIds[] = (int) $warehouseId;
                        if ($user->warehouse_id) $targetWarehouseIds[] = (int) $user->warehouse_id;
                        if (method_exists($user, 'getAccessibleWarehouseIds')) {
                            $targetWarehouseIds = array_merge($targetWarehouseIds, array_map('intval', $user->getAccessibleWarehouseIds()));
                        }
                        $targetWarehouseIds = array_filter(array_unique($targetWarehouseIds));

                        if (!empty($targetBranchIds)) {
                            $sub->orWhereIn('branch_id', $targetBranchIds);
                            $hasLocation = true;
                        }
                        if (!empty($targetOnlineShopIds)) {
                            $sub->orWhereIn('online_shop_id', $targetOnlineShopIds);
                            $hasLocation = true;
                        }
                        if (!empty($targetWarehouseIds)) {
                            $sub->orWhereIn('warehouse_id', $targetWarehouseIds);
                            $hasLocation = true;
                        }

                        if (!$hasLocation) {
                            $sub->whereRaw('0 = 1');
                        }
                    });
                });
            }
        }

        $inventoryUsers = $query->select('id', 'name', 'full_name', 'username', 'code_id', 'created_by', 'photo', 'photo_inventory', 'branch_id', 'warehouse_id', 'online_shop_id', 'pin_enabled', 'password', 'password_changed_at')
            ->get();

        return response()->json($inventoryUsers);
    }

    public function destroyAccount(Request $request, $id)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        $account = User::findOrFail($id);

        $unrestrictedRoles = ['super_admin', 'owner', 'admin_produk', 'analist'];
        $isSamePlacement = $this->hasPlacementAccess($request, $user, $account);

        if ($account->created_by !== $user->id && !$user->hasAnyRole($unrestrictedRoles) && !$isSamePlacement) {
            return response()->json(['message' => 'Unauthorized action.'], 403);
        }

        $hasHistory = \App\Models\InventoryLog::where('user_id', $account->id)->exists() ||
            \App\Models\ProductDetail::where('user_id', $account->id)->exists() ||
            \App\Models\StockOut::where('inventory_user_id', $account->id)->exists() ||
            \App\Models\StockOut::where('confirmed_by', $account->id)->exists();

        if ($hasHistory) {
            $account->update(['is_active' => false]);
            return response()->json(['message' => 'Akun dinonaktifkan karena memiliki riwayat transaksi.', 'status' => 'archived']);
        }

        $account->delete();
        return response()->json(['message' => 'Akun berhasil dihapus permanen.', 'status' => 'deleted']);
    }

    /**
     * Check whether the acting user shares a placement (or accessible multi-placement) with the target CS account.
     */
    private function hasPlacementAccess(Request $request, User $user, User $account): bool
    {
        if ($account->branch_id) {
            $branchIds = array_filter([
                $user->branch_id ? (int) $user->branch_id : null,
                $request->header('X-Branch-ID') ? (int) $request->header('X-Branch-ID') : null,
            ]);
            if (method_exists($user, 'getAccessibleBranchIds')) {
                $branchIds = array_merge($branchIds, array_map('intval', $user->getAccessibleBranchIds()));
            }
            if (in_array((int) $account->branch_id, $branchIds, true)) {
                return true;
            }
        }

        if ($account->online_shop_id) {
            $onlineShopIds = array_filter([
                $user->online_shop_id ? (int) $user->online_shop_id : null,
                $request->header('X-Online-Shop-ID') ? (int) $request->header('X-Online-Shop-ID') : null,
            ]);
            if (method_exists($user, 'getAccessibleOnlineShopIds')) {
                $onlineShopIds = array_merge($onlineShopIds, array_map('intval', $user->getAccessibleOnlineShopIds()));
            }
            if (in_array((int) $account->online_shop_id, $onlineShopIds, true)) {
                return true;
            }
        }

        if ($account->warehouse_id) {
            $warehouseIds = array_filter([
                $user->warehouse_id ? (int) $user->warehouse_id : null,
                $request->header('X-Warehouse-ID') ? (int) $request->header('X-Warehouse-ID') : null,
            ]);
            if (method_exists($user, 'getAccessibleWarehouseIds')) {
                $warehouseIds = array_merge($warehouseIds, array_map('intval', $user->getAccessibleWarehouseIds()));
            }
            if (in_array((int) $account->warehouse_id, $warehouseIds, true)) {
                return true;
            }
        }

        return false;
    }
}

