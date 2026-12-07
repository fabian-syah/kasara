<script setup>
import { ref, computed, onMounted, watch } from "vue";
import { useRoute } from "vue-router";
import api from "../../api/axios";
import { useToast } from "../../composables/useToast";
import { useAuthStore } from "../../store/auth";
import {
    Search, Package, Loader2, Building2, AlertTriangle, RotateCcw,
    ShoppingBag, Calendar, User, Smartphone, ArrowUpRight, MapPin,
    DollarSign, Box, Printer, Eye, X, Gift, Hash, Wallet, CheckSquare,
    Edit3, ArrowRight
} from "lucide-vue-next";
import ReceiptModal from "../../components/modals/ReceiptModal.vue";

const route = useRoute();
const authStore = useAuthStore();
const isSuperAdmin = computed(() => {
    const role = (authStore.userRole || '').toLowerCase().replace(/\s+/g, '_');
    return role === 'super_admin';
});

const toast = useToast();
const query = ref("");
const isLoading = ref(false);
const results = ref([]);
const hasSearched = ref(false);
const showReceiptModal = ref(false);
const currentReceiptData = ref(null);
const activeImage = ref(null);

const currentTrackResult = ref(null);
const currentTrackProofImages = ref([]);
const currentTrackProofLabels = ref([]);
const activeTrackProofIndex = ref(0);

const printableCategories = [
    'penjualan', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'bundling',
    'tukar_unit', 'tukar_tambah', 'downgrade', 'retur', 'keluar',
    'kesalahan_input', 'brand_ambassador',
    'event_sponsorship', 'giveaway_customer', 'inventaris', 'hilang',
    'dp', 'pelunasan_dp', 'balancing', 'refund', 'angkat_barang'
];

const getTrackProofImages = (result) => {
    if (!result) return [];
    let images = (result.proof_images && Array.isArray(result.proof_images)) ? [...result.proof_images] : (result.proof_image ? [result.proof_image] : []);
    if (result.category === 'penjualan_online_toko') {
        if (images.length > 3) {
            images = images.slice(0, 3);
        }
    }
    return images;
};

const getTrackProofLabel = (result, idx) => {
    if (result.category === 'penjualan_online_toko') {
        if (idx === 0) return 'Foto Resi';
        if (idx === 1) return 'Bukti Bayar';
        if (idx === 2) return 'Foto Unit';
    }
    if (result.proof_images && result.proof_images.length === 3) {
        if (idx === 0) return 'Foto Resi';
        if (idx === 1) return 'Bukti Bayar';
        if (idx === 2) return 'Foto Unit';
    }
    if (result.category === 'tukar_tambah' || result.category === 'downgrade' || result.category === 'tukar_unit') {
        if (idx === 0) return 'Foto Unit';
        if (idx === 1) return 'Foto Customer';
    }
    return `Bukti ${idx + 1}`;
};

const getTrackProofClass = (result, idx) => {
    if (result.category === 'cancel_penjualan') {
        return 'bg-red-500/10 hover:bg-red-500/20 text-red-600 dark:text-red-400 border-red-500/30';
    }
    if (result.category === 'penjualan_online_toko' || (result.proof_images && result.proof_images.length === 3)) {
        if (idx === 0) {
            return 'bg-blue-500/10 hover:bg-blue-500/20 text-blue-500 dark:text-blue-400 border-blue-500/30';
        }
        if (idx === 1) {
            return 'bg-amber-500/10 hover:bg-amber-500/20 text-amber-500 dark:text-amber-400 border-amber-500/30';
        }
        if (idx === 2) {
            return 'bg-emerald-500/10 hover:bg-emerald-500/20 text-emerald-500 dark:text-emerald-400 border-emerald-500/30';
        }
    }
    return 'bg-surface-700/50 hover:bg-surface-700 text-text-primary border-surface-600';
};

const openProofImage = (result, idx) => {
    currentTrackResult.value = result;
    const images = getTrackProofImages(result);
    currentTrackProofImages.value = images;
    currentTrackProofLabels.value = images.map((_, i) => getTrackProofLabel(result, i));
    activeTrackProofIndex.value = idx;
    activeImage.value = images[idx] || images[0] || null;
};

const canPrintReceipt = (result) => {
    if (result.type === 'stock_out') {
        return (result.order_no || result.id) && printableCategories.includes(result.category);
    }
    if (result.type === 'stock_in') {
        if (result.source_type === 'pindah_cabang' || result.receipt_data?.category === 'pindah_cabang') {
            return false;
        }
        return !!(result.source_receipt_id || result.receipt_data);
    }
    return false;
};

const showAksiBukti = (result) => {
    return (getTrackProofImages(result).length > 0) || canPrintReceipt(result);
};

const getSourceBadgeClass = (sourceType) => {
    switch (sourceType) {
        case 'angkat_barang':
            return 'bg-amber-500/10 text-amber-400 border-amber-500/20';
        case 'refund':
            return 'bg-rose-500/10 text-rose-400 border-rose-500/20';
        case 'tukar_tambah':
            return 'bg-purple-500/10 text-purple-400 border-purple-500/20';
        case 'downgrade':
            return 'bg-orange-500/10 text-orange-400 border-orange-500/20';
        case 'tukar_unit':
            return 'bg-cyan-500/10 text-cyan-400 border-cyan-500/20';
        case 'store':
        default:
            return 'bg-blue-500/10 text-blue-400 border-blue-500/20';
    }
};

const openReceipt = (result) => {
    const data = result.receipt_data || result;
    const rawItems = (data.raw_items || data.items || []).map(item => ({ ...item }));

    // Find if there is a matching stock_in event for this receipt to sync incoming item IMEI
    let targetImei = (result.type === 'stock_in' && result.imei) ? result.imei : null;
    if (!targetImei && (result.id || result.order_no)) {
        const rcptKey = String(result.id || result.order_no).toLowerCase().trim();
        const matchingIn = results.value.find(r => r.type === 'stock_in' && String(r.source_receipt_id || '').toLowerCase().trim() === rcptKey);
        if (matchingIn && matchingIn.imei) {
            targetImei = matchingIn.imei;
        }
    }

    if (targetImei) {
        rawItems.forEach(item => {
            if (item.type === 'IN' || (item.name || '').includes('IN:') || (item.product_name || '').startsWith('[IN]')) {
                item.imei = targetImei;
            }
        });
    }

    currentReceiptData.value = { ...data, items: rawItems };
    showReceiptModal.value = true;
};

