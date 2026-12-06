<script setup>
import { ref, computed, onMounted, onUnmounted, watch, nextTick } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import {
    Smartphone, Package, Check, X, CheckCircle2, XCircle, ClipboardCheck,
    Camera, Upload, Plus, Trash2, AlertTriangle, Building2,
    User, Lock, ShieldCheck, History, ArrowLeft, ChevronDown,
    RefreshCw, Search, Eye, ArrowRight, Shield, UserCheck, Store,
    Layers, QrCode, Sparkles, Filter, CheckCheck, RotateCcw, Loader2
} from 'lucide-vue-next';
import axios from '../../api/axios';
import { useToast } from '../../composables/useToast';
import { useAuthStore } from '../../store/auth';
import PasswordModal from '../../components/modals/PasswordModal.vue';

const router = useRouter();
const route = useRoute();
const toast = useToast();
const authStore = useAuthStore();

// Re-Opname / Update Today's SO Mode
const isReOpnameMode = ref(false);
const reOpnameId = ref(null);
const hasTodayCompletedOpname = ref(false);
const previousOpnameInfo = ref(null);

// Loading states
const loadingBranches = ref(false);
const loadingCs = ref(false);
const loadingItems = ref(false);
const submitting = ref(false);

// Step Navigation:
// Step 1: Pilih Toko
// Step 2: Pilih CS
// Step 3: Pilih HP / Non-HP
// Step 4: Pilih SO by unit / SO by IMEI (Khusus HP)
// Step 5: Pilih Brand & Kondisi (Multi-select) / Pilih Tipe HP
// Step 6: Pemeriksaan Fisik (Tabel Unit / Checklist IMEI)
const currentStep = ref(1);

// Step 1: Branch Selection
const branches = ref([]);
const selectedBranchId = ref(null);
const searchBranch = ref('');

// Step 2: CS Selection
const csUsers = ref([]);
const selectedCsUserId = ref(null);
const searchCs = ref('');

// Step 3 & 4: Configuration
const categoryType = ref('hp'); // 'hp' | 'non_hp'
const method = ref('by_unit'); // 'by_unit' | 'by_imei'

// Step 5: Multi-select Brand and Condition
const selectedBrands = ref([]); // Array of strings (e.g. ['Apple', 'Samsung']). Empty = Semua Brand.
const selectedConditions = ref([]); // Array of strings (e.g. ['new', 'second', 'ex_ibox']). Empty = Belum Dipilih / Semua.
const selectedProductName = ref(''); // For SO by IMEI (backward-compatibility / summary)
const selectedProductNames = ref([]); // Multi-select array of HP types for SO by IMEI
const searchType = ref(''); // Search bar for phone model in SO by IMEI

// Server Data
const availableBrands = ref([]);
const availableConditions = ref([]);
const availableTypes = ref([]);
const pendingItems = ref([]);
const totalAvailableUnits = ref(0);

// Password verification for non-CS accounts (akun toko, etc.)
const showPasswordModal = ref(false);
const passwordModalMode = ref('password'); // 'password' or 'alert'
const passwordModalError = ref('');
const csPassword = ref('');
const passwordVerified = ref(false);
const verifyingPassword = ref(false);

// Barang Lebih (Excess Items)
const excessItems = ref([]);
const showExcessModal = ref(false);
const newExcess = ref({
    brand: '',
    product_name: '',
    storage: '',
    imei: '',
    quantity: 1,
    notes: ''
});

// IMEI Lookup Cross-Check State
const lookupLoading = ref(false);
const lookupResult = ref(null);
const showLookupModal = ref(false);

const checkImeiInSystem = async (inputImei, source = 'modal') => {
    const raw = String(inputImei || '').trim();
    if (!raw || raw.length < 4) {
        toast.warning('Ketik minimal 4 digit IMEI untuk mengecek ke sistem.');
        return;
    }
    lookupLoading.value = true;
    lookupResult.value = null;
    try {
        const res = await axios.get('/inventory/opname/lookup-imei', {
            params: {
                imei: raw,
                branch_id: selectedBranchId.value
            }
        });
        lookupResult.value = res.data;
        if (source === 'modal' && res.data.found && res.data.item) {
            // Auto-fill modal fields if empty
            if (!newExcess.value.product_name) newExcess.value.product_name = res.data.item.product_name;
            if (!newExcess.value.brand) newExcess.value.brand = res.data.item.brand;
            if (!newExcess.value.storage && res.data.item.storage !== '-') newExcess.value.storage = res.data.item.storage;
        } else if (source === 'search') {
            showLookupModal.value = true;
        }
    } catch (err) {
        console.error('Error lookup IMEI:', err);
        toast.error('Gagal mengecek IMEI ke database sistem.');
    } finally {
        lookupLoading.value = false;
    }
};

const adoptLookupItemToOpname = (item) => {
    if (!item) return;
    const existing = pendingItems.value.find(p => p.imei && String(p.imei).toUpperCase() === String(item.imei).toUpperCase());
    if (existing) {
        existing.is_present = true;
        toast.success(`Unit IMEI ${item.imei} ditandai ADA di checklist.`);
    } else {
        pendingItems.value.unshift({
            product_detail_id: item.id,
            product_id: item.product_id,
            brand: item.brand,
            product_name: item.product_name,
            storage: item.storage,
            condition: item.condition,
            condition_label: item.condition_label,
            imei: item.imei,
            distributor: '-',
            status: item.status,
            is_present: true,
            notes: 'Dimasukkan via Cek Sistem',
            was_previously_audited: false
        });
        toast.success(`Unit ${item.brand} ${item.product_name} (${item.imei}) dimasukkan ke checklist audit.`);
    }
    showLookupModal.value = false;
    showExcessModal.value = false;
};

// Foto SO & Catatan Umum
const photoPreviews = ref([]);
const generalNotes = ref('');

// ==========================================
// DRAFT PERSISTENCE (AUTO-SAVE & RECOVERY)
// ==========================================
const DRAFT_STORAGE_PREFIX = 'kasara_so_draft_';
const getUserId = () => {
    if (authStore.user?.id) return authStore.user.id;
    try {
        const u = JSON.parse(localStorage.getItem('user'));
        if (u?.id) return u.id;
    } catch (e) {}
    return 'default';
};
const getStorageKey = () => `${DRAFT_STORAGE_PREFIX}${getUserId()}`;

const showDraftModal = ref(false);
const existingDraft = ref(null);
const hasActiveDraft = ref(false);
const isRestoringDraft = ref(false);

let saveDraftTimeout = null;

const saveDraftImmediate = () => {
    if (isRestoringDraft.value) return;
    if (currentStep.value !== 6 || !pendingItems.value || pendingItems.value.length === 0) return;

    try {
        const draftData = {
            savedAt: Date.now(),
            currentStep: currentStep.value,
            selectedBranchId: selectedBranchId.value,
            selectedCsUserId: selectedCsUserId.value,
            categoryType: categoryType.value,
            method: method.value,
            selectedBrands: selectedBrands.value,
            selectedConditions: selectedConditions.value,
            selectedProductNames: selectedProductNames.value,
            selectedProductName: selectedProductName.value,
            branchName: activeBranch.value?.name || '',
            csName: activeCsUser.value?.name || '',
            pendingItems: pendingItems.value,
            excessItems: excessItems.value,
            generalNotes: generalNotes.value,
            photoPreviews: photoPreviews.value,
            totalAvailableUnits: totalAvailableUnits.value,
            isReOpnameMode: isReOpnameMode.value,
            reOpnameId: reOpnameId.value,
            previousOpnameInfo: previousOpnameInfo.value
        };
        localStorage.setItem(getStorageKey(), JSON.stringify(draftData));
        hasActiveDraft.value = true;
    } catch (e) {
        try {
            const safeData = {
                savedAt: Date.now(),
                currentStep: currentStep.value,
                selectedBranchId: selectedBranchId.value,
                selectedCsUserId: selectedCsUserId.value,
                categoryType: categoryType.value,
                method: method.value,
                selectedBrands: selectedBrands.value,
                selectedConditions: selectedConditions.value,
                selectedProductNames: selectedProductNames.value,
                selectedProductName: selectedProductName.value,
                branchName: activeBranch.value?.name || '',
                csName: activeCsUser.value?.name || '',
                pendingItems: pendingItems.value,
                excessItems: excessItems.value,
                generalNotes: generalNotes.value,
                photoPreviews: [],
                totalAvailableUnits: totalAvailableUnits.value,
                isReOpnameMode: isReOpnameMode.value,
                reOpnameId: reOpnameId.value,
                previousOpnameInfo: previousOpnameInfo.value
            };
            localStorage.setItem(getStorageKey(), JSON.stringify(safeData));
            hasActiveDraft.value = true;
        } catch (err) {
            console.warn('Failed to save SO draft:', err);
        }
    }
};

const saveDraft = () => {
    if (isRestoringDraft.value) return;
    if (currentStep.value !== 6 || !pendingItems.value || pendingItems.value.length === 0) return;

    clearTimeout(saveDraftTimeout);
    saveDraftTimeout = setTimeout(() => {
        saveDraftImmediate();
    }, 400);
};

const clearDraft = () => {
    try {
        localStorage.removeItem(getStorageKey());
        localStorage.removeItem(`${DRAFT_STORAGE_PREFIX}default`);
        hasActiveDraft.value = false;
        existingDraft.value = null;
    } catch (e) {}
};

const checkSavedDraft = () => {
    try {
        let raw = localStorage.getItem(getStorageKey());
        if (!raw && getUserId() !== 'default') {
            raw = localStorage.getItem(`${DRAFT_STORAGE_PREFIX}default`);
        }
        if (!raw) return;
        const draft = JSON.parse(raw);
        if (!draft || !draft.pendingItems || draft.pendingItems.length === 0) {
            clearDraft();
            return;
        }

        const ageHours = (Date.now() - (draft.savedAt || 0)) / (1000 * 60 * 60);
        if (ageHours > 48) {
            clearDraft();
            return;
        }

        existingDraft.value = draft;
        showDraftModal.value = true;
    } catch (e) {
        clearDraft();
    }
};

const restoreDraft = async () => {
    if (!existingDraft.value) return;
    const draft = existingDraft.value;
    isRestoringDraft.value = true;

    try {
        selectedBranchId.value = draft.selectedBranchId;
        selectedCsUserId.value = draft.selectedCsUserId;
        passwordVerified.value = false;
        csPassword.value = '';
        categoryType.value = draft.categoryType || 'hp';
        method.value = draft.method || 'by_unit';
        selectedBrands.value = draft.selectedBrands || [];
        selectedConditions.value = draft.selectedConditions || [];
        selectedProductNames.value = draft.selectedProductNames || [];
        selectedProductName.value = draft.selectedProductName || '';
        totalAvailableUnits.value = draft.totalAvailableUnits || draft.pendingItems.length;

        pendingItems.value = draft.pendingItems || [];
        excessItems.value = draft.excessItems || [];
        generalNotes.value = draft.generalNotes || '';
        photoPreviews.value = draft.photoPreviews || [];
        isReOpnameMode.value = Boolean(draft.isReOpnameMode);
        reOpnameId.value = draft.reOpnameId || null;
        if (draft.previousOpnameInfo) {
            previousOpnameInfo.value = draft.previousOpnameInfo;
        }

        currentStep.value = 6;
        hasActiveDraft.value = true;
        showDraftModal.value = false;

        toast.success(`Draf SO berhasil dipulihkan! (${pendingItems.value.length} barang siap dilanjutkan) ✅`);
    } catch (err) {
        console.error('Error restoring draft:', err);
        toast.error('Gagal memulihkan draf SO.');
    } finally {
        await nextTick();
        isRestoringDraft.value = false;
    }
};

const discardDraft = () => {
    clearDraft();
    showDraftModal.value = false;
    toast.info('Draf SO lama dibatalkan. Anda dapat memulai SO baru.');
};

const confirmDiscardDraft = () => {
    if (confirm('Apakah Anda yakin ingin membatalkan SO ini dan menghapus draf pemeriksaan? Semua checklist yang belum disimpan akan direset.')) {
        clearDraft();
        currentStep.value = 1;
        pendingItems.value = [];
        excessItems.value = [];
        generalNotes.value = '';
        photoPreviews.value = [];
        toast.info('Draf SO dibatalkan dan direset.');
    }
};

const formatDraftTime = (ts) => {
    if (!ts) return '-';
    const d = new Date(ts);
    return d.toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit'
    });
};

const onBeforeUnload = (e) => {
    if (currentStep.value === 6 && pendingItems.value.length > 0) {
        saveDraftImmediate();
        e.preventDefault();
        e.returnValue = 'Pemeriksaan fisik SO sedang berlangsung. Data telah disimpan di perangkat Anda.';
        return e.returnValue;
    }
};

// User Role Helpers
const userRole = computed(() => (authStore.userRole || '').toLowerCase().trim());

const isLeader = computed(() => {
    const role = userRole.value;
    if (role === 'leader' || role.includes('leader')) return true;
    if (authStore.user?.role && String(authStore.user.role).toLowerCase().includes('leader')) return true;
    if (Array.isArray(authStore.user?.roles)) {
        return authStore.user.roles.some(r => {
            const name = typeof r === 'string' ? r : (r?.name || '');
            return name.toLowerCase().includes('leader');
        });
    }
    return false;
});

const isAudit = computed(() => {
    const role = userRole.value;
    if (role === 'audit' || role.includes('audit')) return true;
    if (authStore.user?.role && String(authStore.user.role).toLowerCase().includes('audit')) return true;
    if (Array.isArray(authStore.user?.roles)) {
        return authStore.user.roles.some(r => {
            const name = typeof r === 'string' ? r : (r?.name || '');
            return name.toLowerCase().includes('audit');
        });
    }
    return false;
});

const isLeaderOrAudit = computed(() => isLeader.value || isAudit.value);

const isPrivilegedRole = computed(() => {
    const privileged = ['super_admin', 'leader', 'audit', 'owner', 'admin_produk', 'analist', 'analis'];
    return isLeaderOrAudit.value || privileged.some(r => userRole.value.includes(r));
});

const isCsLogin = computed(() => {
    const role = userRole.value;
    if (role === 'inventory' || role === 'cs' || role.includes('inventory') || role.includes('cs')) return true;
    if (typeof authStore.hasRole === 'function' && (authStore.hasRole('inventory') || authStore.hasRole('cs'))) return true;
    if (authStore.user?.role && (String(authStore.user.role).toLowerCase().includes('inventory') || String(authStore.user.role).toLowerCase().includes('cs'))) return true;
    if (Array.isArray(authStore.user?.roles)) {
        return authStore.user.roles.some(r => {
            const name = typeof r === 'string' ? r : (r?.name || '');
            const lower = name.toLowerCase();
            return lower.includes('inventory') || lower.includes('cs');
        });
    }
    return false;
});

const isStoreAccount = computed(() => {
    if (isLeaderOrAudit.value || isPrivilegedRole.value) return false;
    const role = (userRole.value || authStore.user?.role || '').toLowerCase();
    const hasTokoRole = role === 'toko_offline' ||
        (typeof authStore.hasRole === 'function' && authStore.hasRole('toko_offline')) ||
        (Array.isArray(authStore.user?.roles) && authStore.user.roles.some(r => {
            const name = typeof r === 'string' ? r : (r?.name || '');
            return name.toLowerCase() === 'toko_offline';
        }));
    if (hasTokoRole) return true;
    if (selectedCsUserId.value && authStore.user?.id && Number(authStore.user.id) !== Number(selectedCsUserId.value)) {
        return true;
    }
    return false;
});

// Akun leader, audit, super admin, atau CS/inventory otomatis menggunakan akun sendiri tanpa pilihan akun CS
const hasCsStep = computed(() => !isLeaderOrAudit.value && !isPrivilegedRole.value && !isCsLogin.value);

// Stepper Progress Definitions
const activeSteps = computed(() => {
    if (categoryType.value === 'non_hp') {
        const steps = [
            { step: 1, label: 'Toko', short: 'Toko' }
        ];
        if (hasCsStep.value) {
            steps.push({ step: 2, label: 'CS Pelaksana', short: 'CS' });
        }
        steps.push(
            { step: 3, label: 'Kategori', short: 'Kat' },
            { step: 5, label: 'Pilih Brand', short: 'Brand' },
            { step: 6, label: 'Pemeriksaan Fisik', short: 'Fisik' }
        );
        return steps;
    }

    const steps = [
        { step: 1, label: 'Toko', short: 'Toko' }
    ];
    if (hasCsStep.value) {
        steps.push({ step: 2, label: 'CS Pelaksana', short: 'CS' });
    }
    steps.push(
        { step: 3, label: 'HP / Non-HP', short: 'Kat' },
        { step: 4, label: 'Unit / IMEI', short: 'Metode' },
        { step: 5, label: method.value === 'by_imei' ? 'Tipe HP' : 'Brand & Kondisi', short: 'Filter' },
        { step: 6, label: 'Pemeriksaan Fisik', short: 'Fisik' }
    );
    return steps;
});

const currentStepIndex = computed(() => {
    return activeSteps.value.findIndex(s => s.step === currentStep.value);
});

const currentStepMeta = computed(() => {
    return activeSteps.value[currentStepIndex.value] || activeSteps.value[0];
});

const progressPercentage = computed(() => {
    const list = activeSteps.value;
    const curIdx = currentStepIndex.value;
    if (curIdx <= 0) return 0;
    return Math.min(100, Math.round((curIdx / (list.length - 1)) * 100));
});

// Filter Helpers
const filteredBranches = computed(() => {
    if (!searchBranch.value.trim()) return branches.value;
    const q = searchBranch.value.toLowerCase().trim();
    return branches.value.filter(b =>
        (b.name && b.name.toLowerCase().includes(q)) ||
        (b.code && b.code.toLowerCase().includes(q))
    );
});

const filteredCsUsers = computed(() => {
    if (!searchCs.value.trim()) return csUsers.value;
    const q = searchCs.value.toLowerCase().trim();
    return csUsers.value.filter(u =>
        (u.name && u.name.toLowerCase().includes(q)) ||
        (u.username && u.username.toLowerCase().includes(q))
    );
});

const filteredAvailableTypes = computed(() => {
    let list = availableTypes.value || [];
    if (selectedBrands.value.length > 0) {
        const cleanB = (s) => String(s || '').toLowerCase().replace(/[™®]/g, '').trim();
        list = list.filter(t => !t.brand || selectedBrands.value.some(b => cleanB(b) === cleanB(t.brand)));
    }
    if (searchType.value.trim()) {
        const q = searchType.value.toLowerCase().trim();
        list = list.filter(t =>
            (t.product_name && t.product_name.toLowerCase().includes(q)) ||
            (t.brand && t.brand.toLowerCase().includes(q))
        );
    }
    return list;
});

const activeBranch = computed(() => {
    return branches.value.find(b => Number(b.id) === Number(selectedBranchId.value)) || null;
});

const activeCsUser = computed(() => {
    if (isLeaderOrAudit.value || isPrivilegedRole.value || isCsLogin.value) {
        return authStore.user || { name: authStore.userName || (isCsLogin.value ? 'CS' : 'Leader / Audit') };
    }
    return csUsers.value.find(u => Number(u.id) === Number(selectedCsUserId.value)) || authStore.user || null;
});

const getInitials = (name) => {
    if (!name) return 'SO';
    return name.split(' ').map(n => n[0]).filter(Boolean).slice(0, 2).join('').toUpperCase();
};

const getCsPhotoUrl = (acc) => {
    if (!acc) return null;
    const rawPhoto = acc.photo || acc.photo_inventory;
    if (!rawPhoto) return null;
    if (rawPhoto.startsWith('http://') || rawPhoto.startsWith('https://') || rawPhoto.startsWith('data:image/')) return rawPhoto;
    let path = rawPhoto;
    if (path.startsWith('/')) path = path.substring(1);
    if (path.startsWith('storage/')) path = path.substring(8);
    const baseUrl = (authStore.storageBaseUrl || 'https://api.stokps.com').replace(/\/+$/, '').replace(/\/api\/?$/, '');
    return `${baseUrl}/storage/${path}`;
};

