<script setup>
import { ref, computed, watch } from 'vue';
import {
    productColors as colorsApi,
    masterColors as masterColorsApi,
    brands as brandsApi,
    productTypes as typesApi,
} from '../../../api/axios';
import { X, Save, Loader2, Palette, Plus, Search } from 'lucide-vue-next';
import { useToast } from '../../../composables/useToast';
import { useEscapeKey } from '../../../composables/useEscapeKey';

const props = defineProps({
    show: Boolean,
    colorGroup: Object,
});

const emit = defineEmits(['close', 'saved', 'masterUpdated']);
const toast = useToast();

const isSaving = ref(false);
const isLoadingMeta = ref(false);
const isLoadingTypeColors = ref(false);

const brands = ref([]);
const types = ref([]);
const masterColorOptions = ref([]);

const selectedBrandId = ref('');
const selectedTypeId = ref('');
const selectedColors = ref([]);
const colorSearchQuery = ref('');

// Inline quick-add form for new preset colors inside the modal
const showQuickAdd = ref(false);
const quickAddText = ref('');
const isSavingQuickAdd = ref(false);

const isImeiCategory = (cat) => ['imei', 'HP / Gadget'].includes(cat);

const imeiTypes = computed(() => types.value.filter(t => isImeiCategory(t.category)));

const filteredBrands = computed(() => {
    const typeBrandIds = new Set(imeiTypes.value.map(t => Number(t.brand_id)));
    return brands.value
        .filter(b => isImeiCategory(b.category) || typeBrandIds.has(Number(b.id)))
        .sort((a, b) => (a.name || '').localeCompare(b.name || '', undefined, { sensitivity: 'base' }));
});

const filteredTypes = computed(() => {
    if (!selectedBrandId.value) return [];
    return imeiTypes.value
        .filter(t => Number(t.brand_id) === Number(selectedBrandId.value))
        .sort((a, b) => (a.name || '').localeCompare(b.name || '', undefined, { sensitivity: 'base', numeric: true }));
});

const availableChips = computed(() => {
    const map = new Map();
    masterColorOptions.value.forEach(item => {
        const clean = normalizeColor(item.name);
        if (clean) map.set(clean, clean);
    });
    // Include any color already assigned to the product even if deleted from master_colors later
    selectedColors.value.forEach(c => {
        const clean = normalizeColor(c);
        if (clean && !map.has(clean)) map.set(clean, clean);
    });

    const q = normalizeColor(colorSearchQuery.value);
    const list = Array.from(map.values()).sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }));
    return q ? list.filter(name => name.includes(q)) : list;
});

const parsedQuickAddPreview = computed(() => {
    const unique = new Set();
    quickAddText.value.split(',').forEach(part => {
        const clean = normalizeColor(part);
        if (clean) unique.add(clean);
    });
    return Array.from(unique);
});

function normalizeColor(val) {
    return String(val || '').trim().replace(/\s+/g, ' ').toLowerCase();
}

async function fetchMetadata() {
    isLoadingMeta.value = true;
    try {
        const [brandRes, typeRes, masterRes] = await Promise.all([
            brands.value.length > 0 ? Promise.resolve(null) : brandsApi.list(),
            types.value.length > 0 ? Promise.resolve(null) : typesApi.list(),
            masterColorsApi.list(),
        ]);
        if (brandRes) brands.value = brandRes.data.data || brandRes.data || [];
        if (typeRes) types.value = typeRes.data.data || typeRes.data || [];
        masterColorOptions.value = masterRes.data?.data || [];
    } catch (e) {
        toast.error('Gagal memuat data brand, tipe produk, atau pilihan warna');
    } finally {
        isLoadingMeta.value = false;
    }
}

async function loadExistingColorsForType(typeId) {
    if (!typeId) {
        selectedColors.value = [];
        return;
    }
    isLoadingTypeColors.value = true;
    try {
        const res = await colorsApi.list({ product_type_id: typeId });
        const rows = res.data?.data || [];
        const unique = new Set();
        rows.forEach(r => {
            const clean = normalizeColor(r.color);
            if (clean) unique.add(clean);
        });
        selectedColors.value = Array.from(unique);
    } catch (e) {
        console.error(e);
    } finally {
        isLoadingTypeColors.value = false;
    }
}