const categoryIcons = {
    pindah_cabang: Building2, kesalahan_input: AlertTriangle, retur: RotateCcw,
    shopee: ShoppingBag, orderan_online: ShoppingBag, penjualan_offline: ShoppingBag,
    penjualan: ShoppingBag, penjualan_store: ShoppingBag, penjualan_online_toko: ShoppingBag, bundling: ShoppingBag,
    tukar_unit: ShoppingBag, tukar_tambah: ShoppingBag, downgrade: ShoppingBag,
    angkat_barang: Box, brand_ambassador: User, event_sponsorship: Calendar,
    keluar: Box, giveaway_customer: Gift, inventaris: Box, hilang: AlertTriangle,
    refund: RotateCcw, cancel_penjualan: RotateCcw,
    dp: Wallet, pelunasan_dp: CheckSquare, balancing: Wallet,
};

const categoryLabels = {
    pindah_cabang: 'Pindah Cabang', kesalahan_input: 'Kesalahan Input', retur: 'Retur',
    shopee: 'Shopee', orderan_online: 'Orderan Online', penjualan_offline: 'Penjualan Offline',
    penjualan: 'Penjualan', penjualan_store: 'Penjualan Store', penjualan_online_toko: 'Penjualan Online Toko', bundling: 'Bundling',
    tukar_unit: 'Tukar Unit', tukar_tambah: 'Tukar Tambah', downgrade: 'Downgrade',
    angkat_barang: 'Angkat Barang', brand_ambassador: 'Brand Ambassador',
    event_sponsorship: 'Event / Sponsorship', keluar: 'Keluar',
    giveaway_customer: 'Giveaway Customer', inventaris: 'Inventaris', hilang: 'Hilang',
    refund: 'Refund', cancel_penjualan: 'Batal Penjualan',
    dp: 'DP', pelunasan_dp: 'Pelunasan DP', balancing: 'Balancing',
};

async function search() {
    if (query.value.length < 3) { toast.error("Minimal 3 karakter"); return; }
    isLoading.value = true;
    hasSearched.value = true;
    try {
        const response = await api.get('/track', { params: { q: query.value } });
        const data = response.data.data || [];
        const filtered = data.filter(r => !(r.type === 'stock_out' && r.category === 'barang_masuk'));

        // Synchronize incoming exchange item IMEIs between stock_in and stock_out
        const stockInMap = new Map();
        filtered.forEach(r => {
            if (r.type === 'stock_in' && r.source_receipt_id && r.imei) {
                stockInMap.set(r.source_receipt_id.toLowerCase().trim(), r.imei);
            }
        });

        filtered.forEach(r => {
            if (r.type === 'stock_out' && (r.id || r.order_no)) {
                const rcptKey = String(r.id || r.order_no).toLowerCase().trim();
                const matchedImei = stockInMap.get(rcptKey);
                if (matchedImei) {
                    if (Array.isArray(r.items)) {
                        r.items.forEach(item => {
                            if ((item.product_name || '').startsWith('[IN]') || item.is_incoming) {
                                item.imei = matchedImei;
                            }
                        });
                    }
                    if (Array.isArray(r.raw_items)) {
                        r.raw_items.forEach(item => {
                            if (item.type === 'IN' || (item.name || '').includes('IN:') || (item.product_name || '').includes('IN:')) {
                                item.imei = matchedImei;
                            }
                        });
                    }
                }
            }
        });

        results.value = filtered;
    } catch (e) {
        toast.error(e.response?.data?.message || "Gagal mencari");
        results.value = [];
    } finally { isLoading.value = false; }
}

function formatDate(dateString) {
    if (!dateString) return '-';
    return new Date(dateString).toLocaleDateString('id-ID', {
        day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit'
    });
}

function formatCurrency(value) {
    if (!value) return '-';
    return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 0 }).format(value);
}

function getCategoryColor(category) {
    if (category === 'pindah_cabang') return 'blue';
    if (category === 'cancel_penjualan') return 'red';
    if (['kesalahan_input', 'hilang'].includes(category)) return 'amber';
    if (['retur', 'keluar', 'giveaway_customer', 'inventaris'].includes(category)) return 'purple';
    if (category === 'brand_ambassador') return 'pink';
    if (category === 'event_sponsorship') return 'cyan';
    if (['shopee', 'orderan_online'].includes(category)) return 'orange';
    if (['penjualan_online_toko'].includes(category)) return 'emerald';
    if (['angkat_barang', 'refund'].includes(category)) return 'indigo';
    if (['dp', 'pelunasan_dp', 'balancing'].includes(category)) return 'emerald';
    return 'emerald';
}

const isSaleItem = (r) => {
    if (!r || r.type !== 'stock_out') return false;
    return [
        'penjualan', 'penjualan_store', 'penjualan_offline', 'penjualan_online_toko',
        'bundling', 'tukar_unit', 'tukar_tambah', 'downgrade', 'shopee',
        'orderan_online', 'pos', 'dp', 'pelunasan_dp'
    ].includes(r.category);
};

const isCancelItem = (r) => {
    if (!r || r.type !== 'stock_out') return false;
    return r.category === 'cancel_penjualan';
};

// Groups results so that a sale and its cancel_penjualan are paired side-by-side in a 2-column row
const displayRows = computed(() => {
    if (!results.value || results.value.length === 0) return [];
    const rows = [];
    const usedIndices = new Set();

    for (let i = 0; i < results.value.length; i++) {
        if (usedIndices.has(i)) continue;
        const current = results.value[i];

        // If current is a sale, check if there is an unconsumed cancel item to pair with
        if (isSaleItem(current)) {
            let cancelIdx = -1;
            // 1st priority: matching receipt ID
            for (let j = 0; j < results.value.length; j++) {
                if (!usedIndices.has(j) && isCancelItem(results.value[j]) && (results.value[j].id === current.id || results.value[j].order_no === current.order_no)) {
                    cancelIdx = j;
                    break;
                }
            }
            // 2nd priority fallback
            if (cancelIdx === -1) {
                for (let j = 0; j < results.value.length; j++) {
                    if (!usedIndices.has(j) && isCancelItem(results.value[j])) {
                        cancelIdx = j;
                        break;
                    }
                }
            }
            if (cancelIdx !== -1) {
                usedIndices.add(i);
                usedIndices.add(cancelIdx);
                // Pair: Sale on left, Cancel on right
                rows.push([current, results.value[cancelIdx]]);
                continue;
            }
        }

        // If current is a cancel item, check if there is an unconsumed sale item to pair with
        if (isCancelItem(current)) {
            let saleIdx = -1;
            // 1st priority: matching receipt ID
            for (let j = 0; j < results.value.length; j++) {
                if (!usedIndices.has(j) && isSaleItem(results.value[j]) && (results.value[j].id === current.id || results.value[j].order_no === current.order_no)) {
                    saleIdx = j;
                    break;
                }
            }
            // 2nd priority fallback
            if (saleIdx === -1) {
                for (let j = 0; j < results.value.length; j++) {
                    if (!usedIndices.has(j) && isSaleItem(results.value[j])) {
                        saleIdx = j;
                        break;
                    }
                }
            }
            if (saleIdx !== -1) {
                usedIndices.add(i);
                usedIndices.add(saleIdx);
                // Pair: Sale on left, Cancel on right
                rows.push([results.value[saleIdx], current]);
                continue;
            }
        }

        usedIndices.add(i);
        rows.push([current]);
    }

    return rows;
});

