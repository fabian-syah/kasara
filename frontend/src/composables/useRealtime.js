import { onMounted, onUnmounted, watch, unref } from 'vue';
import { useAuthStore } from '../store/auth';

/**
 * Normalize polymorphic placement/model type names from backend/DB.
 */
export function normalizeLocationType(rawType) {
    if (!rawType) return null;
    const t = String(rawType).toLowerCase();
    if (t.includes('branch')) return 'branch';
    if (t.includes('online_shop') || t.includes('onlineshop')) return 'online_shop';
    if (t.includes('warehouse')) return 'warehouse';
    if (t.includes('distributor')) return 'distributor';
    return null;
}

/**
 * Extract all accessible location IDs for a user (direct fields + placements).
 */
export function getUserAccessibleLocations(user) {
    const branchIds = new Set();
    const onlineShopIds = new Set();
    const warehouseIds = new Set();
    const distributorIds = new Set();

    if (!user) {
        return { branchIds, onlineShopIds, warehouseIds, distributorIds, hasAnyAssignment: false };
    }

    if (user.branch_id) branchIds.add(String(user.branch_id));
    if (user.online_shop_id) onlineShopIds.add(String(user.online_shop_id));
    if (user.warehouse_id) warehouseIds.add(String(user.warehouse_id));
    if (user.distributor_id) distributorIds.add(String(user.distributor_id));

    if (user.accessible_locations) {
        (user.accessible_locations.branch_ids || []).forEach((id) => branchIds.add(String(id)));
        (user.accessible_locations.online_shop_ids || []).forEach((id) => onlineShopIds.add(String(id)));
        (user.accessible_locations.warehouse_ids || []).forEach((id) => warehouseIds.add(String(id)));
        (user.accessible_locations.distributor_ids || []).forEach((id) => distributorIds.add(String(id)));
    }

    if (Array.isArray(user.placements)) {
        user.placements.forEach((p) => {
            const type = normalizeLocationType(p?.model_type);
            const id = p?.model_id;
            if (!type || !id) return;
            if (type === 'branch') branchIds.add(String(id));
            else if (type === 'online_shop') onlineShopIds.add(String(id));
            else if (type === 'warehouse') warehouseIds.add(String(id));
            else if (type === 'distributor') distributorIds.add(String(id));
        });
    }

    const hasAnyAssignment =
        branchIds.size > 0 ||
        onlineShopIds.size > 0 ||
        warehouseIds.size > 0 ||
        distributorIds.size > 0;

    return { branchIds, onlineShopIds, warehouseIds, distributorIds, hasAnyAssignment };
}

/**
 * Matches backend channels.php global viewer rule strictly.
 */
export function isGlobalRealtimeRole(user, roleName = null) {
    if (!user) return false;
    const role = String(roleName || user.roles?.[0]?.name || user.role || '').toLowerCase();
    const alwaysGlobal = ['super_admin', 'admin_produk', 'owner', 'analist', 'analis'];
    if (alwaysGlobal.some((r) => role === r || role.includes(r))) {
        return true;
    }

    if (role === 'audit' || role === 'leader') {
        const { hasAnyAssignment } = getUserAccessibleLocations(user);
        return !hasAnyAssignment;
    }

    return false;
}

/**
 * Extract normalized locations array [{type, id}] from any item or event payload.
 */
export function extractPayloadLocations(payload) {
    if (!payload) return [];
    if (Array.isArray(payload)) return payload;

    const locs = [];
    const pushLoc = (type, id) => {
        const norm = normalizeLocationType(type);
        if (norm && id !== null && id !== undefined && id !== '') {
            locs.push({ type: norm, id: String(id) });
        }
    };

    if (Array.isArray(payload.locations)) {
        payload.locations.forEach((l) => pushLoc(l?.type, l?.id));
    }

    pushLoc(payload.placement_type, payload.placement_id);
    if (payload.branch_id) pushLoc('branch', payload.branch_id);
    if (payload.online_shop_id) pushLoc('online_shop', payload.online_shop_id);
    if (payload.warehouse_id) pushLoc('warehouse', payload.warehouse_id);
    if (payload.distributor_id) pushLoc('distributor', payload.distributor_id);
    if (payload.destination_type && payload.destination_id) {
        pushLoc(payload.destination_type, payload.destination_id);
    }
    if (payload.destination_branch_id) pushLoc('branch', payload.destination_branch_id);
    if (payload.return_destination_id) pushLoc('warehouse', payload.return_destination_id);

    if (locs.length === 0 && payload.user) {
        if (payload.user.branch_id) pushLoc('branch', payload.user.branch_id);
        if (payload.user.online_shop_id) pushLoc('online_shop', payload.user.online_shop_id);
        if (payload.user.warehouse_id) pushLoc('warehouse', payload.user.warehouse_id);
        if (payload.user.distributor_id) pushLoc('distributor', payload.user.distributor_id);
    }

    return locs;
}