// API Fetching
const fetchBranches = async () => {
    loadingBranches.value = true;
    try {
        const res = await axios.get('/inventory/opname/branches');
        branches.value = res.data.data || [];

        if (branches.value.length > 0) {
            const userBranchId = authStore.user?.branch_id;
            const match = branches.value.find(b => Number(b.id) === Number(userBranchId));
            if (!selectedBranchId.value) {
                selectedBranchId.value = match ? match.id : branches.value[0].id;
            }
        }
    } catch (err) {
        console.error('Error fetching branches for opname:', err);
        toast.error('Gagal memuat daftar cabang.');
    } finally {
        loadingBranches.value = false;
    }
};

const fetchCsUsers = async () => {
    if (!selectedBranchId.value) return;
    loadingCs.value = true;
    try {
        const res = await axios.get(`/inventory/opname/branch-cs/${selectedBranchId.value}`);
        csUsers.value = res.data.data || [];

        if (csUsers.value.length > 0) {
            const myId = authStore.user?.id;
            const myCs = csUsers.value.find(u => Number(u.id) === Number(myId));
            if (myCs) {
                selectedCsUserId.value = myCs.id;
                passwordVerified.value = !isStoreAccount.value;
            } else if (!selectedCsUserId.value) {
                selectedCsUserId.value = csUsers.value[0].id;
                passwordVerified.value = false;
            }
        } else {
            selectedCsUserId.value = authStore.user?.id || null;
            passwordVerified.value = !isStoreAccount.value;
        }
    } catch (err) {
        console.error('Error fetching CS users:', err);
    } finally {
        loadingCs.value = false;
    }
};

const fetchPendingItems = async (options = {}) => {
    if (!selectedBranchId.value) return;
    loadingItems.value = true;

    try {
        const includeAudited = options.include_today_audited !== undefined
            ? options.include_today_audited
            : isReOpnameMode.value;

        const targetId = options.re_opname_id !== undefined
            ? options.re_opname_id
            : reOpnameId.value;

        const params = {
            branch_id: selectedBranchId.value,
            category_type: categoryType.value,
            method: method.value,
        };

        if (includeAudited) {
            params.include_today_audited = 1;
        }
        if (targetId) {
            params.re_opname_id = targetId;
        }

        if (selectedBrands.value.length > 0) {
            params.brands = selectedBrands.value.join(',');
        }
        if (selectedConditions.value.length > 0) {
            params.conditions = selectedConditions.value.join(',');
        }
        if (method.value === 'by_imei') {
            if (selectedProductNames.value.length > 0) {
                params.product_names = selectedProductNames.value.join(',');
                params.product_name = selectedProductNames.value.join(',');
            } else if (selectedProductName.value) {
                params.product_name = selectedProductName.value;
            }
        }

        const res = await axios.get('/inventory/opname/pending-items', { params });
        availableBrands.value = res.data.available_brands || [];
        availableConditions.value = res.data.available_conditions || [];
        totalAvailableUnits.value = res.data.total_available_units || 0;
        hasTodayCompletedOpname.value = !!res.data.has_today_completed_opname;
        if (res.data.previous_opname) {
            previousOpnameInfo.value = res.data.previous_opname;
            if (isReOpnameMode.value) {
                if (res.data.previous_opname.brand && selectedBrands.value.length === 0) {
                    selectedBrands.value = res.data.previous_opname.brand.split(',').map(s => s.trim()).filter(Boolean);
                }
                if (res.data.previous_opname.product_type) {
                    if (selectedProductNames.value.length === 0) {
                        selectedProductNames.value = res.data.previous_opname.product_type.split(',').map(s => s.trim()).filter(Boolean);
                    }
                    if (!selectedProductName.value) {
                        selectedProductName.value = res.data.previous_opname.product_type;
                    }
                }
            }
        }
        if (res.data.selected_product_name && !selectedProductName.value) {
            selectedProductName.value = res.data.selected_product_name;
        }
        if (Array.isArray(res.data.selected_product_names) && res.data.selected_product_names.length > 0 && selectedProductNames.value.length === 0) {
            selectedProductNames.value = res.data.selected_product_names;
        }
        if (Array.isArray(res.data.selected_brands) && res.data.selected_brands.length > 0 && selectedBrands.value.length === 0) {
            selectedBrands.value = res.data.selected_brands;
        }

        if (method.value === 'by_imei') {
            availableTypes.value = res.data.available_types || [];
            pendingItems.value = (res.data.items || []).map(item => ({
                ...item,
                is_present: item.is_present !== undefined && item.is_present !== null ? Boolean(item.is_present) : null,
                notes: item.notes || '',
                was_previously_audited: !!item.was_previously_audited
            }));
        } else {
            pendingItems.value = (res.data.items || []).map(item => {
                const phys = (isReOpnameMode.value && item.physical_qty !== undefined) ? Number(item.physical_qty) : 0;
                const sys = Number(item.system_qty) || 0;
                return {
                    ...item,
                    physical_qty: phys,
                    difference: phys - sys,
                    notes: item.notes || ''
                };
            });
        }
    } catch (err) {
        console.error('Error fetching pending items for opname:', err);
        toast.error('Gagal mengambil data stok sistem.');
    } finally {
        loadingItems.value = false;
    }
};

const startReOpnameMode = async (targetId = null) => {
    isReOpnameMode.value = true;
    if (targetId) {
        reOpnameId.value = targetId;
    } else if (previousOpnameInfo.value?.id) {
        reOpnameId.value = previousOpnameInfo.value.id;
    }
    await fetchPendingItems({ include_today_audited: true, re_opname_id: reOpnameId.value });
    if (previousOpnameInfo.value) {
        if (!generalNotes.value && previousOpnameInfo.value.notes) {
            generalNotes.value = previousOpnameInfo.value.notes;
        }
        if (photoPreviews.value.length === 0 && Array.isArray(previousOpnameInfo.value.photos)) {
            photoPreviews.value = [...previousOpnameInfo.value.photos];
        }
        if (excessItems.value.length === 0 && Array.isArray(previousOpnameInfo.value.excess_items)) {
            excessItems.value = [...previousOpnameInfo.value.excess_items];
        }
        if (selectedBrands.value.length === 0 && previousOpnameInfo.value.brand) {
            selectedBrands.value = previousOpnameInfo.value.brand.split(',').map(s => s.trim()).filter(Boolean);
        }
        if (selectedProductNames.value.length === 0 && previousOpnameInfo.value.product_type) {
            selectedProductName.value = previousOpnameInfo.value.product_type;
            selectedProductNames.value = previousOpnameInfo.value.product_type.split(',').map(s => s.trim()).filter(Boolean);
        }
    }
    currentStep.value = 6;
    toast.info('Mode SO Ulang aktif. Data yang sudah dicek sebelumnya telah dimuat kembali! 🔄');
};

// Wizard Step Navigation Transitions
const goToStep = (step) => {
    if (step === 1) {
        currentStep.value = 1;
    } else if (step === 2) {
        if (!hasCsStep.value) return;
        if (!selectedBranchId.value) {
            toast.warning('Silakan pilih toko terlebih dahulu.');
            return;
        }
        currentStep.value = 2;
    } else if (step === 3) {
        if (!selectedBranchId.value) {
            toast.warning('Silakan pilih toko terlebih dahulu.');
            return;
        }
        if (!hasCsStep.value) {
            selectedCsUserId.value = authStore.user?.id;
            passwordVerified.value = !isStoreAccount.value;
        } else if (!selectedCsUserId.value) {
            toast.warning('Silakan pilih CS terlebih dahulu.');
            return;
        }
        currentStep.value = 3;
    } else if (step === 4) {
        if (categoryType.value !== 'hp') return;
        currentStep.value = 4;
    } else if (step === 5) {
        currentStep.value = 5;
    } else if (step === 6) {
        if (method.value === 'by_imei' && selectedProductNames.value.length === 0 && !selectedProductName.value) {
            toast.warning('Silakan pilih tipe HP terlebih dahulu.');
            return;
        }
        currentStep.value = 6;
    }
};

// Step Transitions
const proceedFromStep1 = async () => {
    if (!selectedBranchId.value) {
        toast.warning('Silakan pilih toko / cabang terlebih dahulu.');
        return;
    }

    // Akun leader, audit, dan super admin otomatis menggunakan akun pribadi sendiri (lewati langkah pilih CS)
    if (!hasCsStep.value) {
        selectedCsUserId.value = authStore.user?.id;
        passwordVerified.value = !isStoreAccount.value;
        currentStep.value = 3;
        return;
    }

    await fetchCsUsers();
    currentStep.value = 2;
};

const proceedFromStep2 = () => {
    if (!selectedCsUserId.value) {
        toast.warning('Silakan pilih akun CS pelaksana.');
        return;
    }

    currentStep.value = 3;
};

const handlePasswordSuccess = async (password) => {
    passwordModalError.value = '';
    verifyingPassword.value = true;
    try {
        const res = await axios.post('/verify-password', {
            password: password,
            inventory_user_id: selectedCsUserId.value
        });

        if (res.data?.success) {
            passwordVerified.value = true;
            csPassword.value = password;
            showPasswordModal.value = false;
            toast.success('Verifikasi berhasil! ✅');
            await submitOpname();
        } else {
            passwordModalError.value = res.data?.message || 'Password verifikasi salah.';
        }
    } catch (err) {
        passwordModalError.value = err.response?.data?.message || 'Password verifikasi salah.';
    } finally {
        verifyingPassword.value = false;
    }
};

const selectCategory = (cat) => {
    categoryType.value = cat;
    selectedBrands.value = [];
    selectedConditions.value = [];
    selectedProductName.value = '';
    selectedProductNames.value = [];
    searchType.value = '';

    if (cat === 'hp') {
        currentStep.value = 4; // Go to Choose Method
    } else {
        method.value = 'by_unit';
        fetchPendingItems();
        currentStep.value = 5; // Go to Brand selection for non-hp
    }
};

const selectMethod = (m) => {
    method.value = m;
    selectedProductName.value = '';
    selectedProductNames.value = [];
    selectedBrands.value = [];
    selectedConditions.value = [];
    searchType.value = '';
    fetchPendingItems();
    currentStep.value = 5;
};

// Multi-select Brand Toggles
const isBrandSelected = (bName) => {
    if (!bName) return selectedBrands.value.length === 0;
    return selectedBrands.value.includes(bName);
};

const toggleBrand = (bName) => {
    if (!bName) {
        selectedBrands.value = [];
    } else {
        const idx = selectedBrands.value.indexOf(bName);
        if (idx > -1) {
            selectedBrands.value.splice(idx, 1);
        } else {
            selectedBrands.value.push(bName);
        }
    }
    fetchPendingItems();
};

const selectAllBrands = () => {
    selectedBrands.value = (availableBrands.value || []).map(b => b.brand);
    fetchPendingItems();
};

const resetBrands = () => {
    selectedBrands.value = [];
    fetchPendingItems();
};

// Multi-select Condition Toggles
const isConditionSelected = (cKey) => {
    if (!cKey || cKey === 'all') return selectedConditions.value.length === 0;
    return selectedConditions.value.includes(cKey);
};

const toggleCondition = (cKey) => {
    if (!cKey || cKey === 'all') {
        selectedConditions.value = [];
    } else {
        const idx = selectedConditions.value.indexOf(cKey);
        if (idx > -1) {
            selectedConditions.value.splice(idx, 1);
        } else {
            selectedConditions.value.push(cKey);
        }
    }
    fetchPendingItems();
};

const proceedFromStep5Unit = async () => {
    await fetchPendingItems();
    currentStep.value = 6;
};

const isTypeSelected = (typeName) => {
    return selectedProductNames.value.includes(typeName);
};

const toggleType = (typeName) => {
    const idx = selectedProductNames.value.indexOf(typeName);
    if (idx > -1) {
        selectedProductNames.value.splice(idx, 1);
    } else {
        selectedProductNames.value.push(typeName);
    }
    selectedProductName.value = selectedProductNames.value.join(', ');
};

const selectAllTypes = () => {
    selectedProductNames.value = (filteredAvailableTypes.value || []).map(t => t.product_name);
    selectedProductName.value = selectedProductNames.value.join(', ');
};

const resetTypes = () => {
    selectedProductNames.value = [];
    selectedProductName.value = '';
};

const selectedTotalUnits = computed(() => {
    if (selectedProductNames.value.length === 0) return 0;
    return (filteredAvailableTypes.value || [])
        .filter(t => selectedProductNames.value.includes(t.product_name))
        .reduce((sum, t) => sum + (t.count || 0), 0);
});

const proceedFromStep5Imei = async () => {
    if (selectedProductNames.value.length === 0) {
        toast.warning('Silakan pilih minimal 1 tipe HP atau klik Pilih Semua Tipe.');
        return;
    }
    selectedProductName.value = selectedProductNames.value.join(', ');
    await fetchPendingItems();
    currentStep.value = 6;
};

const selectTypeAndProceed = async (typeName) => {
    selectedProductNames.value = [typeName];
    selectedProductName.value = typeName;
    await fetchPendingItems();
    currentStep.value = 6;
};

const changeSelectedType = () => {
    const hasProgress = method.value === 'by_imei'
        ? pendingItems.value.some(it => it.is_present !== null)
        : pendingItems.value.some(it => Number(it.physical_qty) > 0);
    if (hasProgress) {
        if (!confirm('Pemeriksaan fisik sedang berjalan. Jika Anda mengganti tipe HP, data centang yang belum disimpan akan direset. Lanjutkan?')) {
            return;
        }
        clearDraft();
    }
    currentStep.value = 5;
};

const goToBranchStep = () => {
    const hasProgress = method.value === 'by_imei'
        ? pendingItems.value.some(it => it.is_present !== null)
        : pendingItems.value.some(it => Number(it.physical_qty) > 0);
    if (hasProgress) {
        if (!confirm('Pemeriksaan fisik sedang berjalan. Jika Anda mengganti toko, draf pemeriksaan saat ini akan direset. Lanjutkan?')) {
            return;
        }
        clearDraft();
    }
    currentStep.value = 1;
};

// Watchers
watch(selectedBranchId, () => {
    if (!hasCsStep.value) {
        selectedCsUserId.value = authStore.user?.id || null;
        passwordVerified.value = !isStoreAccount.value;
    } else {
        selectedCsUserId.value = null;
        passwordVerified.value = false;
        csPassword.value = '';
        fetchCsUsers();
    }
    selectedBrands.value = [];
    selectedConditions.value = [];
    selectedProductName.value = '';
    selectedProductNames.value = [];
});

watch(() => authStore.user, (u) => {
    if (u) {
        if (!hasCsStep.value) {
            selectedCsUserId.value = u.id;
            passwordVerified.value = !isStoreAccount.value;
        }
        if (!existingDraft.value && !showDraftModal.value) {
            checkSavedDraft();
        }
    }
}, { immediate: true });

// Auto-save draft on any changes during physical inspection
watch([pendingItems, excessItems, generalNotes, photoPreviews], () => {
    saveDraft();
}, { deep: true });

// Physical Calculation
const onPhysicalQtyChange = (item) => {
    const sys = Number(item.system_qty) || 0;
    const phys = Number(item.physical_qty) || 0;
    item.difference = phys - sys;
};

const fillAllMatchingSystem = () => {
    if (method.value !== 'by_unit') return;
    pendingItems.value.forEach(item => {
        item.physical_qty = item.system_qty;
        item.difference = 0;
    });
    toast.success('Jumlah fisik disesuaikan dengan stok sistem.');
};

const markAllPresent = (status) => {
    if (method.value !== 'by_imei') return;
    pendingItems.value.forEach(item => {
        item.is_present = status;
    });
    if (status === true) {
        toast.info('Semua unit ditandai Ada ✅');
    } else if (status === false) {
        toast.info('Semua unit ditandai Tidak Ada ❌');
    } else {
        toast.info('Status checklist direset ke Belum Dipilih ⏳');
    }
};

const summaryStats = computed(() => {
    let sys = 0;
    let phys = 0;
    let missing = 0;
    let unselected = 0;
    let rowExcess = 0;

    if (method.value === 'by_imei') {
        sys = pendingItems.value.length;
        pendingItems.value.forEach(it => {
            if (it.is_present === true) phys++;
            else if (it.is_present === false) missing++;
            else unselected++;
        });
    } else {
        pendingItems.value.forEach(it => {
            const s = Number(it.system_qty) || 0;
            const p = Number(it.physical_qty) || 0;
            sys += s;
            phys += p;
            const diff = p - s;
            if (diff < 0) missing += Math.abs(diff);
            else if (diff > 0) rowExcess += diff;
        });
    }

    const modalExcess = excessItems.value.reduce((sum, e) => sum + (Number(e.quantity) || 1), 0);
    const totalExcess = rowExcess + modalExcess;
    const totalPhysical = phys + modalExcess;

    return {
        totalSystem: sys,
        totalPhysical: totalPhysical,
        totalMissing: missing,
        totalUnselected: unselected,
        totalExcess: totalExcess,
        hasDifference: (missing > 0 || totalExcess > 0)
    };
});

// Step 6: IMEI Filter & Search inside Checklist
const filterImeiStatus = ref('all'); // 'all', 'ada', 'tidak_ada', 'belum_dipilih'
const searchImeiQuery = ref('');

const filteredPendingImeis = computed(() => {
    if (method.value !== 'by_imei') return pendingItems.value;
    let list = pendingItems.value;

    if (filterImeiStatus.value === 'ada') {
        list = list.filter(it => it.is_present === true);
    } else if (filterImeiStatus.value === 'tidak_ada') {
        list = list.filter(it => it.is_present === false);
    } else if (filterImeiStatus.value === 'belum_dipilih') {
        list = list.filter(it => it.is_present === null || it.is_present === undefined);
    }

    if (searchImeiQuery.value.trim()) {
        const q = searchImeiQuery.value.toLowerCase().trim();
        list = list.filter(it =>
            (it.imei && String(it.imei).toLowerCase().includes(q)) ||
            (it.product_name && String(it.product_name).toLowerCase().includes(q)) ||
            (it.storage && String(it.storage).toLowerCase().includes(q)) ||
            (it.distributor && String(it.distributor).toLowerCase().includes(q)) ||
            (it.notes && String(it.notes).toLowerCase().includes(q))
        );
    }
    return list;
});

// Excess Items Management
const addExcessItem = () => {
    if (!newExcess.value.product_name) {
        toast.warning('Nama / Tipe barang lebih wajib diisi.');
        return;
    }

    excessItems.value.push({
        ...newExcess.value,
        id: Date.now()
    });

    newExcess.value = {
        brand: selectedBrands.value[0] || '',
        product_name: '',
        storage: '',
        imei: '',
        quantity: 1,
        notes: ''
    };
    showExcessModal.value = false;
    toast.success('Barang lebih berhasil dicatat.');
};

const removeExcessItem = (index) => {
    excessItems.value.splice(index, 1);
};

// Image Compression Helper (prevents 413 Payload Too Large from multi-MB mobile/iPad photos)
const compressImageToDataUrl = (source, maxDim = 1280, quality = 0.72) => {
    return new Promise((resolve) => {
        const img = new Image();
        img.onload = () => {
            let { width, height } = img;
            if (width > maxDim || height > maxDim) {
                if (width >= height) {
                    height = Math.round((height * maxDim) / width);
                    width = maxDim;
                } else {
                    width = Math.round((width * maxDim) / height);
                    height = maxDim;
                }
            }
            const canvas = document.createElement('canvas');
            canvas.width = width;
            canvas.height = height;
            const ctx = canvas.getContext('2d');
            if (!ctx) {
                resolve(typeof source === 'string' ? source : null);
                return;
            }
            ctx.drawImage(img, 0, 0, width, height);
            resolve(canvas.toDataURL('image/jpeg', quality));
        };
        img.onerror = () => resolve(typeof source === 'string' ? source : null);

        if (typeof source === 'string') {
            img.src = source;
        } else {
            const reader = new FileReader();
            reader.onload = (ev) => { img.src = ev.target.result; };
            reader.onerror = () => resolve(null);
            reader.readAsDataURL(source);
        }
    });
};

// Photo Upload Handling
const handlePhotoSelect = async (e) => {
    const files = Array.from(e.target.files || []);
    if (!files.length) return;

    for (const file of files) {
        if (!file.type.startsWith('image/')) {
            toast.warning('Hanya file gambar yang diperbolehkan.');
            continue;
        }
        const compressed = await compressImageToDataUrl(file);
        if (compressed) {
            photoPreviews.value.push(compressed);
        }
    }
    e.target.value = '';
};

