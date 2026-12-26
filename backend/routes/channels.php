<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

$isGlobalViewer = static function ($user): bool {
    if (!$user) {
        return false;
    }

    if ($user->hasAnyRole(['super_admin', 'admin_produk', 'owner', 'analist', 'analis'])) {
        return true;
    }

    if ($user->hasAnyRole(['audit', 'leader']) && !$user->hasAnySpecificAssignment()) {
        return true;
    }

    return false;
};

Broadcast::channel('global.realtime', function ($user) use ($isGlobalViewer) {
    return $isGlobalViewer($user);
});

Broadcast::channel('location.branch.{id}', function ($user, $id) use ($isGlobalViewer) {
    if ($isGlobalViewer($user)) {
        return true;
    }

    $allowed = array_map('intval', (array) ($user->getAccessibleBranchIds() ?: []));
    return in_array((int) $id, $allowed, true);
});

Broadcast::channel('location.online_shop.{id}', function ($user, $id) use ($isGlobalViewer) {
    if ($isGlobalViewer($user)) {
        return true;
    }

    $allowed = array_map('intval', (array) ($user->getAccessibleOnlineShopIds() ?: []));
    return in_array((int) $id, $allowed, true);
});

Broadcast::channel('location.warehouse.{id}', function ($user, $id) use ($isGlobalViewer) {
    if ($isGlobalViewer($user)) {
        return true;
    }

    $allowed = array_map('intval', (array) ($user->getAccessibleWarehouseIds() ?: []));
    return in_array((int) $id, $allowed, true);
});

Broadcast::channel('location.distributor.{id}', function ($user, $id) use ($isGlobalViewer) {
    if ($isGlobalViewer($user)) {
        return true;
    }

    $allowed = array_map('intval', (array) ($user->getAccessibleDistributorIds() ?: []));
    return in_array((int) $id, $allowed, true);
});

// Presence channel for TV monitoring (super_admin only)
Broadcast::channel('tv-monitoring', function ($user) {
    if (!$user || !$user->hasRole('super_admin')) {
        return false;
    }

    return [
        'id' => $user->id,
        'name' => $user->name,
        'role' => 'super_admin',
    ];
});