/**
 * Strict location & access check to prevent cross-branch event leaks (e.g. cabang #58 appearing before refresh).
 */
export function matchesRealtimeScope(payload, user, roleName = null, scope = {}) {
    const locs = extractPayloadLocations(payload);

    const filterBranchId = unref(scope.branchId);
    const filterShopId = unref(scope.onlineShopId);
    const filterWarehouseId = unref(scope.warehouseId);
    const filterDistributorId = unref(scope.distributorId);
    const pageMode = unref(scope.pageMode);

    const hasExplicitFilter = Boolean(
        filterBranchId || filterShopId || filterWarehouseId || filterDistributorId
    );

    if (hasExplicitFilter) {
        return locs.some((loc) => {
            if (filterBranchId && loc.type === 'branch' && String(loc.id) === String(filterBranchId)) return true;
            if (filterShopId && loc.type === 'online_shop' && String(loc.id) === String(filterShopId)) return true;
            if (filterWarehouseId && loc.type === 'warehouse' && String(loc.id) === String(filterWarehouseId)) return true;
            if (filterDistributorId && loc.type === 'distributor' && String(loc.id) === String(filterDistributorId)) return true;
            return false;
        });
    }

    if (pageMode && pageMode !== 'inventory') {
        const requiredType = normalizeLocationType(pageMode);
        if (requiredType && !locs.some((l) => l.type === requiredType)) {
            return false;
        }
    }

    if (isGlobalRealtimeRole(user, roleName)) {
        return true;
    }

    // Fail-closed for non-global users if event has no location or user has no matching assignment
    if (locs.length === 0) {
        return false;
    }

    const access = getUserAccessibleLocations(user);
    if (!access.hasAnyAssignment) {
        return false;
    }

    return locs.some((loc) => {
        if (loc.type === 'branch') return access.branchIds.has(String(loc.id));
        if (loc.type === 'online_shop') return access.onlineShopIds.has(String(loc.id));
        if (loc.type === 'warehouse') return access.warehouseIds.has(String(loc.id));
        if (loc.type === 'distributor') return access.distributorIds.has(String(loc.id));
        return false;
    });
}

// Reference-counted channel pool so unmounting one component never kills channels needed by another
const activeChannelRefs = new Map();
const channelObjects = new Map();

function acquirePrivateChannel(channelName) {
    if (!window.Echo) return null;
    const count = activeChannelRefs.get(channelName) || 0;
    activeChannelRefs.set(channelName, count + 1);

    if (!channelObjects.has(channelName)) {
        channelObjects.set(channelName, window.Echo.private(channelName));
    }
    return channelObjects.get(channelName);
}

function releasePrivateChannel(channelName) {
    if (!window.Echo) return;
    const count = activeChannelRefs.get(channelName) || 0;
    if (count <= 1) {
        activeChannelRefs.delete(channelName);
        channelObjects.delete(channelName);
        try {
            window.Echo.leave(channelName);
        } catch (_) {
            // ignore
        }
    } else {
        activeChannelRefs.set(channelName, count - 1);
    }
}

export function getSubscribedChannelNames(user, roleName = null) {
    if (!user) return [];
    if (isGlobalRealtimeRole(user, roleName)) {
        return ['global.realtime'];
    }

    const access = getUserAccessibleLocations(user);
    const names = [];
    access.branchIds.forEach((id) => names.push(`location.branch.${id}`));
    access.onlineShopIds.forEach((id) => names.push(`location.online_shop.${id}`));
    access.warehouseIds.forEach((id) => names.push(`location.warehouse.${id}`));
    access.distributorIds.forEach((id) => names.push(`location.distributor.${id}`));
    return names;
}

/**
 * Subscribe cleanly to scoped private channels & trigger callback on matching domain updates or reconnect.
 *
 * @param {string|string[]} domains Domain(s) e.g. ['inventory', 'sales', 'transfers']
 * @param {(event: object) => void} onSync Callback to refresh or patch view state
 * @param {object} options { debounceMs, scope, onStockIn, onStockOut, onInventoryLog, resyncOnReconnect }
 */