const removePhoto = (index) => {
    photoPreviews.value.splice(index, 1);
};

// Submission & Verification
const handleVerifyAndSubmit = async () => {
    if (!selectedBranchId.value) {
        toast.warning('Pilih toko terlebih dahulu.');
        return;
    }
    if (!selectedCsUserId.value) {
        if (!hasCsStep.value && authStore.user?.id) {
            selectedCsUserId.value = authStore.user.id;
            passwordVerified.value = !isStoreAccount.value;
        } else {
            toast.warning('Pilih akun CS penanggung jawab SO.');
            return;
        }
    }
    if (pendingItems.value.length === 0 && excessItems.value.length === 0) {
        toast.warning('Tidak ada barang yang diperiksa.');
        return;
    }

    if (method.value === 'by_imei' && summaryStats.value.totalUnselected > 0) {
        const confirmMsg = `Terdapat ${summaryStats.value.totalUnselected} unit IMEI yang statusnya Belum Dipilih (belum diperiksa Ada / Tidak Ada).\n\nApakah unit yang belum dipilih dianggap Tidak Ada dan ingin melanjutkan simpan?`;
        if (!confirm(confirmMsg)) {
            return;
        }
    }

    if (isStoreAccount.value && (!passwordVerified.value || !csPassword.value)) {
        passwordVerified.value = false;
        csPassword.value = '';
        passwordModalMode.value = 'password';
        passwordModalError.value = '';
        showPasswordModal.value = true;
        return;
    }

    await submitOpname();
};

const submitOpname = async () => {
    submitting.value = true;
    try {
        // Compress any oversized draft data-URL photos before submitting
        const optimizedPhotos = await Promise.all(
            (photoPreviews.value || []).map(async (p) => {
                if (typeof p === 'string' && p.startsWith('data:image/') && p.length > 450000) {
                    return (await compressImageToDataUrl(p)) || p;
                }
                return p;
            })
        );

        const payload = {
            branch_id: Number(selectedBranchId.value),
            cs_user_id: Number(selectedCsUserId.value),
            category_type: categoryType.value,
            method: method.value,
            brand: selectedBrands.value.length > 0 ? selectedBrands.value.join(', ') : null,
            product_type: selectedProductNames.value.length > 0 ? (selectedProductNames.value.length === (filteredAvailableTypes.value || []).length ? 'Semua Tipe' : selectedProductNames.value.join(', ')) : (selectedProductName.value ? String(selectedProductName.value) : null),
            items: pendingItems.value.map(it => ({
                product_id: it.product_id ? Number(it.product_id) : null,
                product_detail_id: it.product_detail_id ? Number(it.product_detail_id) : null,
                product_name: it.product_name !== null && it.product_name !== undefined ? String(it.product_name) : null,
                brand: it.brand !== null && it.brand !== undefined ? String(it.brand) : null,
                storage: it.storage !== null && it.storage !== undefined ? String(it.storage) : null,
                condition: it.condition !== null && it.condition !== undefined ? String(it.condition) : null,
                imei: it.imei !== null && it.imei !== undefined ? String(it.imei) : null,
                system_qty: Number(it.system_qty) || 0,
                physical_qty: Number(it.physical_qty) || 0,
                is_present: Boolean(it.is_present),
                notes: it.notes ? String(it.notes) : null
            })),
            excess_items: excessItems.value,
            photos: optimizedPhotos,
            notes: generalNotes.value,
            password: csPassword.value || undefined,
            is_re_opname: isReOpnameMode.value,
            replace_opname_id: reOpnameId.value || undefined,
        };

        const res = await axios.post('/inventory/opname/submit', payload, { timeout: 120000 });

        if (res.data.success) {
            const wasReOpname = isReOpnameMode.value;
            clearDraft();
            isReOpnameMode.value = false;
            reOpnameId.value = null;
            toast.success(wasReOpname ? 'Hasil Stok Opname berhasil diperbarui!' : 'Stok Opname berhasil disimpan!');
            router.push('/inventory/opname/history');
        } else {
            toast.error(res.data.message || 'Gagal menyimpan stok opname.');
        }
    } catch (err) {
        console.error('Error submitting stock opname:', err);
        let errMsg = err.response?.data?.message;
        if (!errMsg) {
            if (err.response?.status === 413) {
                errMsg = 'Ukuran foto atau data terlalu besar. Kurangi jumlah foto lalu coba lagi.';
            } else if (err.code === 'ECONNABORTED') {
                errMsg = 'Waktu pengiriman habis (timeout). Silakan coba simpan ulang.';
            } else {
                errMsg = 'Gagal menyimpan stok opname.';
            }
        }
        toast.error(errMsg);
        if (isStoreAccount.value && (errMsg.toLowerCase().includes('password') || errMsg.toLowerCase().includes('sandi') || errMsg.toLowerCase().includes('verifikasi'))) {
            passwordVerified.value = false;
            csPassword.value = '';
            passwordModalError.value = errMsg;
            passwordModalMode.value = 'password';
            showPasswordModal.value = true;
        }
    } finally {
        submitting.value = false;
    }
};

onMounted(async () => {
    window.addEventListener('beforeunload', onBeforeUnload);
    if (!authStore.user && typeof authStore.fetchUser === 'function') {
        try {
            await authStore.fetchUser();
        } catch (e) {}
    }
    await fetchBranches();
    if (!hasCsStep.value) {
        selectedCsUserId.value = authStore.user?.id;
        passwordVerified.value = !isStoreAccount.value;
    } else if (selectedBranchId.value) {
        await fetchCsUsers();
    }

    if (route.query.re_opname_id) {
        reOpnameId.value = Number(route.query.re_opname_id);
        isReOpnameMode.value = true;
        if (route.query.branch_id) {
            selectedBranchId.value = Number(route.query.branch_id);
        }
        if (route.query.category_type) {
            categoryType.value = route.query.category_type;
        }
        if (route.query.method) {
            method.value = route.query.method;
        }
        if (route.query.brand) {
            selectedBrands.value = String(route.query.brand).split(',').map(s => s.trim()).filter(Boolean);
        }
        if (route.query.product_type) {
            selectedProductName.value = String(route.query.product_type);
            selectedProductNames.value = String(route.query.product_type).split(',').map(s => s.trim()).filter(Boolean);
        }
        await startReOpnameMode(reOpnameId.value);
    } else {
        checkSavedDraft();
    }
});

onUnmounted(() => {
    window.removeEventListener('beforeunload', onBeforeUnload);
    clearTimeout(saveDraftTimeout);
});
</script>