function handleInitialQuery() {
    const qParam = route.query.q || route.query.imei;
    if (qParam && String(qParam).trim().length >= 3) {
        query.value = String(qParam).trim();
        search();
    }
}

onMounted(() => {
    handleInitialQuery();
});

watch(
    () => [route.query.q, route.query.imei],
    ([newQ, newImei]) => {
        const qParam = newQ || newImei;
        if (qParam && String(qParam).trim().length >= 3 && String(qParam).trim() !== query.value) {
            query.value = String(qParam).trim();
            search();
        }
    }
);
</script>

<template>
    <div class="track-page">
        <!-- Header -->
        <div class="text-center pt-6 pb-6 sm:pt-8 sm:pb-8">
            <div class="w-14 h-14 sm:w-16 sm:h-16 mx-auto bg-primary-500/10 rounded-2xl flex items-center justify-center mb-3 border border-primary-500/20">
                <Search :size="24" class="text-primary-500 sm:w-7 sm:h-7" />
            </div>
            <h1 class="text-xl sm:text-2xl font-bold text-text-primary">Lacak & History IMEI</h1>
            <p class="text-text-secondary mt-1.5 text-xs sm:text-sm">Cek riwayat perpindahan dan status barang</p>
        </div>

        <!-- Search -->
        <div class="sticky top-0 z-30 bg-surface-900/95 backdrop-blur-md pb-4 -mx-4 px-4 sm:mx-0 sm:px-0 sm:static sm:bg-transparent sm:backdrop-blur-none pt-2 sm:pt-0">
            <form @submit.prevent="search" class="flex gap-2">
                <div class="relative flex-1">
                    <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-surface-400">
                        <Search :size="18" />
                    </div>
                    <input v-model="query" type="text" placeholder="IMEI, Resi, atau Kode Nota..."
                        class="w-full bg-surface-800 border border-surface-700 rounded-xl pr-3 h-11 sm:h-12 text-sm text-text-primary placeholder:text-surface-500 focus:outline-none focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 transition-all font-mono"
                        style="padding-left: 2.75rem !important;" />
                </div>
                <button type="submit" :disabled="isLoading || query.length < 3"
                    class="h-11 sm:h-12 px-4 sm:px-6 bg-primary-600 hover:bg-primary-500 text-white rounded-xl text-sm font-semibold disabled:opacity-30 disabled:cursor-not-allowed transition-all shrink-0 flex items-center gap-2">
                    <Loader2 v-if="isLoading" :size="16" class="animate-spin" />
                    <template v-else>
                        <Search :size="16" class="sm:hidden" />
                        <span class="hidden sm:inline">Cari</span>
                    </template>
                </button>
            </form>
        </div>

        <!-- Results -->
        <div v-if="hasSearched" class="mt-4 sm:mt-6">
            <!-- Loading -->
            <div v-if="isLoading" class="flex flex-col items-center py-16">
                <Loader2 :size="28" class="animate-spin text-primary-500 mb-3" />
                <p class="text-text-secondary text-sm">Mencari...</p>
            </div>

            <!-- Empty -->
            <div v-else-if="results.length === 0" class="flex flex-col items-center py-16">
                <Package :size="40" class="text-surface-600 mb-3" />
                <p class="text-text-primary font-medium text-sm">Tidak ditemukan</p>
                <p class="text-text-secondary text-xs mt-1">Coba kata kunci lain</p>
            </div>

            <!-- Results List -->
            <div v-else>
                <div class="flex items-center justify-between mb-3 sm:mb-4 flex-wrap gap-2">
                    <p class="text-xs text-text-secondary">
                        Ditemukan <span class="text-text-primary font-semibold">{{ results.length }}</span> riwayat
                    </p>
                    <router-link v-if="isSuperAdmin && query.length >= 5" :to="`/inventory/change-type?imei=${query}`"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-primary-500/10 hover:bg-primary-500/20 text-primary-700 dark:text-emerald-400 border border-primary-500/30 rounded-lg text-xs font-semibold transition-all">
                        <Edit3 :size="13" />
                        <span>Koreksi / Rubah Tipe IMEI Ini</span>
                    </router-link>
                </div>

                <div class="space-y-3 sm:space-y-4">
                    <div v-for="(row, rowIdx) in displayRows" :key="'row-' + rowIdx"
                        :class="row.length === 2 ? 'grid grid-cols-1 md:grid-cols-2 gap-3 sm:gap-4 items-stretch' : 'w-full'">
                        <div v-for="(result, rIdx) in row" :key="result.type + '-' + result.id + '-' + rIdx"
                            :class="row.length === 2 ? 'h-full flex flex-col' : ''">

                            <!-- Paired Sub-header when side-by-side -->
                            <div v-if="row.length === 2" class="mb-1.5 flex items-center gap-1.5 px-1">
                                <span v-if="result.category === 'cancel_penjualan'" class="text-[11px] font-bold text-red-600 dark:text-red-400 uppercase tracking-wider flex items-center gap-1">
                                    <RotateCcw :size="12" />
                                    <span>History Cancel Penjualan</span>
                                </span>
                                <span v-else class="text-[11px] font-bold text-emerald-600 dark:text-emerald-400 uppercase tracking-wider flex items-center gap-1">
                                    <ShoppingBag :size="12" />
                                    <span>History Penjualan</span>
                                </span>
                            </div>

                            <!-- ══ STOCK IN ══ -->
                            <div v-if="result.type === 'stock_in'" class="card-track overflow-hidden" :class="row.length === 2 ? 'h-full flex flex-col justify-between' : ''">
                            <!-- Top bar color -->
                            <div class="h-0.5"
                                :class="result.is_retur_rejection ? 'bg-red-500' : (result.is_return_transfer ? 'bg-amber-500' : (result.is_arrival ? 'bg-indigo-500' : 'bg-green-500'))"></div>
                            
                            <!-- Header row -->
                            <div class="p-3.5 sm:p-4">
                                <div class="flex items-center gap-2.5 sm:gap-3">
                                    <div class="w-9 h-9 sm:w-10 sm:h-10 rounded-lg flex items-center justify-center shrink-0"
                                        :class="result.is_retur_rejection ? 'bg-red-500/10 text-red-400' : (result.is_return_transfer ? 'bg-amber-500/10 text-amber-400' : (result.is_arrival ? 'bg-indigo-500/10 text-indigo-400' : 'bg-green-500/10 text-green-400'))">
                                        <ArrowUpRight v-if="!result.is_arrival && !result.is_return_transfer" :size="18" />
                                        <MapPin v-else :size="18" />
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <div class="flex items-center gap-1.5 flex-wrap">
                                            <span v-if="result.is_retur_rejection" class="badge-xs bg-red-500/10 text-red-400 border-red-500/20">RETUR DITOLAK</span>
                                            <span v-else-if="result.is_return_transfer" class="badge-xs bg-amber-500/10 text-amber-400 border-amber-500/20">TERIMA BALIK</span>
                                            <span v-else-if="!result.is_arrival" class="badge-xs bg-green-500/10 text-green-400 border-green-500/20">MASUK</span>
                                            <span v-else class="badge-xs bg-indigo-500/10 text-indigo-400 border-indigo-500/20">TRANSFER MASUK</span>
                                            <span v-if="result.source_label" class="badge-xs" :class="getSourceBadgeClass(result.source_type)">
                                                {{ result.source_label }}
                                            </span>
                                            <span v-if="result.source_receipt_id" class="badge-xs bg-primary-500/10 text-primary-400 border-primary-500/30 font-mono">
                                                NOTA: {{ result.source_receipt_id }}
                                            </span>
                                        </div>
                                        <p class="text-sm font-semibold text-text-primary mt-0.5 truncate">{{ result.product_name }}</p>
                                        <div class="flex flex-wrap items-center gap-1.5 mt-0.5">
                                            <p class="text-[11px] text-text-secondary font-mono">{{ result.imei }}</p>
                                            <span v-if="result.color && result.color !== '-'" class="px-1.5 py-0.2 rounded text-[10px] bg-surface-700/70 text-text-primary font-medium">{{ result.color }}</span>
                                        </div>
                                    </div>
                                    <div class="text-[10px] sm:text-xs text-text-secondary text-right shrink-0 whitespace-nowrap">
                                        {{ formatDate(result.created_at) }}
                                    </div>
                                </div>

                                <!-- Details -->
                                <div class="mt-3 pt-3 border-t border-surface-700/50 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-x-4 gap-y-2.5">
                                    <div v-if="result.source_receipt_id">
                                        <p class="text-[10px] text-text-secondary">No. Nota Masuk</p>
                                        <p class="text-xs text-primary-400 font-mono font-bold">{{ result.source_receipt_id }}</p>
                                    </div>
                                    <div v-else-if="result.id && isNaN(result.id)">
                                        <p class="text-[10px] text-text-secondary">No. Transaksi</p>
                                        <p class="text-xs text-text-primary font-mono">{{ result.id }}</p>
                                    </div>
                                    <div v-if="result.source_customer_name">
                                        <p class="text-[10px] text-text-secondary">Dari Konsumen</p>
                                        <p class="text-xs text-text-primary font-medium">{{ result.source_customer_name }}</p>
                                    </div>
                                    <div v-if="result.condition && result.condition !== '-'">
                                        <p class="text-[10px] text-text-secondary">Kondisi</p>
                                        <p class="text-xs text-text-primary capitalize">{{ result.condition }}</p>
                                    </div>
                                    <div>
                                        <p class="text-[10px] text-text-secondary">Status</p>
                                        <span class="inline-block px-1.5 py-0.5 rounded text-[10px] font-bold capitalize" :class="{
                                            'bg-green-500/10 text-green-400': result.status === 'available',
                                            'bg-amber-500/10 text-amber-400': result.status === 'sold',
                                            'bg-blue-500/10 text-blue-400': result.status === 'transfer',
                                            'bg-red-500/10 text-red-400': result.status === 'deleted'
                                        }">{{ result.status }}</span>
                                    </div>
                                    <div v-if="result.source_label">
                                        <p class="text-[10px] text-text-secondary">Sumber</p>
                                        <span class="inline-block px-1.5 py-0.5 rounded text-[10px] font-bold border" :class="getSourceBadgeClass(result.source_type)">
                                            {{ result.source_label }}
                                        </span>
                                    </div>
                                    <div>
                                        <p class="text-[10px] text-text-secondary">Lokasi</p>
                                        <p class="text-xs text-text-primary">{{ result.placement_name || '-' }}</p>
                                    </div>
                                    <div>
                                        <p class="text-[10px] text-text-secondary">Harga Jual</p>
                                        <p class="text-xs text-text-primary font-semibold">{{ formatCurrency(result.selling_price) }}</p>
                                    </div>
                                    <div v-if="result.distributor || result.supplier_name">
                                        <p class="text-[10px] text-text-secondary">Distributor</p>
                                        <p class="text-xs text-text-primary">{{ result.distributor || result.supplier_name }}</p>
                                    </div>
                                    <div>
                                        <p class="text-[10px] text-text-secondary">{{ result.is_arrival ? 'Diterima oleh' : 'Diinput oleh' }}</p>
                                        <p class="text-xs text-text-primary">{{ result.input_by || '-' }}</p>
                                    </div>
                                    <div v-if="result.storage && result.storage !== '-' && (!result.is_arrival || result.is_return_transfer)">
                                        <p class="text-[10px] text-text-secondary">Storage</p>
                                        <p class="text-xs text-text-primary">{{ result.storage }}</p>
                                    </div>
                                    <div v-if="result.notes" class="col-span-full">
                                        <p class="text-[10px] text-text-secondary">Keterangan</p>
                                        <p class="text-xs text-text-primary italic">{{ result.notes }}</p>
                                    </div>
                                </div>

                                <!-- Aksi & Bukti -->
                                <div v-if="showAksiBukti(result)" class="mt-3 pt-3 border-t border-surface-700/50 flex flex-wrap items-center gap-2">
                                    <span class="text-[10px] text-text-secondary font-semibold uppercase tracking-wider">Aksi & Bukti:</span>
                                    <template v-if="result.proof_images && result.proof_images.length > 0">
                                        <button v-for="(img, idx) in result.proof_images" :key="idx"
                                            @click="openProofImage(result, idx)"
                                            class="flex items-center gap-1.5 border px-2.5 py-1.5 rounded-lg text-[11px] font-medium transition-all active:scale-95"
                                            :class="getTrackProofClass(result, idx)"
                                            :title="getTrackProofLabel(result, idx)">
                                            <Eye :size="12" class="text-primary-400" />
                                            {{ getTrackProofLabel(result, idx) }}
                                        </button>
                                    </template>
                                    <button v-if="canPrintReceipt(result)" @click="openReceipt(result)"
                                        class="flex items-center gap-1.5 bg-primary-600/10 hover:bg-primary-600/20 text-primary-400 border border-primary-500/30 px-2.5 py-1.5 rounded-lg text-[11px] font-medium transition-all active:scale-95">
                                        <Printer :size="12" />
                                        Lihat Nota
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- ══ IMEI SPECIFICATION CORRECTION (SUPER ADMIN) ══ -->
                        <div v-else-if="result.type === 'imei_correction'" class="card-track overflow-hidden border-primary-500/30 shadow-sm" :class="row.length === 2 ? 'h-full flex flex-col justify-between' : ''">
                            <!-- Top bar gradient -->
                            <div class="h-1 bg-gradient-to-r from-primary-700 via-primary-500 to-emerald-400"></div>

                            <div class="p-3.5 sm:p-4">
                                <!-- Header row -->
                                <div class="flex items-center gap-2.5 sm:gap-3">
                                    <div class="w-9 h-9 sm:w-10 sm:h-10 rounded-lg flex items-center justify-center shrink-0 bg-primary-500/10 text-primary-600 dark:text-emerald-400 border border-primary-500/20">
                                        <Edit3 :size="18" />
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <div class="flex items-center gap-1.5 flex-wrap">
                                            <span class="badge-xs bg-primary-500/10 text-primary-700 dark:text-emerald-300 border-primary-500/20 font-bold">KOREKSI SPESIFIKASI HP</span>
                                        </div>
                                        <p class="text-sm font-bold text-text-primary mt-0.5 truncate">Perubahan Tipe / Kapasitas Unit</p>
                                        <div class="flex flex-wrap items-center gap-1.5 mt-0.5">
                                            <p class="text-[11px] text-text-secondary font-mono">{{ result.imei }}</p>
                                            <span v-if="result.color && result.color !== '-'" class="px-1.5 py-0.2 rounded text-[10px] bg-surface-700/70 text-text-primary font-medium">{{ result.color }}</span>
                                        </div>
                                    </div>
                                    <div class="text-[10px] sm:text-xs text-text-secondary text-right shrink-0 whitespace-nowrap">
                                        {{ formatDate(result.created_at) }}
                                    </div>
                                </div>

                                <!-- Before vs After Comparison Card -->
                                <div class="mt-3.5 grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                    <!-- Before (Salah Input) -->
                                    <div class="p-3 rounded-xl bg-red-500/5 dark:bg-red-950/20 border border-red-500/20">
                                        <div class="flex items-center justify-between mb-1.5">
                                            <span class="text-[10px] font-bold text-red-600 dark:text-red-400 uppercase tracking-wider">Sebelum Koreksi (Salah Input)</span>
                                        </div>
                                        <p class="text-sm font-bold text-text-primary">{{ result.old_product_name }}</p>
                                        <div class="flex items-center gap-2 mt-1.5 text-xs text-text-secondary flex-wrap">
                                            <span>Merek: <strong class="text-text-primary">{{ result.old_brand || '-' }}</strong></span>
                                            <span>•</span>
                                            <span>Storage: <strong class="text-text-primary">{{ result.old_storage || '-' }}</strong></span>
                                        </div>
                                    </div>

                                    <!-- After (Koreksi Benar) -->
                                    <div class="p-3 rounded-xl bg-emerald-500/5 dark:bg-emerald-950/20 border border-emerald-500/20">
                                        <div class="flex items-center justify-between mb-1.5">
                                            <span class="text-[10px] font-bold text-emerald-600 dark:text-emerald-400 uppercase tracking-wider">Setelah Koreksi (Spesifikasi Benar)</span>
                                        </div>
                                        <p class="text-sm font-bold text-emerald-600 dark:text-emerald-400">{{ result.new_product_name }}</p>
                                        <div class="flex items-center gap-2 mt-1.5 text-xs text-text-secondary flex-wrap">
                                            <span>Merek: <strong class="text-text-primary">{{ result.new_brand || '-' }}</strong></span>
                                            <span>•</span>
                                            <span>Storage: <strong class="text-text-primary">{{ result.new_storage || '-' }}</strong></span>
                                        </div>
                                    </div>
                                </div>

                                <!-- CS Mistake Highlight & Metadata -->
                                <div class="mt-3 pt-3 border-t border-surface-700/50 grid grid-cols-1" :class="result.notes ? 'sm:grid-cols-2 gap-3' : ''">
                                    <div class="flex items-start gap-2.5 bg-amber-500/10 border border-amber-500/20 rounded-xl p-3">
                                        <AlertTriangle :size="16" class="text-amber-500 dark:text-amber-400 shrink-0 mt-0.5" />
                                        <div>
                                            <p class="text-[10px] text-amber-600 dark:text-amber-400 font-bold uppercase tracking-wider">Nama CS Yang Salah Input:</p>
                                            <p class="text-xs sm:text-sm font-black text-amber-600 dark:text-amber-400 mt-0.5">{{ result.cs_name_mistake }}</p>
                                        </div>
                                    </div>
                                    <div v-if="result.notes" class="flex flex-col justify-center px-1 py-0.5">
                                        <span class="text-[10px] text-text-secondary font-semibold">Catatan / Alasan:</span>
                                        <p class="text-xs text-text-primary italic mt-0.5 bg-surface-800/80 p-2.5 rounded-xl border border-surface-700/60">{{ result.notes }}</p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- ══ STOCK OUT ══ -->
                        <div v-else-if="result.type === 'stock_out'" class="card-track overflow-hidden"
                            :class="[
                                row.length === 2 ? 'h-full flex flex-col justify-between' : '',
                                result.category === 'cancel_penjualan' ? 'card-cancel-red shadow-sm' : ''
                            ]">
                            <!-- Top bar color -->
                            <div class="h-1" :class="{
                                'bg-red-500': result.category === 'cancel_penjualan',
                                'bg-blue-500': result.category === 'pindah_cabang',
                                'bg-amber-500': ['kesalahan_input', 'hilang'].includes(result.category),
                                'bg-purple-500': ['retur', 'keluar', 'giveaway_customer', 'inventaris'].includes(result.category),
                                'bg-pink-500': result.category === 'brand_ambassador',
                                'bg-cyan-500': result.category === 'event_sponsorship',
                                'bg-[#EE4D2D]': ['shopee', 'orderan_online'].includes(result.category),
                                'bg-indigo-500': ['angkat_barang', 'refund'].includes(result.category),
                                'bg-emerald-500': ['penjualan', 'penjualan_store', 'penjualan_offline', 'penjualan_online_toko', 'bundling', 'tukar_unit', 'tukar_tambah', 'downgrade', 'dp', 'pelunasan_dp', 'balancing'].includes(result.category),
                            }"></div>

                            <!-- Header & Body -->
                            <div class="p-3.5 sm:p-4 flex-1 flex flex-col justify-between">
                                <div class="space-y-3">
                                    <div class="flex items-center gap-2.5 sm:gap-3">
                                        <div class="w-9 h-9 sm:w-10 sm:h-10 rounded-lg flex items-center justify-center shrink-0" :class="{
                                            'bg-red-500/15 text-red-600 dark:text-red-400 border border-red-500/30': result.category === 'cancel_penjualan',
                                            'bg-blue-500/10 text-blue-400': result.category === 'pindah_cabang',
                                            'bg-amber-500/10 text-amber-400': ['kesalahan_input', 'hilang'].includes(result.category),
                                            'bg-purple-500/10 text-purple-400': ['retur', 'keluar', 'giveaway_customer', 'inventaris'].includes(result.category),
                                            'bg-pink-500/10 text-pink-400': result.category === 'brand_ambassador',
                                            'bg-cyan-500/10 text-cyan-400': result.category === 'event_sponsorship',
                                            'bg-[#EE4D2D]/10 text-[#EE4D2D]': ['shopee', 'orderan_online'].includes(result.category),
                                            'bg-indigo-500/10 text-indigo-400': ['angkat_barang', 'refund'].includes(result.category),
                                            'bg-emerald-500/10 text-emerald-400': ['penjualan', 'penjualan_store', 'penjualan_offline', 'penjualan_online_toko', 'bundling', 'tukar_unit', 'tukar_tambah', 'downgrade', 'dp', 'pelunasan_dp', 'balancing'].includes(result.category),
                                        }">
                                            <component :is="categoryIcons[result.category]" :size="18" />
                                        </div>
                                        <div class="flex-1 min-w-0">
                                            <div class="flex items-center gap-1.5 flex-wrap">
                                                <span v-if="['angkat_barang', 'refund'].includes(result.category)"
                                                    class="badge-xs bg-indigo-500/10 text-indigo-400 border-indigo-500/20 font-bold">MASUK</span>
                                                <span v-else-if="result.category === 'cancel_penjualan'"
                                                    class="badge-xs bg-red-500/20 text-red-700 dark:text-red-400 border-red-500/30 font-bold">BATAL (MASUK)</span>
                                                <span v-else class="badge-xs bg-red-500/10 text-red-400 border-red-500/20 font-bold">KELUAR</span>
                                                <span class="badge-xs font-bold uppercase"
                                                    :class="result.category === 'cancel_penjualan' ? 'bg-red-500/20 text-red-700 dark:text-red-400 border-red-500/30' : 'bg-primary-500/10 text-primary-400 border-primary-500/20'">
                                                    {{ categoryLabels[result.category] || result.category?.replace(/_/g, ' ') }}
                                                </span>
                                                <span v-if="result.is_cancelled_sale || (result.status === 'cancelled' && result.category !== 'cancel_penjualan')"
                                                    class="badge-xs bg-red-500/15 text-red-600 dark:text-red-400 border-red-500/30 font-bold">
                                                    DIBATALKAN
                                                </span>
                                                <span v-if="result.category === 'pindah_cabang'" class="badge-xs" :class="{
                                                    'bg-yellow-500/10 text-yellow-400 border-yellow-500/20': result.status === 'pending',
                                                    'bg-green-500/10 text-green-400 border-green-500/20': result.status === 'received',
                                                    'bg-red-500/10 text-red-400 border-red-500/20': result.status === 'rejected'
                                                }">{{ result.status === 'pending' ? 'Menunggu' : (result.status === 'rejected' ? 'Ditolak' : 'Selesai') }}</span>
                                                <span v-if="result.source_label" class="badge-xs" :class="getSourceBadgeClass(result.source_type)">
                                                    {{ result.source_label }}
                                                </span>
                                            </div>
                                            <p class="text-sm font-semibold text-text-primary mt-0.5 truncate font-mono">{{ result.id }}</p>
                                        </div>
                                        <div class="text-[10px] sm:text-xs text-text-secondary text-right shrink-0 whitespace-nowrap">
                                            {{ formatDate(result.created_at) }}
                                        </div>
                                    </div>

                                    <!-- Items -->
                                    <div v-if="result.items && result.items.length > 0" class="mt-3 pt-3"
                                        :class="result.category === 'cancel_penjualan' ? 'border-t border-red-200/80 dark:border-red-900/40' : 'border-t border-surface-700/50'">
                                        <p class="text-[10px] text-text-secondary font-semibold uppercase tracking-wider mb-2">Barang ({{ result.items.length }})</p>
                                        <div class="space-y-1.5">
                                            <div v-for="(item, idx) in result.items" :key="idx"
                                                class="flex items-center gap-2.5 px-2.5 py-2 rounded-lg"
                                                :class="result.category === 'cancel_penjualan' ? 'bg-white/85 dark:bg-surface-800/80 border border-red-200/70 dark:border-red-900/40' : 'bg-surface-800/50'">
                                                <component :is="item.type === 'bundle' ? Package : (item.type === 'non-hp' ? Box : Smartphone)" :size="14" class="text-surface-500 shrink-0" />
                                                <div class="flex-1 min-w-0">
                                                    <p class="text-xs text-text-primary truncate" :class="{'text-primary-400 font-bold': item.type === 'bundle'}">{{ item.product_name }}</p>
                                                    <div class="flex items-center gap-2 mt-0.5 flex-wrap">
                                                        <span v-if="item.imei && item.imei !== '-'" class="text-[10px] text-text-secondary font-mono">{{ item.imei }}</span>
                                                        <span v-else class="text-[10px] text-text-secondary">Qty: {{ item.quantity }}</span>
                                                        <span v-if="item.color && item.color !== '-'" class="text-[9px] px-1.5 py-0.5 rounded bg-surface-700/80 text-text-primary font-medium">{{ item.color }}</span>
                                                        <span v-if="item.distributor_name || item.supplier_name" class="text-[9px] px-1.5 py-0.5 rounded bg-surface-700 text-primary-400 font-medium">{{ item.distributor_name || item.supplier_name }}</span>
                                                        <span v-if="item.source_label" class="text-[9px] px-1.5 py-0.5 rounded font-bold border" :class="getSourceBadgeClass(item.source_type)">
                                                            {{ item.source_label }}
                                                        </span>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Category-specific details -->
                                    <div class="mt-3 pt-3 grid grid-cols-2 sm:grid-cols-3 gap-x-4 gap-y-2.5"
                                        :class="result.category === 'cancel_penjualan' ? 'border-t border-red-200/80 dark:border-red-900/40' : 'border-t border-surface-700/50'">
                                        <!-- Pindah Cabang -->
                                        <template v-if="result.category === 'pindah_cabang'">
                                            <div>
                                                <p class="text-[10px] text-text-secondary">Cabang Tujuan</p>
                                                <p class="text-xs text-text-primary">{{ result.destination?.name || '-' }}</p>
                                            </div>
                                            <div>
                                                <p class="text-[10px] text-text-secondary">Penerima</p>
                                                <p class="text-xs text-text-primary">{{ result.receiver_name || '-' }}</p>
                                            </div>
                                        </template>

                                        <!-- Sales / Retur / Cancel -->
                                        <template v-if="['retur', 'penjualan', 'penjualan_store', 'penjualan_offline', 'bundling', 'tukar_unit', 'tukar_tambah', 'downgrade', 'refund', 'cancel_penjualan', 'dp', 'pelunasan_dp', 'balancing'].includes(result.category)">
                                            <div>
                                                <p class="text-[10px] text-text-secondary">Customer</p>
                                                <p class="text-xs text-text-primary uppercase">{{ result.customer_name || '-' }}</p>
                                            </div>
                                            <div v-if="result.customer_wa">
                                                <p class="text-[10px] text-text-secondary">WhatsApp</p>
                                                <p class="text-xs text-text-primary">{{ result.customer_wa }}</p>
                                            </div>

                                            <div v-if="result.notes || result.cancel_reason" class="col-span-full">
                                                <p class="text-[10px] text-text-secondary">Keterangan</p>
                                                <p v-if="result.cancelled_by_name" class="text-[11px] text-red-600 dark:text-red-400 mb-0.5 font-bold flex items-center gap-1">
                                                    <AlertTriangle :size="12" />
                                                    <span>Dibatalkan oleh: {{ result.cancelled_by_name }}</span>
                                                </p>
                                                <p class="text-xs text-text-primary italic"
                                                    :class="result.category === 'cancel_penjualan' ? 'p-2 rounded-lg bg-red-100/70 dark:bg-red-950/50 border border-red-200 dark:border-red-900/50 font-medium' : ''">
                                                    {{ result.cancel_reason || result.notes }}
                                                </p>
                                            </div>
                                        </template>

                                        <!-- Shopee -->
                                        <template v-if="['shopee', 'orderan_online'].includes(result.category)">
                                            <template v-if="result.shopee_items_data?.length > 0">
                                                <div class="col-span-full space-y-1.5">
                                                    <p class="text-[10px] text-text-secondary uppercase font-semibold">Detail Penerima</p>
                                                    <div v-for="(si, idx) in result.shopee_items_data" :key="idx"
                                                        class="bg-surface-800/50 rounded-lg px-3 py-2 text-xs flex flex-wrap gap-x-4 gap-y-1">
                                                        <span><span class="text-text-secondary">Penerima:</span> <span class="text-text-primary">{{ si.receiver || '-' }}</span></span>
                                                        <span><span class="text-text-secondary">Resi:</span> <span class="text-text-primary font-mono">{{ si.tracking_no || result.shopee_tracking_no || '-' }}</span></span>
                                                        <span v-if="si.phone"><span class="text-text-secondary">WA:</span> <span class="text-text-primary">{{ si.phone }}</span></span>
                                                    </div>
                                                </div>
                                            </template>
                                            <template v-else>
                                                <div>
                                                    <p class="text-[10px] text-text-secondary">Penerima</p>
                                                    <p class="text-xs text-text-primary">{{ result.shopee_receiver || '-' }}</p>
                                                </div>
                                                <div>
                                                    <p class="text-[10px] text-text-secondary">No. Resi</p>
                                                    <p class="text-xs text-text-primary font-mono">{{ result.shopee_tracking_no || '-' }}</p>
                                                </div>
                                            </template>
                                        </template>

                                        <!-- Penjualan Online Toko -->
                                        <template v-if="result.category === 'penjualan_online_toko'">
                                            <div>
                                                <p class="text-[10px] text-text-secondary">Penerima / Customer</p>
                                                <p class="text-xs text-text-primary font-medium uppercase">{{ result.customer_name || result.shopee_receiver || result.receiver_name || '-' }}</p>
                                            </div>
                                            <div>
                                                <p class="text-[10px] text-text-secondary">No. Resi</p>
                                                <p class="text-xs text-text-primary font-mono font-medium">{{ result.expedition_tracking_no || result.shopee_tracking_no || '-' }}</p>
                                            </div>
                                            <div v-if="result.customer_wa">
                                                <p class="text-[10px] text-text-secondary">No. WhatsApp</p>
                                                <p class="text-xs text-text-primary">{{ result.customer_wa }}</p>
                                            </div>
                                            <div v-if="result.shopee_city || result.shopee_province || result.shopee_address" class="col-span-full">
                                                <p class="text-[10px] text-text-secondary">Tujuan / Alamat</p>
                                                <p class="text-xs text-text-primary">
                                                    {{ [result.shopee_address, result.shopee_district, result.shopee_city, result.shopee_province].filter(Boolean).join(', ') || '-' }}
                                                </p>
                                            </div>
                                            <div v-if="result.notes" class="col-span-full">
                                                <p class="text-[10px] text-text-secondary">Catatan</p>
                                                <p class="text-xs text-text-primary italic">{{ result.notes }}</p>
                                            </div>
                                        </template>

                                        <!-- Brand Ambassador -->
                                        <template v-if="result.category === 'brand_ambassador'">
                                            <div>
                                                <p class="text-[10px] text-text-secondary">Nama BA</p>
                                                <p class="text-xs text-text-primary uppercase">{{ result.ba_name || '-' }}</p>
                                            </div>
                                            <div v-if="result.ba_phone">
                                                <p class="text-[10px] text-text-secondary">No. WA</p>
                                                <p class="text-xs text-text-primary">{{ result.ba_phone }}</p>
                                            </div>
                                            <div v-if="result.ba_notes" class="col-span-full">
                                                <p class="text-[10px] text-text-secondary">Catatan</p>
                                                <p class="text-xs text-text-primary italic">{{ result.ba_notes }}</p>
                                            </div>
                                        </template>

                                        <!-- Event / Sponsorship -->
                                        <template v-if="result.category === 'event_sponsorship'">
                                            <div>
                                                <p class="text-[10px] text-text-secondary">Nama Event</p>
                                                <p class="text-xs text-text-primary">{{ result.event_name || '-' }}</p>
                                            </div>
                                            <div>
                                                <p class="text-[10px] text-text-secondary">Penanggung Jawab</p>
                                                <p class="text-xs text-text-primary uppercase">{{ result.event_receiver || '-' }}</p>
                                            </div>
                                            <div v-if="result.event_doc" class="col-span-full">
                                                <p class="text-[10px] text-text-secondary">Dokumen</p>
                                                <a :href="result.event_doc" target="_blank" class="text-xs text-primary-400 hover:underline break-all">{{ result.event_doc }}</a>
                                            </div>
                                        </template>

                                        <!-- Keluar -->
                                        <template v-if="result.category === 'keluar'">
                                            <div>
                                                <p class="text-[10px] text-text-secondary">Sub Kategori</p>
                                                <p class="text-xs text-text-primary uppercase font-semibold">{{ result.sub_category || '-' }}</p>
                                            </div>
                                            <div>
                                                <p class="text-[10px] text-text-secondary">Penerima</p>
                                                <p class="text-xs text-text-primary uppercase">{{ result.receiver_name || result.notes || '-' }}</p>
                                            </div>
                                        </template>

                                        <!-- Kesalahan Input -->
                                        <template v-if="result.category === 'kesalahan_input'">
                                            <div class="col-span-full">
                                                <p class="text-[10px] text-text-secondary">Alasan</p>
                                                <p v-if="result.cancelled_by_name" class="text-[11px] text-red-500 mb-0.5 font-medium">Dihapus oleh: {{ result.cancelled_by_name }}</p>
                                                <p class="text-xs text-text-primary">{{ result.deletion_reason }}</p>
                                            </div>
                                        </template>

                                        <!-- Giveaway -->
                                        <template v-if="result.category === 'giveaway_customer'">
                                            <div>
                                                <p class="text-[10px] text-text-secondary">Penerima</p>
                                                <p class="text-xs text-text-primary uppercase">{{ result.giveaway_receiver || '-' }}</p>
                                            </div>
                                            <div v-if="result.giveaway_phone">
                                                <p class="text-[10px] text-text-secondary">No. WA</p>
                                                <p class="text-xs text-text-primary">{{ result.giveaway_phone }}</p>
                                            </div>
                                            <div v-if="result.giveaway_address" class="col-span-full">
                                                <p class="text-[10px] text-text-secondary">Alamat</p>
                                                <p class="text-xs text-text-primary">{{ result.giveaway_address }}</p>
                                            </div>
                                        </template>

                                        <!-- Hilang / Inventaris -->
                                        <template v-if="['hilang', 'inventaris'].includes(result.category)">
                                            <div v-if="result.person_in_charge">
                                                <p class="text-[10px] text-text-secondary">Penanggung Jawab</p>
                                                <p class="text-xs text-text-primary uppercase">{{ result.person_in_charge }}</p>
                                            </div>
                                            <div v-if="result.sub_category">
                                                <p class="text-[10px] text-text-secondary">Sub Kategori</p>
                                                <p class="text-xs text-text-primary uppercase">{{ result.sub_category }}</p>
                                            </div>
                                            <div v-if="result.loss_chronology" class="col-span-full">
                                                <p class="text-[10px] text-text-secondary">Kronologi</p>
                                                <p class="text-xs text-text-primary">{{ result.loss_chronology }}</p>
                                            </div>
                                            <div v-if="result.notes" class="col-span-full">
                                                <p class="text-[10px] text-text-secondary">Keterangan</p>
                                                <p class="text-xs text-text-primary italic">{{ result.notes }}</p>
                                            </div>
                                        </template>

                                        <!-- Lokasi & Admin (always shown) -->
                                        <div>
                                            <p class="text-[10px] text-text-secondary">Lokasi Asal</p>
                                            <p class="text-xs text-text-primary">{{ result.source_name || result.branch?.name || result.online_shop?.name || result.warehouse?.name || '-' }}</p>
                                        </div>
                                        <div v-if="result.source_label">
                                            <p class="text-[10px] text-text-secondary">Sumber Barang</p>
                                            <span class="inline-block px-1.5 py-0.5 rounded text-[10px] font-bold border" :class="getSourceBadgeClass(result.source_type)">
                                                {{ result.source_label }}
                                            </span>
                                        </div>
                                        <div>
                                            <p class="text-[10px] text-text-secondary">Diproses oleh</p>
                                            <p class="text-xs text-text-primary">{{ result.processed_by || '-' }}</p>
                                        </div>
                                    </div>
                                </div><!-- close space-y-3 -->

                                <!-- Aksi & Bukti -->
                                <div v-if="showAksiBukti(result)" class="mt-3 pt-3 flex flex-wrap items-center gap-2"
                                    :class="result.category === 'cancel_penjualan' ? 'border-t border-red-200/80 dark:border-red-900/40' : 'border-t border-surface-700/50'">
                                    <span class="text-[10px] text-text-secondary font-semibold uppercase tracking-wider">Aksi & Bukti:</span>
                                    <template v-if="getTrackProofImages(result).length > 0">
                                        <button v-for="(img, idx) in getTrackProofImages(result)" :key="idx"
                                            @click="openProofImage(result, idx)"
                                            class="flex items-center gap-1.5 border px-2.5 py-1.5 rounded-lg text-[11px] font-medium transition-all active:scale-95"
                                            :class="getTrackProofClass(result, idx)"
                                            :title="getTrackProofLabel(result, idx)">
                                            <Eye :size="12" :class="result.category === 'cancel_penjualan' ? 'text-red-500' : 'text-primary-400'" />
                                            {{ getTrackProofLabel(result, idx) }}
                                        </button>
                                    </template>
                                    <button v-if="canPrintReceipt(result)" @click="openReceipt(result)"
                                        class="flex items-center gap-1.5 bg-primary-600/10 hover:bg-primary-600/20 text-primary-400 border border-primary-500/30 px-2.5 py-1.5 rounded-lg text-[11px] font-medium transition-all active:scale-95">
                                        <Printer :size="12" />
                                        Lihat Nota
                                    </button>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

    <!-- Receipt Modal -->
    <ReceiptModal :is-open="showReceiptModal" :transaction="currentReceiptData" :auto-send="false" @close="showReceiptModal = false" />

    <!-- Image Modal (Gallery with Tabs / Thumbnails) -->
    <div v-if="activeImage" class="fixed inset-0 z-[99999] flex items-center justify-center p-4 bg-black/90 backdrop-blur-sm" @click.self="activeImage = null">
        <div class="relative w-full max-w-3xl flex flex-col items-center">
            <button @click="activeImage = null" class="absolute -top-12 right-0 p-2 bg-white/10 hover:bg-white/20 text-white rounded-full transition-all">
                <X :size="20" />
            </button>

            <!-- Gallery Tabs if multiple images -->
            <div v-if="currentTrackProofImages && currentTrackProofImages.length > 1" class="flex flex-wrap items-center justify-center gap-2 mb-3">
                <button v-for="(img, pIdx) in currentTrackProofImages" :key="pIdx"
                    @click="activeImage = img; activeTrackProofIndex = pIdx"
                    class="px-3 py-1.5 rounded-lg text-xs font-bold transition-all border active:scale-95"
                    :class="activeImage === img ? 'bg-primary-600 text-white border-primary-500 shadow-md' : 'bg-surface-800 text-text-secondary border-surface-700 hover:text-white'">
                    {{ currentTrackProofLabels[pIdx] || `Bukti ${pIdx + 1}` }}
                </button>
            </div>

            <img :src="activeImage" alt="Bukti" class="w-full max-h-[75vh] object-contain rounded-xl shadow-2xl border border-white/10" />
        </div>
    </div>
</template>

<style scoped>
@reference "../../style.css";

.track-page {
    @apply max-w-5xl mx-auto px-4 sm:px-6 pb-12;
}

.card-track {
    @apply bg-surface-800 border border-surface-700 rounded-xl transition-all;
}

.card-cancel-red {
    background-color: #fff5f5 !important;
    border-color: #fca5a5 !important;
}

:global(.dark .card-cancel-red) {
    background-color: #1c0e10 !important;
    border-color: #7f1d1d !important;
}

.badge-xs {
    @apply inline-flex px-1.5 py-0.5 rounded text-[9px] sm:text-[10px] font-bold uppercase tracking-wider border;
}
</style>
