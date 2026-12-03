<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import { productColors as colorsApi, auth as apiAuth } from '../../../api/axios';
import ColorModal from './ColorModal.vue';
import MasterColorModal from './MasterColorModal.vue';
import { Plus, Search, Edit2, Trash2, RefreshCw, Download, Palette, ListPlus } from 'lucide-vue-next';
import { useToast } from '../../../composables/useToast';
import { useEscapeKey } from '../../../composables/useEscapeKey';

const toast = useToast();
const rawColors = ref([]);
const loading = ref(false);
const loadError = ref('');
const exporting = ref(false);

const filters = ref({
    search: '',
});

const showModal = ref(false);
const selectedColorGroup = ref(null);
const showMasterModal = ref(false);

const showDeleteModal = ref(false);
const typeToDelete = ref(null);
const deletePassword = ref('');
const verifyingPassword = ref(false);

const groupedColors = computed(() => {
    const groups = new Map();
    rawColors.value.forEach(item => {
        const typeId = item.product_type_id;
        if (!groups.has(typeId)) {
            groups.set(typeId, {
                product_type_id: typeId,
                brand_id: item.product_type?.brand_id || item.product_type?.brand?.id || '',
                brand_name: item.product_type?.brand?.name || '-',
                type_name: item.product_type?.name || '-',
                colors: [],
                updated_at: item.updated_at,
            });
        }
        const grp = groups.get(typeId);
        const c = String(item.color || '').trim();
        if (c && !grp.colors.includes(c)) {
            grp.colors.push(c);
        }
        if (item.updated_at && (!grp.updated_at || new Date(item.updated_at) > new Date(grp.updated_at))) {
            grp.updated_at = item.updated_at;
        }
    });

    return Array.from(groups.values()).map(grp => ({
        ...grp,
        colors: [...grp.colors].sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' })),
    }));
});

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
        rawColors.value = res.data.data || [];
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

function openModal(group = null) {
    selectedColorGroup.value = group ? { ...group } : null;
    showModal.value = true;
}

function openDeleteModal(productTypeId) {
    typeToDelete.value = productTypeId;
    deletePassword.value = '';
    showDeleteModal.value = true;
}

