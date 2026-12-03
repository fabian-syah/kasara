<script setup>
import { ref, computed, watch } from 'vue';
import { productColors as colorsApi, brands as brandsApi, productTypes as typesApi } from '../../../api/axios';
import { X, Save, Loader2, Palette } from 'lucide-vue-next';
import { useToast } from '../../../composables/useToast';
import { useEscapeKey } from '../../../composables/useEscapeKey';

const props = defineProps({
    show: Boolean,
    colorItem: Object,
});

const emit = defineEmits(['close', 'saved']);
const toast = useToast();

const isSaving = ref(false);
const isLoadingMeta = ref(false);
const brands = ref([]);
const types = ref([]);

const selectedBrandId = ref('');
const selectedCapacity = ref('');

const form = ref({
    product_type_id: '',
    condition: 'new',
    ram: '',
    storage: '',
    color: '',
});

const isImeiCategory = (cat) => ['imei', 'HP / Gadget'].includes(cat);

const isAppleBrand = computed(() => {
    if (Number(selectedBrandId.value) === 1) return true;
    const brand = brands.value.find(b => Number(b.id) === Number(selectedBrandId.value));
    if (!brand) return false;
    const lower = (brand.name || '').toLowerCase();
    return lower.includes('apple') || lower.includes('iphone');
});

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

const selectedTypeObj = computed(() => {
    if (!form.value.product_type_id) return null;
    return types.value.find(t => Number(t.id) === Number(form.value.product_type_id)) || null;
});

