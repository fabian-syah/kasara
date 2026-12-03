<script setup>
import { ref, onMounted, watch } from 'vue';
import { productColors as colorsApi, auth as apiAuth } from '../../../api/axios';
import ColorModal from './ColorModal.vue';
import { Plus, Search, Edit2, Trash2, RefreshCw, Download, Palette } from 'lucide-vue-next';
import { useToast } from '../../../composables/useToast';
import { useEscapeKey } from '../../../composables/useEscapeKey';

const toast = useToast();
const colors = ref([]);
const loading = ref(false);
const loadError = ref('');
const exporting = ref(false);

const filters = ref({
    search: '',
    condition: '',
});

const showModal = ref(false);
const selectedColor = ref(null);

const showDeleteModal = ref(false);
const colorToDelete = ref(null);
const deletePassword = ref('');
const verifyingPassword = ref(false);

const formatConditionLabel = (condition) => {
    if (condition === 'new') return 'BARU';
    if (condition === 'ex_ibox') return 'EX iBOX';
    return 'BEKAS';
};

const formatDate = (isoString) => {
    if (!isoString) return '-';
    return new Date(isoString).toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    });
};

const getTodayLocal = () => {
    const d = new Date();
    const yyyy = d.getFullYear();
    const mm = String(d.getMonth() + 1).padStart(2, '0');
    const dd = String(d.getDate()).padStart(2, '0');
    return `${yyyy}-${mm}-${dd}`;
};

async function fetchData() {
    loading.value = true;
    loadError.value = '';
    try {
        const res = await colorsApi.list(filters.value);
        colors.value = res.data.data || [];
    } catch (error) {
        console.error(error);
        loadError.value = error.response?.data?.message || 'Gagal memuat data warna';
        toast.error(loadError.value);
    } finally {
        loading.value = false;
    }
}

let searchDebounce = null;
watch(() => filters.value.search, () => {
    if (searchDebounce) clearTimeout(searchDebounce);
    searchDebounce = setTimeout(fetchData, 300);
});

watch(() => filters.value.condition, fetchData);

function openModal(item = null) {
    selectedColor.value = item ? { ...item } : null;
    showModal.value = true;
}

function openDeleteModal(id) {
    colorToDelete.value = id;
    deletePassword.value = '';
    showDeleteModal.value = true;
}

async function confirmDelete() {
    if (!deletePassword.value) {
        toast.error('Masukkan Password untuk menghapus warna ini');
        return;
    }
    verifyingPassword.value = true;
    try {
        await apiAuth.verifyPassword(deletePassword.value);
        await colorsApi.delete(colorToDelete.value);
        toast.success('Warna berhasil dihapus');
        showDeleteModal.value = false;
        fetchData();
    } catch (error) {
        toast.error(error.response?.data?.message || 'Password salah atau gagal menghapus warna');
    } finally {
        verifyingPassword.value = false;
    }
}