async function confirmDelete() {
    if (!deletePassword.value) {
        toast.error('Masukkan Password untuk menghapus warna produk ini');
        return;
    }
    verifyingPassword.value = true;
    try {
        await apiAuth.verifyPassword(deletePassword.value);
        await colorsApi.deleteByType(typeToDelete.value);
        toast.success('Warna produk berhasil dihapus');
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
        html += '<td>No</td><td>Brand</td><td>Tipe</td><td>Pilihan Warna</td><td>Tanggal Update</td>';
        html += '</tr>';

        groupedColors.value.forEach((group, index) => {
            html += `<tr><td>${index + 1}</td><td>${escapeHtml(group.brand_name)}</td><td>${escapeHtml(group.type_name)}</td><td>${escapeHtml(group.colors.join(', '))}</td><td>${escapeHtml(formatDate(group.updated_at))}</td></tr>`;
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
        <div class="flex flex-col lg:flex-row justify-between items-start lg:items-center gap-3">
            <div>
                <h1 class="text-xl sm:text-2xl font-bold text-text-primary tracking-tight">Tambah Warna</h1>
                <p class="text-text-secondary text-sm mt-1">Pilih warna per Brand &amp; Tipe Produk IMEI, atau tambah pilihan warna baru ke daftar</p>
            </div>
            <div class="flex flex-wrap items-center gap-2 w-full lg:w-auto">
                <button type="button" @click="showMasterModal = true"
                    class="flex-1 sm:flex-initial min-h-[44px] px-4 bg-surface-700 hover:bg-surface-600 text-text-primary border border-surface-600 rounded-xl font-medium text-sm transition-colors flex items-center justify-center gap-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
                    <ListPlus :size="17" />
                    <span>Kelola Daftar Warna</span>
                </button>
                <button type="button" @click="exportToExcel" :disabled="exporting || groupedColors.length === 0"
                    class="flex-1 sm:flex-initial min-h-[44px] px-4 bg-emerald-600 hover:bg-emerald-500 text-white rounded-xl font-medium text-sm transition-colors flex items-center justify-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-400">
                    <Download :size="17" />
                    <span>{{ exporting ? 'Mengexport...' : 'Export Excel' }}</span>
                </button>
                <button type="button" @click="openModal()"
                    class="w-full sm:w-auto min-h-[44px] px-4 bg-primary-600 hover:bg-primary-500 text-white rounded-xl font-medium text-sm transition-colors flex items-center justify-center gap-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-400">
                    <Plus :size="18" />
                    <span>Tambah Warna</span>
                </button>
            </div>
        </div>

        <!-- Filters -->
        <div class="bg-surface-800 border border-surface-700 rounded-2xl p-4">
            <div class="flex items-center gap-3">
                <div class="relative flex-1">
                    <Search class="absolute left-3.5 top-1/2 -translate-y-1/2 text-text-secondary pointer-events-none" :size="18" />
                    <label for="color-search-input" class="sr-only">Cari brand, tipe produk, atau warna</label>
                    <input id="color-search-input" v-model="filters.search" type="text"
                        placeholder="Cari brand, tipe produk, atau warna..."
                        class="w-full bg-surface-900 border border-surface-700 rounded-xl pl-10 pr-4 min-h-[44px] text-sm text-text-primary placeholder:text-surface-500 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus:border-primary-500" />
                </div>

                <button type="button" @click="fetchData" :disabled="loading" aria-label="Muat ulang data warna"
                    class="min-w-[44px] min-h-[44px] flex items-center justify-center bg-surface-900 border border-surface-700 hover:bg-surface-700 text-text-secondary hover:text-text-primary rounded-xl transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 shrink-0">
                    <RefreshCw :size="17" :class="{ 'animate-spin': loading }" />
                </button>
            </div>
        </div>

        <!-- Content Card -->
        <div class="bg-surface-800 border border-surface-700 rounded-2xl overflow-hidden">
            <!-- Loading State -->
            <div v-if="loading && groupedColors.length === 0" class="py-16 flex flex-col items-center justify-center gap-3 text-text-secondary">
                <RefreshCw :size="28" class="animate-spin text-primary-500" />
                <p class="text-sm">Memuat data warna...</p>
            </div>

            <!-- Error State -->
            <div v-else-if="loadError && groupedColors.length === 0" class="py-16 px-4 text-center space-y-3">
                <p class="text-sm text-red-400">{{ loadError }}</p>
                <button type="button" @click="fetchData"
                    class="min-h-[44px] px-4 bg-surface-700 hover:bg-surface-600 text-text-primary rounded-xl text-sm font-medium transition-colors">
                    Coba Lagi
                </button>
            </div>

            <!-- Empty State -->
            <div v-else-if="groupedColors.length === 0" class="py-16 px-4 flex flex-col items-center justify-center text-center gap-3">
                <div class="w-12 h-12 rounded-2xl bg-surface-900 border border-surface-700 flex items-center justify-center">
                    <Palette :size="24" class="text-text-secondary" />
                </div>
                <div>
                    <p class="text-sm font-semibold text-text-primary">Belum ada data warna</p>
                    <p class="text-xs text-text-secondary mt-1">Klik "Tambah Warna" untuk memilih warna tiap Tipe Produk, atau "Kelola Daftar Warna" untuk menambah opsi baru</p>
                </div>
            </div>

            <!-- Desktop Table (>= md) -->
            <div v-else>
                <div class="hidden md:block overflow-x-auto">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="border-b border-surface-700 bg-surface-900/50 text-xs font-semibold text-text-secondary uppercase tracking-wider">
                                <th class="px-5 py-3.5 w-14">No</th>
                                <th class="px-5 py-3.5 min-w-[200px]">Brand &amp; Tipe</th>
                                <th class="px-5 py-3.5">Pilihan Warna</th>
                                <th class="px-5 py-3.5 w-32">Update</th>
                                <th class="px-5 py-3.5 text-center w-28">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-surface-700/60 text-sm">
                            <tr v-for="(group, index) in groupedColors" :key="group.product_type_id" class="hover:bg-surface-700/30 transition-colors">
                                <td class="px-5 py-3.5 text-text-secondary align-top">{{ index + 1 }}</td>
                                <td class="px-5 py-3.5 align-top">
                                    <div class="font-semibold text-text-primary">
                                        {{ group.brand_name }} {{ group.type_name }}
                                    </div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <div class="flex flex-wrap gap-1.5">
                                        <span v-for="c in group.colors" :key="c"
                                            class="inline-flex items-center px-2.5 py-1 rounded-lg bg-primary-500/10 border border-primary-500/25 text-primary-300 font-semibold text-xs">
                                            {{ c }}
                                        </span>
                                    </div>
                                </td>
                                <td class="px-5 py-3.5 text-xs text-text-secondary whitespace-nowrap align-top">
                                    {{ formatDate(group.updated_at) }}
                                </td>
                                <td class="px-5 py-3.5 align-top">
                                    <div class="flex items-center justify-center gap-1.5">
                                        <button type="button" @click="openModal(group)"
                                            :aria-label="'Edit warna ' + group.type_name"
                                            class="min-w-[36px] min-h-[36px] flex items-center justify-center text-blue-400 hover:bg-blue-500/10 rounded-lg transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-400">
                                            <Edit2 :size="16" />
                                        </button>
                                        <button type="button" @click="openDeleteModal(group.product_type_id)"
                                            :aria-label="'Hapus warna ' + group.type_name"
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
                    <div v-for="group in groupedColors" :key="'mob-' + group.product_type_id" class="p-4 space-y-3">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0 flex-1">
                                <p class="font-semibold text-sm text-text-primary break-words">
                                    {{ group.brand_name }} {{ group.type_name }}
                                </p>
                                <p class="text-[11px] text-text-secondary mt-0.5">{{ formatDate(group.updated_at) }}</p>
                            </div>
                            <div class="flex items-center gap-1 shrink-0">
                                <button type="button" @click="openModal(group)"
                                    :aria-label="'Edit warna ' + group.type_name"
                                    class="min-w-[44px] min-h-[44px] flex items-center justify-center text-blue-400 hover:bg-blue-500/10 rounded-xl transition-colors">
                                    <Edit2 :size="17" />
                                </button>
                                <button type="button" @click="openDeleteModal(group.product_type_id)"
                                    :aria-label="'Hapus warna ' + group.type_name"
                                    class="min-w-[44px] min-h-[44px] flex items-center justify-center text-red-400 hover:bg-red-500/10 rounded-xl transition-colors">
                                    <Trash2 :size="17" />
                                </button>
                            </div>
                        </div>

                        <div class="flex flex-wrap gap-1.5 pt-2 border-t border-surface-700/50">
                            <span v-for="c in group.colors" :key="c"
                                class="inline-flex items-center px-2.5 py-1 rounded-lg bg-primary-500/10 border border-primary-500/25 text-primary-300 font-semibold text-xs">
                                {{ c }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <ColorModal :show="showModal" :colorGroup="selectedColorGroup" @close="showModal = false"
            @saved="fetchData(); showModal = false" />

        <MasterColorModal :show="showMasterModal" @close="showMasterModal = false" />

        <!-- Delete Confirmation Modal -->
        <Teleport to="body">
            <div v-if="showDeleteModal"
                class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm"
                role="dialog" aria-modal="true" aria-labelledby="delete-color-title"
                @click.self="!verifyingPassword && (showDeleteModal = false)">
                <div class="bg-surface-800 border border-surface-700 rounded-2xl w-full max-w-md p-6 shadow-xl">
                    <h3 id="delete-color-title" class="text-lg font-bold text-text-primary mb-2">Konfirmasi Hapus</h3>
                    <p class="text-text-secondary text-sm mb-5">
                        Masukkan Password Anda untuk menghapus daftar warna pada tipe produk ini.
                    </p>
                    <form @submit.prevent="confirmDelete" class="space-y-4">
                        <div>
                            <label for="delete-color-password" class="block text-xs font-medium text-text-secondary uppercase mb-1">Password</label>
                            <input id="delete-color-password" v-model="deletePassword" type="password"
                                name="delete_confirm_secret" autocomplete="new-password" data-lpignore="true"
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
