<script setup>
import { ref, computed, watch } from 'vue';
import { masterColors as masterColorsApi } from '../../../api/axios';
import { X, Plus, Loader2, Palette, Trash2 } from 'lucide-vue-next';
import { useToast } from '../../../composables/useToast';
import { useEscapeKey } from '../../../composables/useEscapeKey';

const props = defineProps({
    show: Boolean,
});

const emit = defineEmits(['close', 'updated']);
const toast = useToast();

const loading = ref(false);
const saving = ref(false);
const deletingId = ref(null);
const colors = ref([]);
const rawInput = ref('');

const parsedPreview = computed(() => {
    const parts = rawInput.value.split(',');
    const unique = new Set();
    parts.forEach(part => {
        const clean = part.trim().replace(/\s+/g, ' ').toLowerCase();
        if (clean) unique.add(clean);
    });
    return Array.from(unique);
});

async function fetchMasterColors() {
    loading.value = true;
    try {
        const res = await masterColorsApi.list();
        colors.value = res.data?.data || [];
    } catch (e) {
        toast.error('Gagal memuat daftar pilihan warna');
    } finally {
        loading.value = false;
    }
}

watch(() => props.show, (isOpen) => {
    if (isOpen) {
        rawInput.value = '';
        fetchMasterColors();
    }
}, { immediate: true });

async function handleAddColors() {
    if (parsedPreview.value.length === 0) {
        toast.error('Masukkan minimal satu nama warna (pisahkan dengan koma)');
        return;
    }

    saving.value = true;
    try {
        const res = await masterColorsApi.create(rawInput.value);
        colors.value = res.data?.data || [];
        rawInput.value = '';
        toast.success(res.data?.message || 'Pilihan warna berhasil ditambahkan');
        emit('updated', colors.value);
    } catch (error) {
        toast.error(error.response?.data?.message || 'Gagal menambah pilihan warna');
    } finally {
        saving.value = false;
    }
}

async function handleDeletePreset(item) {
    deletingId.value = item.id;
    try {
        await masterColorsApi.delete(item.id);
        colors.value = colors.value.filter(c => c.id !== item.id);
        toast.success(`Warna "${item.name}" dihapus dari daftar pilihan`);
        emit('updated', colors.value);
    } catch (error) {
        toast.error(error.response?.data?.message || 'Gagal menghapus pilihan warna');
    } finally {
        deletingId.value = null;
    }
}

useEscapeKey(() => {
    if (props.show && !saving.value) emit('close');
});
</script>

<template>
    <Teleport to="body">
        <div v-if="show"
            class="fixed inset-0 z-[60] flex items-center justify-center p-3 sm:p-4 bg-black/60 backdrop-blur-sm"
            role="dialog" aria-modal="true" aria-labelledby="master-color-modal-title"
            @click.self="!saving && emit('close')">
            <div
                class="bg-surface-800 border border-surface-700 rounded-2xl w-full max-w-lg shadow-2xl overflow-hidden max-h-[92vh] flex flex-col">
                <!-- Header -->
                <div class="px-5 py-4 border-b border-surface-700 flex items-center justify-between gap-3 bg-surface-800/80 shrink-0">
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="w-10 h-10 rounded-xl bg-primary-500/15 border border-primary-500/25 flex items-center justify-center shrink-0">
                            <Palette :size="20" class="text-primary-400" />
                        </div>
                        <div class="min-w-0">
                            <h2 id="master-color-modal-title" class="text-base sm:text-lg font-bold text-text-primary truncate">
                                Daftar Pilihan Warna
                            </h2>
                            <p class="text-xs text-text-secondary truncate">Tambah warna baru ke database agar tinggal pilih</p>
                        </div>
                    </div>
                    <button type="button" @click="emit('close')" :disabled="saving"
                        aria-label="Tutup modal daftar warna"
                        class="min-w-[44px] min-h-[44px] flex items-center justify-center rounded-xl text-text-secondary hover:text-text-primary hover:bg-surface-700 transition-colors">
                        <X :size="20" />
                    </button>
                </div>

                <!-- Body -->
                <div class="p-5 space-y-5 overflow-y-auto custom-scrollbar">
                    <form @submit.prevent="handleAddColors" class="space-y-3">
                        <div>
                            <label for="master-color-names" class="block text-xs font-semibold text-text-secondary uppercase tracking-wider mb-1.5">
                                Tambah Warna Baru (Pisahkan Pakai Koma)
                            </label>
                            <textarea id="master-color-names" v-model="rawInput" rows="2"
                                placeholder="Contoh: hitam, putih, pink, natural titanium"
                                class="w-full bg-surface-900 border border-surface-700 rounded-xl px-3.5 py-2.5 text-sm text-text-primary placeholder:text-surface-500 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus:border-primary-500"></textarea>
                            <p class="text-[11px] text-text-secondary mt-1">
                                Besar kecil huruf otomatis dinormalisasi ke huruf kecil &amp; tanpa duplikat (misal <code class="text-primary-300">Putih, putih</code> menjadi <code class="text-primary-300">putih</code>).
                            </p>
                        </div>

                        <div v-if="parsedPreview.length > 0" class="flex flex-wrap items-center gap-1.5">
                            <span class="text-[11px] text-text-secondary mr-1">Akan disimpan:</span>
                            <span v-for="c in parsedPreview" :key="c"
                                class="px-2.5 py-1 rounded-lg bg-primary-500/15 border border-primary-500/30 text-primary-300 text-xs font-semibold">
                                {{ c }}
                            </span>
                        </div>

                        <button type="submit" :disabled="saving || parsedPreview.length === 0"
                            class="w-full min-h-[44px] px-4 bg-primary-600 hover:bg-primary-500 text-white rounded-xl font-semibold text-sm transition-colors flex items-center justify-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed">
                            <Loader2 v-if="saving" :size="16" class="animate-spin" />
                            <Plus v-else :size="16" />
                            <span>{{ saving ? 'Menyimpan...' : 'Tambahkan ke Daftar Warna' }}</span>
                        </button>
                    </form>

                    <!-- Existing Presets -->
                    <div class="pt-4 border-t border-surface-700 space-y-2.5">
                        <div class="flex items-center justify-between">
                            <h3 class="text-xs font-semibold text-text-secondary uppercase tracking-wider">
                                Pilihan Tersedia ({{ colors.length }})
                            </h3>
                        </div>

                        <div v-if="loading" class="py-6 flex items-center justify-center gap-2 text-xs text-text-secondary">
                            <Loader2 :size="16" class="animate-spin text-primary-500" />
                            <span>Memuat daftar warna...</span>
                        </div>

                        <div v-else-if="colors.length === 0" class="py-4 text-center text-xs text-text-secondary">
                            Belum ada pilihan warna di database.
                        </div>

                        <div v-else class="flex flex-wrap gap-2 max-h-56 overflow-y-auto pr-1 custom-scrollbar">
                            <div v-for="item in colors" :key="item.id"
                                class="inline-flex items-center gap-1.5 pl-3 pr-1.5 py-1 rounded-lg bg-surface-900 border border-surface-700 text-xs font-medium text-text-primary">
                                <span>{{ item.name }}</span>
                                <button type="button" @click="handleDeletePreset(item)" :disabled="deletingId === item.id"
                                    :aria-label="'Hapus pilihan warna ' + item.name"
                                    class="p-1 rounded hover:bg-red-500/15 text-text-secondary hover:text-red-400 transition-colors disabled:opacity-40">
                                    <Loader2 v-if="deletingId === item.id" :size="12" class="animate-spin" />
                                    <Trash2 v-else :size="12" />
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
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