function escapeHtml(val) {
    return String(val ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function exportToExcel() {
    exporting.value = true;
    try {
        let html = '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel"><head><meta charset="UTF-8"></head><body><table border="1">';
        html += '<tr style="background:#1E293B;color:#fff;font-weight:bold">';
        html += '<td>No</td><td>Brand</td><td>Tipe</td><td>Kapasitas</td><td>Kondisi</td><td>Warna</td><td>Tanggal Update</td>';
        html += '</tr>';

        colors.value.forEach((item, index) => {
            const brand = escapeHtml(item.product_type?.brand?.name || '-');
            const tipe = escapeHtml(item.product_type?.name || '-');
            const kapasitas = escapeHtml([item.ram, item.storage].filter(Boolean).join('/') || '-');
            const kondisi = escapeHtml(formatConditionLabel(item.condition));
            const warna = escapeHtml(item.color || '-');
            const tanggal = escapeHtml(formatDate(item.updated_at));

            html += `<tr><td>${index + 1}</td><td>${brand}</td><td>${tipe}</td><td>${kapasitas}</td><td>${kondisi}</td><td>${warna}</td><td>${tanggal}</td></tr>`;
        });

        html += '</table></body></html>';
        const blob = new Blob(['\uFEFF' + html], { type: 'application/vnd.ms-excel;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = `Data_Warna_HP_${getTodayLocal()}.xls`;
        link.click();
        URL.revokeObjectURL(url);
        toast.success('Data warna berhasil diexport!');
    } catch (e) {
        console.error(e);
        toast.error('Gagal export data warna');
    } finally {
        exporting.value = false;
    }
}

useEscapeKey(() => {
    if (showDeleteModal.value && !verifyingPassword.value) {
        showDeleteModal.value = false;
    }
});

onMounted(fetchData);
</script>

<template>
    <div class="space-y-4 sm:space-y-6">
        <!-- Header -->
        <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-3">
            <div>
                <h1 class="text-xl sm:text-2xl font-bold text-text-primary tracking-tight">Tambah Warna</h1>
                <p class="text-text-secondary text-sm mt-1">Kelola daftar warna produk IMEI berdasarkan Brand, Tipe, Kapasitas, dan Kondisi</p>
            </div>
            <div class="flex flex-wrap items-center gap-2 w-full sm:w-auto">
                <button type="button" @click="exportToExcel" :disabled="exporting || colors.length === 0"
                    class="flex-1 sm:flex-initial min-h-[44px] px-4 bg-emerald-600 hover:bg-emerald-500 text-white rounded-xl font-medium text-sm transition-colors flex items-center justify-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-400">
                    <Download :size="17" />
                    <span>{{ exporting ? 'Mengexport...' : 'Export Excel' }}</span>
                </button>
                <button type="button" @click="openModal()"
                    class="flex-1 sm:flex-initial min-h-[44px] px-4 bg-primary-600 hover:bg-primary-500 text-white rounded-xl font-medium text-sm transition-colors flex items-center justify-center gap-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-400">
                    <Plus :size="18" />
                    <span>Tambah Warna</span>
                </button>
            </div>
        </div>

        <!-- Filters -->
        <div class="bg-surface-800 border border-surface-700 rounded-2xl p-4">
            <div class="flex flex-col sm:flex-row gap-3">
                <div class="relative flex-1">
                    <Search class="absolute left-3.5 top-1/2 -translate-y-1/2 text-text-secondary pointer-events-none" :size="18" />
                    <label for="color-search-input" class="sr-only">Cari brand, tipe, kapasitas, atau warna</label>
                    <input id="color-search-input" v-model="filters.search" type="text"
                        placeholder="Cari brand, tipe, kapasitas, atau warna..."
                        class="w-full bg-surface-900 border border-surface-700 rounded-xl pl-10 pr-4 min-h-[44px] text-sm text-text-primary placeholder:text-surface-500 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus:border-primary-500" />
                </div>

                <div class="flex items-center gap-2 w-full sm:w-auto">
                    <label for="color-condition-filter" class="sr-only">Filter Kondisi</label>
                    <select id="color-condition-filter" v-model="filters.condition"
                        class="flex-1 sm:w-44 bg-surface-900 border border-surface-700 rounded-xl px-3.5 min-h-[44px] text-sm text-text-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus:border-primary-500">
                        <option value="">Semua Kondisi</option>
                        <option value="new">BARU</option>
                        <option value="second">BEKAS</option>
                        <option value="ex_ibox">EX iBOX</option>
                    </select>

                    <button type="button" @click="fetchData" :disabled="loading" aria-label="Muat ulang data warna"
                        class="min-w-[44px] min-h-[44px] flex items-center justify-center bg-surface-900 border border-surface-700 hover:bg-surface-700 text-text-secondary hover:text-text-primary rounded-xl transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
                        <RefreshCw :size="17" :class="{ 'animate-spin': loading }" />
                    </button>
                </div>
            </div>
        </div>

        <!-- Content Card -->
        <div class="bg-surface-800 border border-surface-700 rounded-2xl overflow-hidden">
            <!-- Loading State -->
            <div v-if="loading && colors.length === 0" class="py-16 flex flex-col items-center justify-center gap-3 text-text-secondary">
                <RefreshCw :size="28" class="animate-spin text-primary-500" />
                <p class="text-sm">Memuat data warna...</p>
            </div>

            <!-- Error State -->
            <div v-else-if="loadError && colors.length === 0" class="py-16 px-4 text-center space-y-3">
                <p class="text-sm text-red-400">{{ loadError }}</p>
                <button type="button" @click="fetchData"
                    class="min-h-[44px] px-4 bg-surface-700 hover:bg-surface-600 text-text-primary rounded-xl text-sm font-medium transition-colors">
                    Coba Lagi
                </button>
            </div>

            <!-- Empty State -->
            <div v-else-if="colors.length === 0" class="py-16 px-4 flex flex-col items-center justify-center text-center gap-3">
                <div class="w-12 h-12 rounded-2xl bg-surface-900 border border-surface-700 flex items-center justify-center">
                    <Palette :size="24" class="text-text-secondary" />
                </div>
                <div>
                    <p class="text-sm font-semibold text-text-primary">Belum ada data warna</p>
                    <p class="text-xs text-text-secondary mt-1">Tambahkan warna produk IMEI baru atau ubah filter pencarian</p>
                </div>
            </div>

            <!-- Desktop Table (>= md) -->
            <div v-else>
                <div class="hidden md:block overflow-x-auto">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="border-b border-surface-700 bg-surface-900/50 text-xs font-semibold text-text-secondary uppercase tracking-wider">
                                <th class="px-5 py-3.5 w-14">No</th>
                                <th class="px-5 py-3.5">Brand & Tipe</th>
                                <th class="px-5 py-3.5">Kapasitas</th>
                                <th class="px-5 py-3.5">Kondisi</th>
                                <th class="px-5 py-3.5">Warna</th>
                                <th class="px-5 py-3.5">Update</th>
                                <th class="px-5 py-3.5 text-center w-28">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-surface-700/60 text-sm">
                            <tr v-for="(item, index) in colors" :key="item.id" class="hover:bg-surface-700/30 transition-colors">
                                <td class="px-5 py-3.5 text-text-secondary">{{ index + 1 }}</td>
                                <td class="px-5 py-3.5">
                                    <div class="font-semibold text-text-primary">
                                        {{ item.product_type?.brand?.name || '-' }} {{ item.product_type?.name || '' }}
                                    </div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <span v-if="item.ram || item.storage"
                                        class="inline-flex px-2.5 py-1 rounded-lg bg-surface-900 border border-surface-700 text-xs font-semibold text-text-primary">
                                        {{ [item.ram, item.storage].filter(Boolean).join('/') }}
                                    </span>
                                    <span v-else class="text-text-secondary">-</span>
                                </td>
                                <td class="px-5 py-3.5">
                                    <span class="inline-flex px-2.5 py-1 rounded-lg text-xs font-bold uppercase border"
                                        :class="item.condition === 'new'
                                            ? 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25'
                                            : (item.condition === 'ex_ibox'
                                                ? 'bg-purple-500/10 text-purple-400 border-purple-500/25'
                                                : 'bg-amber-500/10 text-amber-400 border-amber-500/25')">
                                        {{ formatConditionLabel(item.condition) }}
                                    </span>
                                </td>
                                <td class="px-5 py-3.5">
                                    <span class="inline-flex items-center px-3 py-1 rounded-lg bg-primary-500/10 border border-primary-500/25 text-primary-300 font-semibold text-xs">
                                        {{ item.color }}
                                    </span>
                                </td>
                                <td class="px-5 py-3.5 text-xs text-text-secondary whitespace-nowrap">
                                    {{ formatDate(item.updated_at) }}
                                </td>
                                <td class="px-5 py-3.5">
                                    <div class="flex items-center justify-center gap-1.5">
                                        <button type="button" @click="openModal(item)"
                                            :aria-label="'Edit warna ' + item.color"
                                            class="min-w-[36px] min-h-[36px] flex items-center justify-center text-blue-400 hover:bg-blue-500/10 rounded-lg transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-400">
                                            <Edit2 :size="16" />
                                        </button>
                                        <button type="button" @click="openDeleteModal(item.id)"
                                            :aria-label="'Hapus warna ' + item.color"
                                            class="min-w-[36px] min-h-[36px] flex items-center justify-center text-red-400 hover:bg-red-500/10 rounded-lg transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red-400">
                                            <Trash2 :size="16" />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Mobile Cards (< md) -->
                <div class="md:hidden divide-y divide-surface-700/60">
                    <div v-for="item in colors" :key="'mob-' + item.id" class="p-4 space-y-3">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0 flex-1 space-y-1.5">
                                <p class="font-semibold text-sm text-text-primary break-words">
                                    {{ item.product_type?.brand?.name || '-' }} {{ item.product_type?.name || '' }}
                                </p>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span v-if="item.ram || item.storage"
                                        class="px-2 py-0.5 rounded bg-surface-900 border border-surface-700 text-xs font-semibold text-text-primary">
                                        {{ [item.ram, item.storage].filter(Boolean).join('/') }}
                                    </span>
                                    <span class="px-2 py-0.5 rounded text-[11px] font-bold uppercase border"
                                        :class="item.condition === 'new'
                                            ? 'bg-emerald-500/10 text-emerald-400 border-emerald-500/25'
                                            : (item.condition === 'ex_ibox'
                                                ? 'bg-purple-500/10 text-purple-400 border-purple-500/25'
                                                : 'bg-amber-500/10 text-amber-400 border-amber-500/25')">
                                        {{ formatConditionLabel(item.condition) }}
                                    </span>
                                </div>
                            </div>
                            <div class="flex items-center gap-1 shrink-0">
                                <button type="button" @click="openModal(item)"
                                    :aria-label="'Edit warna ' + item.color"
                                    class="min-w-[44px] min-h-[44px] flex items-center justify-center text-blue-400 hover:bg-blue-500/10 rounded-xl transition-colors">
                                    <Edit2 :size="17" />
                                </button>
                                <button type="button" @click="openDeleteModal(item.id)"
                                    :aria-label="'Hapus warna ' + item.color"
                                    class="min-w-[44px] min-h-[44px] flex items-center justify-center text-red-400 hover:bg-red-500/10 rounded-xl transition-colors">
                                    <Trash2 :size="17" />
                                </button>
                            </div>
                        </div>

                        <div class="flex items-center justify-between pt-2 border-t border-surface-700/50 gap-2">
                            <span class="inline-flex items-center px-3 py-1 rounded-lg bg-primary-500/10 border border-primary-500/25 text-primary-300 font-semibold text-xs break-words">
                                Warna: {{ item.color }}
                            </span>
                            <span class="text-xs text-text-secondary shrink-0">{{ formatDate(item.updated_at) }}</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <ColorModal :show="showModal" :colorItem="selectedColor" @close="showModal = false"
            @saved="fetchData(); showModal = false" />

        <!-- Delete Confirmation Modal -->
        <Teleport to="body">
            <div v-if="showDeleteModal"
                class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm"
                role="dialog" aria-modal="true" aria-labelledby="delete-color-title"
                @click.self="!verifyingPassword && (showDeleteModal = false)">
                <div class="bg-surface-800 border border-surface-700 rounded-2xl w-full max-w-md p-6 shadow-xl">
                    <h3 id="delete-color-title" class="text-lg font-bold text-text-primary mb-2">Konfirmasi Hapus</h3>
                    <p class="text-text-secondary text-sm mb-5">
                        Masukkan Password Anda untuk melanjutkan penghapusan warna ini.
                    </p>
                    <form @submit.prevent="confirmDelete" class="space-y-4">
                        <div>
                            <label for="delete-color-password" class="block text-xs font-medium text-text-secondary uppercase mb-1">Password</label>
                            <input id="delete-color-password" v-model="deletePassword" type="password"
                                placeholder="Masukkan password anda"
                                class="w-full bg-surface-900 border border-surface-700 rounded-xl px-4 min-h-[44px] text-sm text-text-primary focus:outline-none focus:ring-2 focus:ring-red-500/50 focus:border-red-500 transition-all placeholder:text-surface-500" />
                        </div>
                        <div class="flex flex-col-reverse sm:flex-row justify-end gap-2.5 pt-1">
                            <button type="button" @click="showDeleteModal = false" :disabled="verifyingPassword"
                                class="w-full sm:w-auto min-h-[44px] px-4 bg-surface-700 hover:bg-surface-600 text-text-primary rounded-xl font-medium text-sm transition-colors">
                                Batal
                            </button>
                            <button type="submit" :disabled="verifyingPassword || !deletePassword"
                                class="w-full sm:w-auto min-h-[44px] px-4 bg-red-600 hover:bg-red-500 text-white rounded-xl font-medium text-sm transition-all flex items-center justify-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed">
                                <RefreshCw v-if="verifyingPassword" class="animate-spin" :size="16" />
                                <Trash2 v-else :size="16" />
                                <span>{{ verifyingPassword ? 'Memverifikasi...' : 'Hapus' }}</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>
    </div>
</template>
