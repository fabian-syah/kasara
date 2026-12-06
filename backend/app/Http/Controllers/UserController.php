<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        // Auto-fix for name desyncs

        $desynced = \App\Models\User::whereNotNull('full_name')
            ->whereRaw('name != full_name')
            ->get();
        if ($desynced->count() > 0) {
            foreach ($desynced as $u) {
                // Use update() instead of save() to avoid potential stdClass issues
                \App\Models\User::where('id', $u->id)->update(['name' => $u->full_name]);
            }
        }

        // Auto-migrate roles from 'sales' to 'toko_offline'
        try {
            $salesRole = \Illuminate\Support\Facades\DB::table('roles')->where('name', 'sales')->first();
            if ($salesRole) {
                $offlineRole = \Illuminate\Support\Facades\DB::table('roles')->where('name', 'toko_offline')->first();
                if ($offlineRole) {
                    \Illuminate\Support\Facades\DB::table('model_has_roles')->where('role_id', $salesRole->id)->update(['role_id' => $offlineRole->id]);
                    \Illuminate\Support\Facades\DB::table('roles')->where('id', $salesRole->id)->delete();
                } else {
                    \Illuminate\Support\Facades\DB::table('roles')->where('id', $salesRole->id)->update(['name' => 'toko_offline']);
                }
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning("Role migration failed: " . $e->getMessage());
        }

        $query = User::with(['branch', 'warehouse', 'onlineShop', 'distributor', 'roles', 'createdBy', 'createdUsers', 'placements']);

        // Jika bukan super_admin, filter berdasarkan placement user login
        if (!$user->hasRole('super_admin')) {
            // Logic Isolation:
            // Akun CS (inventory) hanya boleh melihat akun dirinya sendiri.
            // Untuk role Toko Online, Toko Offline / Sales, dll bisa melihat akun yang dibuatnya atau akun CS di penempatan yang sama.
            if ($user->hasRole('inventory')) {
                $query->where('id', $user->id);
            } elseif ($user->hasAnyRole(['toko_online', 'toko_offline', 'leader_shopee'])) {
                $query->where(function ($q) use ($user) {
                    // 1. Own accounts or Self
                    $q->where('created_by', $user->id)
                        ->orWhere('id', $user->id);

                    // 2. Allow seeing "Inventory" accounts in the SAME placement
                    $q->orWhere(function ($sub) use ($user) {
                        $sub->whereHas('roles', function ($r) {
                            $r->where('name', 'inventory');
                        });

                        $sub->where(function ($place) use ($user) {
                            // Match any placement that the current user has
                            $hasPlacement = false;
                            if ($user->branch_id) {
                                $place->orWhere('branch_id', $user->branch_id);
                                $hasPlacement = true;
                            }
                            if ($user->warehouse_id) {
                                $place->orWhere('warehouse_id', $user->warehouse_id);
                                $hasPlacement = true;
                            }
                            if ($user->online_shop_id) {
                                $place->orWhere('online_shop_id', $user->online_shop_id);
                                $hasPlacement = true;
                            }

                            // If user has no placement (edge case), ensure we don't return all inventory
                            if (!$hasPlacement) {
                                $place->whereRaw('1 = 0');
                            }
                        });
                    });
                });
            }
            // Untuk Branch/Warehouse/Gudang, kita tetap pakai logic placement sharing
            else {
                if ($user->hasRole('audit') && !$user->hasAnySpecificAssignment()) {
                    // Global unrestricted audit user has access to view all users
                } elseif ($user->hasAnyRole(['audit', 'leader'])) {
                    // Logic sharing
                    $bIds = $user->getAccessibleBranchIds();
                    $wIds = $user->getAccessibleWarehouseIds();
                    $osIds = $user->getAccessibleOnlineShopIds();
                    $dIds = $user->getAccessibleDistributorIds();

                    $query->where(function ($q) use ($bIds, $wIds, $osIds, $dIds, $user) {
                        $hasConstraint = false;
                        if (!empty($bIds)) {
                            $q->orWhereIn('branch_id', $bIds)
                              ->orWhereHas('placements', function ($pq) use ($bIds) {
                                  $pq->where(function ($typeQ) {
                                      $typeQ->whereIn('model_type', ['branch', 'Branch', 'App\Models\Branch', 'App\\Models\\Branch'])
                                            ->orWhereRaw("LOWER(model_type) LIKE '%branch%'");
                                  })->whereIn('model_id', $bIds);
                              })
                              ->orWhere(function ($cq) use ($bIds) {
                                  $cq->whereHas('createdBy', function ($creatorQ) use ($bIds) {
                                      $creatorQ->whereIn('branch_id', $bIds)
                                               ->orWhereHas('placements', function ($pq) use ($bIds) {
                                                   $pq->where(function ($typeQ) {
                                                       $typeQ->whereIn('model_type', ['branch', 'Branch', 'App\Models\Branch', 'App\\Models\\Branch'])
                                                             ->orWhereRaw("LOWER(model_type) LIKE '%branch%'");
                                                   })->whereIn('model_id', $bIds);
                                               });
                                  });
                              });
                            $hasConstraint = true;
                        }
                        if (!empty($wIds)) {
                            $q->orWhereIn('warehouse_id', $wIds)
                              ->orWhereHas('placements', function ($pq) use ($wIds) {
                                  $pq->where(function ($typeQ) {
                                      $typeQ->whereIn('model_type', ['warehouse', 'Warehouse', 'App\Models\Warehouse', 'App\\Models\\Warehouse'])
                                            ->orWhereRaw("LOWER(model_type) LIKE '%warehouse%'");
                                  })->whereIn('model_id', $wIds);
                              })
                              ->orWhere(function ($cq) use ($wIds) {
                                  $cq->whereHas('createdBy', function ($creatorQ) use ($wIds) {
                                      $creatorQ->whereIn('warehouse_id', $wIds)
                                               ->orWhereHas('placements', function ($pq) use ($wIds) {
                                                   $pq->where(function ($typeQ) {
                                                       $typeQ->whereIn('model_type', ['warehouse', 'Warehouse', 'App\Models\Warehouse', 'App\\Models\\Warehouse'])
                                                             ->orWhereRaw("LOWER(model_type) LIKE '%warehouse%'");
                                                   })->whereIn('model_id', $wIds);
                                               });
                                  });
                              });
                            $hasConstraint = true;
                        }
                        if (!empty($osIds)) {
                            $q->orWhereIn('online_shop_id', $osIds)
                              ->orWhereHas('placements', function ($pq) use ($osIds) {
                                  $pq->where(function ($typeQ) {
                                      $typeQ->whereIn('model_type', ['online_shop', 'OnlineShop', 'App\Models\OnlineShop', 'App\\Models\\OnlineShop'])
                                            ->orWhereRaw("LOWER(model_type) LIKE '%online%'");
                                  })->whereIn('model_id', $osIds);
                              })
                              ->orWhere(function ($cq) use ($osIds) {
                                  $cq->whereHas('createdBy', function ($creatorQ) use ($osIds) {
                                      $creatorQ->whereIn('online_shop_id', $osIds)
                                               ->orWhereHas('placements', function ($pq) use ($osIds) {
                                                   $pq->where(function ($typeQ) {
                                                       $typeQ->whereIn('model_type', ['online_shop', 'OnlineShop', 'App\Models\OnlineShop', 'App\\Models\\OnlineShop'])
                                                             ->orWhereRaw("LOWER(model_type) LIKE '%online%'");
                                                   })->whereIn('model_id', $osIds);
                                               });
                                  });
                              });
                            $hasConstraint = true;
                        }
                        if (!empty($dIds)) {
                            $q->orWhereIn('distributor_id', $dIds)
                              ->orWhereHas('placements', function ($pq) use ($dIds) {
                                  $pq->where(function ($typeQ) {
                                      $typeQ->whereIn('model_type', ['distributor', 'Distributor', 'App\Models\Distributor', 'App\\Models\\Distributor'])
                                            ->orWhereRaw("LOWER(model_type) LIKE '%distributor%'");
                                  })->whereIn('model_id', $dIds);
                              })
                              ->orWhere(function ($cq) use ($dIds) {
                                  $cq->whereHas('createdBy', function ($creatorQ) use ($dIds) {
                                      $creatorQ->whereIn('distributor_id', $dIds)
                                               ->orWhereHas('placements', function ($pq) use ($dIds) {
                                                   $pq->where(function ($typeQ) {
                                                       $typeQ->whereIn('model_type', ['distributor', 'Distributor', 'App\Models\Distributor', 'App\\Models\\Distributor'])
                                                             ->orWhereRaw("LOWER(model_type) LIKE '%distributor%'");
                                                   })->whereIn('model_id', $dIds);
                                               });
                                  });
                              });
                            $hasConstraint = true;
                        }

                        // Always allow seeing own account and users created by oneself
                        $q->orWhere('id', $user->id)
                          ->orWhere('created_by', $user->id);
                        $hasConstraint = true;

                        if (!$hasConstraint)
                            $q->whereRaw('0 = 1');
                    });
                } else {
                    // Skip strict location filtering if fetching owned inventory accounts
                    if ($request->role !== 'inventory') {
                        if ($user->branch_id) {
                            $query->where('branch_id', $user->branch_id);
                        }
                        if ($user->warehouse_id) {
                            $query->where('warehouse_id', $user->warehouse_id);
                        }
                        if ($user->online_shop_id) {
                            $query->where('online_shop_id', $user->online_shop_id);
                        }
                        if ($user->distributor_id) {
                            $query->where('distributor_id', $user->distributor_id);
                        }
                    }
                }
            }
        }

        // Filters
        if ($request->filled('branch_id')) {
            $bId = $request->branch_id;
            $query->where(function ($q) use ($bId) {
                $q->where('branch_id', $bId)
                  ->orWhereHas('placements', function ($pq) use ($bId) {
                      $pq->where(function ($typeQ) {
                          $typeQ->whereIn('model_type', ['branch', 'Branch', 'App\Models\Branch', 'App\\Models\\Branch'])
                                ->orWhereRaw("LOWER(model_type) LIKE '%branch%'");
                      })->where('model_id', $bId);
                  });
            });
        }
        if ($request->filled('warehouse_id')) {
            $wId = $request->warehouse_id;
            $query->where(function ($q) use ($wId) {
                $q->where('warehouse_id', $wId)
                  ->orWhereHas('placements', function ($pq) use ($wId) {
                      $pq->where(function ($typeQ) {
                          $typeQ->whereIn('model_type', ['warehouse', 'Warehouse', 'App\Models\Warehouse', 'App\\Models\\Warehouse'])
                                ->orWhereRaw("LOWER(model_type) LIKE '%warehouse%'");
                      })->where('model_id', $wId);
                  });
            });
        }
        if ($request->has('role')) {
            $query->role($request->role);
            
            // Allow seeing inventory accounts created by user OR within user's accessible placements (e.g. created by Leader/Audit/Admin)
            if ($request->role === 'inventory' && !$user->hasRole(['super_admin', 'owner', 'admin_produk', 'analist'])) {
                $query->where(function ($q) use ($user) {
                    $q->where('created_by', $user->id);

                    $bIds = method_exists($user, 'getAccessibleBranchIds') ? array_map('intval', $user->getAccessibleBranchIds()) : [];
                    if ($user->branch_id && !in_array((int) $user->branch_id, $bIds)) $bIds[] = (int) $user->branch_id;
                    $bIds = array_filter(array_unique($bIds));
                    if (!empty($bIds)) {
                        $q->orWhereIn('branch_id', $bIds);
                    }

                    $osIds = method_exists($user, 'getAccessibleOnlineShopIds') ? array_map('intval', $user->getAccessibleOnlineShopIds()) : [];
                    if ($user->online_shop_id && !in_array((int) $user->online_shop_id, $osIds)) $osIds[] = (int) $user->online_shop_id;
                    $osIds = array_filter(array_unique($osIds));
                    if (!empty($osIds)) {
                        $q->orWhereIn('online_shop_id', $osIds);
                    }

                    $wIds = method_exists($user, 'getAccessibleWarehouseIds') ? array_map('intval', $user->getAccessibleWarehouseIds()) : [];
                    if ($user->warehouse_id && !in_array((int) $user->warehouse_id, $wIds)) $wIds[] = (int) $user->warehouse_id;
                    $wIds = array_filter(array_unique($wIds));
                    if (!empty($wIds)) {
                        $q->orWhereIn('warehouse_id', $wIds);
                    }
                });
            }
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        return response()->json([
            'success' => true,
            'data' => $query->latest()->get()
        ]);
    }

    public function checkUsername(Request $request)
    {
        $raw = trim((string)$request->input('username', ''));
        $excludeId = $request->input('exclude_id');
        $suggestName = trim((string)$request->input('name', ''));

        if ($raw === '') {
            return response()->json([
                'available' => false,
                'clean_username' => '',
                'message' => 'ID login (username) tidak boleh kosong.',
                'suggestions' => []
            ]);
        }

        $clean = strtolower($raw);

        $query = User::whereRaw('LOWER(TRIM(username)) = ?', [$clean]);
        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }
        $duplicate = $query->with(['roles', 'branch'])->first();

        if ($duplicate) {
            $roleName = $duplicate->roles->first()?->name ?? 'User';
            $roleDisplay = $roleName === 'inventory' ? 'CS' : ($roleName === 'toko_offline' ? 'Toko Offline' : $roleName);
            $location = $duplicate->branch?->name ?? '';
            $ownerName = $duplicate->full_name ?: $duplicate->name;

            // Generate smart available suggestions
            $suggestions = [];
            $nameSlug = !empty($suggestName) ? Str::slug($suggestName, '') : '';
            if (empty($nameSlug) && $excludeId) {
                $self = User::find($excludeId);
                if ($self) {
                    $nameSlug = Str::slug($self->full_name ?: $self->name, '');
                }
            }

            $candidates = [];
            if ($nameSlug && $nameSlug !== $clean) {
                $candidates[] = $clean . '.' . $nameSlug;
                $candidates[] = $nameSlug . '.' . $clean;
                $candidates[] = $clean . '_' . $nameSlug;
            }
            $candidates[] = $clean . '.cs';
            $candidates[] = $clean . '.1';
            $candidates[] = $clean . '.2';
            $candidates[] = $clean . '.pos';

            foreach ($candidates as $cand) {
                $candClean = strtolower(trim($cand));
                $taken = User::whereRaw('LOWER(TRIM(username)) = ?', [$candClean])->exists();
                if (!$taken && !in_array($candClean, $suggestions)) {
                    $suggestions[] = $candClean;
                }
                if (count($suggestions) >= 3) break;
            }

            $info = $ownerName . ' [' . $roleDisplay . ']' . ($location ? " ({$location})" : '');

            return response()->json([
                'available' => false,
                'clean_username' => $clean,
                'message' => "ID login '{$clean}' sudah digunakan oleh akun {$info}. Silakan gunakan ID lain.",
                'existing_user' => [
                    'id' => $duplicate->id,
                    'name' => $ownerName,
                    'role' => $roleDisplay,
                    'placement' => $location
                ],
                'suggestions' => $suggestions
            ]);
        }

        return response()->json([
            'available' => true,
            'clean_username' => $clean,
            'message' => "ID login '{$clean}' tersedia!",
            'suggestions' => []
        ]);
    }

    public function store(Request $request)
    {
        $currentUser = $request->user();

        // Audit role restriction: block forbidden roles
        if ($currentUser->hasRole('audit')) {
            $forbiddenRoles = ['super_admin', 'audit', 'analist', 'admin_produk', 'toko_offline'];
            if (in_array($request->role, $forbiddenRoles)) {
                return response()->json(['message' => 'Anda tidak memiliki izin untuk membuat user dengan role ini.'], 403);
            }

            // Validate placements against audit user's accessible locations
            $accessibleBranchIds = $currentUser->getAccessibleBranchIds();
            $accessibleWarehouseIds = $currentUser->getAccessibleWarehouseIds();
            $accessibleOnlineShopIds = $currentUser->getAccessibleOnlineShopIds();
            $accessibleDistributorIds = $currentUser->getAccessibleDistributorIds();

            if ($request->branch_id && !in_array($request->branch_id, $accessibleBranchIds)) {
                return response()->json(['message' => 'Anda tidak memiliki akses ke cabang ini.'], 403);
            }
            if ($request->warehouse_id && !in_array($request->warehouse_id, $accessibleWarehouseIds)) {
                return response()->json(['message' => 'Anda tidak memiliki akses ke gudang ini.'], 403);
            }
            if ($request->online_shop_id && !in_array($request->online_shop_id, $accessibleOnlineShopIds)) {
                return response()->json(['message' => 'Anda tidak memiliki akses ke toko online ini.'], 403);
            }
            if ($request->distributor_id && !in_array($request->distributor_id, $accessibleDistributorIds)) {
                return response()->json(['message' => 'Anda tidak memiliki akses ke distributor ini.'], 403);
            }
        }

        // Leader role restriction: can only create staff (role: inventory) within leader's branch
        if ($currentUser->hasRole('leader')) {
            if ($request->role !== 'inventory') {
                return response()->json(['message' => 'Leader hanya dapat membuat akun staff (CS).'], 403);
            }
            $accessibleBranchIds = $currentUser->getAccessibleBranchIds();
            if ($request->branch_id && !in_array($request->branch_id, $accessibleBranchIds)) {
                return response()->json(['message' => 'Anda tidak memiliki akses ke cabang ini.'], 403);
            }
            if ($request->warehouse_id || $request->online_shop_id || $request->distributor_id) {
                return response()->json(['message' => 'Leader hanya dapat menempatkan staff pada cabang fisik yang dikelola.'], 403);
            }
        }

        $request->validate([
            'username' => 'required|string|max:50',
            'full_name' => 'required|string',
            'password' => 'required|string|min:6',
        ]);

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

        try {
            // Determine placement based on input. Only one should be set ideally, or handled by frontend.
            $branchId = $request->branch_id ?: null;
            $warehouseId = $request->warehouse_id ?: null;
            $onlineShopId = $request->online_shop_id ?: null;
            $distributorId = $request->distributor_id ?: null;

            $user = \App\Models\User::create([
                'name' => $request->full_name,
                'full_name' => $request->full_name,
                'username' => $cleanUsername,
                'email' => $cleanUsername . ($request->role === 'inventory' ? '@apex-inventory.com' : '@apexpos.com'),
                'password' => $request->password,
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'online_shop_id' => $onlineShopId,
                'distributor_id' => $distributorId,
                'is_active' => $request->is_active ?? true,
                'theme_color' => 'default',
                'created_by' => $currentUser->id,
            ]);

            if ($request->role) {
                $user->assignRole($request->role);
            }

            // Handle Multi-Placements (Audit, Leader, Distributor, etc.)
            // If any of these keys exist in request, we process them
            if (
                $request->has('selected_branches') ||
                $request->has('selected_online_shops') ||
                $request->has('selected_warehouses') ||
                $request->has('selected_distributors')
            ) {
                $placements = [];
                if ($request->selected_branches && is_array($request->selected_branches)) {
                    foreach ($request->selected_branches as $id) {
                        $placements[] = ['model_type' => 'branch', 'model_id' => $id];
                    }
                }
                if ($request->selected_online_shops && is_array($request->selected_online_shops)) {
                    foreach ($request->selected_online_shops as $id) {
                        $placements[] = ['model_type' => 'online_shop', 'model_id' => $id];
                    }
                }
                if ($request->selected_warehouses && is_array($request->selected_warehouses)) {
                    foreach ($request->selected_warehouses as $id) {
                        $placements[] = ['model_type' => 'warehouse', 'model_id' => $id];
                    }
                }
                if ($request->selected_distributors && is_array($request->selected_distributors)) {
                    foreach ($request->selected_distributors as $id) {
                        $placements[] = ['model_type' => 'distributor', 'model_id' => $id];
                    }
                }
                if (!empty($placements)) {
                    $user->placements()->createMany($placements);
                }
            }

            return response()->json([
                'success' => true,
                'data' => $user->load('roles', 'branch', 'warehouse', 'onlineShop', 'distributor', 'placements', 'createdBy', 'createdUsers')
            ], 201);

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("User store failed: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Gagal membuat user: ' . $e->getMessage()
            ], 500);
        }
    }

    public function show(User $user)
    {
        // Simple auth check for now
        return response()->json(['success' => true, 'data' => $user->load('roles', 'branch', 'warehouse', 'onlineShop', 'distributor', 'placements', 'createdBy', 'createdUsers')]);
    }

    public function update(Request $request, $id)
    {
        $user = User::findOrFail($id);
        $currentUser = $request->user();

        // FORCED DEBUG LOG TO /tmp/
        $debugInfo = "[" . date('Y-m-d H:i:s') . "] --- UPDATE START ID: $id ---\n";
        $debugInfo .= "Has Photo: " . ($request->hasFile('photo') ? 'YES' : 'NO') . "\n";
        if ($request->hasFile('photo')) {
            $debugInfo .= "Photo Name: " . $request->file('photo')->getClientOriginalName() . "\n";
            $debugInfo .= "Photo Size: " . $request->file('photo')->getSize() . " bytes\n";
            $debugInfo .= "Photo Error Status: " . $request->file('photo')->getError() . "\n";
        }
        $debugInfo .= "Request Headers: " . json_encode($request->headers->all()) . "\n";

        // Audit role restriction on update
        if ($currentUser->hasRole('audit')) {
            // Audit cannot change the role at all
            if ($request->has('role')) {
                $currentRole = $user->roles->first() ? $user->roles->first()->name : null;
                if ($request->role !== $currentRole) {
                    return response()->json(['message' => 'Anda tidak memiliki izin untuk mengubah Role.'], 403);
                }
            }

            $forbiddenRolesToEdit = ['super_admin', 'audit', 'analist', 'admin_produk'];
            if ($user->hasAnyRole($forbiddenRolesToEdit)) {
                return response()->json(['message' => 'Anda tidak memiliki izin untuk mengedit user ini.'], 403);
            }
        }

        // Leader role restriction on update
        if ($currentUser->hasRole('leader')) {
            // Leader can only edit staff (role inventory) in their accessible branches, OR their own profile
            if ($currentUser->id !== $user->id) {
                if (!$user->hasRole('inventory')) {
                    return response()->json(['message' => 'Leader hanya dapat mengedit akun staff (CS).'], 403);
                }
                $accessibleBranchIds = $currentUser->getAccessibleBranchIds();
                if (!$user->branch_id || !in_array($user->branch_id, $accessibleBranchIds)) {
                    return response()->json(['message' => 'Anda tidak memiliki izin untuk mengedit staff di luar cabang Anda.'], 403);
                }
            }

            // Leader cannot change the role of any user
            if ($request->has('role')) {
                $currentRole = $user->roles->first() ? $user->roles->first()->name : null;
                if ($request->role !== $currentRole) {
                    return response()->json(['message' => 'Leader tidak memiliki izin untuk mengubah Role.'], 403);
                }
            }

            // Leader cannot change branch to an unaccessible branch
            if ($request->has('branch_id') && $request->branch_id) {
                $accessibleBranchIds = $currentUser->getAccessibleBranchIds();
                if (!in_array($request->branch_id, $accessibleBranchIds)) {
                    return response()->json(['message' => 'Cabang yang dipilih tidak valid untuk akun Anda.'], 403);
                }
            }
        }

        $inputs = $request->all();
        $validated = [];

        if ($request->has('username')) {
            $rawUsername = trim($request->username ?? '');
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
                $validated['username'] = $cleanUsername;
                $validated['email'] = $cleanUsername . ($user->hasRole('inventory') ? '@apex-inventory.com' : '@apexpos.com');
            }
        }

        $fields = ['full_name', 'email', 'password', 'role', 'branch_id', 'warehouse_id', 'online_shop_id', 'distributor_id', 'address', 'phone', 'birth_date', 'is_active', 'cover_photo'];
        foreach ($fields as $field) {
            if ($request->has($field) && !isset($validated[$field])) {
                $validated[$field] = $inputs[$field];
            }
        }

        $photoStatus = "No photo detected";
        $savedPath = null;

        if ($request->hasFile('photo')) {
            $photoStatus = "Photo detected, processing...";
            $path = $request->file('photo')->store('profile-photos', 'public');
            $savedPath = $path;
            
            // Logic: Jika sudah ada foto, kirim ke pending dulu. 
            if ($user->photo || $user->photo_inventory) {
                $photoStatus = "Direct DB Write to PENDING columns";
                
                // Simpan ke kolom pending
                $updateData = [
                    'pending_photo' => $path,
                    'pending_photo_inventory' => $path
                ];
                
                \Illuminate\Support\Facades\DB::table('users')->where('id', $id)->update($updateData);
                
                // Update in-memory for the response
                $user->pending_photo = $path;
                $user->pending_photo_inventory = $path;
                
                unset($validated['photo']);
            } else {
                $photoStatus = "Direct DB Write to LIVE columns";
                $validated['photo'] = $path;
                $validated['photo_inventory'] = $path;
                
                \Illuminate\Support\Facades\DB::table('users')->where('id', $id)->update([
                    'photo' => $path,
                    'photo_inventory' => $path,
                    'pending_photo' => null,
                    'pending_photo_inventory' => null
                ]);
            }
        }

        if ($request->hasFile('cover_photo')) {
            $coverPath = $request->file('cover_photo')->store('cover-photos', 'public');
            $validated['cover_photo'] = $coverPath;
            
            \Illuminate\Support\Facades\DB::table('users')->where('id', $id)->update([
                'cover_photo' => $coverPath
            ]);
            $user->cover_photo = $coverPath;
        }

        $debugInfo .= "End Status: $photoStatus | Saved Path: $savedPath\n";
        file_put_contents('/tmp/apex_debug.log', $debugInfo, FILE_APPEND);

        if ($request->filled('password')) {
            $validated['password'] = \Illuminate\Support\Facades\Hash::make($request->password);
            $validated['password_changed_at'] = now();
            // Hanya hapus token jika user mengedit password DIRI SENDIRI
            // Jika admin/orang lain yang edit, jangan paksa logout user tersebut
            if ($currentUser->id === $user->id) {
                $user->tokens()->delete();
            }
        } else {
            unset($validated['password']);
        }

        if (isset($validated['full_name'])) {
            $validated['name'] = $validated['full_name'];
        }

        if ($request->remove_pin === true || $request->remove_pin === 'true') {
            $validated['transaction_pin'] = null;
            $validated['pin_enabled'] = false;
            $validated['pin_reset_requested_at'] = null;
        } elseif ($request->filled('transaction_pin')) {
            $validated['transaction_pin'] = $request->transaction_pin;
            $validated['pin_enabled'] = true;
            $validated['pin_reset_requested_at'] = null;
        }

        $user->update($validated);

        if (isset($validated['role'])) {
            $user->syncRoles([$validated['role']]);
        }

        // Handle Multi-Placements (Audit, Leader, Distributor, etc.)
        if (
            $request->has('selected_branches') ||
            $request->has('selected_online_shops') ||
            $request->has('selected_warehouses') ||
            $request->has('selected_distributors')
        ) {
            $user->placements()->delete();
            $placements = [];
            if ($request->selected_branches && is_array($request->selected_branches)) {
                foreach ($request->selected_branches as $branchId) {
                    $placements[] = ['model_type' => 'branch', 'model_id' => $branchId];
                }
            }
            if ($request->selected_online_shops && is_array($request->selected_online_shops)) {
                foreach ($request->selected_online_shops as $osId) {
                    $placements[] = ['model_type' => 'online_shop', 'model_id' => $osId];
                }
            }
            if ($request->selected_warehouses && is_array($request->selected_warehouses)) {
                foreach ($request->selected_warehouses as $whId) {
                    $placements[] = ['model_type' => 'warehouse', 'model_id' => $whId];
                }
            }
            if ($request->selected_distributors && is_array($request->selected_distributors)) {
                foreach ($request->selected_distributors as $distId) {
                    $placements[] = ['model_type' => 'distributor', 'model_id' => $distId];
                }
            }
            if (!empty($placements)) {
                $user->placements()->createMany($placements);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Profil berhasil diperbarui.',
            'debug' => [
                'has_photo_file' => $request->hasFile('photo'),
                'photo_status' => $photoStatus,
                'db_status' => 'Checked ID: ' . $id
            ],
            'data' => $user->load('roles', 'branch', 'warehouse', 'onlineShop', 'distributor', 'placements', 'createdBy', 'createdUsers')
        ]);
    }

    public function destroy(Request $request, User $user)
    {
        $currentUser = $request->user();

        // Audit role: can only delete users within their accessible placements, not forbidden roles
        if ($currentUser->hasRole('audit')) {
            $forbiddenRoles = ['super_admin', 'audit', 'analist', 'admin_produk'];
            if ($user->hasAnyRole($forbiddenRoles)) {
                return response()->json(['message' => 'Anda tidak memiliki izin untuk menghapus user ini.'], 403);
            }

            $accessibleBranchIds = $currentUser->getAccessibleBranchIds();
            $accessibleWarehouseIds = $currentUser->getAccessibleWarehouseIds();
            $accessibleOnlineShopIds = $currentUser->getAccessibleOnlineShopIds();
            $accessibleDistributorIds = $currentUser->getAccessibleDistributorIds();

            $hasAccess = false;
            if ($user->branch_id && in_array($user->branch_id, $accessibleBranchIds))
                $hasAccess = true;
            if ($user->warehouse_id && in_array($user->warehouse_id, $accessibleWarehouseIds))
                $hasAccess = true;
            if ($user->online_shop_id && in_array($user->online_shop_id, $accessibleOnlineShopIds))
                $hasAccess = true;
            if ($user->distributor_id && in_array($user->distributor_id, $accessibleDistributorIds))
                $hasAccess = true;

            // Check multi-placements (for Leader, Audit, etc.)
            if (!$hasAccess && method_exists($user, 'getAccessibleBranchIds')) {
                $targetBranches = $user->getAccessibleBranchIds();
                if (!empty(array_intersect($targetBranches, $accessibleBranchIds))) {
                    $hasAccess = true;
                }
            }
            if (!$hasAccess && method_exists($user, 'getAccessibleWarehouseIds')) {
                $targetWarehouses = $user->getAccessibleWarehouseIds();
                if (!empty(array_intersect($targetWarehouses, $accessibleWarehouseIds))) {
                    $hasAccess = true;
                }
            }
            if (!$hasAccess && method_exists($user, 'getAccessibleOnlineShopIds')) {
                $targetOnlineShops = $user->getAccessibleOnlineShopIds();
                if (!empty(array_intersect($targetOnlineShops, $accessibleOnlineShopIds))) {
                    $hasAccess = true;
                }
            }
            if (!$hasAccess && method_exists($user, 'getAccessibleDistributorIds')) {
                $targetDistributors = $user->getAccessibleDistributorIds();
                if (!empty(array_intersect($targetDistributors, $accessibleDistributorIds))) {
                    $hasAccess = true;
                }
            }

            // Also check if created by current user
            if ($user->created_by === $currentUser->id) {
                $hasAccess = true;
            }

            if (!$hasAccess) {
                return response()->json(['message' => 'Anda tidak memiliki akses untuk menghapus user ini.'], 403);
            }
        } elseif ($currentUser->hasRole('leader')) {
            if (!$user->hasRole('inventory')) {
                return response()->json(['message' => 'Leader hanya dapat menghapus akun staff (CS).'], 403);
            }
            $accessibleBranchIds = $currentUser->getAccessibleBranchIds();
            if (!$user->branch_id || !in_array($user->branch_id, $accessibleBranchIds)) {
                return response()->json(['message' => 'Anda tidak memiliki akses untuk menghapus user ini.'], 403);
            }
        } elseif (!$currentUser->hasRole('super_admin') && $currentUser->branch_id !== $user->branch_id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $user->delete();
        return response()->json(['success' => true]);
    }

    public function pendingPhotos(Request $request)
    {
        $user = $request->user();

        // Check both pending columns to ensure visibility
        $query = User::with(['roles', 'branch', 'warehouse', 'onlineShop'])
            ->where(function ($q) {
                $q->whereNotNull('pending_photo')
                  ->orWhereNotNull('pending_photo_inventory');
            })
            ->select('id', 'name', 'full_name', 'username', 'photo', 'photo_inventory', 'pending_photo', 'pending_photo_inventory', 'branch_id', 'warehouse_id', 'online_shop_id');

        if (!$user->hasRole('super_admin')) {
            if ($user->hasAnyRole(['audit', 'leader'])) {
                $branchIds = $user->getAccessibleBranchIds();
                $onlineShopIds = $user->getAccessibleOnlineShopIds();
                $warehouseIds = $user->getAccessibleWarehouseIds();
                $distributorIds = $user->getAccessibleDistributorIds();

                $query->where(function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                    if (!empty($branchIds)) {
                        $q->orWhereIn('branch_id', $branchIds)
                          ->orWhereHas('placements', function ($pq) use ($branchIds) {
                              $pq->where(function ($typeQ) {
                                  $typeQ->whereIn('model_type', ['branch', 'Branch', 'App\Models\Branch', 'App\\Models\\Branch'])
                                        ->orWhereRaw("LOWER(model_type) LIKE '%branch%'");
                              })->whereIn('model_id', $branchIds);
                          });
                    }
                    if (!empty($warehouseIds)) {
                        $q->orWhereIn('warehouse_id', $warehouseIds)
                          ->orWhereHas('placements', function ($pq) use ($warehouseIds) {
                              $pq->where(function ($typeQ) {
                                  $typeQ->whereIn('model_type', ['warehouse', 'Warehouse', 'App\Models\Warehouse', 'App\\Models\\Warehouse'])
                                        ->orWhereRaw("LOWER(model_type) LIKE '%warehouse%'");
                              })->whereIn('model_id', $warehouseIds);
                          });
                    }
                    if (!empty($distributorIds)) {
                        $q->orWhereIn('distributor_id', $distributorIds)
                          ->orWhereHas('placements', function ($pq) use ($distributorIds) {
                              $pq->where(function ($typeQ) {
                                  $typeQ->whereIn('model_type', ['distributor', 'Distributor', 'App\Models\Distributor', 'App\\Models\\Distributor'])
                                        ->orWhereRaw("LOWER(model_type) LIKE '%distributor%'");
                              })->whereIn('model_id', $distributorIds);
                          });
                    }
                    if (!empty($onlineShopIds)) {
                        $q->orWhere(function ($sub) use ($onlineShopIds) {
                            $sub->whereIn('online_shop_id', $onlineShopIds)
                                ->whereNull('branch_id');
                        })->orWhereHas('placements', function ($pq) use ($onlineShopIds) {
                            $pq->where(function ($typeQ) {
                                $typeQ->whereIn('model_type', ['online_shop', 'OnlineShop', 'App\Models\OnlineShop', 'App\\Models\\OnlineShop'])
                                      ->orWhereRaw("LOWER(model_type) LIKE '%online%'");
                            })->whereIn('model_id', $onlineShopIds);
                        });
                    }
                    if (empty($branchIds) && empty($onlineShopIds) && empty($warehouseIds) && empty($distributorIds))
                        $q->whereRaw('0=1');
                });
            } else {
                $query->where(function ($q) use ($user) {
                    if ($user->branch_id) $q->where('branch_id', $user->branch_id);
                    if ($user->warehouse_id) $q->where('warehouse_id', $user->warehouse_id);
                    if ($user->online_shop_id) $q->where('online_shop_id', $user->online_shop_id);
                    if ($user->distributor_id) $q->where('distributor_id', $user->distributor_id);
                });
            }
        }

        $users = $query->get();

        return response()->json([
            'success' => true,
            'data' => $users
        ]);
    }

    public function approvePhoto($id)
    {
        $user = User::findOrFail($id);
        $pending = $user->pending_photo ?: $user->pending_photo_inventory;
        if (!$pending) {
            return response()->json(['message' => 'Tidak ada foto yang menunggu persetujuan.'], 400);
        }

        // Hapus foto lama dari storage
        if ($user->photo && \Illuminate\Support\Facades\Storage::disk('public')->exists($user->photo)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($user->photo);
        }
        if ($user->photo_inventory && $user->photo_inventory !== $user->photo && \Illuminate\Support\Facades\Storage::disk('public')->exists($user->photo_inventory)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($user->photo_inventory);
        }

        // Pindahkan pending ke asli
        $user->photo = $pending;
        $user->photo_inventory = $pending; // Sync
        $user->pending_photo = null;
        $user->pending_photo_inventory = null; 
        $user->save();

        \App\Support\RealtimeBroadcaster::emit('users', 'photo_approved', \App\Support\RealtimeBroadcaster::extractLocations($user), ['id' => $user->id]);

        return response()->json(['success' => true, 'message' => 'Foto profil berhasil disetujui.']);
    }

    public function rejectPhoto($id)
    {
        $user = User::findOrFail($id);
        
        $pending = $user->pending_photo ?: $user->pending_photo_inventory;
        if ($pending && \Illuminate\Support\Facades\Storage::disk('public')->exists($pending)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($pending);
        }
        
        $user->pending_photo = null;
        $user->pending_photo_inventory = null; 
        $user->save();

        \App\Support\RealtimeBroadcaster::emit('users', 'photo_rejected', \App\Support\RealtimeBroadcaster::extractLocations($user), ['id' => $user->id]);

        return response()->json([
            'success' => true,
            'message' => 'Foto berhasil ditolak.',
            'user' => $user->fresh()
        ]);
    }

    public function debugPendingDump()
    {
        $allPending = User::whereNotNull('pending_photo')
            ->orWhereNotNull('pending_photo_inventory')
            ->get(['id', 'name', 'username', 'pending_photo', 'pending_photo_inventory', 'photo', 'photo_inventory']);

        return response()->json([
            'status' => 'Diagnostic Dump',
            'count' => $allPending->count(),
            'data' => $allPending,
            'server_time' => now()->toDateTimeString()
        ]);
    }
}