watch(() => props.show, async (isOpen) => {
    if (!isOpen) return;
    colorSearchQuery.value = '';
    showQuickAdd.value = false;
    quickAddText.value = '';
    await fetchMetadata();

    if (props.colorGroup?.product_type_id) {
        selectedBrandId.value = props.colorGroup.brand_id || '';
        selectedTypeId.value = props.colorGroup.product_type_id;
        selectedColors.value = Array.isArray(props.colorGroup.colors)
            ? Array.from(new Set(props.colorGroup.colors.map(normalizeColor).filter(Boolean)))
            : [];
    } else {
        selectedBrandId.value = '';
        selectedTypeId.value = '';
        selectedColors.value = [];
    }
}, { immediate: true });

function handleBrandChange() {
    selectedTypeId.value = '';
    selectedColors.value = [];
}

function handleTypeChange() {
    loadExistingColorsForType(selectedTypeId.value);
}

function toggleColor(colorName) {
    const clean = normalizeColor(colorName);
    if (!clean) return;
    if (selectedColors.value.includes(clean)) {
        selectedColors.value = selectedColors.value.filter(c => c !== clean);
    } else {
        selectedColors.value = [...selectedColors.value, clean];
    }
}

async function saveQuickAddColors() {
    const items = parsedQuickAddPreview.value;
    if (items.length === 0) {
        toast.error('Masukkan minimal satu nama warna (pisahkan dengan koma)');
        return;
    }
    isSavingQuickAdd.value = true;
    try {
        const res = await masterColorsApi.create(quickAddText.value);
        masterColorOptions.value = res.data?.data || [];
        // Automatically select the newly added/normalized colors for the current product
        const merged = new Set(selectedColors.value);
        items.forEach(c => merged.add(c));
        selectedColors.value = Array.from(merged);

        quickAddText.value = '';
        showQuickAdd.value = false;
        toast.success(res.data?.message || 'Pilihan warna ditambahkan');
        emit('masterUpdated', masterColorOptions.value);
    } catch (error) {
        toast.error(error.response?.data?.message || 'Gagal menambahkan pilihan warna');
    } finally {
        isSavingQuickAdd.value = false;
    }
}

async function save() {
    if (!selectedBrandId.value) {
        toast.error('Silakan pilih Brand terlebih dahulu');
        return;
    }
    if (!selectedTypeId.value) {
        toast.error('Silakan pilih Tipe Produk terlebih dahulu');
        return;
    }
    if (selectedColors.value.length === 0) {
        toast.error('Pilih minimal satu warna terlebih dahulu');
        return;
    }

    isSaving.value = true;
    try {
        await colorsApi.create({
            product_type_id: Number(selectedTypeId.value),
            colors: selectedColors.value,
            sync: true,
        });
        toast.success('Warna produk berhasil disimpan');
        emit('saved');
    } catch (error) {
        toast.error(error.response?.data?.message || 'Gagal menyimpan warna');
    } finally {
        isSaving.value = false;
    }
}

useEscapeKey(() => {
    if (props.show && !isSaving.value) emit('close');
});
</script>