<template>
    <div class="space-y-5 sm:space-y-6 pb-12 sm:pb-8 max-w-7xl mx-auto px-2 sm:px-4">
        <!-- Top AI Header Bar -->
        <div class="relative overflow-hidden rounded-2xl sm:rounded-3xl bg-gradient-to-r from-surface-900 via-surface-850 to-surface-900 border border-emerald-500/20 p-4 sm:p-6 shadow-xl shadow-black/20">
            <div class="absolute -right-16 -top-16 w-60 h-60 bg-emerald-500/10 rounded-full blur-3xl pointer-events-none"></div>
            <div class="absolute -left-16 -bottom-16 w-60 h-60 bg-teal-500/10 rounded-full blur-3xl pointer-events-none"></div>

            <div class="relative z-10 flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
                <div>
                    <div class="flex items-center gap-2 mb-2 flex-wrap">
                        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-[11px] font-black bg-gradient-to-r from-emerald-500/15 to-teal-500/15 border border-emerald-500/30 text-emerald-400 shadow-sm backdrop-blur-md">
                            <Sparkles :size="13" class="text-emerald-400 animate-pulse" />
                            <span>KASARA AI • Smart Stock Opname</span>
                        </span>
                        <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-amber-500/15 text-amber-300 border border-amber-500/30">
                            Mode Harian (Reset 05:00 AM)
                        </span>
                    </div>

                    <div class="flex items-center gap-2.5">
                        <button @click="router.back()" class="p-2 rounded-xl text-surface-400 hover:text-text-primary hover:bg-surface-800 transition-colors cursor-pointer">
                            <ArrowLeft :size="20" />
                        </button>
                        <h1 class="text-xl sm:text-2xl font-black text-neutral-900 dark:text-white tracking-tight">
                            Pemeriksaan Fisik Stok Toko
                        </h1>
                    </div>
                    <p class="text-surface-400 text-xs sm:text-sm mt-1 ml-10">
                        Pencatatan real-time audit fisik unit HP & aksesoris di cabang toko.
                    </p>
                </div>

                <div class="flex items-center gap-2 w-full md:w-auto">
                    <router-link to="/inventory/opname/history"
                        class="flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl border border-surface-700 bg-surface-800/80 hover:bg-surface-700 text-xs sm:text-sm font-bold text-neutral-900 dark:text-white hover:border-emerald-500 transition-all shadow-sm w-full md:w-auto">
                        <History :size="16" class="text-emerald-400" />
                        <span>Riwayat / History SO</span>
                    </router-link>
                </div>
            </div>
        </div>

        <!-- AI PIPELINE STEPPER -->
        <!-- Desktop / Tablet View (Horizontal Node Stepper) -->
        <div class="hidden sm:block bg-surface-900/90 dark:bg-surface-900/90 backdrop-blur-xl rounded-2xl sm:rounded-3xl p-4 border border-surface-750 shadow-lg">
            <div class="flex items-center justify-between relative px-4 max-w-4xl mx-auto">
                <div v-for="(s, sIdx) in activeSteps" :key="s.step" class="z-10 flex flex-col items-center gap-2 flex-1 group">
                    <button type="button" @click="goToStep(s.step)"
                        class="w-10 h-10 rounded-2xl flex items-center justify-center font-black transition-all cursor-pointer text-xs relative"
                        :class="currentStep === s.step
                            ? 'bg-gradient-to-tr from-emerald-600 to-teal-500 text-white shadow-lg shadow-emerald-500/30 ring-4 ring-emerald-500/25 scale-110'
                            : s.step < currentStep
                            ? 'bg-emerald-500/20 text-emerald-400 border border-emerald-500/40 hover:bg-emerald-500/30'
                            : 'bg-surface-800 text-surface-500 border border-surface-700/60 opacity-60'">
                        <CheckCircle2 v-if="s.step < currentStep" :size="18" class="text-emerald-400" />
                        <span v-else>{{ sIdx + 1 }}</span>
                    </button>
                    <span class="text-[11px] font-black uppercase tracking-wider text-center truncate max-w-[110px]"
                        :class="currentStep === s.step ? 'text-emerald-400 font-extrabold' : 'text-surface-400'">
                        {{ s.label }}
                    </span>
                </div>
                <!-- Connected Glow Line -->
                <div class="absolute left-10 right-10 top-5 -translate-y-1/2 h-1 -z-0 bg-surface-800 rounded-full overflow-hidden">
                    <div class="h-full bg-gradient-to-r from-emerald-500 via-teal-400 to-emerald-400 transition-all duration-500 shadow-sm shadow-emerald-500"
                        :style="{ width: progressPercentage + '%' }"></div>
                </div>
            </div>
        </div>

        <!-- Mobile View (Compact AI Pill Stepper) -->
        <div class="block sm:hidden bg-surface-900/95 backdrop-blur-xl rounded-2xl p-3 border border-surface-800 shadow-lg space-y-2">
            <div class="flex items-center justify-between text-xs">
                <div class="flex items-center gap-2">
                    <span class="w-6 h-6 rounded-lg bg-emerald-500/20 text-emerald-400 flex items-center justify-center font-black text-[11px] border border-emerald-500/30">
                        {{ currentStepIndex + 1 }}
                    </span>
                    <span class="font-bold text-white text-xs tracking-tight">
                        {{ currentStepMeta.label }}
                    </span>
                </div>
                <span class="text-[10px] font-mono font-bold text-emerald-400">
                    Langkah {{ currentStepIndex + 1 }} / {{ activeSteps.length }}
                </span>
            </div>
            <!-- Progress Line -->
            <div class="w-full bg-surface-800 h-1.5 rounded-full overflow-hidden">
                <div class="h-full bg-gradient-to-r from-emerald-500 to-teal-400 transition-all duration-300"
                    :style="{ width: progressPercentage + '%' }"></div>
            </div>
        </div>

        <!-- ========================================== -->
        <!-- STEP 1: PILIH TOKO                         -->
        <!-- ========================================== -->
        <div v-if="currentStep === 1" class="flex items-center justify-center py-2 sm:py-6">
            <div class="w-full max-w-2xl bg-gradient-to-b from-surface-850 to-surface-900 rounded-3xl border border-surface-750 p-5 sm:p-10 shadow-2xl relative overflow-hidden">
                <div class="absolute -top-24 -right-24 w-72 h-72 bg-emerald-500/10 rounded-full blur-3xl pointer-events-none"></div>

                <div class="relative z-10">
                    <div class="w-16 h-16 sm:w-20 sm:h-20 bg-gradient-to-br from-emerald-500/20 to-teal-500/10 border border-emerald-500/30 rounded-3xl flex items-center justify-center mb-5 mx-auto ring-8 ring-emerald-500/10 shadow-lg shadow-emerald-500/10">
                        <Building2 class="text-emerald-400" :size="36" stroke-width="2.5" />
                    </div>

                    <h2 class="text-xl sm:text-3xl font-black text-neutral-900 dark:text-white text-center mb-2">
                        1. Pilih Toko / Cabang
                    </h2>
                    <p class="text-surface-400 text-center mb-6 font-medium text-xs sm:text-sm max-w-md mx-auto">
                        Pilih lokasi cabang toko tempat pemeriksaan stok fisik akan dilakukan.
                    </p>

                    <div class="space-y-4">
                        <!-- List Header -->
                        <div class="flex items-center justify-between px-1">
                            <label class="block text-xs font-black text-surface-400 uppercase tracking-widest">
                                Daftar Cabang Toko
                            </label>
                            <span class="text-xs text-emerald-400 font-bold font-mono">
                                {{ filteredBranches.length }} cabang
                            </span>
                        </div>

                        <!-- Search Input -->
                        <div class="relative">
                            <input v-model="searchBranch" type="text" placeholder="Cari nama toko atau kode cabang..."
                                class="w-full px-4 py-3 pl-10 text-xs sm:text-sm rounded-xl bg-surface-800/80 border border-surface-700 text-text-primary placeholder:text-surface-500 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20 focus:outline-none transition-all" />
                            <Search :size="16" class="absolute left-3.5 top-1/2 -translate-y-1/2 text-surface-400" />
                        </div>

                        <!-- Grid of Branches -->
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 max-h-[340px] overflow-y-auto pr-1 custom-scrollbar">
                            <div v-if="loadingBranches" class="col-span-full py-10 text-center text-surface-400 text-xs flex items-center justify-center gap-2">
                                <RefreshCw :size="16" class="animate-spin text-emerald-500" />
                                <span>Memuat daftar toko...</span>
                            </div>
                            <div v-else-if="filteredBranches.length === 0" class="col-span-full py-10 text-center text-surface-400 text-xs">
                                Tidak ada toko yang sesuai pencarian.
                            </div>
                            <button v-for="b in filteredBranches" :key="b.id"
                                type="button"
                                @click="selectedBranchId = b.id"
                                @dblclick="proceedFromStep1"
                                class="w-full p-3.5 sm:p-4 rounded-2xl border-2 transition-all flex items-center justify-between gap-3 relative overflow-hidden group cursor-pointer text-left"
                                :class="selectedBranchId === b.id
                                    ? 'border-emerald-500 bg-emerald-500/10 shadow-lg shadow-emerald-500/10 ring-2 ring-emerald-500/30'
                                    : 'border-surface-750 bg-surface-800/70 hover:border-surface-600 hover:bg-surface-800'">
                                <div class="flex items-center gap-3 min-w-0 pr-6">
                                    <div class="w-10 h-10 sm:w-11 sm:h-11 shrink-0 rounded-xl bg-surface-700/80 flex items-center justify-center font-black text-xs text-text-primary border border-surface-600">
                                        {{ b.code ? b.code.substring(0, 3).toUpperCase() : getInitials(b.name) }}
                                    </div>
                                    <div class="flex flex-col items-start truncate min-w-0">
                                        <span class="font-black text-xs sm:text-sm truncate w-full"
                                            :class="selectedBranchId === b.id ? 'text-primary-600 dark:text-emerald-400' : 'text-neutral-900 dark:text-white'">
                                            {{ b.name }}
                                        </span>
                                        <span class="text-[10px] sm:text-xs font-semibold text-surface-400 truncate w-full mt-0.5 font-mono">
                                            Kode: {{ b.code || '-' }}
                                        </span>
                                    </div>
                                </div>
                                <div class="w-5 h-5 shrink-0 rounded-full border-2 flex items-center justify-center transition-all absolute top-1/2 -translate-y-1/2 right-4"
                                    :class="selectedBranchId === b.id ? 'border-emerald-500 bg-emerald-500' : 'border-surface-600 bg-surface-800'">
                                    <div v-if="selectedBranchId === b.id" class="w-2 h-2 rounded-full bg-white"></div>
                                </div>
                            </button>
                        </div>
                    </div>

                    <!-- Continue Button -->
                    <button type="button" @click="proceedFromStep1"
                        :disabled="!selectedBranchId"
                        class="w-full mt-7 h-12 sm:h-14 bg-gradient-to-r from-emerald-600 to-teal-500 hover:from-emerald-500 hover:to-teal-400 disabled:opacity-50 text-white rounded-2xl font-black text-sm sm:text-base shadow-xl shadow-emerald-500/25 transition-all flex items-center justify-center gap-3 cursor-pointer">
                        <span>{{ hasCsStep ? 'Lanjutkan ke Pilih CS' : 'Lanjut Pilih Kategori' }}</span>
                        <ArrowRight :size="20" stroke-width="2.5" />
                    </button>
                </div>
            </div>
        </div>

        <!-- ========================================== -->
        <!-- STEP 2: PILIH CS                           -->
        <!-- ========================================== -->
        <div v-else-if="currentStep === 2 && hasCsStep" class="flex items-center justify-center py-2 sm:py-6">
            <div class="w-full max-w-2xl bg-gradient-to-b from-surface-850 to-surface-900 rounded-3xl border border-surface-750 p-5 sm:p-10 shadow-2xl relative overflow-hidden">
                <div class="absolute -top-24 -right-24 w-72 h-72 bg-emerald-500/10 rounded-full blur-3xl pointer-events-none"></div>

                <div class="relative z-10">
                    <!-- Selected Branch Banner -->
                    <div class="mb-5 p-3.5 rounded-2xl bg-emerald-500/10 border border-emerald-500/30 flex items-center justify-between gap-3">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <Building2 :size="18" class="text-emerald-400 shrink-0" />
                            <div class="truncate text-xs">
                                <span class="text-surface-400">Toko:</span>
                                <strong class="text-white ml-1 font-black">{{ activeBranch?.name || 'Cabang Terpilih' }}</strong>
                                <span v-if="activeBranch?.code" class="ml-1.5 px-1.5 py-0.2 rounded text-[10px] bg-emerald-950/80 text-emerald-300 font-mono border border-emerald-500/30">
                                    {{ activeBranch.code }}
                                </span>
                            </div>
                        </div>
                        <button type="button" @click="currentStep = 1"
                            class="text-xs font-bold text-emerald-400 hover:underline shrink-0 flex items-center gap-1 cursor-pointer">
                            <ArrowLeft :size="13" />
                            <span>Ganti Toko</span>
                        </button>
                    </div>

                    <div class="w-16 h-16 sm:w-20 sm:h-20 bg-gradient-to-br from-emerald-500/20 to-teal-500/10 border border-emerald-500/30 rounded-3xl flex items-center justify-center mb-5 mx-auto ring-8 ring-emerald-500/10 shadow-lg shadow-emerald-500/10">
                        <Shield class="text-emerald-400" :size="36" stroke-width="2.5" />
                    </div>

                    <h2 class="text-xl sm:text-3xl font-black text-neutral-900 dark:text-white text-center mb-2">
                        2. Pilih Akun CS Pelaksana
                    </h2>
                    <p class="text-surface-400 text-center mb-6 font-medium text-xs sm:text-sm max-w-md mx-auto">
                        Pilih staf Customer Service yang bertugas atau bertanggung jawab pada SO ini.
                    </p>

                    <!-- Self-Audit Option for Leader / Audit / Admin -->
                    <div v-if="isLeaderOrAudit || isPrivilegedRole" class="mb-4 p-3.5 rounded-2xl border-2 transition-all flex items-center justify-between gap-3 cursor-pointer"
                        :class="selectedCsUserId === authStore.user?.id ? 'border-primary-600 bg-primary-500/15 ring-2 ring-primary-500/30' : 'border-surface-750 bg-surface-800/70'"
                        @click="selectedCsUserId = authStore.user?.id; passwordVerified = true">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-full bg-primary-900/60 text-primary-300 flex items-center justify-center font-black text-xs border border-primary-500/40">
                                <ShieldCheck :size="20" />
                            </div>
                            <div>
                                <div class="text-xs font-bold text-neutral-900 dark:text-white flex items-center gap-1.5">
                                    <span>{{ authStore.user?.name || authStore.userName }} (Saya Sendiri)</span>
                                    <span class="text-[10px] px-2 py-0.5 rounded-full bg-primary-800 text-primary-200 font-bold uppercase border border-primary-600/40">
                                        {{ isAudit ? 'Audit' : isLeader ? 'Leader' : 'Admin' }}
                                    </span>
                                </div>
                                <div class="text-[11px] text-surface-400">Audit stok atas nama sendiri tanpa verifikasi password CS</div>
                            </div>
                        </div>
                        <div class="w-5 h-5 shrink-0 rounded-full border-2 flex items-center justify-center"
                            :class="selectedCsUserId === authStore.user?.id ? 'border-primary-600 bg-primary-600' : 'border-surface-600 bg-surface-800'">
                            <div v-if="selectedCsUserId === authStore.user?.id" class="w-2 h-2 rounded-full bg-white"></div>
                        </div>
                    </div>

                    <div class="space-y-4">
                        <!-- List Header -->
                        <div class="flex items-center justify-between px-1">
                            <label class="block text-xs font-black text-surface-400 uppercase tracking-widest">
                                Daftar CS di {{ activeBranch?.name || 'Toko' }}
                            </label>
                            <span class="text-xs text-emerald-400 font-bold font-mono">
                                {{ filteredCsUsers.length }} akun
                            </span>
                        </div>

                        <!-- Search Input -->
                        <div class="relative">
                            <input v-model="searchCs" type="text" placeholder="Cari nama CS..."
                                class="w-full px-4 py-3 pl-10 text-xs sm:text-sm rounded-xl bg-surface-800/80 border border-surface-700 text-text-primary placeholder:text-surface-500 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20 focus:outline-none transition-all" />
                            <Search :size="16" class="absolute left-3.5 top-1/2 -translate-y-1/2 text-surface-400" />
                        </div>

                        <!-- Grid of CS Accounts -->
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 max-h-[340px] overflow-y-auto pr-1 custom-scrollbar">
                            <div v-if="loadingCs" class="col-span-full py-10 text-center text-surface-400 text-xs flex items-center justify-center gap-2">
                                <RefreshCw :size="16" class="animate-spin text-emerald-500" />
                                <span>Memuat daftar akun CS...</span>
                            </div>
                            <div v-else-if="filteredCsUsers.length === 0" class="col-span-full py-10 text-center text-surface-400 text-xs">
                                Tidak ada akun CS di cabang ini.
                            </div>
                            <button v-for="u in filteredCsUsers" :key="u.id"
                                type="button"
                                @click="selectedCsUserId = u.id; passwordVerified = (isCsLogin && authStore.user?.id === u.id); csPassword = ''"
                                @dblclick="proceedFromStep2"
                                class="w-full p-3.5 sm:p-4 rounded-2xl border-2 transition-all flex items-center justify-between gap-3 relative overflow-hidden group cursor-pointer text-left"
                                :class="selectedCsUserId === u.id
                                    ? 'border-emerald-500 bg-emerald-500/10 shadow-lg shadow-emerald-500/10 ring-2 ring-emerald-500/30'
                                    : 'border-surface-750 bg-surface-800/70 hover:border-surface-600 hover:bg-surface-800'">
                                <div class="flex items-center gap-3 min-w-0 pr-6">
                                    <div class="w-10 h-10 sm:w-12 sm:h-12 shrink-0 rounded-full bg-surface-700 flex items-center justify-center overflow-hidden border border-surface-600">
                                        <img v-if="getCsPhotoUrl(u)" :src="getCsPhotoUrl(u)" class="w-full h-full object-cover" alt="Profile"
                                            @error="(e) => e.target.style.display='none'" />
                                        <span class="text-xs sm:text-sm font-black text-surface-300">{{ getInitials(u.name) }}</span>
                                    </div>
                                    <div class="flex flex-col items-start truncate min-w-0 flex-1">
                                        <span class="font-black text-xs sm:text-sm truncate w-full"
                                            :class="selectedCsUserId === u.id ? 'text-primary-600 dark:text-emerald-400' : 'text-neutral-900 dark:text-white'">
                                            {{ u.name }}
                                        </span>
                                        <span class="text-[10px] sm:text-xs font-semibold text-surface-400 truncate w-full mt-0.5">
                                            {{ u.created_by ? 'by ' + (u.created_by.full_name || u.created_by.name) : '@' + (u.username || 'cs') }}
                                        </span>
                                    </div>
                                </div>
                                <div class="w-5 h-5 shrink-0 rounded-full border-2 flex items-center justify-center transition-all absolute top-1/2 -translate-y-1/2 right-4"
                                    :class="selectedCsUserId === u.id ? 'border-emerald-500 bg-emerald-500' : 'border-surface-600 bg-surface-800'">
                                    <div v-if="selectedCsUserId === u.id" class="w-2 h-2 rounded-full bg-white"></div>
                                </div>
                            </button>
                        </div>
                    </div>

                    <!-- Action Buttons -->
                    <div class="flex items-center gap-3 mt-7">
                        <button type="button" @click="currentStep = 1"
                            class="px-5 h-12 sm:h-14 rounded-2xl border border-surface-700 font-bold text-xs sm:text-sm text-surface-400 hover:text-white hover:bg-surface-800 transition-all flex items-center justify-center gap-2 cursor-pointer">
                            <ArrowLeft :size="16" />
                            <span>Kembali</span>
                        </button>
                        <button type="button" @click="proceedFromStep2"
                            :disabled="!selectedCsUserId"
                            class="flex-1 h-12 sm:h-14 bg-gradient-to-r from-emerald-600 to-teal-500 hover:from-emerald-500 hover:to-teal-400 disabled:opacity-50 text-white rounded-2xl font-black text-sm sm:text-base shadow-xl shadow-emerald-500/25 transition-all flex items-center justify-center gap-3 cursor-pointer">
                            <span>Lanjut Pilih Kategori</span>
                            <ArrowRight :size="20" stroke-width="2.5" />
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- ========================================== -->
        <!-- STEP 3: PILIH HP / NON-HP                  -->
        <!-- ========================================== -->
        <div v-else-if="currentStep === 3" class="flex items-center justify-center py-2 sm:py-6">
            <div class="w-full max-w-2xl bg-gradient-to-b from-surface-850 to-surface-900 rounded-3xl border border-surface-750 p-5 sm:p-10 shadow-2xl relative overflow-hidden">
                <div class="absolute -top-24 -right-24 w-72 h-72 bg-emerald-500/10 rounded-full blur-3xl pointer-events-none"></div>

                <div class="relative z-10">
                    <!-- Context Pill -->
                    <div class="mb-5 p-3 rounded-2xl bg-surface-800/80 border border-surface-700 flex items-center justify-between text-xs">
                        <div class="truncate">
                            <span class="text-surface-400">Toko:</span>
                            <strong class="text-white ml-1 font-bold">{{ activeBranch?.name }}</strong>
                            <span class="mx-2 text-surface-600">•</span>
                            <span class="text-surface-400">{{ hasCsStep ? 'CS:' : 'Pelaksana:' }}</span>
                            <strong class="text-white ml-1 font-bold">{{ activeCsUser?.name }}</strong>
                        </div>
                        <button v-if="hasCsStep" type="button" @click="currentStep = 2" class="text-emerald-400 font-bold hover:underline cursor-pointer">
                            Ganti CS
                        </button>
                    </div>

                    <div class="w-16 h-16 sm:w-20 sm:h-20 bg-gradient-to-br from-emerald-500/20 to-teal-500/10 border border-emerald-500/30 rounded-3xl flex items-center justify-center mb-5 mx-auto ring-8 ring-emerald-500/10 shadow-lg shadow-emerald-500/10">
                        <Smartphone class="text-emerald-400" :size="36" stroke-width="2.5" />
                    </div>

                    <h2 class="text-xl sm:text-3xl font-black text-neutral-900 dark:text-white text-center mb-2">
                        {{ currentStepIndex + 1 }}. Pilih Kategori Barang
                    </h2>
                    <p class="text-surface-400 text-center mb-7 font-medium text-xs sm:text-sm max-w-md mx-auto">
                        Pilih jenis barang yang akan diperiksa stok fisiknya di toko hari ini.
                    </p>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <!-- Card HP -->
                        <button type="button" @click="selectCategory('hp')"
                            class="p-5 sm:p-6 rounded-3xl border-2 transition-all flex flex-col items-center text-center gap-3 group cursor-pointer text-left relative overflow-hidden"
                            :class="categoryType === 'hp'
                                ? 'border-emerald-500 bg-emerald-500/10 shadow-xl shadow-emerald-500/10 ring-2 ring-emerald-500/30'
                                : 'border-surface-750 bg-surface-800/70 hover:border-emerald-500/50 hover:bg-surface-800'">
                            <div class="w-16 h-16 rounded-2xl bg-emerald-500/20 text-emerald-400 flex items-center justify-center group-hover:scale-110 transition-transform border border-emerald-500/30 shadow-md">
                                <Smartphone :size="30" />
                            </div>
                            <div>
                                <span class="text-[10px] font-black uppercase tracking-wider px-2.5 py-0.5 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-500/30">
                                    Ber-Nomor IMEI
                                </span>
                                <h3 class="text-base sm:text-lg font-black text-neutral-900 dark:text-white mt-2 group-hover:text-emerald-400 transition-colors">
                                    HP (Smartphone)
                                </h3>
                                <p class="text-xs text-surface-400 mt-1">
                                    iPhone, Samsung, Xiaomi, Vivo, Oppo, Infinix, dll.
                                </p>
                            </div>
                            <div class="mt-2 text-xs font-bold text-emerald-400 flex items-center gap-1 group-hover:translate-x-1 transition-transform">
                                <span>Pilih HP</span>
                                <ArrowRight :size="14" />
                            </div>
                        </button>

                        <!-- Card Non-HP -->
                        <button type="button" @click="selectCategory('non_hp')"
                            class="p-5 sm:p-6 rounded-3xl border-2 transition-all flex flex-col items-center text-center gap-3 group cursor-pointer text-left relative overflow-hidden"
                            :class="categoryType === 'non_hp'
                                ? 'border-emerald-500 bg-emerald-500/10 shadow-xl shadow-emerald-500/10 ring-2 ring-emerald-500/30'
                                : 'border-surface-750 bg-surface-800/70 hover:border-emerald-500/50 hover:bg-surface-800'">
                            <div class="w-16 h-16 rounded-2xl bg-teal-500/20 text-teal-400 flex items-center justify-center group-hover:scale-110 transition-transform border border-teal-500/30 shadow-md">
                                <Package :size="30" />
                            </div>
                            <div>
                                <span class="text-[10px] font-black uppercase tracking-wider px-2.5 py-0.5 rounded-full bg-teal-500/20 text-teal-300 border border-teal-500/30">
                                    Tanpa IMEI
                                </span>
                                <h3 class="text-base sm:text-lg font-black text-neutral-900 dark:text-white mt-2 group-hover:text-teal-400 transition-colors">
                                    Non-HP / Aksesoris
                                </h3>
                                <p class="text-xs text-surface-400 mt-1">
                                    Charger, kabel data, casing, TWS, tempered glass, dll.
                                </p>
                            </div>
                            <div class="mt-2 text-xs font-bold text-teal-400 flex items-center gap-1 group-hover:translate-x-1 transition-transform">
                                <span>Pilih Non-HP</span>
                                <ArrowRight :size="14" />
                            </div>
                        </button>
                    </div>

                    <!-- Back Button -->
                    <div class="flex items-center justify-start mt-7">
                        <button type="button" @click="currentStep = hasCsStep ? 2 : 1"
                            class="px-5 h-12 rounded-2xl border border-surface-700 font-bold text-xs sm:text-sm text-surface-400 hover:text-white hover:bg-surface-800 transition-all flex items-center gap-2 cursor-pointer">
                            <ArrowLeft :size="16" />
                            <span>{{ hasCsStep ? 'Kembali ke Pilih CS' : 'Kembali ke Pilih Toko' }}</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- ========================================== -->
        <!-- STEP 4: PILIH SO BY UNIT / SO BY IMEI      -->
        <!-- ========================================== -->
        <div v-else-if="currentStep === 4" class="flex items-center justify-center py-2 sm:py-6">
            <div class="w-full max-w-2xl bg-gradient-to-b from-surface-850 to-surface-900 rounded-3xl border border-surface-750 p-5 sm:p-10 shadow-2xl relative overflow-hidden">
                <div class="absolute -top-24 -right-24 w-72 h-72 bg-emerald-500/10 rounded-full blur-3xl pointer-events-none"></div>

                <div class="relative z-10">
                    <!-- Context Pill -->
                    <div class="mb-5 p-3 rounded-2xl bg-surface-800/80 border border-surface-700 flex items-center justify-between text-xs">
                        <div class="truncate">
                            <span class="text-surface-400">Toko:</span>
                            <strong class="text-white ml-1 font-bold">{{ activeBranch?.name }}</strong>
                            <span class="mx-2 text-surface-600">•</span>
                            <span class="text-surface-400">Kategori:</span>
                            <strong class="text-emerald-400 ml-1 font-bold">HP (Smartphone)</strong>
                        </div>
                        <button type="button" @click="currentStep = 3" class="text-emerald-400 font-bold hover:underline cursor-pointer">
                            Ganti Kategori
                        </button>
                    </div>

                    <div class="w-16 h-16 sm:w-20 sm:h-20 bg-gradient-to-br from-emerald-500/20 to-teal-500/10 border border-emerald-500/30 rounded-3xl flex items-center justify-center mb-5 mx-auto ring-8 ring-emerald-500/10 shadow-lg shadow-emerald-500/10">
                        <Layers class="text-emerald-400" :size="36" stroke-width="2.5" />
                    </div>

                    <h2 class="text-xl sm:text-3xl font-black text-neutral-900 dark:text-white text-center mb-2">
                        {{ currentStepIndex + 1 }}. Pilih Metode Stok Opname
                    </h2>
                    <p class="text-surface-400 text-center mb-7 font-medium text-xs sm:text-sm max-w-md mx-auto">
                        Pilih cara pemeriksaan unit smartphone yang tersedia di toko.
                    </p>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <!-- SO by Unit -->
                        <button type="button" @click="selectMethod('by_unit')"
                            class="p-5 sm:p-6 rounded-3xl border-2 transition-all flex flex-col items-center text-center gap-3 group cursor-pointer text-left relative overflow-hidden"
                            :class="method === 'by_unit'
                                ? 'border-emerald-500 bg-emerald-500/10 shadow-xl shadow-emerald-500/10 ring-2 ring-emerald-500/30'
                                : 'border-surface-750 bg-surface-800/70 hover:border-emerald-500/50 hover:bg-surface-800'">
                            <div class="w-16 h-16 rounded-2xl bg-emerald-500/20 text-emerald-400 flex items-center justify-center group-hover:scale-110 transition-transform border border-emerald-500/30 shadow-md">
                                <Layers :size="30" />
                            </div>
                            <div>
                                <span class="text-[10px] font-black uppercase tracking-wider px-2.5 py-0.5 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-500/30">
                                    Hitung Kuantitas
                                </span>
                                <h3 class="text-base sm:text-lg font-black text-neutral-900 dark:text-white mt-2 group-hover:text-emerald-400 transition-colors">
                                    SO by Unit
                                </h3>
                                <p class="text-xs text-surface-400 mt-1">
                                    Hitung total unit fisik berdasarkan brand, tipe, dan kondisi (Baru / Second).
                                </p>
                            </div>
                            <div class="mt-2 text-xs font-bold text-emerald-400 flex items-center gap-1 group-hover:translate-x-1 transition-transform">
                                <span>Pilih SO by Unit</span>
                                <ArrowRight :size="14" />
                            </div>
                        </button>

                        <!-- SO by IMEI -->
                        <button type="button" @click="selectMethod('by_imei')"
                            class="p-5 sm:p-6 rounded-3xl border-2 transition-all flex flex-col items-center text-center gap-3 group cursor-pointer text-left relative overflow-hidden"
                            :class="method === 'by_imei'
                                ? 'border-emerald-500 bg-emerald-500/10 shadow-xl shadow-emerald-500/10 ring-2 ring-emerald-500/30'
                                : 'border-surface-750 bg-surface-800/70 hover:border-emerald-500/50 hover:bg-surface-800'">
                            <div class="w-16 h-16 rounded-2xl bg-teal-500/20 text-teal-400 flex items-center justify-center group-hover:scale-110 transition-transform border border-teal-500/30 shadow-md">
                                <QrCode :size="30" />
                            </div>
                            <div>
                                <span class="text-[10px] font-black uppercase tracking-wider px-2.5 py-0.5 rounded-full bg-teal-500/20 text-teal-300 border border-teal-500/30">
                                    Checklist Seri
                                </span>
                                <h3 class="text-base sm:text-lg font-black text-neutral-900 dark:text-white mt-2 group-hover:text-teal-400 transition-colors">
                                    SO by IMEI
                                </h3>
                                <p class="text-xs text-surface-400 mt-1">
                                    Pilih tipe HP lalu periksa dan checklist nomor IMEI fisik satu per satu.
                                </p>
                            </div>
                            <div class="mt-2 text-xs font-bold text-teal-400 flex items-center gap-1 group-hover:translate-x-1 transition-transform">
                                <span>Pilih SO by IMEI</span>
                                <ArrowRight :size="14" />
                            </div>
                        </button>
                    </div>

                    <!-- Back Button -->
                    <div class="flex items-center justify-start mt-7">
                        <button type="button" @click="currentStep = 3"
                            class="px-5 h-12 rounded-2xl border border-surface-700 font-bold text-xs sm:text-sm text-surface-400 hover:text-white hover:bg-surface-800 transition-all flex items-center gap-2 cursor-pointer">
                            <ArrowLeft :size="16" />
                            <span>Kembali ke Kategori</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- ========================================== -->
        <!-- STEP 5A: PILIH BRAND & KONDISI (BY UNIT)   -->
        <!-- ========================================== -->
        <div v-else-if="currentStep === 5 && method === 'by_unit'" class="flex items-center justify-center py-2 sm:py-6">
            <div class="w-full max-w-3xl bg-gradient-to-b from-surface-850 to-surface-900 rounded-3xl border border-surface-750 p-5 sm:p-10 shadow-2xl relative overflow-hidden">
                <div class="absolute -top-24 -right-24 w-72 h-72 bg-emerald-500/10 rounded-full blur-3xl pointer-events-none"></div>

                <div class="relative z-10 space-y-6">
                    <!-- Context Pill -->
                    <div class="p-3.5 rounded-2xl bg-surface-800/80 border border-surface-700 flex flex-wrap items-center justify-between gap-2 text-xs">
                        <div class="truncate">
                            <span class="text-surface-400">Toko:</span>
                            <strong class="text-white ml-1 font-bold">{{ activeBranch?.name }}</strong>
                            <span class="mx-2 text-surface-600">•</span>
                            <span class="text-surface-400">Metode:</span>
                            <strong class="text-emerald-400 ml-1 font-bold">
                                {{ categoryType === 'hp' ? 'HP by Unit' : 'Non-HP / Aksesoris' }}
                            </strong>
                        </div>
                        <button type="button" @click="currentStep = (categoryType === 'hp' ? 4 : 3)" class="text-emerald-400 font-bold hover:underline cursor-pointer">
                            Ubah Metode
                        </button>
                    </div>

                    <div class="text-center max-w-lg mx-auto">
                        <h2 class="text-xl sm:text-3xl font-black text-neutral-900 dark:text-white mb-2">
                            {{ currentStepIndex + 1 }}. Pilih Brand & Kondisi
                        </h2>
                        <p class="text-text-secondary font-medium text-xs sm:text-sm">
                            Anda dapat memilih <strong class="text-primary-700 dark:text-emerald-400 font-bold">lebih dari 1 brand</strong> dan <strong class="text-primary-700 dark:text-emerald-400 font-bold">lebih dari 1 kondisi</strong>.
                        </p>
                    </div>

                    <!-- Info banner when some/most units were already SO'd today -->
                    <div v-if="!isReOpnameMode && (hasTodayCompletedOpname || previousOpnameInfo)"
                        class="p-4 rounded-2xl bg-amber-500/10 border border-amber-500/30 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
                        <div class="space-y-1 text-left">
                            <div class="flex items-center gap-2 text-xs font-black text-amber-400">
                                <RotateCcw :size="15" />
                                <span>Sudah ada SO hari ini ({{ previousOpnameInfo?.opname_number || 'Hari Ini' }})</span>
                            </div>
                            <p class="text-[11px] text-amber-200/90 leading-relaxed">
                                Daftar di bawah hanya menampilkan unit yang belum di-SO hari ini. Klik tombol di kanan jika ingin menampilkan seluruh stok lagi (SO Ulang).
                            </p>
                        </div>
                        <button type="button" @click="startReOpnameMode()"
                            class="w-full sm:w-auto shrink-0 min-h-[40px] px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-400 text-slate-950 font-black text-xs transition-colors flex items-center justify-center gap-2 cursor-pointer">
                            <RotateCcw :size="14" />
                            <span>SO Ulang (Tampilkan Semua)</span>
                        </button>
                    </div>

                    <!-- 1. MULTI-SELECT BRAND -->
                    <div class="space-y-3 bg-surface-800 p-4 sm:p-5 rounded-2xl border border-surface-700 shadow-xs">
                        <div class="flex items-center justify-between flex-wrap gap-2">
                            <div class="flex items-center gap-2">
                                <Filter :size="14" class="text-primary-600 dark:text-emerald-400" />
                                <label class="text-xs font-black text-neutral-900 dark:text-white uppercase tracking-wider">
                                    Pilih Brand (Merek)
                                </label>
                                <span v-if="selectedBrands.length > 0" class="text-[10px] px-2 py-0.2 rounded-full bg-primary-500/15 text-primary-700 dark:text-emerald-300 font-mono font-bold">
                                    {{ selectedBrands.length }} terpilih
                                </span>
                            </div>
                            <div class="flex items-center gap-2 text-xs">
                                <button type="button" @click="selectAllBrands" class="text-[11px] font-bold text-primary-600 dark:text-emerald-400 hover:underline cursor-pointer">
                                    Pilih Semua
                                </button>
                                <span class="text-surface-600">•</span>
                                <button type="button" @click="resetBrands" class="text-[11px] font-bold text-text-secondary hover:text-text-primary cursor-pointer">
                                    Semua Brand (Default)
                                </button>
                            </div>
                        </div>

                        <!-- Brand Chips -->
                        <div class="flex flex-wrap gap-2 pt-1">
                            <!-- Button Semua Brand -->
                            <button type="button" @click="toggleBrand('')"
                                class="px-4 py-2 rounded-xl text-xs font-bold transition-all border cursor-pointer flex items-center gap-1.5"
                                :class="isBrandSelected('')
                                    ? 'bg-primary-600 text-white border-primary-600 shadow-sm'
                                    : 'bg-surface-800 text-text-secondary border-surface-700 hover:border-surface-600 hover:text-text-primary'">
                                <Check v-if="isBrandSelected('')" :size="13" />
                                <span>Semua Brand</span>
                            </button>

                            <!-- Individual Brands -->
                            <button v-for="b in availableBrands" :key="b.brand" type="button" @click="toggleBrand(b.brand)"
                                class="px-3.5 py-2 rounded-xl text-xs font-bold transition-all border flex items-center gap-2 cursor-pointer"
                                :class="isBrandSelected(b.brand)
                                    ? 'bg-primary-500/15 text-primary-800 dark:text-emerald-300 border-primary-500 shadow-xs'
                                    : 'bg-surface-800 text-text-secondary border-surface-700 hover:border-surface-600 hover:text-text-primary'">
                                <Check v-if="isBrandSelected(b.brand)" :size="13" class="text-primary-600 dark:text-emerald-400" />
                                <span>{{ b.brand }}</span>
                                <span class="text-[10px] px-1.5 py-0.2 rounded-full font-mono"
                                    :class="isBrandSelected(b.brand) ? 'bg-primary-500/25 text-primary-900 dark:text-emerald-200' : 'bg-surface-700 text-text-secondary'">
                                    {{ b.count }}
                                </span>
                            </button>
                        </div>
                    </div>

                    <!-- 2. MULTI-SELECT KONDISI (Khusus HP) -->
                    <div v-if="categoryType === 'hp'" class="space-y-3 bg-surface-800 p-4 sm:p-5 rounded-2xl border border-surface-700 shadow-xs">
                        <div class="flex items-center justify-between flex-wrap gap-2">
                            <div class="flex items-center gap-2">
                                <Sparkles :size="14" class="text-primary-600 dark:text-emerald-400" />
                                <label class="text-xs font-black text-neutral-900 dark:text-white uppercase tracking-wider">
                                    Pilih Kondisi Unit
                                </label>
                                <span v-if="selectedConditions.length > 0" class="text-[10px] px-2 py-0.2 rounded-full bg-primary-500/15 text-primary-700 dark:text-emerald-300 font-mono font-bold">
                                    {{ selectedConditions.length }} kondisi terpilih
                                </span>
                            </div>
                            <button type="button" @click="toggleCondition('all')" class="text-[11px] font-bold text-text-secondary hover:text-text-primary cursor-pointer">
                                Semua Kondisi (Default)
                            </button>
                        </div>

                        <!-- Condition Chips -->
                        <div class="flex flex-wrap gap-2 pt-1">
                            <!-- Semua Kondisi -->
                            <button type="button" @click="toggleCondition('all')"
                                class="px-4 py-2 rounded-xl text-xs font-bold transition-all border cursor-pointer flex items-center gap-1.5"
                                :class="isConditionSelected('all')
                                    ? 'bg-primary-600 text-white border-primary-600 shadow-sm'
                                    : 'bg-surface-800 text-text-secondary border-surface-700 hover:border-surface-600 hover:text-text-primary'">
                                <Check v-if="isConditionSelected('all')" :size="13" />
                                <span>Semua Kondisi</span>
                            </button>

                            <!-- Baru (New) -->
                            <button type="button" @click="toggleCondition('new')"
                                class="px-4 py-2 rounded-xl text-xs font-bold transition-all border flex items-center gap-2 cursor-pointer"
                                :class="isConditionSelected('new')
                                    ? 'bg-primary-500/15 text-primary-800 dark:text-emerald-300 border-primary-500 shadow-xs'
                                    : 'bg-surface-800 text-text-secondary border-surface-700 hover:border-surface-600 hover:text-text-primary'">
                                <Check v-if="isConditionSelected('new')" :size="13" class="text-primary-600 dark:text-emerald-400" />
                                <span>Baru (New)</span>
                                <span v-if="availableConditions.find(c => c.condition === 'new')" class="text-[10px] px-1.5 py-0.2 rounded-full font-mono"
                                    :class="isConditionSelected('new') ? 'bg-primary-500/25 text-primary-900 dark:text-emerald-200' : 'bg-surface-700 text-text-secondary'">
                                    {{ availableConditions.find(c => c.condition === 'new')?.count || 0 }}
                                </span>
                            </button>

                            <!-- Second (Bekas) -->
                            <button type="button" @click="toggleCondition('second')"
                                class="px-4 py-2 rounded-xl text-xs font-bold transition-all border flex items-center gap-2 cursor-pointer"
                                :class="isConditionSelected('second')
                                    ? 'bg-amber-500/15 text-amber-800 dark:text-amber-300 border-amber-500 shadow-xs'
                                    : 'bg-surface-800 text-text-secondary border-surface-700 hover:border-surface-600 hover:text-text-primary'">
                                <Check v-if="isConditionSelected('second')" :size="13" class="text-amber-600 dark:text-amber-400" />
                                <span>Second (Bekas)</span>
                                <span v-if="availableConditions.find(c => c.condition === 'second')" class="text-[10px] px-1.5 py-0.2 rounded-full font-mono"
                                    :class="isConditionSelected('second') ? 'bg-amber-500/25 text-amber-900 dark:text-amber-200' : 'bg-surface-700 text-text-secondary'">
                                    {{ availableConditions.find(c => c.condition === 'second')?.count || 0 }}
                                </span>
                            </button>

                            <!-- Ex iBox -->
                            <button type="button" @click="toggleCondition('ex_ibox')"
                                class="px-4 py-2 rounded-xl text-xs font-bold transition-all border flex items-center gap-2 cursor-pointer"
                                :class="isConditionSelected('ex_ibox')
                                    ? 'bg-surface-700 text-text-primary border-surface-600 shadow-xs'
                                    : 'bg-surface-800 text-text-secondary border-surface-700 hover:border-surface-600 hover:text-text-primary'">
                                <Check v-if="isConditionSelected('ex_ibox')" :size="13" class="text-text-primary" />
                                <span>Ex iBox</span>
                                <span v-if="availableConditions.find(c => c.condition === 'ex_ibox')" class="text-[10px] px-1.5 py-0.2 rounded-full font-mono"
                                    :class="isConditionSelected('ex_ibox') ? 'bg-surface-600 text-text-primary' : 'bg-surface-700 text-text-secondary'">
                                    {{ availableConditions.find(c => c.condition === 'ex_ibox')?.count || 0 }}
                                </span>
                            </button>
                        </div>
                    </div>

                    <!-- Live AI Ready Status Card -->
                    <div class="p-4 sm:p-5 rounded-2xl bg-surface-800 border border-surface-700 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 shadow-xs">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-xl bg-primary-500/15 text-primary-700 dark:text-emerald-400 flex items-center justify-center font-black">
                                <ClipboardCheck :size="20" />
                            </div>
                            <div>
                                <div class="text-[11px] uppercase font-bold text-text-secondary tracking-wider">
                                    Stok Sistem Siap Diperiksa
                                </div>
                                <div class="text-base sm:text-lg font-black text-neutral-900 dark:text-white">
                                    {{ pendingItems.length }} varian <span class="text-primary-700 dark:text-emerald-400 text-xs sm:text-sm font-bold">({{ totalAvailableUnits }} total unit)</span>
                                </div>
                            </div>
                        </div>

                        <div class="flex items-center gap-1.5 text-xs font-bold text-text-secondary self-stretch sm:self-auto justify-end">
                            <span v-if="selectedBrands.length > 0" class="text-[10px] px-2 py-0.5 rounded bg-surface-700/60 text-text-primary font-mono border border-surface-600/40">
                                {{ selectedBrands.join(', ') }}
                            </span>
                            <span v-else class="text-[10px] px-2 py-0.5 rounded bg-surface-700/60 text-text-primary border border-surface-600/40">
                                Semua Brand
                            </span>
                        </div>
                    </div>

                    <!-- Action Buttons -->
                    <div class="flex items-center gap-3 pt-2">
                        <button type="button" @click="currentStep = (categoryType === 'hp' ? 4 : 3)"
                            class="px-5 h-12 sm:h-14 rounded-2xl border border-surface-700 font-bold text-xs sm:text-sm text-text-secondary hover:text-text-primary hover:bg-surface-800 transition-all flex items-center gap-2 cursor-pointer">
                            <ArrowLeft :size="16" />
                            <span>Kembali</span>
                        </button>
                        <button type="button" @click="proceedFromStep5Unit"
                            class="flex-1 h-12 sm:h-14 bg-primary-600 hover:bg-primary-500 text-white rounded-2xl font-black text-sm sm:text-base shadow-lg shadow-primary-600/20 transition-all flex items-center justify-center gap-3 cursor-pointer">
                            <span>Mulai Perhitungan Fisik (Tabel)</span>
                            <ArrowRight :size="20" stroke-width="2.5" />
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- ========================================== -->
        <!-- STEP 5B: PILIH TIPE HP (SO BY IMEI)        -->
        <!-- ========================================== -->
        <div v-else-if="currentStep === 5 && method === 'by_imei'" class="flex items-center justify-center py-2 sm:py-6">
            <div class="w-full max-w-4xl bg-gradient-to-b from-surface-850 to-surface-900 rounded-3xl border border-surface-750 p-5 sm:p-10 shadow-2xl relative overflow-hidden">
                <div class="absolute -top-24 -right-24 w-72 h-72 bg-emerald-500/10 rounded-full blur-3xl pointer-events-none"></div>

                <div class="relative z-10 space-y-6">
                    <!-- Context Pill -->
                    <div class="p-3.5 rounded-2xl bg-surface-800 border border-surface-700 flex flex-wrap items-center justify-between gap-2 text-xs">
                        <div class="truncate">
                            <span class="text-text-secondary">Toko:</span>
                            <strong class="text-neutral-900 dark:text-white ml-1 font-bold">{{ activeBranch?.name }}</strong>
                            <span class="mx-2 text-surface-600">•</span>
                            <span class="text-text-secondary">Metode:</span>
                            <strong class="text-primary-600 dark:text-emerald-400 ml-1 font-bold">SO by IMEI (Checklist)</strong>
                        </div>
                        <button type="button" @click="currentStep = 4" class="text-primary-600 dark:text-emerald-400 font-bold hover:underline cursor-pointer">
                            Ganti Metode
                        </button>
                    </div>

                    <div class="text-center max-w-lg mx-auto">
                        <h2 class="text-xl sm:text-3xl font-black text-neutral-900 dark:text-white mb-2">
                            {{ currentStepIndex + 1 }}. Pilih Tipe HP
                        </h2>
                        <p class="text-text-secondary font-medium text-xs sm:text-sm">
                            Pilih model/tipe HP di bawah untuk memeriksa nomor seri IMEI satu per satu.
                        </p>
                    </div>

                    <!-- Info banner when some/most units were already SO'd today -->
                    <div v-if="!isReOpnameMode && (hasTodayCompletedOpname || previousOpnameInfo)"
                        class="p-4 rounded-2xl bg-amber-500/10 border border-amber-500/30 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
                        <div class="space-y-1 text-left">
                            <div class="flex items-center gap-2 text-xs font-black text-amber-400">
                                <RotateCcw :size="15" />
                                <span>Sudah ada SO hari ini ({{ previousOpnameInfo?.opname_number || 'Hari Ini' }})</span>
                            </div>
                            <p class="text-[11px] text-amber-200/90 leading-relaxed">
                                Daftar di bawah hanya menampilkan unit yang belum di-SO hari ini. Klik tombol di kanan jika ingin menampilkan seluruh stok lagi (SO Ulang).
                            </p>
                        </div>
                        <button type="button" @click="startReOpnameMode()"
                            class="w-full sm:w-auto shrink-0 min-h-[40px] px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-400 text-slate-950 font-black text-xs transition-colors flex items-center justify-center gap-2 cursor-pointer">
                            <RotateCcw :size="14" />
                            <span>SO Ulang (Tampilkan Semua)</span>
                        </button>
                    </div>

                    <!-- Multi-Brand Filter Chips for Types -->
                    <div class="space-y-2 bg-surface-800 p-3.5 sm:p-4 rounded-2xl border border-surface-700 shadow-xs">
                        <div class="flex items-center justify-between text-xs">
                            <span class="font-bold text-text-secondary uppercase text-[10px] tracking-wider">
                                Filter Merek HP (Multi-select)
                            </span>
                            <button v-if="selectedBrands.length > 0" @click="resetBrands" class="text-primary-600 dark:text-emerald-400 text-[11px] font-bold hover:underline cursor-pointer">
                                Reset ke Semua Brand
                            </button>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <button type="button" @click="toggleBrand('')"
                                class="px-3 py-1.5 rounded-xl text-xs font-bold transition-all border cursor-pointer flex items-center gap-1"
                                :class="isBrandSelected('')
                                    ? 'bg-primary-700 text-white border-primary-700 shadow-sm'
                                    : 'bg-surface-800 text-text-secondary border-surface-700 hover:border-surface-600 hover:text-text-primary'">
                                <Check v-if="isBrandSelected('')" :size="12" />
                                <span>Semua Brand</span>
                            </button>
                            <button v-for="b in availableBrands" :key="b.brand" type="button" @click="toggleBrand(b.brand)"
                                class="px-3 py-1.5 rounded-xl text-xs font-bold transition-all border flex items-center gap-1.5 cursor-pointer"
                                :class="isBrandSelected(b.brand)
                                    ? 'bg-primary-700/15 text-primary-900 dark:text-emerald-300 border-primary-700 font-black'
                                    : 'bg-surface-800 text-text-secondary border-surface-700 hover:border-surface-600 hover:text-text-primary'">
                                <Check v-if="isBrandSelected(b.brand)" :size="12" class="text-primary-700 dark:text-emerald-400" />
                                <span>{{ b.brand }}</span>
                                <span class="text-[10px] px-1.5 py-0.2 rounded-full font-mono"
                                    :class="isBrandSelected(b.brand) ? 'bg-primary-700/25 text-primary-900 dark:text-emerald-200 font-bold' : 'bg-surface-700 text-text-secondary'">
                                    {{ b.count }}
                                </span>
                            </button>
                        </div>
                    </div>

                    <!-- Opsi Pilih Per Kondisi (New, Second, Ex iBox) -->
                    <div class="space-y-2 bg-surface-800 p-3.5 sm:p-4 rounded-2xl border border-surface-700 shadow-xs">
                        <div class="flex items-center justify-between text-xs">
                            <div class="flex items-center gap-1.5">
                                <Sparkles :size="13" class="text-primary-700 dark:text-emerald-400" />
                                <span class="font-bold text-text-secondary uppercase text-[10px] tracking-wider">
                                    Opsi Kondisi Unit (New / Scd / Ex iBox)
                                </span>
                            </div>
                            <span class="text-[10px] text-text-secondary italic">
                                Default: Belum Dipilih
                            </span>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <!-- Button Belum Dipilih (Default) -->
                            <button type="button" @click="toggleCondition('all')"
                                class="px-3 py-1.5 rounded-xl text-xs font-bold transition-all border cursor-pointer flex items-center gap-1"
                                :class="selectedConditions.length === 0
                                    ? 'bg-primary-700 text-white border-primary-700 shadow-sm'
                                    : 'bg-surface-800 text-text-secondary border-surface-700 hover:border-surface-600 hover:text-text-primary'">
                                <Check v-if="selectedConditions.length === 0" :size="12" />
                                <span>Belum Dipilih (Semua)</span>
                            </button>

                            <!-- Baru (New) -->
                            <button type="button" @click="toggleCondition('new')"
                                class="px-3 py-1.5 rounded-xl text-xs font-bold transition-all border flex items-center gap-1.5 cursor-pointer"
                                :class="isConditionSelected('new')
                                    ? 'bg-primary-700/15 text-primary-900 dark:text-emerald-300 border-primary-700 shadow-xs font-black'
                                    : 'bg-surface-800 text-text-secondary border-surface-700 hover:border-surface-600 hover:text-text-primary'">
                                <Check v-if="isConditionSelected('new')" :size="12" class="text-primary-700 dark:text-emerald-400" />
                                <span>Baru (New)</span>
                                <span v-if="availableConditions.find(c => c.condition === 'new')" class="text-[10px] px-1.5 py-0.2 rounded-full font-mono"
                                    :class="isConditionSelected('new') ? 'bg-primary-700/25 text-primary-900 dark:text-emerald-200 font-bold' : 'bg-surface-700 text-text-secondary'">
                                    {{ availableConditions.find(c => c.condition === 'new')?.count || 0 }}
                                </span>
                            </button>

                            <!-- Second (Bekas) -->
                            <button type="button" @click="toggleCondition('second')"
                                class="px-3 py-1.5 rounded-xl text-xs font-bold transition-all border flex items-center gap-1.5 cursor-pointer"
                                :class="isConditionSelected('second')
                                    ? 'bg-amber-500/15 text-amber-800 dark:text-amber-300 border-amber-500 shadow-xs'
                                    : 'bg-surface-800 text-text-secondary border-surface-700 hover:border-surface-600 hover:text-text-primary'">
                                <Check v-if="isConditionSelected('second')" :size="12" class="text-amber-600 dark:text-amber-400" />
                                <span>Second (Bekas)</span>
                                <span v-if="availableConditions.find(c => c.condition === 'second')" class="text-[10px] px-1.5 py-0.2 rounded-full font-mono"
                                    :class="isConditionSelected('second') ? 'bg-amber-500/25 text-amber-900 dark:text-amber-200' : 'bg-surface-700 text-text-secondary'">
                                    {{ availableConditions.find(c => c.condition === 'second')?.count || 0 }}
                                </span>
                            </button>

                            <!-- Ex iBox -->
                            <button type="button" @click="toggleCondition('ex_ibox')"
                                class="px-3 py-1.5 rounded-xl text-xs font-bold transition-all border flex items-center gap-1.5 cursor-pointer"
                                :class="isConditionSelected('ex_ibox')
                                    ? 'bg-surface-700 text-text-primary border-surface-600 shadow-xs'
                                    : 'bg-surface-800 text-text-secondary border-surface-700 hover:border-surface-600 hover:text-text-primary'">
                                <Check v-if="isConditionSelected('ex_ibox')" :size="12" class="text-text-primary" />
                                <span>Ex iBox</span>
                                <span v-if="availableConditions.find(c => c.condition === 'ex_ibox')" class="text-[10px] px-1.5 py-0.2 rounded-full font-mono"
                                    :class="isConditionSelected('ex_ibox') ? 'bg-surface-600 text-text-primary' : 'bg-surface-700 text-text-secondary'">
                                    {{ availableConditions.find(c => c.condition === 'ex_ibox')?.count || 0 }}
                                </span>
                            </button>
                        </div>
                    </div>

                    <!-- Search & Multi-select Actions Bar -->
                    <div class="space-y-2">
                        <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                            <span class="font-bold text-text-secondary uppercase text-[10px] tracking-wider">
                                Pilih Tipe HP (Bisa Pilih Banyak):
                            </span>
                            <div class="flex items-center gap-2">
                                <span v-if="selectedProductNames.length > 0" class="text-xs font-bold text-primary-600 dark:text-emerald-400">
                                    {{ selectedProductNames.length }} tipe dipilih ({{ selectedTotalUnits }} unit)
                                </span>
                                <button type="button" @click="selectAllTypes" class="text-primary-600 dark:text-emerald-400 text-xs font-bold hover:underline cursor-pointer">
                                    Pilih Semua ({{ filteredAvailableTypes.length }})
                                </button>
                                <span class="text-surface-600">•</span>
                                <button v-if="selectedProductNames.length > 0" type="button" @click="resetTypes" class="text-rose-600 dark:text-rose-400 text-xs font-bold hover:underline cursor-pointer">
                                    Reset
                                </button>
                            </div>
                        </div>

                        <!-- Search Type Input -->
                        <div class="relative">
                            <input v-model="searchType" type="text" placeholder="Cari nama tipe HP (contoh: iPhone 11, Samsung S24)..."
                                class="w-full px-4 py-3 pl-10 text-xs sm:text-sm rounded-xl bg-surface-800 border border-surface-700 text-neutral-900 dark:text-white placeholder:text-text-secondary/60 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 focus:outline-none transition-all" />
                            <Search :size="18" class="absolute left-3.5 top-1/2 -translate-y-1/2 text-text-secondary" />
                        </div>
                    </div>

                    <!-- Types Cards Grid (Multi-Select) -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-3 max-h-[380px] overflow-y-auto pr-1 custom-scrollbar">
                        <div v-if="filteredAvailableTypes.length === 0" class="col-span-full py-12 text-center text-text-secondary text-xs">
                            Tidak ada tipe HP yang perlu di-SO untuk filter ini.
                        </div>
                        <button v-for="t in filteredAvailableTypes" :key="t.product_name"
                            type="button"
                            @click="toggleType(t.product_name)"
                            class="p-4 rounded-2xl border-2 transition-all text-left flex items-center justify-between gap-3 group cursor-pointer relative"
                            :class="isTypeSelected(t.product_name)
                                ? 'border-primary-700 bg-primary-700/10 dark:bg-emerald-950/40 ring-1 ring-primary-700/30 shadow-xs'
                                : 'border-surface-700 bg-surface-800 hover:border-primary-700/50 hover:bg-surface-750'">
                            <div class="flex items-center gap-3 min-w-0 flex-1">
                                <!-- Checkbox Indicator -->
                                <div class="w-5 h-5 rounded-lg border flex items-center justify-center shrink-0 transition-all"
                                    :class="isTypeSelected(t.product_name)
                                        ? 'bg-primary-700 border-primary-700 text-white'
                                        : 'border-surface-600 bg-surface-750 group-hover:border-primary-700/60'">
                                    <Check v-if="isTypeSelected(t.product_name)" :size="13" class="stroke-[3]" />
                                </div>
                                <div class="min-w-0 flex-1">
                                    <span class="text-[10px] font-black uppercase text-primary-700 dark:text-emerald-400">
                                        {{ t.brand || 'HP' }}
                                    </span>
                                    <div class="font-black text-xs sm:text-sm text-neutral-900 dark:text-white truncate group-hover:text-primary-600 dark:group-hover:text-emerald-400 transition-colors mt-0.5">
                                        {{ t.product_name }}
                                    </div>
                                </div>
                            </div>
                            <div class="shrink-0 flex items-center gap-2">
                                <span class="px-2.5 py-1 rounded-full text-xs font-black bg-surface-700/60 text-text-primary font-mono border border-surface-600/40">
                                    {{ t.count }} unit
                                </span>
                            </div>
                        </button>
                    </div>

                    <!-- Bottom Navigation: Back on Left, Proceed on Right -->
                    <div class="flex flex-col sm:flex-row items-center justify-between gap-3 pt-3 border-t border-surface-750">
                        <button type="button" @click="currentStep = 4"
                            class="w-full sm:w-auto px-5 h-12 rounded-2xl border border-surface-700 font-bold text-xs sm:text-sm text-text-secondary hover:text-text-primary hover:bg-surface-800 transition-all flex items-center justify-center gap-2 cursor-pointer">
                            <ArrowLeft :size="16" />
                            <span>Kembali ke Pilih Metode</span>
                        </button>

                        <button type="button" @click="proceedFromStep5Imei" :disabled="selectedProductNames.length === 0"
                            class="w-full sm:w-auto btn btn-primary px-8 h-12 rounded-2xl font-bold text-xs sm:text-sm flex items-center justify-center gap-2 shadow-lg shadow-primary-600/20 disabled:opacity-50 disabled:cursor-not-allowed">
                            <span>Lanjutkan Audit ({{ selectedProductNames.length }} Tipe, {{ selectedTotalUnits }} Unit)</span>
                            <ArrowRight :size="16" />
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- ========================================== -->
        <!-- STEP 6: PEMERIKSAAN FISIK STOK             -->
        <!-- ========================================== -->
        <div v-else-if="currentStep === 6" class="space-y-6">
            <!-- Active Context Banner -->
            <div class="bg-surface-800 p-4 sm:p-5 rounded-3xl border border-surface-700 shadow-sm flex flex-col lg:flex-row items-start lg:items-center justify-between gap-4">
                <div class="flex items-center gap-3.5 min-w-0">
                    <div class="w-11 h-11 rounded-2xl bg-primary-500/15 text-primary-600 dark:text-emerald-400 flex items-center justify-center shrink-0 border border-primary-500/30">
                        <Building2 :size="22" />
                    </div>
                    <div class="min-w-0">
                        <div class="flex items-center gap-2 flex-wrap">
                            <h3 class="text-base sm:text-lg font-black text-neutral-900 dark:text-white tracking-tight">
                                {{ activeBranch?.name || 'Cabang Terpilih' }}
                            </h3>
                            <span v-if="activeBranch?.code" class="text-[10px] font-bold px-2 py-0.5 rounded-md bg-surface-700/60 text-text-primary font-mono border border-surface-600/40">
                                {{ activeBranch.code }}
                            </span>
                            <!-- Role Scope Pill Badge -->
                            <span v-if="isAudit" class="inline-flex items-center gap-1 text-[10px] font-black px-2.5 py-0.5 rounded-full bg-surface-700/60 text-text-primary border border-surface-600/40">
                                <ShieldCheck :size="12" />
                                <span>SO AUDIT</span>
                            </span>
                            <span v-else-if="isLeader" class="inline-flex items-center gap-1 text-[10px] font-black px-2.5 py-0.5 rounded-full bg-surface-700/60 text-text-primary border border-surface-600/40">
                                <UserCheck :size="12" />
                                <span>SO LEADER</span>
                            </span>
                            <span v-else class="inline-flex items-center gap-1 text-[10px] font-black px-2.5 py-0.5 rounded-full bg-primary-500/15 text-primary-800 dark:text-emerald-300 border border-primary-500/30">
                                <Store :size="12" />
                                <span>SO CS TOKO</span>
                            </span>
                        </div>
                        <p class="text-xs text-text-secondary mt-1 flex items-center gap-2 flex-wrap">
                            <span>Pelaksana: <strong class="text-neutral-900 dark:text-white">{{ activeCsUser?.name || 'CS' }}</strong></span>
                            <span class="text-surface-600">•</span>
                            <span class="font-bold text-primary-700 dark:text-emerald-400">
                                <template v-if="categoryType === 'hp' && method === 'by_imei'">
                                    Tipe: {{ selectedProductNames.length === 1 ? selectedProductNames[0] : (selectedProductNames.length === (filteredAvailableTypes || []).length ? 'Semua Tipe (' + selectedProductNames.length + ' Tipe)' : (selectedProductNames.length > 0 ? selectedProductNames.join(', ') : (selectedProductName || 'Semua Tipe'))) }} ({{ pendingItems.length }} unit)
                                </template>
                                <template v-else-if="categoryType === 'hp'">
                                    SO by Unit •
                                    {{ selectedBrands.length > 0 ? selectedBrands.join(', ') : 'Semua Brand' }}
                                    ({{ selectedConditions.length > 0 ? selectedConditions.map(c => c === 'new' ? 'Baru' : (c === 'ex_ibox' ? 'Ex iBox' : 'Second')).join(', ') : 'Semua Kondisi' }})
                                </template>
                                <template v-else>
                                    Non-HP • {{ selectedBrands.length > 0 ? selectedBrands.join(', ') : 'Semua Brand' }}
                                </template>
                            </span>
                        </p>
                    </div>
                </div>

                <!-- Fast Navigation Buttons -->
                <div class="flex items-center gap-2 self-stretch lg:self-auto flex-wrap">
                    <button v-if="method === 'by_imei'" type="button" @click="changeSelectedType"
                        class="flex-1 sm:flex-initial flex items-center justify-center gap-1.5 px-3.5 py-2.5 rounded-xl bg-primary-500/15 border border-primary-500/30 text-xs font-bold text-primary-800 dark:text-emerald-300 hover:bg-primary-500/25 transition-all cursor-pointer">
                        <Smartphone :size="14" />
                        <span>Ganti Tipe HP</span>
                    </button>
                    <button v-else type="button" @click="currentStep = 5"
                        class="flex-1 sm:flex-initial flex items-center justify-center gap-1.5 px-3.5 py-2.5 rounded-xl bg-primary-500/15 border border-primary-500/30 text-xs font-bold text-primary-800 dark:text-emerald-300 hover:bg-primary-500/25 transition-all cursor-pointer">
                        <Filter :size="14" />
                        <span>Filter Brand / Kondisi</span>
                    </button>
                    <button v-if="hasCsStep" type="button" @click="currentStep = 2"
                        class="flex-1 sm:flex-initial flex items-center justify-center gap-1.5 px-3.5 py-2.5 rounded-xl border border-surface-700 bg-surface-800 text-xs font-bold text-text-secondary hover:text-text-primary hover:border-surface-600 transition-all cursor-pointer">
                        <User :size="14" />
                        <span>Ganti CS</span>
                    </button>
                    <button type="button" @click="goToBranchStep"
                        class="flex-1 sm:flex-initial flex items-center justify-center gap-1.5 px-3.5 py-2.5 rounded-xl border border-surface-700 bg-surface-800 text-xs font-bold text-text-secondary hover:text-text-primary hover:border-surface-600 transition-all cursor-pointer">
                        <Building2 :size="14" />
                        <span>Ganti Toko</span>
                    </button>
                </div>
            </div>

            <!-- Autosave & Draft Info Banner -->
            <div class="px-4 py-2.5 rounded-2xl bg-emerald-500/10 border border-emerald-500/25 flex items-center justify-between gap-3 text-xs flex-wrap">
                <div class="flex items-center gap-2 text-emerald-800 dark:text-emerald-300">
                    <span class="w-2.5 h-2.5 rounded-full bg-emerald-500 animate-pulse shrink-0"></span>
                    <span class="font-medium">Autosave Aktif: Progres checklist SO tersimpan otomatis di perangkat ini. Jika halaman tertutup atau reload, data ratusan barang tidak akan hilang.</span>
                </div>
                <button type="button" @click="confirmDiscardDraft"
                    class="text-rose-600 hover:text-rose-700 dark:text-rose-400 dark:hover:text-rose-300 font-bold hover:underline cursor-pointer flex items-center gap-1 shrink-0">
                    <RotateCcw :size="13" />
                    <span>Mulai Ulang dari Awal</span>
                </button>
            </div>

            <!-- Mode SO Ulang / Perbarui Hasil SO Hari Ini Banner -->
            <div v-if="isReOpnameMode" class="p-4 rounded-2xl bg-amber-500/15 border border-amber-500/35 text-amber-300 flex items-start sm:items-center justify-between gap-3 shadow-md shadow-amber-500/5">
                <div class="flex items-start sm:items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-amber-500/20 border border-amber-500/30 flex items-center justify-center shrink-0 text-amber-400">
                        <RotateCcw :size="18" />
                    </div>
                    <div>
                        <div class="font-black text-xs sm:text-sm text-amber-200 flex items-center gap-2 flex-wrap">
                            <span>Mode SO Ulang / Perbarui SO Hari Ini Aktif</span>
                            <span v-if="previousOpnameInfo?.opname_number" class="font-mono text-[10px] px-2 py-0.5 rounded-full bg-amber-500/25 text-amber-300 border border-amber-500/40 font-bold">
                                {{ previousOpnameInfo.opname_number }}
                            </span>
                        </div>
                        <p class="text-[11px] text-amber-300/85 mt-0.5 leading-relaxed">
                            Checklist dan data yang sudah Anda periksa sebelumnya telah terisi otomatis (tidak hilang). Anda dapat memeriksa sisa unit atau mengubah status fisik sebelum menyimpan perbaruan.
                        </p>
                    </div>
                </div>
                <button type="button" @click="isReOpnameMode = false; reOpnameId = null; fetchPendingItems()"
                    class="px-2.5 py-1 text-[11px] font-bold rounded-lg border border-amber-500/40 hover:bg-amber-500/20 text-amber-200 transition-colors shrink-0 cursor-pointer">
                    Keluar Mode Ini
                </button>
            </div>

            <!-- Examination Content (Tabel by Unit ATAU Checklist by IMEI) -->
            <div class="bg-surface-800 rounded-3xl border border-surface-700 p-4 sm:p-6 shadow-sm space-y-4">
                <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-3">
                    <div>
                        <h2 class="text-base sm:text-lg font-black text-neutral-900 dark:text-white flex items-center gap-2">
                            <ClipboardCheck :size="20" class="text-primary-600 dark:text-emerald-400" />
                            <span>{{ method === 'by_imei' ? 'Checklist IMEI: ' + selectedProductName : 'Tabel Perhitungan Unit Fisik' }}</span>
                        </h2>
                        <p class="text-xs text-text-secondary mt-0.5">
                            {{ method === 'by_imei' ? 'Tandai Ada ✅ jika unit fisik ditemukan di toko, atau ❌ jika tidak ada' : 'Masukkan jumlah fisik unit yang ditemukan di toko' }}
                        </p>
                    </div>

                    <!-- Quick Action Buttons -->
                    <div class="flex items-center gap-2 self-stretch sm:self-auto flex-wrap">
                        <button v-if="method === 'by_unit' && pendingItems.length > 0" type="button" @click="fillAllMatchingSystem"
                            class="px-3.5 py-2 rounded-xl border border-surface-700 bg-surface-750 text-xs font-bold text-text-secondary hover:text-text-primary hover:border-primary-500 transition-all cursor-pointer">
                            Isi Sesuai Sistem
                        </button>
                        <template v-else-if="method === 'by_imei' && pendingItems.length > 0">
                            <button type="button" @click="markAllPresent(true)"
                                class="px-3.5 py-2 rounded-xl bg-primary-500/15 border border-primary-500/30 text-primary-800 dark:text-emerald-300 text-xs font-bold hover:bg-primary-500/25 transition-all flex items-center gap-1.5 cursor-pointer">
                                <Check :size="15" />
                                <span>Semua Ada ✅</span>
                            </button>
                            <button type="button" @click="markAllPresent(false)"
                                class="px-3.5 py-2 rounded-xl bg-rose-500/15 border border-rose-500/30 text-rose-700 dark:text-rose-300 text-xs font-bold hover:bg-rose-500/25 transition-all flex items-center gap-1.5 cursor-pointer">
                                <X :size="15" />
                                <span>Semua Tidak Ada ❌</span>
                            </button>
                            <button type="button" @click="markAllPresent(null)"
                                class="px-3.5 py-2 rounded-xl bg-surface-750 border border-surface-700 text-text-secondary text-xs font-bold hover:bg-surface-700 hover:text-text-primary transition-all flex items-center gap-1.5 cursor-pointer">
                                <RotateCcw :size="14" />
                                <span>Reset (Belum Dipilih)</span>
                            </button>
                        </template>
                    </div>
                </div>

                <!-- Loading State -->
                <div v-if="loadingItems" class="py-14 flex flex-col items-center justify-center text-text-secondary gap-3">
                    <RefreshCw :size="26" class="animate-spin text-primary-600" />
                    <span class="text-xs font-medium">Memuat data stok sistem...</span>
                </div>

                <!-- Empty State -->
                <div v-else-if="pendingItems.length === 0" class="py-10 text-center text-text-secondary bg-surface-750/60 rounded-2xl border border-dashed border-surface-700 px-5 space-y-4">
                    <div class="w-14 h-14 mx-auto rounded-2xl bg-emerald-500/10 border border-emerald-500/20 flex items-center justify-center text-emerald-400">
                        <CheckCircle2 :size="32" />
                    </div>
                    <div v-if="isReOpnameMode">
                        <p class="text-base sm:text-lg font-black text-amber-400">
                            Tidak Ada Unit untuk Filter Saat Ini
                        </p>
                        <p class="text-xs sm:text-sm text-text-secondary mt-1.5 max-w-lg mx-auto leading-relaxed">
                            Jika daftar unit belum muncul, silakan pilih brand atau tipe produk yang ingin diperiksa melalui tombol di bawah.
                        </p>
                    </div>
                    <div v-else>
                        <p class="text-base sm:text-lg font-black text-neutral-900 dark:text-white">
                            Semua Unit Selesai di-SO Hari Ini ✅
                        </p>
                        <p class="text-xs sm:text-sm text-text-secondary mt-1.5 max-w-lg mx-auto leading-relaxed">
                            Semua unit untuk filter ini telah tercatat di sistem hari ini. Sesi SO baru akan aktif otomatis besok pukul <strong>05:00 AM</strong>.
                        </p>
                    </div>

                    <!-- RE-OPNAME BUTTON & INFO -->
                    <div v-if="!isReOpnameMode && (hasTodayCompletedOpname || previousOpnameInfo)" class="p-4 rounded-2xl bg-amber-500/10 border border-amber-500/25 max-w-md mx-auto text-left space-y-2">
                        <div class="flex items-center gap-2 text-xs font-black text-amber-400">
                            <RotateCcw :size="15" />
                            <span>Fitur SO Ulang / Perbarui Hasil SO Hari Ini</span>
                        </div>
                        <p class="text-[11px] text-amber-200/90 leading-relaxed">
                            Jika tidak sengaja ter-submit atau ingin memperbaiki checklist, klik tombol di bawah. <strong>Barang yang sudah di-SO sebelumnya tidak akan hilang</strong> dan langsung terisi kembali!
                        </p>
                        <button type="button" @click="startReOpnameMode()"
                            class="w-full mt-2 py-2.5 px-4 rounded-xl bg-gradient-to-r from-amber-500 to-amber-600 hover:from-amber-600 hover:to-amber-700 text-slate-950 font-black text-xs shadow-md transition-all flex items-center justify-center gap-2 cursor-pointer">
                            <RotateCcw :size="15" />
                            <span>Buka SO Ulang & Lanjutkan Checklist</span>
                        </button>
                    </div>

                    <div class="pt-2 flex items-center justify-center gap-2 flex-wrap">
                        <button type="button" @click="currentStep = 5"
                            class="px-4 py-2 rounded-xl border border-surface-700 bg-surface-800 text-xs font-bold text-text-primary hover:border-primary-500 transition-all cursor-pointer">
                            Pilih Brand / Tipe Lain
                        </button>
                        <router-link to="/inventory/opname/history"
                            class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-surface-800 hover:bg-surface-700 border border-surface-700 text-text-primary text-xs font-bold shadow-sm transition-all">
                            <History :size="15" />
                            <span>Buka History Stok Opname</span>
                        </router-link>
                    </div>
                </div>

                <!-- CASE A: STOK BY UNIT (TABEL PERHITUNGAN FISIK) -->
                <div v-else-if="method === 'by_unit'" class="overflow-x-auto custom-scrollbar">
                    <table class="w-full text-left border-collapse min-w-[720px]">
                        <thead>
                            <tr class="border-b border-surface-700 bg-surface-750 text-[11px] font-black text-text-secondary uppercase tracking-wider">
                                <th class="py-3 px-3">Brand & Tipe Produk</th>
                                <th class="py-3 px-3 text-center">Kondisi</th>
                                <th class="py-3 px-3 text-center">Kapasitas</th>
                                <th class="py-3 px-3 text-center">Stok Sistem</th>
                                <th class="py-3 px-3 text-center w-36">Fisik Toko</th>
                                <th class="py-3 px-3 text-center">Selisih</th>
                                <th class="py-3 px-3">Catatan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-surface-700/60 text-sm">
                            <tr v-for="it in pendingItems" :key="it.key" class="hover:bg-surface-750/60 transition-colors">
                                <td class="py-3 px-3">
                                    <div class="font-bold text-neutral-900 dark:text-white">{{ it.product_name }}</div>
                                    <div class="text-xs text-text-secondary font-medium">{{ it.brand }}</div>
                                </td>
                                <td class="py-3 px-3 text-center">
                                    <span v-if="it.condition === 'new'" class="inline-flex px-2 py-0.5 rounded-full text-[10px] font-black bg-primary-500/15 text-primary-800 dark:text-emerald-300 border border-primary-500/30">
                                        Baru
                                    </span>
                                    <span v-else-if="it.condition === 'ex_ibox'" class="inline-flex px-2 py-0.5 rounded-full text-[10px] font-black bg-indigo-500/15 text-indigo-700 dark:text-indigo-300 border border-indigo-500/30">
                                        Ex iBox
                                    </span>
                                    <span v-else class="inline-flex px-2 py-0.5 rounded-full text-[10px] font-black bg-amber-500/15 text-amber-800 dark:text-amber-300 border border-amber-500/30">
                                        Second
                                    </span>
                                </td>
                                <td class="py-3 px-3 text-center font-mono text-xs font-semibold text-text-secondary">
                                    {{ it.storage || '-' }}
                                </td>
                                <td class="py-3 px-3 text-center">
                                    <span class="px-2.5 py-1 rounded-lg bg-surface-750 border border-surface-700 font-black font-mono text-xs text-neutral-900 dark:text-white">
                                        {{ it.system_qty }}
                                    </span>
                                </td>
                                <td class="py-3 px-3 text-center">
                                    <input type="number" min="0" v-model.number="it.physical_qty" @input="onPhysicalQtyChange(it)"
                                        class="w-24 text-center font-bold font-mono text-sm py-1.5 bg-surface-800 border border-surface-700 rounded-xl focus:ring-2 focus:ring-primary-500/30 focus:border-primary-500 text-neutral-900 dark:text-white" />
                                </td>
                                <td class="py-3 px-3 text-center font-mono font-bold text-xs">
                                    <span v-if="it.difference === 0" class="text-emerald-700 dark:text-emerald-400 bg-emerald-500/15 border border-emerald-500/30 px-2.5 py-0.5 rounded-lg">
                                        Cocok (0)
                                    </span>
                                    <span v-else-if="it.difference < 0" class="text-rose-700 dark:text-rose-400 bg-rose-500/15 border border-rose-500/30 px-2.5 py-0.5 rounded-lg">
                                        Kurang ({{ it.difference }})
                                    </span>
                                    <span v-else class="text-amber-700 dark:text-amber-400 bg-amber-500/15 border border-amber-500/30 px-2.5 py-0.5 rounded-lg">
                                        Lebih (+{{ it.difference }})
                                    </span>
                                </td>
                                <td class="py-3 px-3">
                                    <input type="text" v-model="it.notes" placeholder="Catatan (opsional)..."
                                        class="w-full text-xs py-1.5 px-3 bg-surface-800 border border-surface-700 rounded-xl focus:ring-1 focus:ring-primary-500 text-neutral-900 dark:text-white placeholder:text-text-secondary/60" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- CASE B: STOK BY IMEI (SEARCH, FILTER & CHECKLIST CARDS) -->
                <div v-else-if="method === 'by_imei'" class="space-y-4">
                    <!-- Search & Status Filter for IMEI -->
                    <div v-if="pendingItems.length > 0" class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-2.5 pt-1 pb-2 border-b border-surface-700/60">
                        <!-- Status Filter Tabs -->
                        <div class="flex items-center gap-1.5 overflow-x-auto custom-scrollbar pb-1 sm:pb-0">
                            <button type="button" @click="filterImeiStatus = 'all'"
                                class="px-3 py-1.5 rounded-xl text-xs font-bold transition-all shrink-0 cursor-pointer"
                                :class="filterImeiStatus === 'all'
                                    ? 'bg-surface-700 text-text-primary shadow-xs'
                                    : 'text-text-secondary hover:text-text-primary hover:bg-surface-750'">
                                Semua ({{ pendingItems.length }})
                            </button>
                            <button type="button" @click="filterImeiStatus = 'ada'"
                                class="px-3 py-1.5 rounded-xl text-xs font-bold transition-all shrink-0 cursor-pointer flex items-center gap-1"
                                :class="filterImeiStatus === 'ada'
                                    ? 'bg-primary-500/25 border border-primary-500/40 text-emerald-400 shadow-xs'
                                    : 'text-text-secondary hover:text-emerald-400 hover:bg-surface-750'">
                                <Check :size="13" />
                                <span>Ada ({{ summaryStats.totalPhysical }})</span>
                            </button>
                            <button type="button" @click="filterImeiStatus = 'tidak_ada'"
                                class="px-3 py-1.5 rounded-xl text-xs font-bold transition-all shrink-0 cursor-pointer flex items-center gap-1"
                                :class="filterImeiStatus === 'tidak_ada'
                                    ? 'bg-rose-500/25 border border-rose-500/40 text-rose-400 shadow-xs'
                                    : 'text-text-secondary hover:text-rose-400 hover:bg-surface-750'">
                                <X :size="13" />
                                <span>Tidak Ada ({{ summaryStats.totalMissing }})</span>
                            </button>
                            <button v-if="summaryStats.totalUnselected > 0" type="button" @click="filterImeiStatus = 'belum_dipilih'"
                                class="px-3 py-1.5 rounded-xl text-xs font-bold transition-all shrink-0 cursor-pointer flex items-center gap-1"
                                :class="filterImeiStatus === 'belum_dipilih'
                                    ? 'bg-amber-500/25 border border-amber-500/40 text-amber-400 shadow-xs animate-pulse'
                                    : 'text-text-secondary hover:text-amber-400 hover:bg-surface-750'">
                                <span>Belum Dipilih ({{ summaryStats.totalUnselected }})</span>
                            </button>
                        </div>

                        <!-- Search IMEI / Tipe Input -->
                        <div class="relative w-full sm:w-64">
                            <Search :size="14" class="absolute left-3 top-1/2 -translate-y-1/2 text-text-secondary/60 pointer-events-none" />
                            <input type="text" v-model="searchImeiQuery" placeholder="Cari IMEI / unit..."
                                class="w-full text-xs py-2 pl-9 pr-7 bg-surface-750 border border-surface-700 rounded-xl focus:ring-1 focus:ring-primary-500 text-neutral-900 dark:text-white placeholder:text-text-secondary/60" />
                            <button v-if="searchImeiQuery" @click="searchImeiQuery = ''" class="absolute right-2.5 top-1/2 -translate-y-1/2 text-text-secondary hover:text-text-primary cursor-pointer">
                                <X :size="12" />
                            </button>
                        </div>
                    </div>

                    <!-- Cards Container -->
                    <div v-if="filteredPendingImeis.length === 0" class="py-10 text-center text-text-secondary bg-surface-750/30 rounded-2xl border border-dashed border-surface-700/80 p-4 space-y-3">
                        <p class="text-xs font-bold">Tidak ada unit IMEI yang cocok dengan filter atau pencarian ini.</p>
                        <div v-if="searchImeiQuery.trim().length >= 4" class="pt-1">
                            <button type="button" @click="checkImeiInSystem(searchImeiQuery, 'search')" :disabled="lookupLoading"
                                class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-primary-500/15 text-primary-700 dark:text-emerald-300 border border-primary-500/30 text-xs font-bold hover:bg-primary-500/25 transition-all cursor-pointer">
                                <Search :size="14" />
                                <span>{{ lookupLoading ? 'Mengecek Sistem...' : 'Cek Status IMEI "' + searchImeiQuery + '" di Seluruh Sistem' }}</span>
                            </button>
                        </div>
                        <div>
                            <button type="button" @click="filterImeiStatus = 'all'; searchImeiQuery = ''" class="text-xs text-primary-400 hover:underline cursor-pointer">
                                Tampilkan Semua ({{ pendingItems.length }} unit)
                            </button>
                        </div>
                    </div>
                    <div v-else class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                        <div v-for="it in filteredPendingImeis" :key="it.product_detail_id || it.imei"
                        class="p-4 rounded-2xl border transition-all flex flex-col justify-between gap-3"
                        :class="it.is_present === true
                            ? 'bg-surface-800 border-primary-500/50 ring-1 ring-primary-500/20'
                            : (it.is_present === false
                                ? 'bg-rose-500/5 border-rose-300 dark:border-rose-800/60'
                                : 'bg-surface-800 border-surface-700')">

                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-mono text-sm sm:text-base font-black text-neutral-900 dark:text-white tracking-wider">
                                    {{ it.imei }}
                                </div>
                                <div class="text-xs text-text-secondary mt-1 flex flex-wrap items-center gap-2">
                                    <span class="font-bold text-neutral-900 dark:text-white">{{ it.product_name }}</span>
                                    <span v-if="it.storage && it.storage !== '-'" class="px-1.5 py-0.5 rounded bg-surface-700/60 text-[10px] font-mono font-bold text-text-primary border border-surface-600/40">
                                        {{ it.storage }}
                                    </span>
                                    <span v-if="it.color && it.color !== '-'" class="px-1.5 py-0.5 rounded bg-surface-700/80 text-[10px] font-bold text-text-primary border border-surface-600/40">
                                        {{ it.color }}
                                    </span>
                                    <span class="px-1.5 py-0.5 rounded text-[10px] font-black"
                                        :class="it.condition === 'new' 
                                            ? 'bg-primary-500/15 text-primary-800 dark:text-emerald-300 border border-primary-500/30' 
                                            : (it.condition === 'ex_ibox' 
                                                ? 'bg-indigo-500/15 text-indigo-700 dark:text-indigo-300 border border-indigo-500/30' 
                                                : 'bg-amber-500/15 text-amber-800 dark:text-amber-300 border border-amber-500/30')">
                                        {{ it.condition_label || (it.condition === 'new' ? 'Baru' : (it.condition === 'ex_ibox' ? 'Ex iBox' : 'Second')) }}
                                    </span>
                                    <span class="text-text-secondary text-[11px]">{{ it.distributor }}</span>
                                    <span v-if="it.was_previously_audited" class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-amber-500/15 text-amber-400 border border-amber-500/30">
                                        Sudah di-SO
                                    </span>
                                </div>
                            </div>

                            <!-- Status Indicator Pill -->
                            <span class="text-[11px] font-black px-2.5 py-0.5 rounded-full uppercase"
                                :class="it.is_present === true 
                                    ? 'bg-primary-500/15 text-primary-800 dark:text-emerald-300 border border-primary-500/30' 
                                    : (it.is_present === false 
                                        ? 'bg-rose-500/15 text-rose-800 dark:text-rose-300 border border-rose-500/30' 
                                        : 'bg-surface-700/60 text-text-secondary border border-surface-600/40')">
                                {{ it.is_present === true ? 'Ada ✅' : (it.is_present === false ? 'Tidak Ada ❌' : 'Belum Dipilih ⏳') }}
                            </span>
                        </div>

                        <!-- Checklist Action Buttons: Ada (✅) / Tidak Ada (❌) -->
                        <div class="grid grid-cols-2 gap-2 pt-1">
                            <button type="button" @click="it.is_present = true"
                                class="py-2.5 px-3 rounded-xl text-xs sm:text-sm font-bold flex items-center justify-center gap-1.5 transition-all touch-manipulation min-h-[44px] cursor-pointer"
                                :class="it.is_present === true
                                    ? 'bg-primary-600 text-white shadow-sm ring-1 ring-primary-500/40 font-black'
                                    : 'border border-surface-700 bg-surface-750 text-text-secondary hover:text-text-primary hover:bg-surface-700'">
                                <Check :size="16" />
                                <span>Ada ✅</span>
                            </button>
                            <button type="button" @click="it.is_present = false"
                                class="py-2.5 px-3 rounded-xl text-xs sm:text-sm font-bold flex items-center justify-center gap-1.5 transition-all touch-manipulation min-h-[44px] cursor-pointer"
                                :class="it.is_present === false
                                    ? 'bg-rose-600 text-white shadow-sm ring-1 ring-rose-500/40 font-black'
                                    : 'border border-surface-700 bg-surface-750 text-text-secondary hover:text-text-primary hover:bg-surface-700'">
                                <X :size="16" />
                                <span>Tidak Ada ❌</span>
                            </button>
                        </div>

                        <!-- Input Notes if Missing -->
                        <div v-if="it.is_present === false" class="pt-1">
                            <input type="text" v-model="it.notes" placeholder="Alasan tidak ada (misal: servis, display, dll)..."
                                class="w-full text-xs py-2 px-3 bg-surface-800 border border-rose-300 dark:border-rose-800/80 rounded-xl focus:ring-1 focus:ring-rose-500 text-neutral-900 dark:text-white placeholder:text-text-secondary/60" />
                        </div>
                    </div>
                    </div>
                </div>
            </div>

            <!-- Section: Barang Lebih (Surplus) -->
            <div class="bg-surface-800 rounded-3xl border border-surface-700 p-4 sm:p-6 shadow-sm space-y-4">
                <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-3">
                    <div>
                        <h2 class="text-base font-black text-neutral-900 dark:text-white flex items-center gap-2">
                            <AlertTriangle :size="18" class="text-amber-600 dark:text-amber-400" />
                            <span>Barang Lebih (Fisik Ada tapi Tidak di Sistem)</span>
                        </h2>
                        <p class="text-xs text-text-secondary mt-0.5">
                            Catat jika ada barang fisik di toko yang belum terdaftar di sistem.
                        </p>
                    </div>

                    <button type="button" @click="showExcessModal = true"
                        class="px-3.5 py-2 rounded-xl bg-amber-500/15 border border-amber-500/30 text-amber-800 dark:text-amber-300 text-xs font-bold hover:bg-amber-500/25 transition-all flex items-center gap-1.5 cursor-pointer">
                        <Plus :size="16" />
                        <span>Catat Barang Lebih</span>
                    </button>
                </div>

                <!-- List of Excess Items -->
                <div v-if="excessItems.length > 0" class="divide-y divide-surface-700 border border-surface-700 rounded-2xl overflow-hidden">
                    <div v-for="(ex, idx) in excessItems" :key="ex.id || idx" class="p-3.5 flex items-center justify-between gap-3 bg-surface-750/60">
                        <div class="space-y-0.5">
                            <div class="text-xs sm:text-sm font-bold text-neutral-900 dark:text-white flex items-center gap-2">
                                <span>{{ ex.product_name }}</span>
                                <span v-if="ex.brand" class="text-[10px] bg-surface-700/60 px-1.5 py-0.5 rounded font-medium text-text-secondary">{{ ex.brand }}</span>
                                <span v-if="ex.storage" class="text-[10px] bg-primary-500/15 text-primary-800 dark:text-emerald-300 px-1.5 py-0.5 rounded font-bold font-mono">{{ ex.storage }}</span>
                            </div>
                            <div class="text-xs text-text-secondary flex flex-wrap items-center gap-2 font-mono">
                                <span v-if="ex.imei">IMEI: {{ ex.imei }}</span>
                                <span v-else>Jumlah: {{ ex.quantity }} unit</span>
                                <span v-if="ex.notes" class="text-text-secondary font-sans italic">— "{{ ex.notes }}"</span>
                            </div>
                        </div>
                        <button type="button" @click="removeExcessItem(idx)" class="p-2 text-rose-600 dark:text-rose-400 hover:text-rose-700 hover:bg-rose-500/15 rounded-xl transition-colors cursor-pointer">
                            <Trash2 :size="16" />
                        </button>
                    </div>
                </div>
                <div v-else class="text-xs text-text-secondary italic py-2">
                    Belum ada barang lebih yang dicatat.
                </div>
            </div>

            <!-- Section: Foto Bukti SO & Catatan Umum -->
            <div class="bg-surface-800 rounded-3xl border border-surface-700 p-4 sm:p-6 shadow-sm space-y-4">
                <h2 class="text-base font-black text-neutral-900 dark:text-white flex items-center gap-2">
                    <Camera :size="18" class="text-primary-600 dark:text-emerald-400" />
                    <span>Foto Bukti SO & Catatan Tambahan</span>
                </h2>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <!-- Foto Upload -->
                    <div>
                        <label class="block text-xs font-black text-text-secondary uppercase tracking-wider mb-2">
                            Foto Bukti Fisik Stok
                        </label>

                        <div class="flex items-center gap-3">
                            <label class="flex items-center gap-2 px-4 py-2.5 bg-surface-750 border border-dashed border-surface-700 rounded-xl cursor-pointer hover:border-primary-500 transition-colors text-xs font-semibold text-text-primary">
                                <Upload :size="16" class="text-primary-600 dark:text-emerald-400" />
                                <span>Pilih / Ambil Foto</span>
                                <input type="file" accept="image/*" multiple @change="handlePhotoSelect" class="hidden" />
                            </label>
                            <span class="text-xs text-text-secondary">{{ photoPreviews.length }} foto terpilih</span>
                        </div>

                        <!-- Thumbnails Preview -->
                        <div v-if="photoPreviews.length > 0" class="flex flex-wrap gap-2.5 mt-3">
                            <div v-for="(p, pIdx) in photoPreviews" :key="pIdx" class="relative group w-20 h-20 rounded-xl border border-surface-700 overflow-hidden bg-surface-800">
                                <img :src="p" alt="Bukti SO" class="w-full h-full object-cover" />
                                <button type="button" @click="removePhoto(pIdx)"
                                    class="absolute top-1 right-1 p-1 bg-black/80 text-white rounded-full hover:bg-rose-600 transition-colors cursor-pointer">
                                    <X :size="12" />
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Catatan Umum -->
                    <div>
                        <label class="block text-xs font-black text-text-secondary uppercase tracking-wider mb-2">
                            Catatan Tambahan (Opsional)
                        </label>
                        <textarea v-model="generalNotes" rows="3" placeholder="Tuliskan catatan kondisi fisik stok, temuan khusus, atau kendala toko..."
                            class="w-full text-xs sm:text-sm p-3 bg-surface-800 border border-surface-700 rounded-xl focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 text-neutral-900 dark:text-white placeholder:text-text-secondary/60"></textarea>
                    </div>
                </div>
            </div>

            <!-- Sticky Bottom Summary & Submit Dock -->
            <div class="sticky bottom-4 z-30 bg-surface-800/95 backdrop-blur-2xl rounded-2xl sm:rounded-3xl border border-surface-700 p-4 sm:p-5 shadow-xl transition-all">
                <div class="flex flex-col lg:flex-row justify-between items-start lg:items-center gap-4">
                    <!-- Summary Metrics Group -->
                    <div class="flex flex-col sm:flex-row items-start sm:items-center gap-3 sm:gap-5 w-full lg:w-auto">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-2xl bg-primary-500/15 text-primary-600 dark:text-emerald-400 flex items-center justify-center shrink-0 border border-primary-500/30">
                                <ClipboardCheck :size="20" />
                            </div>
                            <div>
                                <div class="text-[10px] uppercase font-black text-text-secondary tracking-wider">Hasil Pemeriksaan</div>
                                <div class="text-sm sm:text-base font-black text-neutral-900 dark:text-white">
                                    {{ summaryStats.totalPhysical }} <span class="font-normal text-text-secondary text-xs">dari {{ summaryStats.totalSystem }} unit</span>
                                </div>
                            </div>
                        </div>

                        <!-- Metrics Badges -->
                        <div class="flex flex-wrap items-center gap-2 text-xs">
                            <div class="px-3 py-1.5 rounded-xl bg-surface-750 border border-surface-700 font-semibold text-text-secondary flex items-center gap-1.5">
                                <span>Sistem:</span>
                                <span class="font-bold font-mono text-neutral-900 dark:text-white">{{ summaryStats.totalSystem }}</span>
                            </div>
                            <div class="px-3 py-1.5 rounded-xl bg-primary-500/15 border border-primary-500/30 font-semibold text-primary-800 dark:text-emerald-300 flex items-center gap-1.5">
                                <span>Fisik Ada:</span>
                                <span class="font-bold font-mono">{{ summaryStats.totalPhysical }}</span>
                            </div>
                            <div v-if="method === 'by_imei' && summaryStats.totalUnselected > 0" class="px-3 py-1.5 rounded-xl bg-amber-500/15 border border-amber-500/40 font-semibold text-amber-800 dark:text-amber-300 flex items-center gap-1.5 animate-pulse">
                                <span>Belum Dipilih:</span>
                                <span class="font-bold font-mono">{{ summaryStats.totalUnselected }}</span>
                            </div>
                            <div v-if="summaryStats.totalMissing > 0" class="px-3 py-1.5 rounded-xl bg-rose-500/15 border border-rose-500/30 font-semibold text-rose-800 dark:text-rose-300 flex items-center gap-1.5">
                                <span>Selisih:</span>
                                <span class="font-bold font-mono">-{{ summaryStats.totalMissing }}</span>
                            </div>
                            <div v-if="summaryStats.totalExcess > 0" class="px-3 py-1.5 rounded-xl bg-amber-500/15 border border-amber-500/30 font-semibold text-amber-800 dark:text-amber-300 flex items-center gap-1.5">
                                <span>Lebih:</span>
                                <span class="font-bold font-mono">+{{ summaryStats.totalExcess }}</span>
                            </div>
                        </div>
                    </div>

                    <!-- Submit Button -->
                    <div class="w-full lg:w-auto">
                        <button v-if="!isReOpnameMode && pendingItems.length === 0 && excessItems.length === 0 && totalAvailableUnits === 0"
                            type="button"
                            disabled
                            class="w-full lg:w-auto px-7 py-3 rounded-2xl bg-surface-750 border border-surface-700 text-text-secondary font-bold text-xs sm:text-sm flex items-center justify-center gap-2 cursor-not-allowed min-h-[48px]">
                            <CheckCircle2 :size="18" class="text-primary-600" />
                            <span>Sudah Selesai di-SO Hari Ini (Reset 05:00 AM)</span>
                        </button>
                        <button v-else
                            type="button"
                            @click="handleVerifyAndSubmit"
                            :disabled="submitting || (pendingItems.length === 0 && excessItems.length === 0)"
                            class="w-full lg:w-auto px-7 py-3 rounded-2xl font-black text-sm shadow-lg transition-all flex items-center justify-center gap-2.5 disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer min-h-[48px]"
                            :class="isReOpnameMode
                                ? 'bg-gradient-to-r from-amber-500 to-amber-600 hover:from-amber-600 hover:to-amber-700 text-slate-950 shadow-amber-500/25'
                                : 'bg-primary-600 hover:bg-primary-500 active:bg-primary-700 text-white shadow-primary-600/25'">
                            <RefreshCw v-if="submitting" :size="18" class="animate-spin" />
                            <RotateCcw v-else-if="isReOpnameMode" :size="18" />
                            <CheckCircle2 v-else :size="18" />
                            <span>{{ submitting ? (isReOpnameMode ? 'Menyimpan Perbaruan SO...' : 'Menyimpan Hasil SO...') : (isReOpnameMode ? 'Perbarui Hasil SO Hari Ini' : 'Simpan & Selesaikan SO') }}</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal Catat Barang Lebih -->
        <div v-if="showExcessModal" class="fixed inset-0 z-[999] flex items-center justify-center p-4 bg-black/80 backdrop-blur-md">
            <div class="bg-surface-800 rounded-3xl max-w-md w-full p-6 border border-surface-700 shadow-2xl space-y-4">
                <div class="flex items-center justify-between border-b border-surface-700 pb-3">
                    <h3 class="text-base font-black text-neutral-900 dark:text-white flex items-center gap-2">
                        <Plus :size="18" class="text-amber-600 dark:text-amber-400" />
                        <span>Tambah Barang Lebih</span>
                    </h3>
                    <button @click="showExcessModal = false" class="p-1.5 rounded-lg text-text-secondary hover:text-text-primary hover:bg-surface-700 transition-colors cursor-pointer">
                        <X :size="18" />
                    </button>
                </div>

                <div class="space-y-3 text-xs">
                    <div>
                        <label class="block font-bold text-text-secondary uppercase mb-1">Merek / Brand</label>
                        <input type="text" v-model="newExcess.brand" placeholder="Misal: iPhone / Samsung / Ugreen"
                            class="w-full py-2.5 px-3 bg-surface-800 border border-surface-700 rounded-xl text-sm text-neutral-900 dark:text-white placeholder:text-text-secondary/60" />
                    </div>

                    <div>
                        <label class="block font-bold text-text-secondary uppercase mb-1">Nama / Tipe Barang *</label>
                        <input type="text" v-model="newExcess.product_name" placeholder="Misal: iPhone 13 / Charger 20W"
                            class="w-full py-2.5 px-3 bg-surface-800 border border-surface-700 rounded-xl text-sm text-neutral-900 dark:text-white placeholder:text-text-secondary/60" />
                    </div>

                    <div v-if="categoryType === 'hp'" class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="block font-bold text-text-secondary uppercase mb-1">Storage (GB)</label>
                            <input type="text" v-model="newExcess.storage" placeholder="Misal: 128 GB"
                                class="w-full py-2.5 px-3 bg-surface-800 border border-surface-700 rounded-xl text-sm text-neutral-900 dark:text-white placeholder:text-text-secondary/60" />
                        </div>
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="block font-bold text-text-secondary uppercase">IMEI Unit</label>
                                <button v-if="newExcess.imei && newExcess.imei.trim().length >= 4" type="button"
                                    @click="checkImeiInSystem(newExcess.imei, 'modal')" :disabled="lookupLoading"
                                    class="text-[10px] font-bold text-primary-600 dark:text-emerald-400 hover:underline cursor-pointer">
                                    {{ lookupLoading ? 'Mengecek...' : '🔍 Cek Sistem' }}
                                </button>
                            </div>
                            <input type="text" v-model="newExcess.imei" @blur="newExcess.imei && newExcess.imei.length >= 10 && checkImeiInSystem(newExcess.imei, 'modal')"
                                placeholder="15 digit IMEI"
                                class="w-full py-2.5 px-3 bg-surface-800 border border-surface-700 rounded-xl text-sm text-neutral-900 dark:text-white placeholder:text-text-secondary/60 font-mono" />
                        </div>
                    </div>

                    <!-- Alert Banner if IMEI exists in system -->
                    <div v-if="lookupResult && lookupResult.found && lookupResult.item" class="p-3 rounded-2xl bg-amber-500/10 border border-amber-500/30 text-amber-800 dark:text-amber-200 text-xs space-y-2">
                        <div class="font-bold flex items-center gap-1.5 text-amber-700 dark:text-amber-300">
                            <span>⚠️ Unit IMEI ini SUDAH TERDAFTAR di Database Sistem!</span>
                        </div>
                        <div class="space-y-0.5 text-[11px] text-text-secondary dark:text-amber-100/80">
                            <div>• Tipe: <strong class="text-neutral-900 dark:text-white">{{ lookupResult.item.brand }} {{ lookupResult.item.product_name }} ({{ lookupResult.item.storage }})</strong> [{{ lookupResult.item.condition_label }}]</div>
                            <div>• Lokasi Terdaftar: <strong class="text-neutral-900 dark:text-white">{{ lookupResult.item.placement_name }}</strong> (Status: {{ lookupResult.item.status }})</div>
                            <div v-if="lookupResult.message" class="italic text-amber-700 dark:text-amber-300 font-medium mt-1">"{{ lookupResult.message }}"</div>
                        </div>
                        <div v-if="lookupResult.item.is_same_branch" class="pt-1">
                            <button type="button" @click="adoptLookupItemToOpname(lookupResult.item)"
                                class="w-full py-1.5 px-3 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-xs shadow cursor-pointer transition-colors">
                                ➕ Masukkan Langsung ke Checklist Audit
                            </button>
                        </div>
                    </div>
                    <div v-else-if="lookupResult && !lookupResult.found" class="p-2.5 rounded-xl bg-emerald-500/10 border border-emerald-500/20 text-emerald-800 dark:text-emerald-300 text-xs">
                        ✅ {{ lookupResult.message }}
                    </div>

                    <div v-else>
                        <label class="block font-bold text-text-secondary uppercase mb-1">Jumlah (Qty)</label>
                        <input type="number" min="1" v-model.number="newExcess.quantity"
                            class="w-full py-2.5 px-3 bg-surface-800 border border-surface-700 rounded-xl text-sm text-neutral-900 dark:text-white placeholder:text-text-secondary/60 font-mono" />
                    </div>

                    <div>
                        <label class="block font-bold text-text-secondary uppercase mb-1">Catatan / Keterangan</label>
                        <textarea v-model="newExcess.notes" rows="2" placeholder="Keterangan asal barang lebih (misal: kiriman dari cabang lain)..."
                            class="w-full py-2 px-3 bg-surface-800 border border-surface-700 rounded-xl text-sm text-neutral-900 dark:text-white placeholder:text-text-secondary/60"></textarea>
                    </div>
                </div>

                <div class="flex items-center justify-end gap-2 pt-2 border-t border-surface-700">
                    <button type="button" @click="showExcessModal = false"
                        class="px-4 py-2.5 rounded-xl text-xs font-bold text-text-secondary hover:bg-surface-700 hover:text-text-primary cursor-pointer">
                        Batal
                    </button>
                    <button type="button" @click="addExcessItem"
                        class="px-4 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-500 text-white font-black text-xs shadow-md cursor-pointer">
                        Simpan Barang Lebih
                    </button>
                </div>
            </div>
        </div>

        <!-- Modal Hasil Cek Status IMEI Sistem -->
        <div v-if="showLookupModal" class="fixed inset-0 z-[999] flex items-center justify-center p-4 bg-black/80 backdrop-blur-md">
            <div class="bg-surface-800 rounded-3xl max-w-md w-full p-6 border border-surface-700 shadow-2xl space-y-4">
                <div class="flex items-center justify-between border-b border-surface-700 pb-3">
                    <h3 class="text-base font-black text-neutral-900 dark:text-white flex items-center gap-2">
                        <Search :size="18" class="text-primary-600 dark:text-emerald-400" />
                        <span>Hasil Pelacakan IMEI Sistem</span>
                    </h3>
                    <button @click="showLookupModal = false" class="p-1.5 rounded-lg text-text-secondary hover:text-text-primary hover:bg-surface-700 transition-colors cursor-pointer">
                        <X :size="18" />
                    </button>
                </div>

                <div v-if="lookupLoading" class="py-8 text-center text-text-secondary space-y-2">
                    <Loader2 :size="24" class="animate-spin mx-auto text-primary-500" />
                    <p class="text-xs">Mencari data IMEI di seluruh database...</p>
                </div>

                <div v-else-if="lookupResult && lookupResult.found && lookupResult.item" class="space-y-3 text-xs">
                    <div class="p-3.5 rounded-2xl bg-surface-750 border border-surface-700 space-y-2">
                        <div class="flex items-center justify-between">
                            <span class="font-mono font-bold text-sm text-neutral-900 dark:text-white">{{ lookupResult.item.imei }}</span>
                            <span class="text-[10px] font-bold px-2 py-0.5 rounded-full"
                                :class="lookupResult.item.condition === 'new' ? 'bg-primary-500/15 text-primary-700 dark:text-emerald-300' : (lookupResult.item.condition === 'ex_ibox' ? 'bg-indigo-500/15 text-indigo-700 dark:text-indigo-300' : 'bg-amber-500/15 text-amber-700 dark:text-amber-300')">
                                {{ lookupResult.item.condition_label }}
                            </span>
                        </div>
                        <div class="text-sm font-bold text-neutral-900 dark:text-white">
                            {{ lookupResult.item.brand }} {{ lookupResult.item.product_name }}
                        </div>
                        <div class="text-text-secondary text-[11px] flex flex-wrap items-center gap-2">
                            <span>Storage: {{ lookupResult.item.storage }}</span>
                            <template v-if="lookupResult.item.color && lookupResult.item.color !== '-'">
                                <span>•</span>
                                <span>Warna: <strong class="text-neutral-900 dark:text-white">{{ lookupResult.item.color }}</strong></span>
                            </template>
                            <span>•</span>
                            <span>Status: <strong class="text-neutral-900 dark:text-white">{{ lookupResult.item.status }}</strong></span>
                        </div>
                        <div class="text-[11px] text-text-secondary">
                            Lokasi Sistem: <strong class="text-neutral-900 dark:text-white">{{ lookupResult.item.placement_name }}</strong>
                        </div>
                    </div>

                    <!-- Explanation -->
                    <div class="p-3 rounded-2xl bg-amber-500/10 border border-amber-500/25 text-amber-800 dark:text-amber-200 text-xs space-y-1">
                        <div class="font-bold">Kenapa tidak muncul di checklist saat ini?</div>
                        <div class="text-[11px] leading-relaxed">{{ lookupResult.message }}</div>
                    </div>

                    <div v-if="lookupResult.item.is_same_branch" class="pt-1">
                        <button type="button" @click="adoptLookupItemToOpname(lookupResult.item)"
                            class="w-full py-2.5 px-4 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white font-black text-xs shadow cursor-pointer transition-colors">
                            ➕ Masukkan Unit Ini ke Checklist SO Sekarang
                        </button>
                    </div>
                </div>

                <div v-else-if="lookupResult && !lookupResult.found" class="py-6 text-center space-y-2">
                    <p class="text-xs text-text-secondary font-medium">{{ lookupResult.message }}</p>
                    <p class="text-[11px] text-text-secondary/70">Silakan catat unit ini pada menu "Barang Lebih".</p>
                </div>

                <div class="flex items-center justify-end pt-2 border-t border-surface-700">
                    <button type="button" @click="showLookupModal = false"
                        class="px-4 py-2 rounded-xl text-xs font-bold text-text-secondary hover:bg-surface-700 hover:text-text-primary cursor-pointer">
                        Tutup
                    </button>
                </div>
            </div>
        </div>

        <!-- Modal Verifikasi Password CS (Menggunakan Password Login CS atau Password Akun Toko) -->
        <PasswordModal v-if="showPasswordModal"
            :show="showPasswordModal"
            mode="password"
            title="Verifikasi Password Akun Toko / CS"
            :description="'Masukkan Password Akun CS (' + (activeCsUser?.name || 'CS') + ') atau Password Akun Toko ini untuk menyelesaikan Stok Opname.'"
            :user="activeCsUser"
            :loading="verifyingPassword"
            :error="passwordModalError"
            @close="showPasswordModal = false; passwordModalError = ''; csPassword = ''; passwordVerified = false"
            @success="handlePasswordSuccess" />

        <!-- Modal Pemulihan Draf SO -->
        <div v-if="showDraftModal && existingDraft" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/70 backdrop-blur-sm">
            <div class="w-full max-w-lg bg-surface-900 border border-surface-700 rounded-3xl p-6 shadow-2xl space-y-5 text-neutral-900 dark:text-white relative overflow-hidden">
                <div class="absolute -top-24 -right-24 w-60 h-60 bg-emerald-500/10 rounded-full blur-3xl pointer-events-none"></div>

                <div class="flex items-center gap-3 relative z-10">
                    <div class="w-12 h-12 rounded-2xl bg-emerald-500/15 border border-emerald-500/30 flex items-center justify-center text-emerald-400 shrink-0">
                        <History :size="24" />
                    </div>
                    <div>
                        <h3 class="text-lg font-black text-white">Draf Sesi SO Ditemukan!</h3>
                        <p class="text-xs text-surface-400">Terdapat data pemeriksaan stok fisik yang belum selesai sebelumnya.</p>
                    </div>
                </div>

                <div class="p-4 rounded-2xl bg-surface-800/80 border border-surface-700 space-y-2.5 text-xs relative z-10">
                    <div class="flex items-center justify-between">
                        <span class="text-surface-400">Toko / Cabang:</span>
                        <strong class="text-white">{{ existingDraft.branchName || 'Cabang Terpilih' }}</strong>
                    </div>
                    <div class="flex items-center justify-between">
                        <span class="text-surface-400">Metode / Kategori:</span>
                        <span class="text-white font-semibold">
                            {{ existingDraft.categoryType === 'hp' ? 'HP' : 'Non-HP' }} • 
                            {{ existingDraft.method === 'by_imei' ? 'SO by IMEI' : 'SO by Unit' }}
                        </span>
                    </div>
                    <div v-if="existingDraft.selectedProductName" class="flex items-center justify-between">
                        <span class="text-surface-400">Tipe / Brand:</span>
                        <span class="text-emerald-400 font-bold truncate max-w-[240px]">{{ existingDraft.selectedProductName }}</span>
                    </div>
                    <div class="flex items-center justify-between">
                        <span class="text-surface-400">Jumlah Barang Tersimpan:</span>
                        <span class="px-2 py-0.5 rounded-full bg-emerald-500/20 text-emerald-300 font-bold">
                            {{ existingDraft.pendingItems?.length || 0 }} unit
                        </span>
                    </div>
                    <div class="flex items-center justify-between border-t border-surface-700/60 pt-2">
                        <span class="text-surface-400">Waktu Tersimpan:</span>
                        <span class="text-surface-300 font-mono">{{ formatDraftTime(existingDraft.savedAt) }}</span>
                    </div>
                </div>

                <div class="text-xs text-surface-400 leading-relaxed relative z-10">
                    Apakah Anda ingin melanjutkan pemeriksaan fisik yang sudah di-SO sebelumnya? Semua centang dan progres ratusan barang akan langsung dipulihkan.
                </div>

                <div class="flex flex-col sm:flex-row items-center justify-end gap-2.5 pt-2 border-t border-surface-750 relative z-10">
                    <button type="button" @click="discardDraft"
                        class="w-full sm:w-auto px-4 py-3 rounded-xl border border-surface-700 hover:bg-surface-800 text-xs font-bold text-surface-400 hover:text-rose-400 transition-colors flex items-center justify-center gap-1.5 cursor-pointer">
                        <Trash2 :size="14" />
                        <span>Hapus & Mulai Baru</span>
                    </button>
                    <button type="button" @click="restoreDraft"
                        class="w-full sm:w-auto px-6 py-3 rounded-xl bg-gradient-to-r from-emerald-600 to-teal-600 hover:from-emerald-500 hover:to-teal-500 text-white font-black text-xs shadow-lg shadow-emerald-500/20 flex items-center justify-center gap-2 cursor-pointer">
                        <ArrowRight :size="15" />
                        <span>Lanjutkan Sesi SO</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