function buildCapacityOptions(typeObj) {
    if (!typeObj) return [];
    const options = new Set();
    const rawRam = (typeObj.ram || '').trim();
    const rawStorage = (typeObj.storage || '').trim();
    const combinedRaw = `${rawRam} ${rawStorage}`.trim();
    const pairRegex = /(\d+\s*(?:TB|GB|MB)?)\s*[\/-]\s*(\d+\s*(?:TB|GB|MB)?)/gi;
    const pairMatches = combinedRaw.match(pairRegex);

    if (pairMatches && pairMatches.length > 0) {
        pairMatches.forEach(pair => {
            const parts = pair.split(/[\/-]/);
            const r = parts[0].trim();
            const s = parts[1].trim();
            if (isAppleBrand.value || r === '1') {
                options.add(s);
            } else {
                options.add(`${r}/${s}`);
            }
        });
    } else {
        const rams = rawRam
            ? rawRam.split(',').map(v => v.trim()).filter(Boolean)
            : [];
        const storages = rawStorage
            ? rawStorage.split(',').map(v => v.trim()).filter(Boolean)
            : [];

        if (rams.length > 0 && storages.length > 0) {
            rams.forEach(r => {
                storages.forEach(s => {
                    if (isAppleBrand.value || r === '1') {
                        options.add(s);
                    } else {
                        options.add(`${r}/${s}`);
                    }
                });
            });
        } else if (storages.length > 0) {
            storages.forEach(s => options.add(s));
        } else if (rams.length > 0) {
            rams.forEach(r => options.add(r));
        }
    }

    return Array.from(options).sort((a, b) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' }));
}

const combinedCapacityOptions = computed(() => {
    const opts = buildCapacityOptions(selectedTypeObj.value);
    if (selectedCapacity.value && !opts.includes(selectedCapacity.value)) {
        return [selectedCapacity.value, ...opts];
    }
    return opts;
});

async function fetchMetadata() {
    if (brands.value.length > 0 && types.value.length > 0) return;
    isLoadingMeta.value = true;
    try {
        const [brandRes, typeRes] = await Promise.all([
            brandsApi.list(),
            typesApi.list(),
        ]);
        brands.value = brandRes.data.data || brandRes.data || [];
        types.value = typeRes.data.data || typeRes.data || [];
    } catch (e) {
        toast.error('Gagal memuat data brand & tipe produk');
    } finally {
        isLoadingMeta.value = false;
    }
}

function syncFromProps() {
    if (props.colorItem) {
        const item = props.colorItem;
        selectedBrandId.value = item.product_type?.brand_id || item.product_type?.brand?.id || '';
        form.value = {
            product_type_id: item.product_type_id || '',
            condition: item.condition || 'new',
            ram: item.ram || '',
            storage: item.storage || '',
            color: item.color || '',
        };
        const capParts = [item.ram, item.storage].filter(Boolean);
        selectedCapacity.value = capParts.join('/');
    } else {
        selectedBrandId.value = '';
        selectedCapacity.value = '';
        form.value = {
            product_type_id: '',
            condition: 'new',
            ram: '',
            storage: '',
            color: '',
        };
    }
}

watch(() => props.show, async (isOpen) => {
    if (isOpen) {
        await fetchMetadata();
        syncFromProps();
    }
}, { immediate: true });

function handleBrandChange() {
    form.value.product_type_id = '';
    selectedCapacity.value = '';
    form.value.ram = '';
    form.value.storage = '';
    if (!isAppleBrand.value && form.value.condition === 'ex_ibox') {
        form.value.condition = 'new';
    }
}

function handleTypeChange() {
    selectedCapacity.value = '';
    form.value.ram = '';
    form.value.storage = '';
    const opts = combinedCapacityOptions.value;
    if (opts.length === 1) {
        selectedCapacity.value = opts[0];
        handleCapacityChange();
    }
}

function handleCapacityChange() {
    if (!selectedCapacity.value) {
        form.value.ram = '';
        form.value.storage = '';
        return;
    }
    if (selectedCapacity.value.includes('/')) {
        const [ram, storage] = selectedCapacity.value.split('/');
        form.value.ram = (ram || '').trim();
        form.value.storage = (storage || '').trim();
    } else {
        form.value.ram = '';
        form.value.storage = selectedCapacity.value.trim();
    }
}

async function save() {
    if (!selectedBrandId.value) {
        toast.error('Silakan pilih Brand terlebih dahulu');
        return;
    }
    if (!form.value.product_type_id) {
        toast.error('Silakan pilih Tipe Produk terlebih dahulu');
        return;
    }
    if (combinedCapacityOptions.value.length > 0 && !selectedCapacity.value) {
        toast.error('Silakan pilih Kapasitas (RAM / Storage)');
        return;
    }
    const cleanColor = (form.value.color || '').trim();
    if (!cleanColor) {
        toast.error('Nama Warna wajib diisi');
        return;
    }

    isSaving.value = true;
    try {
        const payload = {
            product_type_id: Number(form.value.product_type_id),
            condition: form.value.condition,
            ram: form.value.ram || null,
            storage: form.value.storage || null,
            color: cleanColor,
        };

        if (props.colorItem?.id) {
            await colorsApi.update(props.colorItem.id, payload);
            toast.success('Warna berhasil diperbarui');
        } else {
            await colorsApi.create(payload);
            toast.success('Warna berhasil ditambahkan');
        }
        emit('saved');
    } catch (error) {
        const msg = error.response?.data?.message || 'Gagal menyimpan warna';
        toast.error(msg);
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
                                {{ colorItem ? 'Edit Warna' : 'Tambah Warna' }}
                            </h2>
                            <p class="text-xs text-text-secondary truncate">Khusus tipe produk IMEI / HP</p>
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
                        <span>Memuat data tipe produk...</span>
                    </div>

                    <template v-else>
                        <!-- Brand & Tipe Produk -->
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label for="color-brand" class="block text-xs font-semibold text-text-secondary uppercase tracking-wider mb-1.5">
                                    Brand <span class="text-red-500">*</span>
                                </label>
                                <select id="color-brand" v-model="selectedBrandId" @change="handleBrandChange"
                                    class="w-full bg-surface-900 border border-surface-700 rounded-xl px-3.5 min-h-[44px] text-sm text-text-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus:border-primary-500">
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
                                <select id="color-type" v-model="form.product_type_id" @change="handleTypeChange"
                                    :disabled="!selectedBrandId"
                                    class="w-full bg-surface-900 border border-surface-700 rounded-xl px-3.5 min-h-[44px] text-sm text-text-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus:border-primary-500 disabled:opacity-50 disabled:cursor-not-allowed">
                                    <option value="">-- Pilih Tipe --</option>
                                    <option v-for="t in filteredTypes" :key="t.id" :value="t.id">
                                        {{ t.name }}
                                    </option>
                                </select>
                            </div>
                        </div>

                        <!-- Kapasitas (RAM / Storage) -->
                        <div>
                            <label for="color-capacity" class="block text-xs font-semibold text-text-secondary uppercase tracking-wider mb-1.5">
                                RAM / Kapasitas <span v-if="combinedCapacityOptions.length > 0" class="text-red-500">*</span>
                            </label>
                            <select id="color-capacity" v-model="selectedCapacity" @change="handleCapacityChange"
                                :disabled="!form.product_type_id"
                                class="w-full bg-surface-900 border border-surface-700 rounded-xl px-3.5 min-h-[44px] text-sm text-text-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus:border-primary-500 disabled:opacity-50 disabled:cursor-not-allowed">
                                <option value="">-- Pilih RAM / Storage --</option>
                                <option v-for="cap in combinedCapacityOptions" :key="cap" :value="cap">
                                    {{ cap }}
                                </option>
                            </select>
                            <p v-if="form.product_type_id && combinedCapacityOptions.length === 0" class="text-xs text-text-secondary mt-1">
                                Tipe ini belum memiliki opsi kapasitas; akan disimpan tanpa kapasitas spesifik.
                            </p>
                        </div>

                        <!-- Kondisi -->
                        <div>
                            <span class="block text-xs font-semibold text-text-secondary uppercase tracking-wider mb-1.5">
                                Kondisi <span class="text-red-500">*</span>
                            </span>
                            <div class="grid gap-2" :class="isAppleBrand ? 'grid-cols-3' : 'grid-cols-2'">
                                <button type="button" @click="form.condition = 'new'"
                                    class="min-h-[44px] px-3 rounded-xl text-xs sm:text-sm font-bold border transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                                    :class="form.condition === 'new'
                                        ? 'bg-emerald-600/20 border-emerald-500 text-emerald-400'
                                        : 'bg-surface-900 border-surface-700 text-text-secondary hover:bg-surface-700'">
                                    BARU
                                </button>
                                <button type="button" @click="form.condition = 'second'"
                                    class="min-h-[44px] px-3 rounded-xl text-xs sm:text-sm font-bold border transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                                    :class="form.condition === 'second'
                                        ? 'bg-amber-500/20 border-amber-500 text-amber-400'
                                        : 'bg-surface-900 border-surface-700 text-text-secondary hover:bg-surface-700'">
                                    BEKAS
                                </button>
                                <button v-if="isAppleBrand" type="button" @click="form.condition = 'ex_ibox'"
                                    class="min-h-[44px] px-3 rounded-xl text-xs sm:text-sm font-bold border transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                                    :class="form.condition === 'ex_ibox'
                                        ? 'bg-purple-500/20 border-purple-500 text-purple-400'
                                        : 'bg-surface-900 border-surface-700 text-text-secondary hover:bg-surface-700'">
                                    EX iBOX
                                </button>
                            </div>
                        </div>

                        <!-- Warna (Text Input) -->
                        <div>
                            <label for="color-name" class="block text-xs font-semibold text-text-secondary uppercase tracking-wider mb-1.5">
                                Warna <span class="text-red-500">*</span>
                            </label>
                            <input id="color-name" v-model="form.color" type="text" maxlength="100"
                                placeholder="Ketik warna, contoh: Midnight, Natural Titanium, Black"
                                class="w-full bg-surface-900 border border-surface-700 rounded-xl px-4 min-h-[44px] text-sm text-text-primary placeholder:text-surface-500 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus:border-primary-500" />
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
                            <span>{{ isSaving ? 'Menyimpan...' : (colorItem ? 'Simpan Perubahan' : 'Simpan Warna') }}</span>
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