<template>
    <Teleport to="body">
        <div v-if="show"
            class="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-4 bg-black/60 backdrop-blur-sm"
            role="dialog" aria-modal="true" aria-labelledby="color-modal-title"
            @click.self="!isSaving && emit('close')">
            <div
                class="bg-surface-800 border border-surface-700 rounded-2xl w-full max-w-lg shadow-2xl overflow-hidden max-h-[92vh] flex flex-col">
                <!-- Header -->
                <div class="px-5 py-4 border-b border-surface-700 flex items-center justify-between gap-3 bg-surface-800/80 shrink-0">
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="w-10 h-10 rounded-xl bg-primary-500/15 border border-primary-500/25 flex items-center justify-center shrink-0">
                            <Palette :size="20" class="text-primary-400" />
                        </div>
                        <div class="min-w-0">
                            <h2 id="color-modal-title" class="text-base sm:text-lg font-bold text-text-primary truncate">
                                {{ colorGroup ? 'Edit Warna Produk' : 'Tambah Warna' }}
                            </h2>
                            <p class="text-xs text-text-secondary truncate">Pilih Brand, Tipe Produk (IMEI), lalu klik warna</p>
                        </div>
                    </div>
                    <button type="button" @click="emit('close')" :disabled="isSaving"
                        aria-label="Tutup modal warna"
                        class="min-w-[44px] min-h-[44px] flex items-center justify-center rounded-xl text-text-secondary hover:text-text-primary hover:bg-surface-700 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 disabled:opacity-50">
                        <X :size="20" />
                    </button>
                </div>

                <!-- Body -->
                <form @submit.prevent="save" class="p-5 space-y-4 overflow-y-auto custom-scrollbar">
                    <div v-if="isLoadingMeta" class="py-8 flex items-center justify-center gap-2 text-text-secondary text-sm">
                        <Loader2 :size="18" class="animate-spin text-primary-500" />
                        <span>Memuat data tipe produk &amp; daftar warna...</span>
                    </div>

                    <template v-else>
                        <!-- Brand & Tipe Produk -->
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label for="color-brand" class="block text-xs font-semibold text-text-secondary uppercase tracking-wider mb-1.5">
                                    Brand <span class="text-red-500">*</span>
                                </label>
                                <select id="color-brand" v-model="selectedBrandId" @change="handleBrandChange"
                                    :disabled="!!colorGroup"
                                    class="w-full bg-surface-900 border border-surface-700 rounded-xl px-3.5 min-h-[44px] text-sm text-text-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus:border-primary-500 disabled:opacity-60 disabled:cursor-not-allowed">
                                    <option value="">-- Pilih Brand --</option>
                                    <option v-for="b in filteredBrands" :key="b.id" :value="b.id">
                                        {{ b.name }}
                                    </option>
                                </select>
                            </div>

                            <div>
                                <label for="color-type" class="block text-xs font-semibold text-text-secondary uppercase tracking-wider mb-1.5">
                                    Tipe Produk <span class="text-red-500">*</span>
                                </label>
                                <select id="color-type" v-model="selectedTypeId" @change="handleTypeChange"
                                    :disabled="!selectedBrandId || !!colorGroup"
                                    class="w-full bg-surface-900 border border-surface-700 rounded-xl px-3.5 min-h-[44px] text-sm text-text-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus:border-primary-500 disabled:opacity-60 disabled:cursor-not-allowed">
                                    <option value="">-- Pilih Tipe --</option>
                                    <option v-for="t in filteredTypes" :key="t.id" :value="t.id">
                                        {{ t.name }}
                                    </option>
                                </select>
                            </div>
                        </div>

                        <!-- Color Chip Selector (like TypeModal capacity selector) -->
                        <div class="space-y-2.5">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="block text-xs font-semibold text-text-secondary uppercase tracking-wider">
                                    Pilih Warna <span class="text-red-500">*</span>
                                </span>
                                <button type="button" @click="showQuickAdd = !showQuickAdd"
                                    class="inline-flex items-center gap-1 text-xs font-semibold text-primary-400 hover:text-primary-300 transition-colors">
                                    <Plus :size="14" />
                                    <span>{{ showQuickAdd ? 'Tutup Form Warna Baru' : 'Tambah Pilihan Warna' }}</span>
                                </button>
                            </div>

                            <!-- Inline Quick-Add New Preset Colors -->
                            <div v-if="showQuickAdd" class="p-3.5 rounded-xl bg-surface-900 border border-primary-500/30 space-y-2.5">
                                <label for="quick-add-colors" class="block text-[11px] font-semibold text-text-secondary uppercase">
                                    Ketik warna baru (pisahkan pakai koma)
                                </label>
                                <div class="flex flex-col sm:flex-row gap-2">
                                    <input id="quick-add-colors" v-model="quickAddText" type="text"
                                        placeholder="Contoh: hitam, putih, pink"
                                        @keydown.enter.prevent="saveQuickAddColors"
                                        class="flex-1 bg-surface-800 border border-surface-700 rounded-xl px-3 min-h-[40px] text-sm text-text-primary placeholder:text-surface-500 focus:outline-none focus:border-primary-500" />
                                    <button type="button" @click="saveQuickAddColors"
                                        :disabled="isSavingQuickAdd || parsedQuickAddPreview.length === 0"
                                        class="min-h-[40px] px-4 bg-primary-600 hover:bg-primary-500 text-white rounded-xl text-xs font-semibold transition-colors flex items-center justify-center gap-1.5 disabled:opacity-50 shrink-0">
                                        <Loader2 v-if="isSavingQuickAdd" :size="14" class="animate-spin" />
                                        <Plus v-else :size="14" />
                                        <span>Simpan Pilihan</span>
                                    </button>
                                </div>
                                <div v-if="parsedQuickAddPreview.length > 0" class="flex flex-wrap items-center gap-1.5">
                                    <span class="text-[11px] text-text-secondary">Preview:</span>
                                    <span v-for="c in parsedQuickAddPreview" :key="c"
                                        class="px-2 py-0.5 rounded bg-primary-500/15 text-primary-300 text-[11px] font-medium">
                                        {{ c }}
                                    </span>
                                </div>
                            </div>

                            <!-- Search within color chips -->
                            <div class="relative">
                                <Search class="absolute left-3 top-1/2 -translate-y-1/2 text-text-secondary pointer-events-none" :size="15" />
                                <label for="color-chip-filter" class="sr-only">Cari pilihan warna</label>
                                <input id="color-chip-filter" v-model="colorSearchQuery" type="text"
                                    placeholder="Cari pilihan warna..."
                                    class="w-full bg-surface-900 border border-surface-700 rounded-xl pl-9 pr-3 min-h-[38px] text-xs text-text-primary placeholder:text-surface-500 focus:outline-none focus:border-primary-500" />
                            </div>

                            <!-- Chips Grid -->
                            <div v-if="isLoadingTypeColors" class="py-4 flex items-center justify-center gap-2 text-xs text-text-secondary">
                                <Loader2 :size="15" class="animate-spin text-primary-500" />
                                <span>Memuat warna yang sudah terpasang...</span>
                            </div>

                            <div v-else class="flex flex-wrap gap-2 max-h-[210px] overflow-y-auto pr-1 custom-scrollbar">
                                <button v-for="colorName in availableChips" :key="colorName" type="button"
                                    @click="toggleColor(colorName)"
                                    class="px-3 py-1.5 min-h-[36px] rounded-lg text-xs font-medium border transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                                    :class="selectedColors.includes(colorName)
                                        ? 'bg-primary-600 border-primary-500 text-white'
                                        : 'bg-surface-900 border-surface-700 text-text-secondary hover:border-surface-500 hover:text-text-primary'">
                                    {{ colorName }}
                                </button>
                                <div v-if="availableChips.length === 0" class="w-full py-4 text-center text-xs text-text-secondary">
                                    Warna tidak ditemukan. Klik "+ Tambah Pilihan Warna" untuk menambahkan.
                                </div>
                            </div>

                            <!-- Selected Summary -->
                            <div v-if="selectedColors.length > 0" class="text-xs text-emerald-400">
                                Terpilih ({{ selectedColors.length }}): {{ selectedColors.join(', ') }}
                            </div>
                        </div>
                    </template>

                    <!-- Footer Actions -->
                    <div class="pt-3 border-t border-surface-700 flex flex-col-reverse sm:flex-row justify-end gap-2.5">
                        <button type="button" @click="emit('close')" :disabled="isSaving"
                            class="w-full sm:w-auto min-h-[44px] px-5 bg-surface-700 hover:bg-surface-600 text-text-primary rounded-xl font-medium text-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 disabled:opacity-50">
                            Batal
                        </button>
                        <button type="submit" :disabled="isSaving || isLoadingMeta"
                            class="w-full sm:w-auto min-h-[44px] px-5 bg-primary-600 hover:bg-primary-500 text-white rounded-xl font-semibold text-sm transition-colors flex items-center justify-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-400">
                            <Loader2 v-if="isSaving" :size="16" class="animate-spin" />
                            <Save v-else :size="16" />
                            <span>{{ isSaving ? 'Menyimpan...' : 'Simpan Warna' }}</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </Teleport>
</template>

<style scoped>
.custom-scrollbar::-webkit-scrollbar {
    width: 6px;
}
.custom-scrollbar::-webkit-scrollbar-thumb {
    background: rgba(148, 163, 184, 0.25);
    border-radius: 9999px;
}
</style>