export function useRealtime(domains, onSync, options = {}) {
    const authStore = useAuthStore();
    const domainList = Array.isArray(domains) ? domains : [domains];
    const debounceMs = options.debounceMs ?? 100;
    const resyncOnReconnect = options.resyncOnReconnect ?? true;
    const scope = options.scope || {};

    let subscribedChannels = [];
    let debounceTimer = null;
    let isMounted = false;

    const triggerSync = (payload = { reason: 'domain_event' }) => {
        if (typeof onSync !== 'function') return;
        if (debounceTimer) clearTimeout(debounceTimer);
        debounceTimer = setTimeout(() => {
            if (isMounted) {
                onSync({ ...payload, silent: true });
            }
        }, debounceMs);
    };

    const handleDomainEvent = (e) => {
        if (!e || !domainList.includes(e.domain)) return;

        // Global domain events with empty locations (e.g. master/ranking/imei correction) apply to matching views
        const hasLocations = Array.isArray(e.locations) && e.locations.length > 0;
        if (hasLocations && !matchesRealtimeScope(e.locations, authStore.user, authStore.userRole, scope)) {
            return;
        }

        triggerSync(e);
    };

    const handleStockInEvent = (e) => {
        if (typeof options.onStockIn !== 'function') return;
        if (!e?.product) return;
        if (!matchesRealtimeScope(e.product, authStore.user, authStore.userRole, scope)) return;
        options.onStockIn(e.product, e);
    };

    const handleStockOutEvent = (e) => {
        if (typeof options.onStockOut !== 'function') return;
        if (!e?.stockOut) return;
        if (!matchesRealtimeScope(e.stockOut, authStore.user, authStore.userRole, scope)) return;
        options.onStockOut(e.stockOut, e);
    };

    const handleInventoryLogEvent = (e) => {
        if (typeof options.onInventoryLog !== 'function') return;
        if (!e?.log) return;
        if (!matchesRealtimeScope(e.log, authStore.user, authStore.userRole, scope)) return;
        options.onInventoryLog(e.log, e);
    };

    const handleReconnect = () => {
        if (resyncOnReconnect) {
            triggerSync({ reason: 'reconnect' });
        }
    };

    const subscribe = () => {
        if (!window.Echo || !authStore.user) return;
        const names = getSubscribedChannelNames(authStore.user, authStore.userRole);

        names.forEach((name) => {
            const ch = acquirePrivateChannel(name);
            if (!ch) return;
            ch.listen('.DomainDataChanged', handleDomainEvent);
            if (options.onStockIn) ch.listen('.StockInEvent', handleStockInEvent);
            if (options.onStockOut) ch.listen('.StockOutEvent', handleStockOutEvent);
            if (options.onInventoryLog) ch.listen('.InventoryLogEvent', handleInventoryLogEvent);
            subscribedChannels.push({ name, ch });
        });
    };

    const unsubscribe = () => {
        subscribedChannels.forEach(({ name, ch }) => {
            try {
                ch.stopListening('.DomainDataChanged', handleDomainEvent);
                if (options.onStockIn) ch.stopListening('.StockInEvent', handleStockInEvent);
                if (options.onStockOut) ch.stopListening('.StockOutEvent', handleStockOutEvent);
                if (options.onInventoryLog) ch.stopListening('.InventoryLogEvent', handleInventoryLogEvent);
            } catch (_) {
                // ignore
            }
            releasePrivateChannel(name);
        });
        subscribedChannels = [];
    };

    onMounted(() => {
        isMounted = true;
        subscribe();
        if (resyncOnReconnect && typeof window !== 'undefined') {
            window.addEventListener('reverb:reconnected', handleReconnect);
        }
    });

    // Re-subscribe if authStore.user loads asynchronously after mount
    const stopUserWatch = watch(
        () => authStore.user?.id,
        (newId, oldId) => {
            if (newId && newId !== oldId && isMounted) {
                unsubscribe();
                subscribe();
            }
        }
    );

    onUnmounted(() => {
        isMounted = false;
        if (debounceTimer) clearTimeout(debounceTimer);
        stopUserWatch();
        unsubscribe();
        if (resyncOnReconnect && typeof window !== 'undefined') {
            window.removeEventListener('reverb:reconnected', handleReconnect);
        }
    });
}
