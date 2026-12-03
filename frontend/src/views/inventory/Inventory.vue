<script setup>
import { ref, reactive, computed, onMounted, onUnmounted, watch } from "vue";
import { useRouter } from "vue-router";
import { useInventoryStore } from "../../store/inventory";
import { useAuthStore } from "../../store/auth";
import { storeToRefs } from "pinia";
import { useToast } from "../../composables/useToast";
import api, {
  inventory as inventoryApi,
  productTypes as productTypesApi,
  productColors as productColorsApi,
  brands as brandsApi,
  products as productsApi,
  users as usersApi,
  branches as branchesApi,
  warehouses as warehousesApi,
  onlineShops as onlineShopsApi,
  distributors as distributorsApi
} from "../../api/axios";
import { formatCurrency, formatNumber, parseCurrency } from "../../utils/formatters";

// ... (existing code)




import { defineAsyncComponent } from "vue";

// Scanner and modal imported dynamically when needed
const StockOutModal = defineAsyncComponent(() => import("../../components/inventory/StockOutModal.vue"));
const router = useRouter();
const props = defineProps({
  isEmbedded: {
    type: Boolean,
    default: false
  },
  branchId: {
    type: [Number, String],
    default: null
  },
  onlineShopId: {
    type: [Number, String],
    default: null
  },
  pageMode: {
    type: String,
    default: 'inventory', // 'inventory', 'warehouse', 'online_shop', 'distributor'
  },
  title: {
    type: String,
    default: 'Inventory'
  },
  subtitle: {
    type: String,
    default: 'Kelola stok produk di semua cabang'
  },
  hideActions: {
    type: Boolean,
    default: false
  }
});

const apiUrl = import.meta.env.VITE_API_URL || import.meta.env.VITE_API_BASE_URL || 'https://api.stokps.com/api';
const storageUrl = apiUrl.replace(/\/api\/?$/, '');
import {
  Search,
  Package,
  AlertTriangle,
  ArrowDownUp,
  Plus,
  Filter,
  Download,
  RefreshCw,
  Eye,

  ChevronDown,
  TrendingUp,
  TrendingDown,
  Box,
  Smartphone,
  X,
  Building2,
  RotateCcw,
  ShoppingBag,
  Globe,
  PackageSearch,
  LogOut,
  Gift,
  Trophy,
  UserCheck,
  Calendar,
  Percent,
  Archive,
  ChevronLeft,
  ChevronRight,
  Check,
  MapPin,
  Database,
  CheckCircle,
  Loader2,
  ScanBarcode,
  Upload,
  Warehouse,
  Save,
  Pencil,
  Truck
} from "lucide-vue-next";

const inventoryStore = useInventoryStore();
const authStore = useAuthStore();
const toast = useToast();

import { debounce } from "../../utils/debounce";

// Local state
const isLoading = ref(false);
const isInitialLoading = ref(true);
const inventoryItems = ref([]);
const pagination = ref({
  current_page: 1,
  last_page: 1,
  total: 0,
  from: 0,
  to: 0
});
const searchQuery = ref("");
const debouncedSearch = ref("");
const selectedCategory = ref('');
const selectedBrand = ref('');
const selectedCondition = 'all'; // Defaulted
const selectedStockStatus = 'all'; // Defaulted
// Month Filter
const currentDate = new Date();
const currentMonth = currentDate.getMonth() + 1;
const currentYear = currentDate.getFullYear();
const prevDate = new Date();
prevDate.setMonth(prevDate.getMonth() - 1);
const prevMonth = prevDate.getMonth() + 1;
const prevYear = prevDate.getFullYear();

const monthOptions = [
  {
    label: currentDate.toLocaleString('id-ID', { month: 'long', year: 'numeric' }),
    value: { month: currentMonth, year: currentYear }
  },
  {
    label: prevDate.toLocaleString('id-ID', { month: 'long', year: 'numeric' }),
    value: { month: prevMonth, year: prevYear }
  }
];
const selectedMonth = ref(monthOptions[0].value);

const typeList = ref([]);
const brandList = ref([]);
const availableLocations = ref([]);
const selectedLocationKey = ref('all');
const isLocationDropdownOpen = ref(false);
const locationDropdownRef = ref(null);
const locationSearchQuery = ref("");

const filteredLocations = computed(() => {
  if (!locationSearchQuery.value) return availableLocations.value;
  const q = locationSearchQuery.value.toLowerCase();
  return availableLocations.value.filter(loc => 
    loc.label.toLowerCase().includes(q) || 
    loc.type.toLowerCase().includes(q)
  );
});

const selectedLocationLabel = computed(() => {
  if (selectedLocationKey.value === 'all') return 'Semua Lokasi';
  const loc = availableLocations.value.find(l => l.key === selectedLocationKey.value);
  if (!loc) return 'Semua Lokasi';
  const typeLabel = loc.type === 'branch' ? '[Cabang]' : (loc.type === 'online_shop' ? '[Toko]' : (loc.type === 'distributor' ? '[Distributor]' : '[Gudang]'));
  return `${typeLabel} ${loc.label}`;
});

function selectLocation(key) {
  selectedLocationKey.value = key;
  isLocationDropdownOpen.value = false;
  locationSearchQuery.value = "";
  loadInventory(1);
}

const selectedLocationValue = computed(() => {
  if (!selectedLocationKey.value || selectedLocationKey.value === 'all') return null;
  return selectedLocationKey.value.split('_')[1];
});

const effectiveBranchId = computed(() => selectedLocationKey.value?.startsWith('branch_') ? selectedLocationValue.value : '');
const effectiveOnlineShopId = computed(() => selectedLocationKey.value?.startsWith('shop_') ? selectedLocationValue.value : '');
const effectiveWarehouseId = computed(() => selectedLocationKey.value?.startsWith('warehouse_') ? selectedLocationValue.value : '');
const effectiveDistributorId = computed(() => selectedLocationKey.value?.startsWith('distributor_') ? selectedLocationValue.value : '');
let inventoryController = null;
// Column Filters (Faceted)
const filterProduct = ref([])
const filterCapacity = ref([])
const filterBrand = ref([])
const filterDistributorHp = ref([])
const filterDistributorNonHp = ref([])
const filterDistributor = computed({
  get: () => activeTab.value === 'hp' ? filterDistributorHp.value : filterDistributorNonHp.value,
  set: (val) => {
    if (activeTab.value === 'hp') filterDistributorHp.value = val;
    else filterDistributorNonHp.value = val;
  }
});

// Filter Options
const productOptions = ref([])
const capacityOptions = ref([])
const brandOptions = ref([])
const distributorOptionsHp = ref([])
const distributorOptionsNonHp = ref([])
const distributorOptions = computed(() => activeTab.value === 'hp' ? distributorOptionsHp.value : distributorOptionsNonHp.value);

// Dropdown Visibility State
const activeFilterDropdown = ref(null); // 'product', 'capacity', or null

function toggleFilterDropdown(filterName) {
  if (activeFilterDropdown.value === filterName) {
    activeFilterDropdown.value = null;
  } else {
    activeFilterDropdown.value = filterName;
  }
}

// Close dropdown when removing all filters or clicking outside (handled by template click.stop)
function closeFilterDropdown() {
  activeFilterDropdown.value = null;
}

function toggleFilter(filterSet, value) {
  const index = filterSet.indexOf(value);
  if (index === -1) {
    filterSet.push(value);
  } else {
    filterSet.splice(index, 1);
  }
  loadInventory(1); // Trigger reload
}

watch(selectedLocationKey, () => {
  loadInventory(1);
});

function selectAllFilter(filterName) {
  if (filterName === 'brand') {
    filterBrand.value = [...computedBrands.value];
  } else if (filterName === 'product') {
    filterProduct.value = [...computedProducts.value];
  } else if (filterName === 'capacity') {
    filterCapacity.value = [...computedCapacities.value];
  } else if (filterName === 'distributor') {
    filterDistributor.value = [...computedDistributors.value];
  }
  loadInventory(1);
}

function clearFilter(filterName) {
  if (filterName === 'brand') {
    filterBrand.value = [];
  } else if (filterName === 'product') {
    filterProduct.value = [];
  } else if (filterName === 'capacity') {
    filterCapacity.value = [];
  } else if (filterName === 'distributor') {
    filterDistributorHp.value = [];
    filterDistributorNonHp.value = [];
  }
  loadInventory(1);
}

// Fetch Filter Options
async function fetchFilterOptions() {
  try {
    const response = await api.get('/inventory/filter-options', {
      params: { type: activeTab.value }
    });
    productOptions.value = response.data.products;
    capacityOptions.value = response.data.capacities;
    brandOptions.value = response.data.brands;
    
    if (activeTab.value === 'hp') {
      distributorOptionsHp.value = response.data.distributors || [];
    } else {
      distributorOptionsNonHp.value = response.data.distributors || [];
    }
    
    // Also fetch full distributors list to supplement
    await fetchDistributors();
  } catch (error) {
    console.error("Failed to fetch filter options", error);
  }
}

const showStockInModal = ref(false);
const selectedItems = ref([]);
const showStockOutModal = ref(false);

const openStockOutModal = () => {
  if (selectedItems.value.length === 0) {
    toast.warning("Pilih minimal satu barang untuk dikeluarkan");
    return;
  }
  showStockOutModal.value = true;
};

const handleStockOutSuccess = () => {
  showStockOutModal.value = false;
  selectedItems.value = [];
  loadInventory(pagination.value.current_page);
};

// Detail Modal
const showDetailModal = ref(false);
const selectedItemDetail = ref(null);
const openDetailModal = (item) => {
  selectedItemDetail.value = item;
  showDetailModal.value = true;
};

// Image Lightbox
const showLightbox = ref(false);
const lightboxSource = ref("");
const openLightbox = (src) => {
  lightboxSource.value = src;
  showLightbox.value = true;
};

// Tab Switch
const activeTab = ref("hp"); // 'hp' or 'non-hp'

// Watch tab change to reload data and reset filters
watch(activeTab, () => {
  // Reset search and filters on tab change
  searchQuery.value = "";
  debouncedSearch.value = "";
  filterProduct.value = [];
  filterCapacity.value = [];
  filterBrand.value = [];
  filterDistributorHp.value = [];
  filterDistributorNonHp.value = [];

  loadInventory(1);
  fetchFilterOptions();
});



const filterSearchQuery = reactive({
  brand: '',
  product: '',
  capacity: '',
  distributor: '',
  location: ''
});

async function loadInventory(page = 1) {
  if (inventoryController) inventoryController.abort();
  inventoryController = new AbortController();

  isLoading.value = true;
  try {
    const params = {
      page: page,
      search: debouncedSearch.value,
      type: activeTab.value,
      product: filterProduct.value.join(','),
      capacity: filterCapacity.value.join(','),
      brand: filterBrand.value.join(','),
      distributor: filterDistributor.value.join(','),
      month: selectedMonth.value?.month,
      year: selectedMonth.value?.year,
      per_page: 50, // Limit per page to reduce DOM nodes and main-thread work
      signal: inventoryController.signal
    };

    if (props.isEmbedded) {
      if (props.branchId) params.branch_id = props.branchId;
      if (props.onlineShopId) params.online_shop_id = props.onlineShopId;
    }

    if (props.pageMode === 'inventory') {
      if (effectiveBranchId.value) params.branch_id = effectiveBranchId.value;
      if (effectiveOnlineShopId.value) params.online_shop_id = effectiveOnlineShopId.value;
      if (effectiveWarehouseId.value) params.warehouse_id = effectiveWarehouseId.value;
      if (effectiveDistributorId.value) params.distributor_id = effectiveDistributorId.value;
    }

    if (props.pageMode === 'online_shop') {
      params.placement_type = 'online_shop';
      if (props.onlineShopId) params.online_shop_id = props.onlineShopId;
    } else if (props.pageMode === 'warehouse') {
      params.placement_type = 'warehouse';
    } else if (props.pageMode === 'distributor') {
      params.placement_type = 'distributor';
      if (authStore.user?.distributor_id) {
        params.distributor_id = authStore.user.distributor_id;
      }
    }

    await inventoryStore.fetchProducts(params);

    inventoryItems.value = inventoryStore.products;
    pagination.value = inventoryStore.pagination;

  } catch (error) {
    if (error.name === 'AbortError') return;
    console.error("Error loading inventory:", error);
    toast.error("Gagal memuat data inventory");
  } finally {
    isLoading.value = false;
    isInitialLoading.value = false;
  }
}

const filteredInventoryItems = computed(() => {
  let results = inventoryItems.value;
  
  if (filterDistributor.value.length > 0) {
    results = results.filter(item => {
      const name = (
        item.distributor?.name || 
        item.distributor_name || 
        item.supplier_name || 
        item.latest_distributor || 
        item.latest_supplier || 
        '-'
      ).toLowerCase();
      
      return filterDistributor.value.some(f => name.includes(f.toLowerCase()));
    });
  }
  
  return results;
});

const locations = ref([]);

const canFilterBranch = computed(() => {
  if (props.pageMode !== 'inventory') return true;
  const role = (authStore.userRole || '').toLowerCase();
  return ['super_admin', 'audit', 'owner', 'analist', 'leader'].some(r => role.includes(r));
});

const canEditInventory = computed(() => {
  const role = (authStore.userRole || '').toLowerCase();
  return ['super_admin', 'audit', 'owner', 'admin_produk'].some(r => role.includes(r));
});

// Edit Modal State
const showEditModal = ref(false);
const isSavingUpdate = ref(false);
const editingItem = ref(null);
const editColorOptions = ref([]);
const csPasswordReadonly = ref(true);
const colorInputReadonly = ref(true);
const editForm = ref({
  imei: '',
  storage: '',
  color: '',
  cost_price: 0,
  selling_price: 0,
  status: 'available',
  notes: '',
  password: '',
  inventory_user_id: null
});

function canUserEditItem(item) {
  const role = (authStore.userRole || '').toLowerCase();
  if (['audit', 'leader'].includes(role)) return false;
  const isAdmin = ['super_admin', 'audit', 'owner', 'admin_produk'].some(r => role.includes(r));
  if (isAdmin) return true;

  // For HP items, non-admin staff can always open Edit to set/update Warna (price remains locked if > 0)
  if (activeTab.value === 'hp' || Boolean(item?.imei)) {
    return true;
  }

  // For Non-HP items, only allow editing if price is currently 0
  const price = item.selling_price || item.price || 0;
  return Number(price) === 0;
}

const isInventoryUser = computed(() => {
  const role = (authStore.userRole || '').toLowerCase();
  return !['super_admin', 'audit', 'owner', 'admin_produk'].some(r => role.includes(r));
});

const isSellingPriceLocked = computed(() => {
  if (!isInventoryUser.value || !editingItem.value) return false;
  const price = Number(editingItem.value.selling_price || editingItem.value.price || 0);
  return price > 0;
});

const displayCostPrice = computed({
  get: () => formatNumber(editForm.value.cost_price),
  set: (val) => {
    editForm.value.cost_price = parseCurrency(val);
  }
});

const displaySellingPrice = computed({
  get: () => formatNumber(editForm.value.selling_price),
  set: (val) => {
    editForm.value.selling_price = parseCurrency(val);
  }
});

async function loadEditColorOptions(item) {
  editColorOptions.value = [];
  if (!item?.product_id && !item?.product?.name) return;
  try {
    const res = await productColorsApi.options({
      product_id: item.product_id || undefined,
      type_name: item.product?.name || undefined,
      condition: item.condition || undefined,
      ram: item.ram || undefined,
      storage: item.storage || undefined,
    });
    editColorOptions.value = res.data?.data || [];
  } catch (e) {
    console.error("Failed loading color options:", e);
  }
}

async function openEditModal(item) {
  editingItem.value = item;
  csPasswordReadonly.value = true;
  colorInputReadonly.value = true;
  editForm.value = {
    imei: item.imei || '',
    storage: item.storage || '',
    color: item.color || '',
    cost_price: item.cost_price || 0,
    selling_price: item.selling_price || item.price || 0,
    status: item.status || 'available',
    notes: item.notes || '',
    password: '',
    inventory_user_id: null
  };

  if (activeTab.value === 'hp' || item.imei) {
    loadEditColorOptions(item);
  } else {
    editColorOptions.value = [];
  }
  
  if (isInventoryUser.value) {
    await fetchMyInventoryUsers();
    // Auto select if only one user
    if (myInventoryUsers.value.length === 1) {
      editForm.value.inventory_user_id = myInventoryUsers.value[0].id;
    }
  }
  
  showEditModal.value = true;
}

async function saveInventoryUpdate() {
  if (!editingItem.value) return;

  if (isInventoryUser.value) {
    if (!editForm.value.inventory_user_id) {
      toast.error("Silakan pilih akun CS terlebih dahulu");
      return;
    }
    if (!editForm.value.password) {
      toast.error("Silakan masukkan Password akun CS yang dipilih");
      return;
    }
  }
  
  isSavingUpdate.value = true;
  try {
    const response = await api.post(`/inventory/${editingItem.value.id}`, editForm.value);
    if (response.data.success) {
      toast.success("Inventory berhasil diupdate");
      showEditModal.value = false;
      loadInventory(pagination.value.current_page);
    }
  } catch (error) {
    console.error("Update failed:", error);
    toast.error(error.response?.data?.message || "Gagal mengupdate inventory");
  } finally {
    isSavingUpdate.value = false;
  }
}


const computedBrands = computed(() => {
  return brandOptions.value.filter(b => b.toLowerCase().includes(filterSearchQuery.brand.toLowerCase()));
});

const computedProducts = computed(() => {
  return productOptions.value.filter(p => p.toLowerCase().includes(filterSearchQuery.product.toLowerCase()));
});

const computedCapacities = computed(() => {
  return capacityOptions.value.filter(c => c.toLowerCase().includes(filterSearchQuery.capacity.toLowerCase()));
});

const computedDistributors = computed(() => {
  return distributorOptions.value.filter(d => d.toLowerCase().includes(filterSearchQuery.distributor.toLowerCase()));
});

const computedLocations = computed(() => {
  return availableLocations.value.filter(loc => loc.label.toLowerCase().includes(filterSearchQuery.location.toLowerCase()));
});

// Watchers
watch([debouncedSearch, filterProduct, filterCapacity, filterBrand, filterDistributorHp, filterDistributorNonHp, selectedMonth], () => {
  loadInventory(1);
});

// Sync distributor options from loaded products to catch manual entries
watch(() => inventoryStore.products, (items) => {
  if (items && items.length > 0) {
    items.forEach(item => {
      const name = item.distributor?.name || item.distributor_name || item.supplier_name || item.latest_distributor || item.latest_supplier;
      if (!name) return;

      const cat = (item.product?.category || item.category || '').toLowerCase();
      const isHp = cat === 'imei' || cat === 'hp / gadget' || cat === 'hp/gadget';
      
      const targetOptions = isHp ? distributorOptionsHp : distributorOptionsNonHp;
      
      if (!targetOptions.value.some(o => o.toLowerCase() === name.toLowerCase())) {
        targetOptions.value.push(name);
        targetOptions.value.sort((a, b) => a.localeCompare(b));
      }
    });
  }
}, { immediate: true });

// Auto-normalize casing of selected filters to match available options
// This prevents case-sensitive backend mismatch
watch(distributorOptionsHp, (newOptions) => {
  if (filterDistributorHp.value.length > 0) {
    filterDistributorHp.value = filterDistributorHp.value.map(selected => {
      const match = newOptions.find(o => o.toLowerCase() === selected.toLowerCase());
      return match || selected;
    });
  }
});

watch(distributorOptionsNonHp, (newOptions) => {
  if (filterDistributorNonHp.value.length > 0) {
    filterDistributorNonHp.value = filterDistributorNonHp.value.map(selected => {
      const match = newOptions.find(o => o.toLowerCase() === selected.toLowerCase());
      return match || selected;
    });
  }
});

watch(() => props.branchId, () => {
  loadInventory(1);
});

watch(() => props.onlineShopId, () => {
  loadInventory(1);
});


function changePage(page) {
  if (page >= 1 && page <= pagination.value.last_page) {
    loadInventory(page);
  }
}

/**
 * Helper to filter incoming real-time stock events based on user location context
 * and active UI location filters.
 */
const shouldProcessEchoEvent = (item) => {
  if (!item) return false;

  // Extract placement/branch/shop info from the event payload
  const itemBranchId = item.branch_id || (item.placement_type === 'branch' ? item.placement_id : null);
  const itemShopId = item.online_shop_id || (item.placement_type === 'online_shop' ? item.placement_id : null);
  const itemWarehouseId = item.warehouse_id || (item.placement_type === 'warehouse' ? item.placement_id : null);
  const itemDistributorId = item.distributor_id || (item.placement_type === 'distributor' ? item.placement_id : null);

  // 1. Active Specific UI Location Filter Context
  if (selectedLocationKey.value && selectedLocationKey.value !== 'all') {
    if (effectiveBranchId.value && String(itemBranchId) !== String(effectiveBranchId.value)) return false;
    if (effectiveOnlineShopId.value && String(itemShopId) !== String(effectiveOnlineShopId.value)) return false;
    if (effectiveWarehouseId.value && String(itemWarehouseId) !== String(effectiveWarehouseId.value)) return false;
    if (effectiveDistributorId.value && String(itemDistributorId) !== String(effectiveDistributorId.value)) return false;
    
    // Filter mismatched empty mappings
    if (effectiveBranchId.value && !itemBranchId) return false;
    if (effectiveOnlineShopId.value && !itemShopId) return false;
    if (effectiveWarehouseId.value && !itemWarehouseId) return false;
    if (effectiveDistributorId.value && !itemDistributorId) return false;

    return true;
  }

  // 2. Restrict by Global Context / User Assigned Assignment
  const role = (authStore.userRole || '').toLowerCase();
  const isPrivileged = ['super_admin', 'audit', 'owner', 'analist'].some(r => role.includes(r));
  
  // Privileged viewing "All Locations" receives all events
  if (isPrivileged) return true;

  // Standard staff are locked strictly to their defined assignments
  const userBranchId = authStore.user?.branch_id;
  const userShopId = authStore.user?.online_shop_id;

  if (userBranchId && String(itemBranchId) !== String(userBranchId)) return false;
  if (userShopId && String(itemShopId) !== String(userShopId)) return false;

  return true;
};




const branches = ref([]);
const { user } = storeToRefs(authStore);

onMounted(() => {
  document.addEventListener('click', handleGlobalClick);
  document.addEventListener('mousedown', handleClickOutside);

  loadInventory();

  // Defer non-critical calls with much shorter delay to reduce LCP/TBT overlap
  setTimeout(() => {
    fetchMyInventoryUsers();
    fetchFilterOptions();
    if (canFilterBranch.value && !props.isEmbedded) {
      fetchLocations();
    }
  }, 300);

  if (window.Echo) {
    window.Echo.channel('inventory')
      .listen('.StockInEvent', (e) => {
        // Limit real-time ingestion to the active or allowed location
        if (!shouldProcessEchoEvent(e.product)) return;

        inventoryStore.pushNewProduct(e.product);
        toast.success(`Stok baru masuk: ${e.product.product?.name || 'Item'}`);
      });

    window.Echo.channel('stock-out')
      .listen('.StockOutEvent', (e) => {
        // Limit stock out events to match selection context
        const affectedItem = e.stockOut?.product || e.stockOut;
        if (affectedItem && !shouldProcessEchoEvent(affectedItem)) return;

        inventoryStore.handleStockOut(e.stockOut);
      });
  }

  setTimeout(() => {
    productTypesApi.list().then(res => {
      typeList.value = res.data.data;
    }).catch(err => console.error("Failed to load types", err));

    brandsApi.list().then(res => {
      brandList.value = res.data.data || res.data;
    }).catch(err => console.error("Failed to load brands", err));
  }, 1200);

  // fetchProvinces(); // Handled by lazy loading in StockOutModal
});

onUnmounted(() => {
  document.removeEventListener('click', handleGlobalClick);
  document.removeEventListener('mousedown', handleClickOutside);

  if (window.Echo) {
    window.Echo.leave('inventory');
    window.Echo.leave('stock-out');
  }
});

function handleGlobalClick(e) {
  if (!e.target.closest('.group')) {
    activeFilterDropdown.value = null;
  }
}

const handleClickOutside = (event) => {
  if (locationDropdownRef.value && !locationDropdownRef.value.contains(event.target)) {
    isLocationDropdownOpen.value = false;
  }
};

watch(searchQuery, debounce((newVal) => {
  debouncedSearch.value = newVal;
}, 300));

watch(debouncedSearch, () => {
  loadInventory(1);
});

const stockOutCategories = ref([
  { id: 'orderan_online', name: 'Orderan Online', icon: 'ShoppingBag', color: 'orange', role: 'toko_online' },
  { id: 'pindah_cabang', name: 'Pindah Cabang', icon: 'ArrowRightLeft', color: 'blue' },
  { id: 'retur', name: 'Retur Barang', icon: 'RotateCcw', color: 'red' },
  { id: 'kesalahan_input', name: 'Kesalahan Input', icon: 'AlertTriangle', color: 'yellow' },
  { id: 'keluar', name: 'Keluar', icon: 'LogOut', color: 'purple' },
]);

const availableStockOutCategories = computed(() => {
  const role = authStore.userRole;
  return stockOutCategories.value.filter(cat => {
    if (cat.role && role !== cat.role && role !== 'super_admin') return false;
    return true;
  });
});

const requiresInventoryUser = computed(() => {
  return ['pindah_cabang', 'inventaris'].includes(selectedStockOutCategory.value);
});

const inventoryUsers = ref([]);
const selectedInventoryUser = ref(null);
const isLoadingUsers = ref(false);

const myInventoryUsers = ref([]);
const isAccountDropdownOpen = ref(false);

async function fetchMyInventoryUsers() {
  isLoadingUsers.value = true;
  try {
    const params = {};
    if (selectedLocationKey.value && selectedLocationKey.value !== 'all') {
      const [type, id] = selectedLocationKey.value.split(':');
      if (type === 'branch') params.branch_id = id;
      if (type === 'online_shop') params.online_shop_id = id;
    } else if (authStore.user?.branch_id) {
      params.branch_id = authStore.user.branch_id;
    }

    const response = await inventoryApi.myAccounts(params);
    // Show all accounts but mark those without PIN
    const users = (response.data.data || response.data || []);
    myInventoryUsers.value = users;
    inventoryUsers.value = users;
  } catch (e) {
    console.error("Failed to load my inventory users", e);
  } finally {
    isLoadingUsers.value = false;
  }
}

function selectAccount(user) {
  if (!user) return;
  editForm.value.inventory_user_id = user.id;
  isAccountDropdownOpen.value = false;
}

const selectedAccountLabel = computed(() => {
  if (!editForm.value.inventory_user_id) return '-- Pilih Akun CS --';
  const user = myInventoryUsers.value.find(u => u.id === editForm.value.inventory_user_id);
  return user ? `${user.name} (${user.username})` : '-- Pilih Akun CS --';
});

const filteredProducts = computed(() => {
  return inventoryStore.products;
});

const isAllSelected = computed(() => {
  if (filteredProducts.value.length === 0) return false;
  return filteredProducts.value.every(item => isSelected(item));
});

const isSomeSelected = computed(() => {
  if (filteredProducts.value.length === 0) return false;
  const selectedCount = filteredProducts.value.filter(item => isSelected(item)).length;
  return selectedCount > 0 && selectedCount < filteredProducts.value.length;
});

const toggleSelectAll = () => {
  if (isAllSelected.value) {
    selectedItems.value = selectedItems.value.filter(i => i.type !== activeTab.value);
  } else {
    const itemsToAdd = filteredProducts.value.map(item => {
      const copy = { ...item };
      if (!copy.type) copy.type = activeTab.value;
      if (copy.type === 'non-hp' && !copy.out_quantity) copy.out_quantity = 1;
      copy.selling_price = copy.selling_price || 0;
      return copy;
    });
    const existingOther = selectedItems.value.filter(i => i.type !== activeTab.value);
    selectedItems.value = [...existingOther, ...itemsToAdd];
  }
};

function toggleSelect(item) {
  if (!item.type) {
    item.type = activeTab.value;
  }

  const idx = selectedItems.value.findIndex(i => i.id === item.id && i.type === item.type);
  if (idx === -1) {
    if (item.type === 'non-hp') {
      item.out_quantity = 1;
    }
    item.selling_price = item.selling_price || 0;

    selectedItems.value.push(item);
  } else {
    selectedItems.value.splice(idx, 1);
  }
}

function isSelected(item) {
  return selectedItems.value.some(i => i.id === item.id && i.type === activeTab.value);
}

const stats = computed(() => [
  {
    label: "Total Produk",
    value: pagination.value.total,
    icon: Box,
    color: "emerald",
  },
  {
    label: "Nilai Inventori",
    value: formatCurrency(inventoryStore.totalValue),
    icon: TrendingUp,
    color: "emerald",
  }
]);

const currentBranch = ref(null);
const isTogglingReturn = ref(false);

async function fetchCurrentBranch() {
  if (authStore.userBranch?.id) {
    try {
      const response = await branchesApi.get(authStore.userBranch.id);
      currentBranch.value = response.data.data || response.data;
    } catch (e) {
      console.error("Gagal load info branch", e);
    }
  }
}

const warehouses = ref([]);

async function fetchWarehouses() {
  try {
    const response = await warehousesApi.list();
    warehouses.value = response.data.data || response.data;
  } catch (e) {
    console.error("Gagal load warehouses", e);
  }
}

const fetchLocations = async () => {
  try {
    const response = await api.get('/inventory/meta-locations');
    const { branches: bList, online_shops: sList, warehouses: wList, distributors: dList } = response.data;

    const locs = [];

    bList.forEach(b => {
      locs.push({ key: `branch_${b.id}`, value: b.id, label: b.name, type: 'branch', icon: MapPin });
    });

    sList.forEach(s => {
      locs.push({ key: `shop_${s.id}`, value: s.id, label: s.name, type: 'online_shop', icon: ShoppingBag });
    });

    wList.forEach(w => {
      locs.push({ key: `warehouse_${w.id}`, value: w.id, label: w.name, type: 'warehouse', icon: Database });
    });

    dList.forEach(d => {
      locs.push({ key: `distributor_${d.id}`, value: d.id, label: d.name, type: 'distributor', icon: Truck });
    });

    availableLocations.value = locs;
  } catch (err) {
    console.error('Error loading locations:', err);
  }
};

async function fetchBranches() {
  try {
    const response = await branchesApi.list();
    const allBranches = response.data.data || response.data;
    branches.value = allBranches.filter(b => b.is_active);
  } catch (e) {
    console.error("Gagal memuat cabang", e);
  }
}

const onlineShops = ref([]);
const distributors = ref([]);

async function fetchOnlineShops() {
  try {
    const response = await onlineShopsApi.list();
    onlineShops.value = response.data.data || response.data;
  } catch (e) {
    console.error("Gagal load online shops", e);
  }
}

async function fetchDistributors() {
  try {
    const response = await distributorsApi.list();
    const data = response.data.data || response.data;
    distributors.value = data;
    
    // We no longer blindly add all official distributors to the filter options
    // because this mixes HP and Non-HP distributors. The options will be 
    // populated by the backend's filter-options endpoint (if supported) 
    // and by the frontend extracting names from the currently loaded items.
  } catch (e) {
    console.error("Gagal load distributors", e);
  }
}

const categories = computed(() => inventoryStore.categories);

const canToggleReturn = computed(() => {
  const allowedRoles = ['super_admin'];
  return authStore.hasRole(allowedRoles);
});

function getStockStatus(product) {
  if (product.stock === 0)
    return { label: "Habis", class: "bg-red-500/10 text-red-700 dark:text-red-400 font-bold border border-red-500/20" };
  if (product.stock <= product.minStock)
    return { label: "Menipis", class: "bg-amber-500/10 text-amber-700 dark:text-amber-400 font-bold border border-amber-500/20" };
  return { label: "Tersedia", class: "bg-primary-700/10 text-primary-800 dark:bg-emerald-950/60 dark:text-emerald-400 font-bold border border-primary-700/20" };
}



async function exportInventory() {
  try {
    const params = new URLSearchParams({
      type: activeTab.value,
      search: debouncedSearch.value,
      month: selectedMonth.value?.month || '',
      year: selectedMonth.value?.year || '',
      brand: filterBrand.value.join(','),
      product: filterProduct.value.join(','),
      capacity: filterCapacity.value.join(','),
    });


    if (authStore.user?.distributor_id && props.pageMode === 'distributor') {
      params.append('distributor_id', authStore.user.distributor_id);
    }

    const response = await api.get(`/inventory/export?${params.toString()}`, {
      responseType: 'blob'
    });

    const url = window.URL.createObjectURL(new Blob([response.data]));
    const link = document.createElement('a');
    link.href = url;
    link.setAttribute('download', `inventory-${activeTab.value}-${new Date().toISOString().split('T')[0]}.xlsx`);
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.URL.revokeObjectURL(url);
    toast.success("Export berhasil dimulai");
  } catch (error) {
    console.error("Export failed:", error);
    toast.error("Gagal melakukan export");
  }
}

</script>

<template>
  <div class="space-y-6 pb-20">
    <!-- Header Section with fixed height to prevent CLS -->
    <div v-if="!isEmbedded" class="flex flex-col md:flex-row justify-between items-start md:items-end gap-4 min-h-[90px]">
      <div class="flex items-center gap-3">
        <!-- Dynamic Icon based on pageMode -->
        <Warehouse v-if="pageMode === 'warehouse'" :size="32" class="text-amber-500" />
        <Globe v-else-if="pageMode === 'online_shop'" :size="32" class="text-cyan-500" />
        <PackageSearch v-else-if="pageMode === 'distributor'" :size="32" class="text-primary-500" />

        <div>
          <h1 class="text-2xl font-bold text-text-primary tracking-tight">{{ title }}</h1>
          <p class="text-text-secondary mt-1">{{ subtitle }}</p>
        </div>
      </div>
      <div v-if="!hideActions" class="flex flex-wrap gap-2 items-center justify-start md:justify-end w-full md:w-auto">
        <!-- History Buttons -->
        <button class="btn btn-secondary" @click="router.push({ name: 'StockInHistory' })" title="Riwayat Masuk" aria-label="Lihat Riwayat Stok Masuk">
          <Calendar :size="16" />
          <span class="hidden sm:inline">Riwayat Masuk</span>
        </button>
        <button class="btn btn-secondary" @click="router.push({ name: 'FailedInputHistory' })" title="Riwayat Gagal Input" aria-label="Lihat Riwayat Gagal Input">
          <AlertTriangle :size="16" />
          <span class="hidden sm:inline">Gagal Input</span>
        </button>
        <button class="btn btn-secondary" @click="router.push({ name: 'StockOutHistory' })" title="Riwayat Keluar" aria-label="Lihat Riwayat Stok Keluar">
          <ArrowDownUp :size="16" />
          <span class="hidden sm:inline">Riwayat Keluar</span>
        </button>

        <button class="btn btn-secondary" @click="router.push({ name: 'outgoing_transfer_history' })"
          title="Riwayat Transfer Keluar (Pindah Cabang)" aria-label="Lihat Riwayat Transfer Keluar">
          <Truck :size="16" />
          <span class="hidden sm:inline">Trx Keluar</span>
        </button>

        <!-- Keluar Stok Button -->
        <button v-if="!['audit', 'leader'].includes(authStore.userRole)" class="btn" :class="selectedItems.length > 0 ? 'btn-primary' : 'btn-secondary'"
          @click="openStockOutModal" :disabled="selectedItems.length === 0" aria-label="Keluarkan stok item terpilih">
          <ArrowDownUp :size="16" />
          Keluar Stok
          <span v-if="selectedItems.length > 0" class="ml-1 bg-white/20 px-2 py-0.5 rounded-full text-xs">
            {{ selectedItems.length }}
          </span>
        </button>
        <button v-if="!['audit', 'leader'].includes(authStore.userRole)" class="btn btn-primary" @click="router.push({ name: 'StockIn' })">
          <Plus :size="16" />
          Tambah Stok Masuk
        </button>
      </div>
    </div>

    <!-- Stats Section with fixed height to fix CLS -->
    <div class="min-h-[120px]">
      <div v-if="!isEmbedded && !isInitialLoading" class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div v-for="(stat, index) in stats" :key="index" class="card flex items-center gap-4">
          <div class="w-12 h-12 rounded-xl flex items-center justify-center" :class="{
            'bg-blue-600': stat.color === 'blue',
            'bg-emerald-600': stat.color === 'emerald',
            'bg-amber-600': stat.color === 'amber',
            'bg-red-600': stat.color === 'red',
          }">
            <component :is="stat.icon" :size="20" class="text-white" />
          </div>
          <div>
            <p class="text-text-secondary text-sm">{{ stat.label }}</p>
            <p class="text-xl font-bold text-text-primary">{{ stat.value }}</p>
          </div>
        </div>
      </div>
      <!-- Placeholder while initial loading to prevent shift -->
      <div v-else-if="isInitialLoading && !isEmbedded" class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div v-for="i in 2" :key="i" class="card h-[120px] animate-pulse bg-surface-800/50 border-none"></div>
      </div>
    </div>

    <!-- Tab Switcher -->
    <div class="flex space-x-1 rounded-xl bg-surface-800 p-1 w-full md:w-fit overflow-x-auto">
      <button v-for="tab in ['hp', 'non-hp']" :key="tab" @click="activeTab = tab"
        class="w-36 rounded-lg py-2.5 text-sm font-medium leading-5 transition-all duration-200"
        :aria-label="tab === 'hp' ? 'Pilih kategori Unit/HP' : 'Pilih kategori NON HP/NON IMEI'"
        :class="activeTab === tab
          ? 'bg-primary-500 text-white shadow-lg shadow-primary-500/25'
          : 'text-text-secondary hover:bg-surface-700/50 hover:text-white'
          ">
        {{ tab === 'hp' ? 'Unit / HP' : 'NON HP / NON IMEI' }}
      </button>
    </div>

    <div class="card min-h-[110px]">
      <div class="flex flex-col xl:flex-row gap-4 items-start xl:items-center justify-between">
        <!-- Search -->
        <div class="relative w-full xl:w-auto xl:flex-1 min-w-[200px]">
          <label for="inventory-search" class="sr-only">Cari Inventaris</label>
          <Search class="absolute left-3 top-1/2 -translate-y-1/2 text-text-secondary" :size="18" />
          <input id="inventory-search" v-model="searchQuery" type="text" placeholder="Cari produk, SKU, atau IMEI..."
            class="input w-full pl-10" />
        </div>

        <!-- Filters Wrapper -->
        <div class="flex flex-col md:flex-row flex-wrap gap-3 w-full xl:w-auto items-start md:items-center">

          <!-- Location Filter (Global) -->
          <div v-if="!isEmbedded && canFilterBranch" class="relative" ref="locationDropdownRef">
            <button @click="isLocationDropdownOpen = !isLocationDropdownOpen"
              class="btn btn-secondary w-full md:w-auto flex items-center justify-between gap-2 border-surface-700 bg-surface-800 hover:bg-surface-750">
              <div class="flex items-center gap-2 max-w-[200px]">
                <MapPin :size="16" class="text-text-secondary shrink-0" />
                <span class="truncate text-sm">{{ selectedLocationLabel }}</span>
              </div>
              <ChevronDown :size="14" class="text-text-secondary transition-transform duration-200 shrink-0"
                :class="{ 'rotate-180': isLocationDropdownOpen }" />
            </button>
            <div v-if="isLocationDropdownOpen"
              class="absolute z-50 mt-2 w-full md:w-64 bg-surface-800 border border-surface-700 rounded-xl shadow-xl overflow-hidden right-0">
              <div class="p-2 border-b border-surface-700">
                <div class="relative">
                  <Search class="absolute left-2.5 top-1/2 -translate-y-1/2 text-text-secondary" :size="14" />
                  <input v-model="locationSearchQuery" type="text" placeholder="Cari lokasi..."
                    class="w-full bg-surface-900 border border-surface-700 rounded-lg pl-8 pr-3 py-1.5 text-xs text-white focus:outline-none focus:border-primary-500" />
                </div>
              </div>
              <div class="max-h-64 overflow-y-auto py-1">
                <button @click="selectLocation('all')"
                  class="w-full flex items-center px-3 py-2 text-sm text-left hover:bg-surface-700/50"
                  :class="selectedLocationKey === 'all' ? 'text-primary-400 font-bold bg-primary-500/10' : 'text-text-secondary'">
                  Semua Lokasi
                  <Check v-if="selectedLocationKey === 'all'" :size="14" class="ml-auto" />
                </button>
                <button v-for="loc in filteredLocations" :key="loc.key" @click="selectLocation(loc.key)"
                  class="w-full flex items-center gap-2 px-3 py-2 text-sm text-left hover:bg-surface-700/50 group"
                  :class="selectedLocationKey === loc.key ? 'text-primary-400 font-bold bg-primary-500/10' : 'text-text-secondary'">
                  <component :is="loc.icon" :size="14" class="shrink-0"
                    :class="selectedLocationKey === loc.key ? 'text-primary-400' : 'text-text-secondary group-hover:text-primary-400'" />
                  <div class="truncate flex-1">
                    <div class="text-[10px] uppercase font-bold text-surface-400 leading-tight">
                      {{ loc.type === 'branch' ? 'Cabang' : (loc.type === 'online_shop' ? 'Toko' : (loc.type === 'distributor' ? 'Distributor' : 'Gudang')) }}
                    </div>
                    <div class="truncate">{{ loc.label }}</div>
                  </div>
                  <Check v-if="selectedLocationKey === loc.key" :size="14" class="ml-auto shrink-0" />
                </button>
              </div>
            </div>
          </div>

          <!-- Month Filter -->
          <div class="w-full md:w-48">
            <label for="month-filter" class="sr-only">Filter Bulan</label>
            <select id="month-filter" v-model="selectedMonth" class="input w-full bg-surface-800">
              <option v-for="opt in monthOptions" :key="opt.label" :value="opt.value">
                {{ opt.label }}
              </option>
            </select>
          </div>


          <!-- Export -->
          <button @click="exportInventory" class="btn btn-secondary w-full md:w-auto" aria-label="Export Data">
            <Download :size="16" />
            Export
          </button>
        </div>
      </div>
    </div>

    <!-- Selection Info -->
    <div v-if="selectedItems.length > 0"
      class="bg-primary-500/10 border border-primary-500/30 rounded-xl p-4 flex items-center justify-between">
      <p class="text-primary-400 font-medium">
        {{ selectedItems.length }} item dipilih
      </p>
      <button @click="selectedItems = []" class="text-primary-400 hover:text-primary-300 text-sm">
        Batalkan Semua
      </button>
    </div>

    <!-- Table Card with min-height -->
    <div class="card p-0 overflow-hidden min-h-[600px]">
      <div class="table-container overflow-x-auto inventory-table-container">
        <table class="table">
          <thead>
            <tr>
              <th class="w-12">
                <label for="select-all-checkbox" class="flex items-center cursor-pointer">
                  <span class="sr-only">Pilih Semua</span>
                  <input id="select-all-checkbox" type="checkbox" :checked="isAllSelected"
                    @change="toggleSelectAll" class="inv-checkbox border-surface-400" />
                </label>
              </th>

              <template v-if="activeTab === 'hp'">
                <!-- Filterable Brand Column (Faceted) -->
                <th class="cursor-pointer group relative">
                  <button @click="toggleFilterDropdown('brand')" class="flex items-center justify-between w-full font-semibold uppercase tracking-wider text-xs outline-none" aria-label="Filter Merek">
                    <span>Merek</span>
                    <Filter :size="14" :class="filterBrand.length > 0 ? 'text-primary-600 dark:text-primary-400' : 'text-surface-400'" />
                  </button>
                  <!-- Dropdown -->
                  <div v-if="activeFilterDropdown === 'brand'"
                    class="absolute left-0 top-full mt-2 w-48 bg-surface-800 border border-surface-700 rounded-lg shadow-xl z-50 p-2">
                    <div class="px-1 pb-2 border-b border-surface-700 mb-1 sticky top-0 bg-surface-800">
                      <label for="brand-search" class="sr-only">Cari Merek</label>
                      <input id="brand-search" v-model="filterSearchQuery.brand" placeholder="Cari..." class="w-full bg-surface-900 text-xs p-1.5 rounded outline-none border border-surface-700 focus:border-primary-500" @click.stop />
                    </div>
                    <div class="flex items-center justify-between px-1 pb-2 border-b border-surface-700 mb-1.5 text-[10px] font-bold">
                      <button @click.stop="selectAllFilter('brand')" class="text-primary-400 hover:text-primary-300">Pilih Semua</button>
                      <button @click.stop="clearFilter('brand')" class="text-red-400 hover:text-red-300">Hapus Semua</button>
                    </div>
                    <div class="max-h-52 overflow-y-auto custom-scrollbar">
                      <div v-for="option in computedBrands" :key="option"
                        class="flex items-center gap-2 p-1.5 hover:bg-surface-700 rounded cursor-pointer"
                        @click.stop="toggleFilter(filterBrand, option)">
                        <div class="w-4 h-4 border rounded flex items-center justify-center transition-colors"
                          :class="filterBrand.includes(option) ? 'bg-primary-600 border-primary-600' : 'border-surface-500'">
                          <Check v-if="filterBrand.includes(option)" :size="10" class="text-white" />
                        </div>
                        <span class="text-sm text-text-primary truncate">{{ option }}</span>
                      </div>
                      <div v-if="computedBrands.length === 0" class="text-xs text-text-secondary text-center py-2">Tidak ada hasil</div>
                    </div>
                  </div>
                </th>

                <!-- Filterable Product Column (Faceted) -->
                <th class="cursor-pointer group relative">
                  <button @click="toggleFilterDropdown('product')" class="flex items-center justify-between w-full font-semibold uppercase tracking-wider text-xs outline-none" aria-label="Filter Produk">
                    <span>Produk</span>
                    <Filter :size="14" :class="filterProduct.length > 0 ? 'text-primary-600 dark:text-primary-400' : 'text-surface-400'" />
                  </button>
                  <!-- Dropdown -->
                  <div v-if="activeFilterDropdown === 'product'"
                    class="absolute left-0 top-full mt-2 w-56 bg-surface-800 border border-surface-700 rounded-lg shadow-xl z-50 p-2">
                    <div class="px-1 pb-2 border-b border-surface-700 mb-1 sticky top-0 bg-surface-800">
                      <label for="product-search" class="sr-only">Cari Produk</label>
                      <input id="product-search" v-model="filterSearchQuery.product" placeholder="Cari..." class="w-full bg-surface-900 text-xs p-1.5 rounded outline-none border border-surface-700 focus:border-primary-500" @click.stop />
                    </div>
                    <div class="flex items-center justify-between px-1 pb-2 border-b border-surface-700 mb-1.5 text-[10px] font-bold">
                      <button @click.stop="selectAllFilter('product')" class="text-primary-400 hover:text-primary-300">Pilih Semua</button>
                      <button @click.stop="clearFilter('product')" class="text-red-400 hover:text-red-300">Hapus Semua</button>
                    </div>
                    <div class="max-h-52 overflow-y-auto custom-scrollbar">
                      <div v-for="option in computedProducts" :key="option"
                        class="flex items-center gap-2 p-1.5 hover:bg-surface-700 rounded cursor-pointer"
                        @click.stop="toggleFilter(filterProduct, option)">
                        <div class="w-4 h-4 border rounded flex items-center justify-center transition-colors"
                          :class="filterProduct.includes(option) ? 'bg-primary-600 border-primary-600' : 'border-surface-500'">
                          <Check v-if="filterProduct.includes(option)" :size="10" class="text-white" />
                        </div>
                        <span class="text-sm text-text-primary truncate">{{ option }}</span>
                      </div>
                      <div v-if="computedProducts.length === 0" class="text-xs text-text-secondary text-center py-2">Tidak ada hasil</div>
                    </div>
                  </div>
                </th>

                <!-- Filterable Capacity Column (Faceted) -->
                <th class="hidden lg:table-cell cursor-pointer group relative">
                  <button @click="toggleFilterDropdown('capacity')" class="flex items-center justify-between w-full font-semibold uppercase tracking-wider text-xs outline-none" aria-label="Filter Kapasitas">
                    <span>Kapasitas</span>
                    <Filter :size="14" :class="filterCapacity.length > 0 ? 'text-primary-600 dark:text-primary-400' : 'text-surface-400'" />
                  </button>
                  <!-- Dropdown -->
                  <div v-if="activeFilterDropdown === 'capacity'"
                    class="absolute left-0 top-full mt-2 w-48 bg-surface-800 border border-surface-700 rounded-lg shadow-xl z-50 p-2">
                    <div class="px-1 pb-2 border-b border-surface-700 mb-1 sticky top-0 bg-surface-800">
                      <label for="capacity-search" class="sr-only">Cari Kapasitas</label>
                      <input id="capacity-search" v-model="filterSearchQuery.capacity" placeholder="Cari..." class="w-full bg-surface-900 text-xs p-1.5 rounded outline-none border border-surface-700 focus:border-primary-500" @click.stop />
                    </div>
                    <div class="flex items-center justify-between px-1 pb-2 border-b border-surface-700 mb-1.5 text-[10px] font-bold">
                      <button @click.stop="selectAllFilter('capacity')" class="text-primary-400 hover:text-primary-300">Pilih Semua</button>
                      <button @click.stop="clearFilter('capacity')" class="text-red-400 hover:text-red-300">Hapus Semua</button>
                    </div>
                    <div class="max-h-52 overflow-y-auto custom-scrollbar">
                      <div v-for="option in computedCapacities" :key="option"
                        class="flex items-center gap-2 p-1.5 hover:bg-surface-700 rounded cursor-pointer"
                        @click.stop="toggleFilter(filterCapacity, option)">
                        <div class="w-4 h-4 border rounded flex items-center justify-center transition-colors"
                          :class="filterCapacity.includes(option) ? 'bg-primary-600 border-primary-600' : 'border-surface-500'">
                          <Check v-if="filterCapacity.includes(option)" :size="10" class="text-white" />
                        </div>
                        <span class="text-sm text-text-primary">{{ option }}</span>
                      </div>
                      <div v-if="computedCapacities.length === 0" class="text-xs text-text-secondary text-center py-2">Tidak ada hasil</div>
                    </div>
                  </div>
                </th>

                <th class="hidden lg:table-cell">Kondisi</th>
                <th class="hidden lg:table-cell">Warna</th>
                <th>IMEI</th>
                <th class="hidden md:table-cell">Lokasi</th>
                <!-- Filterable Distributor Column (Faceted) -->
                <th class="hidden xl:table-cell cursor-pointer group relative">
                  <button @click="toggleFilterDropdown('distributor')" class="flex items-center justify-between w-full font-semibold uppercase tracking-wider text-xs outline-none" aria-label="Filter Distributor">
                    <span>Distributor</span>
                    <Filter :size="14" :class="filterDistributor.length > 0 ? 'text-primary-600 dark:text-primary-400' : 'text-surface-400'" />
                  </button>
                  <!-- Dropdown -->
                  <div v-if="activeFilterDropdown === 'distributor'"
                    class="absolute left-0 top-full mt-2 w-48 bg-surface-800 border border-surface-700 rounded-lg shadow-xl z-50 p-2">
                    <div class="px-1 pb-2 border-b border-surface-700 mb-1 sticky top-0 bg-surface-800">
                      <label for="distributor-search" class="sr-only">Cari Distributor</label>
                      <input id="distributor-search" v-model="filterSearchQuery.distributor" placeholder="Cari..." class="w-full bg-surface-900 text-xs p-1.5 rounded outline-none border border-surface-700 focus:border-primary-500" @click.stop />
                    </div>
                    <div class="flex items-center justify-between px-1 pb-2 border-b border-surface-700 mb-1.5 text-[10px] font-bold">
                      <button @click.stop="selectAllFilter('distributor')" class="text-primary-400 hover:text-primary-300">Pilih Semua</button>
                      <button @click.stop="clearFilter('distributor')" class="text-red-400 hover:text-red-300">Hapus Semua</button>
                    </div>
                    <div class="max-h-52 overflow-y-auto custom-scrollbar">
                      <div v-for="option in computedDistributors" :key="option"
                        class="flex items-center gap-2 p-1.5 hover:bg-surface-700 rounded cursor-pointer"
                        @click.stop="toggleFilter(filterDistributor, option)">
                        <div class="w-4 h-4 border rounded flex items-center justify-center transition-colors"
                          :class="filterDistributor.includes(option) ? 'bg-primary-600 border-primary-600' : 'border-surface-500'">
                          <Check v-if="filterDistributor.includes(option)" :size="10" class="text-white" />
                        </div>
                        <span class="text-sm text-text-primary truncate">{{ option }}</span>
                      </div>
                      <div v-if="computedDistributors.length === 0" class="text-xs text-text-secondary text-center py-2">Tidak ada hasil</div>
                    </div>
                  </div>
                </th>
                <th class="text-right">Harga Jual</th>
                <th>Status</th>
              </template>

              <!-- Non-HP Columns -->
              <template v-else>
                <th>Merek</th>
                <th>Produk</th>
                <th>Kategori</th>
                <th class="hidden md:table-cell">Lokasi</th>
                <th>Stok</th>
                <th class="text-right">Harga Jual</th>
                <th class="hidden xl:table-cell cursor-pointer group relative">
                  <button @click="toggleFilterDropdown('distributor')" class="flex items-center justify-between w-full font-semibold uppercase tracking-wider text-xs outline-none" aria-label="Filter Distributor">
                    <span>Distributor / Supplier</span>
                    <Filter :size="14" :class="filterDistributor.length > 0 ? 'text-primary-600 dark:text-primary-400' : 'text-surface-400'" />
                  </button>
                  <!-- Dropdown -->
                  <div v-if="activeFilterDropdown === 'distributor'"
                    class="absolute left-0 top-full mt-2 w-48 bg-surface-800 border border-surface-700 rounded-lg shadow-xl z-50 p-2">
                    <div class="px-1 pb-2 border-b border-surface-700 mb-1 sticky top-0 bg-surface-800">
                      <label for="distributor-search-nonhp" class="sr-only">Cari Distributor</label>
                      <input id="distributor-search-nonhp" v-model="filterSearchQuery.distributor" placeholder="Cari..." class="w-full bg-surface-900 text-xs p-1.5 rounded outline-none border border-surface-700 focus:border-primary-500" @click.stop />
                    </div>
                    <div class="flex items-center justify-between px-1 pb-2 border-b border-surface-700 mb-1.5 text-[10px] font-bold">
                      <button @click.stop="selectAllFilter('distributor')" class="text-primary-400 hover:text-primary-300">Pilih Semua</button>
                      <button @click.stop="clearFilter('distributor')" class="text-red-400 hover:text-red-300">Hapus Semua</button>
                    </div>
                    <div class="max-h-52 overflow-y-auto custom-scrollbar">
                      <div v-for="option in computedDistributors" :key="option"
                        class="flex items-center gap-2 p-1.5 hover:bg-surface-700 rounded cursor-pointer"
                        @click.stop="toggleFilter(filterDistributor, option)">
                        <div class="w-4 h-4 border rounded flex items-center justify-center transition-colors"
                          :class="filterDistributor.includes(option) ? 'bg-primary-600 border-primary-600' : 'border-surface-500'">
                          <Check v-if="filterDistributor.includes(option)" :size="10" class="text-white" />
                        </div>
                        <span class="text-sm text-text-primary truncate">{{ option }}</span>
                      </div>
                      <div v-if="computedDistributors.length === 0" class="text-xs text-text-secondary text-center py-2">Tidak ada hasil</div>
                    </div>
                  </div>
                </th>
              </template>

              <th class="hidden xl:table-cell">Catatan</th>
              <th class="text-center">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <template v-if="isLoading">
              <tr v-for="i in 5" :key="'loading-' + i" class="border-b border-surface-700/50">
                <td class="w-12">
                  <div class="w-4 h-4 bg-surface-700 rounded animate-pulse"></div>
                </td>
                <td class="text-sm">
                  <div class="h-4 bg-surface-700 rounded animate-pulse w-16"></div>
                </td>
                <td class="min-w-[200px]">
                  <div class="flex items-center gap-3">
                    <div class="w-10 h-10 bg-surface-700 rounded-lg animate-pulse"></div>
                    <div class="flex-1 space-y-2">
                      <div class="h-4 bg-surface-700 rounded animate-pulse w-3/4"></div>
                      <div class="h-3 bg-surface-800 rounded animate-pulse w-1/2"></div>
                    </div>
                  </div>
                </td>

                <template v-if="activeTab === 'hp'">
                  <td class="hidden lg:table-cell">
                    <div class="h-6 bg-surface-700 rounded-lg animate-pulse w-16"></div>
                  </td>
                  <td class="hidden lg:table-cell">
                    <div class="h-6 bg-surface-700 rounded-lg animate-pulse w-16"></div>
                  </td>
                  <td class="hidden lg:table-cell">
                    <div class="h-6 bg-surface-700 rounded-lg animate-pulse w-16"></div>
                  </td>
                  <td>
                    <div class="h-5 bg-surface-700 rounded animate-pulse w-28 mb-1"></div>
                    <div class="h-3 bg-surface-800 rounded animate-pulse w-20"></div>
                  </td>
                  <td class="hidden md:table-cell">
                    <div class="h-4 bg-surface-700 rounded animate-pulse w-24 mb-1"></div>
                    <div class="h-3 bg-surface-800 rounded animate-pulse w-16"></div>
                  </td>
                  <td class="hidden xl:table-cell">
                    <div class="h-4 bg-surface-700 rounded animate-pulse w-28"></div>
                  </td>
                  <td class="text-right">
                    <div class="h-4 bg-surface-700 rounded animate-pulse w-24 ml-auto"></div>
                  </td>
                  <td>
                    <div class="h-6 bg-surface-700 rounded-lg animate-pulse w-20"></div>
                  </td>
                </template>

                <template v-else>
                  <td>
                    <div class="h-6 bg-surface-700 rounded-lg animate-pulse w-24"></div>
                  </td>
                  <td class="hidden md:table-cell">
                    <div class="h-4 bg-surface-700 rounded animate-pulse w-24 mb-1"></div>
                    <div class="h-3 bg-surface-800 rounded animate-pulse w-16"></div>
                  </td>
                  <td>
                    <div class="h-6 bg-surface-700 rounded animate-pulse w-12"></div>
                  </td>
                  <td class="text-right">
                    <div class="h-4 bg-surface-700 rounded animate-pulse w-24 ml-auto"></div>
                  </td>
                  <td class="hidden xl:table-cell">
                    <div class="h-4 bg-surface-700 rounded animate-pulse w-28"></div>
                  </td>
                </template>

                <td class="hidden xl:table-cell">
                  <div class="h-4 bg-surface-700 rounded animate-pulse w-20"></div>
                </td>
                <td>
                  <div class="flex items-center justify-center gap-2">
                    <div class="w-8 h-8 bg-surface-700 rounded-lg animate-pulse"></div>
                    <div class="w-8 h-8 bg-surface-700 rounded-lg animate-pulse"></div>
                  </div>
                </td>
              </tr>
            </template>
            <tr v-else-if="filteredInventoryItems.length === 0">
              <td colspan="15" class="text-center py-12">
                <div class="flex flex-col items-center justify-center w-full h-full">
                  <Box :size="48" class="text-text-secondary mb-2" />
                  <p class="text-text-secondary text-center">Tidak ada data ditemukan</p>
                </div>
              </td>
            </tr>
            <tr v-else v-for="item in filteredInventoryItems" :key="item.id" 
              v-memo="[item.id, item.status, item.quantity, item.selling_price, item.color, activeTab, isSelected(item)]"
              @click="toggleSelect(item)"
              class="cursor-pointer transition-colors duration-200 hover:bg-surface-700/30"
              :class="isSelected(item) ? 'bg-primary-500/10' : ''">
              <td @click.stop>
                <label :for="'item-select-' + item.id" class="flex items-center cursor-pointer">
                  <span class="sr-only">Pilih item {{ item.product?.name }}</span>
                  <input :id="'item-select-' + item.id" type="checkbox" :checked="isSelected(item)" @change="toggleSelect(item)"
                    class="inv-checkbox border-surface-400" />
                </label>
              </td>
              <td class="text-sm text-text-secondary whitespace-nowrap">
                {{ item.product?.brand || '-' }}
              </td>
              <td class="min-w-[200px]">
                <div class="flex items-center gap-3">
                  <div class="w-10 h-10 bg-surface-700 rounded-lg flex items-center justify-center">
                    <Smartphone v-if="activeTab === 'hp'" :size="16" class="text-text-secondary" />
                    <Box v-else :size="16" class="text-text-secondary" />
                  </div>
                  <div>
                    <p class="font-medium text-text-primary">{{ item.product?.name }}</p>
                    <p v-if="activeTab === 'hp' && item.color" class="text-[11px] text-primary-400 font-medium lg:hidden">
                      Warna: {{ item.color }}
                    </p>
                    <p class="text-[10px] text-text-secondary xl:hidden">
                      Dist: {{ item.distributor?.name || item.distributor_name || item.supplier_name || item.latest_distributor || item.latest_supplier || '-' }}
                    </p>
                  </div>
                </div>
              </td>

              <!-- HP Specific Columns -->
              <template v-if="activeTab === 'hp'">
                <td class="text-sm hidden lg:table-cell">
                  <span class="bg-surface-800 px-3 py-1 rounded-lg text-text-secondary" v-if="item.ram || item.storage">
                    {{ [...new Set([item.ram, item.storage].filter(Boolean))].join('/') }}
                  </span>
                  <span v-else class="text-text-secondary">-</span>
                </td>
                <td class="text-sm hidden lg:table-cell">
                  <span class="badge"
                    :class="item.condition === 'new' ? 'bg-primary-700/10 text-primary-800 dark:bg-emerald-950/60 dark:text-emerald-400 font-bold border border-primary-700/20' : (item.condition === 'ex_ibox' ? 'bg-purple-500/10 text-purple-700 dark:text-purple-400 font-bold border border-purple-500/20' : 'bg-amber-500/10 text-amber-700 dark:text-amber-400 font-bold border border-amber-500/20')">
                    {{ item.condition === 'new' ? 'Baru' : (item.condition === 'ex_ibox' ? 'Ex iBox' : 'Bekas') }}
                  </span>
                </td>
                <td class="text-sm hidden lg:table-cell">
                  <span v-if="item.color" class="inline-flex px-2.5 py-0.5 rounded-lg bg-primary-500/10 text-primary-400 border border-primary-500/20 text-xs font-semibold">
                    {{ item.color }}
                  </span>
                  <span v-else class="text-text-secondary/40">-</span>
                </td>
                <td class="font-mono text-sm">
                  <div class="bg-surface-700/50 px-2 py-1 rounded w-fit text-text-primary">{{ item.imei }}</div>
                  <p class="text-[9px] text-text-secondary mt-1 ml-1 leading-tight">
                    {{ item.created_at ? new Date(item.created_at).toLocaleString('id-ID', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }).replace(',', '') : '-' }}
                  </p>
                </td>
                <td class="text-sm text-text-secondary hidden md:table-cell">
                  <div v-if="item.placement_name" class="font-medium text-text-primary">
                    {{ item.placement_name }}
                    <span class="text-[10px] text-text-secondary block capitalize">
                      {{ item.placement_type?.replace('_', ' ') }}
                    </span>
                  </div>
                  <div v-else>
                    <span class="capitalize">{{ item.placement_type?.replace('_', ' ') }}</span>
                    <span v-if="item.placement_id" class="text-xs ml-1 text-surface-400">#{{ item.placement_id
                    }}</span>
                  </div>
                </td>
                <td class="text-sm text-text-secondary hidden xl:table-cell">
                   {{ item.distributor?.name || item.distributor_name || item.supplier_name || item.latest_distributor || item.latest_supplier || '-' }}
                </td>
                <td class="text-sm font-bold text-neutral-900 dark:text-white text-right">
                  Rp {{ formatNumber(item.selling_price || item.price) }}
                </td>
                <td>
                  <span class="badge"
                    :class="item.status === 'available' ? 'bg-primary-700/10 text-primary-800 dark:bg-emerald-950/60 dark:text-emerald-400 font-bold border border-primary-700/20' : 'bg-surface-700 text-text-primary border border-surface-600'">
                    {{ item.status }}
                  </span>
                </td>
              </template>

              <!-- Non-HP Specific Columns -->
              <template v-else>
                <td>
                  <span v-if="item.product?.non_imei_category" class="px-2.5 py-1 rounded-lg bg-surface-800 text-xs font-bold text-primary-400 border border-primary-500/20 uppercase tracking-tight">
                    {{ item.product.non_imei_category }}
                  </span>
                  <span v-else class="text-text-secondary/30 text-xs italic">Umum</span>
                </td>
                <td class="text-sm text-text-secondary hidden md:table-cell">
                  <div v-if="item.placement_name" class="font-medium text-text-primary">
                    {{ item.placement_name }}
                    <span class="text-[10px] text-text-secondary block capitalize">
                      {{ item.placement_type?.replace('_', ' ') }}
                    </span>
                  </div>
                  <div v-else>
                    <span class="capitalize">{{ item.placement_type?.replace('_', ' ') }}</span>
                    <span v-if="item.placement_id" class="text-xs ml-1 text-surface-400">#{{ item.placement_id }}</span>
                  </div>
                </td>
                <td>
                  <span class="text-lg font-bold text-text-primary">{{ item.quantity }}</span>
                  <span class="text-xs text-text-secondary ml-1">Pcs</span>
                </td>
                <td class="text-sm font-bold text-neutral-900 dark:text-white text-right">
                  Rp {{ formatNumber(item.selling_price || item.price || 0) }}
                </td>
                <td class="text-sm text-text-secondary hidden xl:table-cell">
                   {{ item.distributor?.name || item.distributor_name || item.supplier_name || item.latest_distributor || item.latest_supplier || '-' }}
                </td>
              </template>

              <td class="max-w-[200px] hidden xl:table-cell">
                <span v-if="item.notes" class="text-xs text-text-secondary italic block truncate" :title="item.notes">
                  {{ item.notes }}
                </span>
                <span v-else class="text-text-secondary/30">-</span>
              </td>


              <td @click.stop>
                <div class="flex items-center justify-center gap-2">

                  <button @click.stop="openDetailModal(item)"
                    class="p-2 hover:bg-surface-700 rounded-lg transition-colors"
                    :aria-label="'Lihat detail ' + (item.product?.name || 'barang')">
                    <Eye :size="16" class="text-text-secondary" />
                  </button>
                  <button v-if="canUserEditItem(item)" @click.stop="openEditModal(item)"
                    class="p-2 hover:bg-surface-700 rounded-lg transition-colors"
                    :aria-label="'Edit ' + (item.product?.name || 'barang')">
                    <Pencil :size="16" class="text-primary-400" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Pagination -->
    <div class="flex items-center justify-between mt-4 mb-8" v-if="inventoryStore.pagination.total > 0">
      <div class="text-sm text-text-secondary">
        Showing {{ inventoryStore.pagination.from }} to {{ inventoryStore.pagination.to }} of {{
          inventoryStore.pagination.total }} results
      </div>
      <div class="flex items-center gap-2">
        <button @click="changePage(inventoryStore.pagination.current_page - 1)"
          :disabled="inventoryStore.pagination.current_page === 1"
          class="p-2 rounded-lg hover:bg-surface-700 disabled:opacity-50 disabled:cursor-not-allowed transition-colors text-text-secondary"
          aria-label="Halaman sebelumnya">
          <ChevronLeft :size="20" />
        </button>

        <div class="flex items-center gap-1">
          <button v-for="page in inventoryStore.pagination.last_page" :key="page" @click="changePage(page)"
            v-show="Math.abs(page - inventoryStore.pagination.current_page) <= 2 || page === 1 || page === inventoryStore.pagination.last_page"
            class="w-8 h-8 rounded-lg flex items-center justify-center text-sm font-medium transition-colors"
            :class="page === inventoryStore.pagination.current_page ? 'bg-primary-500 text-white' : 'hover:bg-surface-700 text-text-secondary'">
            <span
              v-if="Math.abs(page - inventoryStore.pagination.current_page) === 2 && page !== 1 && page !== inventoryStore.pagination.last_page">...</span>
            <span v-else>{{ page }}</span>
          </button>
        </div>

        <button @click="changePage(inventoryStore.pagination.current_page + 1)"
          :disabled="inventoryStore.pagination.current_page === inventoryStore.pagination.last_page"
          class="p-2 rounded-lg hover:bg-surface-700 disabled:opacity-50 disabled:cursor-not-allowed transition-colors text-text-secondary"
          aria-label="Halaman berikutnya">
          <ChevronRight :size="20" />
        </button>
      </div>
    </div>

    <!-- Detail Modal -->
    <div v-if="showDetailModal" class="fixed inset-0 z-[60] flex items-center justify-center p-4 sm:p-6">
      <div class="absolute inset-0 bg-surface-950/80 backdrop-blur-sm" @click="showDetailModal = false"></div>
      <div
        class="relative w-full max-w-2xl bg-surface-900 border border-surface-800 rounded-3xl shadow-2xl overflow-hidden animate-in">
        <div class="p-6 border-b border-surface-800 flex justify-between items-center bg-surface-800/50">
          <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-primary-500/20 flex items-center justify-center">
              <Eye :size="20" class="text-primary-400" />
            </div>
            <div>
              <h3 class="text-xl font-bold text-text-primary">Detail Barang</h3>
              <p class="text-xs text-text-secondary mt-0.5">Informasi lengkap unit inventory</p>
            </div>
          </div>
          <button @click="showDetailModal = false"
            class="p-2 hover:bg-surface-700 rounded-xl transition-colors text-text-secondary"
            aria-label="Tutup modal detail">
            <X :size="20" />
          </button>
        </div>

        <div class="p-6 max-h-[70vh] overflow-y-auto custom-scrollbar">
          <div v-if="selectedItemDetail" class="space-y-6">
            <!-- Basic Info -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
              <div class="space-y-4">
                <div>
                  <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Merek &
                    Tipe</label>
                  <p class="text-lg font-bold text-text-primary">{{ selectedItemDetail.product?.brand }} {{
                    selectedItemDetail.product?.name }}</p>
                </div>
                <div>
                  <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Distributor</label>
                  <p class="text-sm font-medium text-text-primary">
                    {{ selectedItemDetail.distributor?.name || selectedItemDetail.distributor_name || selectedItemDetail.supplier_name || selectedItemDetail.latest_distributor || selectedItemDetail.latest_supplier || '-' }}
                  </p>
                </div>
                <div v-if="selectedItemDetail.imei">
                  <label
                    class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">IMEI</label>
                  <p class="font-mono text-primary-400 font-bold tracking-wider">{{ selectedItemDetail.imei }}</p>
                  <p class="text-[10px] text-text-secondary mt-1 font-medium">
                    Masuk: {{ selectedItemDetail.created_at ? new Date(selectedItemDetail.created_at).toLocaleString('id-ID', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '-' }}
                  </p>
                </div>
                <div v-if="activeTab === 'non-hp'">
                  <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Stok
                    Tersedia</label>
                  <p class="text-text-primary font-bold">{{ selectedItemDetail.quantity }} Pcs</p>
                </div>
                <div>
                  <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Harga
                    Jual</label>
                  <p class="text-lg font-bold text-neutral-900 dark:text-white">{{ formatCurrency(selectedItemDetail.selling_price) }}</p>
                </div>
              </div>
              <div class="space-y-4">
                <div>
                  <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Kapasitas
                    &
                    Kondisi</label>
                  <div class="flex flex-wrap gap-2 mt-1">
                    <span v-if="selectedItemDetail.ram || selectedItemDetail.storage"
                      class="bg-surface-800 px-3 py-1 rounded-lg text-sm text-text-primary border border-surface-700">
                      {{ [selectedItemDetail.ram, selectedItemDetail.storage].filter(Boolean).join('/') }}
                    </span>
                    <span class="badge"
                      :class="selectedItemDetail.condition === 'new' ? 'bg-emerald-500/20 text-emerald-400' : (selectedItemDetail.condition === 'ex_ibox' ? 'bg-purple-500/20 text-purple-400' : 'bg-amber-500/20 text-amber-400')">
                      {{
                        selectedItemDetail.condition === 'new' ? 'Baru' :
                          (selectedItemDetail.condition === 'ex_ibox' ?
                            'ExiBox' : 'Bekas')
                      }}
                    </span>
                  </div>
                </div>
                <div v-if="activeTab === 'hp' || selectedItemDetail.imei">
                  <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Warna</label>
                  <p class="text-sm font-semibold text-text-primary">{{ selectedItemDetail.color || '-' }}</p>
                </div>
                <div>
                  <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Lokasi
                    Saat
                    Ini</label>
                  <p class="text-text-primary font-medium">{{ selectedItemDetail.placement_name }}</p>
                  <span class="text-[10px] text-text-secondary uppercase">{{
                    selectedItemDetail.placement_type?.replace('_',
                      ' ') }}</span>
                </div>
                <div v-if="selectedItemDetail.notes">
                  <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Catatan</label>
                  <p class="text-sm text-text-primary italic">"{{ selectedItemDetail.notes }}"</p>
                </div>
              </div>
            </div>

            <!-- Refund Info Section -->
            <div v-if="selectedItemDetail.refund"
              class="bg-primary-500/5 rounded-2xl border border-primary-500/20 overflow-hidden">
              <div class="p-4 bg-primary-500/10 flex items-center gap-2 border-b border-primary-500/20">
                <RotateCcw :size="16" class="text-primary-400" />
                <h4 class="text-sm font-bold text-primary-400 uppercase tracking-widest">Informasi Refund (Barang Masuk)
                </h4>
              </div>
              <div class="p-5 grid grid-cols-1 md:grid-cols-2 gap-6">
                <div class="space-y-4">
                  <div>
                    <label
                      class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Customer</label>
                    <p class="text-text-primary font-bold">{{ selectedItemDetail.refund.customer_name }}</p>
                    <p class="text-xs text-text-secondary">{{ selectedItemDetail.refund.customer_phone }}</p>
                  </div>
                  <div>
                    <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Harga
                      Refund (Modal)</label>
                    <p class="text-lg font-bold text-emerald-400">{{
                      formatCurrency(selectedItemDetail.refund.refund_price)
                    }}</p>
                  </div>
                  <div>
                    <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Alasan
                      Refund</label>
                    <p class="text-sm text-text-primary italic">"{{ selectedItemDetail.refund.reason }}"</p>
                  </div>
                </div>
                <div class="space-y-4">
                  <div>
                    <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Metode
                      Bayar Refund</label>
                    <p class="text-text-primary font-medium">{{ selectedItemDetail.refund.payment_method?.name || '-' }}
                    </p>
                  </div>
                  <div>
                    <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Foto
                      Bukti</label>
                    <div class="flex flex-wrap gap-3 mt-2">
                      <div v-if="selectedItemDetail.refund.photo_unit"
                        @click="openLightbox(storageUrl + '/storage/' + selectedItemDetail.refund.photo_unit)"
                        class="group relative w-20 h-20 sm:w-24 sm:h-24 rounded-xl bg-surface-800 border border-surface-700 overflow-hidden hover:border-primary-500/50 transition-all cursor-pointer">
                        <img :src="storageUrl + '/storage/' + selectedItemDetail.refund.photo_unit"
                          class="w-full h-full object-cover group-hover:scale-110 transition-transform duration-500"
                          :alt="'Foto unit refund ' + selectedItemDetail.product?.name" />
                        <div
                          class="absolute inset-0 bg-black/40 opacity-0 group-hover:opacity-100 flex items-center justify-center transition-opacity">
                          <Eye :size="16" class="text-white" />
                        </div>
                        <span
                          class="absolute bottom-0 left-0 right-0 bg-black/60 text-[8px] text-white text-center py-0.5">Unit</span>
                      </div>
                      <div v-else
                        class="w-20 h-20 sm:w-24 sm:h-24 rounded-xl bg-surface-800 border border-surface-700 border-dashed flex flex-col items-center justify-center text-surface-600">
                        <Smartphone :size="20" />
                        <span class="text-[8px]">No Photo</span>
                      </div>
                      <div v-if="selectedItemDetail.refund.photo_customer"
                        @click="openLightbox(storageUrl + '/storage/' + selectedItemDetail.refund.photo_customer)"
                        class="group relative w-20 h-20 sm:w-24 sm:h-24 rounded-xl bg-surface-800 border border-surface-700 overflow-hidden hover:border-primary-500/50 transition-all cursor-pointer">
                        <img :src="storageUrl + '/storage/' + selectedItemDetail.refund.photo_customer"
                          class="w-full h-full object-cover group-hover:scale-110 transition-transform duration-500"
                          alt="Customer" loading="lazy" />
                        <div
                          class="absolute inset-0 bg-black/40 opacity-0 group-hover:opacity-100 flex items-center justify-center transition-opacity">
                          <Eye :size="16" class="text-white" />
                        </div>
                        <span
                          class="absolute bottom-0 left-0 right-0 bg-black/60 text-[8px] text-white text-center py-0.5">Customer</span>
                      </div>
                      <div v-else
                        class="w-20 h-20 sm:w-24 sm:h-24 rounded-xl bg-surface-800 border border-surface-700 border-dashed flex flex-col items-center justify-center text-surface-600">
                        <UserCheck :size="20" />
                        <span class="text-[8px]">No Photo</span>
                      </div>
                    </div>
                  </div>
                  <div>
                    <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Diinput
                      Oleh</label>
                    <p class="text-xs text-text-primary font-medium">{{ selectedItemDetail.user?.name || '-' }}</p>
                    <p class="text-[10px] text-text-secondary">{{ selectedItemDetail.created_at ? new
                      Date(selectedItemDetail.created_at).toLocaleString('id-ID') : '-' }}</p>
                  </div>
                </div>
              </div>
              <div v-if="selectedItemDetail.refund.notes" class="px-5 pb-5">
                <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Catatan
                  Tambahan</label>
                <p class="text-xs text-text-primary bg-surface-800/50 p-3 rounded-xl border border-surface-700/50">{{
                  selectedItemDetail.refund.notes }}</p>
              </div>
            </div>

            <!-- Trade In Info Section -->
            <div v-if="selectedItemDetail.trade_in"
              class="bg-amber-500/5 rounded-2xl border border-amber-500/20 overflow-hidden">
              <div class="p-4 bg-amber-500/10 flex items-center gap-2 border-b border-amber-500/20">
                <RefreshCw :size="16" class="text-amber-400" />
                <h4 class="text-sm font-bold text-amber-400 uppercase tracking-widest">Informasi Angkat Barang
                  (Trade-In)
                </h4>
              </div>
              <div class="p-5 grid grid-cols-1 md:grid-cols-2 gap-6">
                <div class="space-y-4">
                  <div>
                    <label
                      class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Customer</label>
                    <p class="text-text-primary font-bold">{{ selectedItemDetail.trade_in.customer_name }}</p>
                    <p class="text-xs text-text-secondary">{{ selectedItemDetail.trade_in.customer_phone }}</p>
                  </div>
                  <div>
                    <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Harga
                      Beli</label>
                    <p class="text-lg font-bold text-amber-400">{{ formatCurrency(selectedItemDetail.trade_in.buy_price)
                    }}
                    </p>
                  </div>
                  <div v-if="selectedItemDetail.trade_in.reason">
                    <label
                      class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Alasan</label>
                    <p class="text-sm text-text-primary italic">"{{ selectedItemDetail.trade_in.reason }}"</p>
                  </div>
                </div>
                <div class="space-y-4">
                  <div>
                    <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Metode
                      Bayar</label>
                    <p class="text-text-primary font-medium">{{ selectedItemDetail.trade_in.payment_method?.name || '-'
                    }}
                    </p>
                  </div>
                  <div>
                    <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Foto
                      Bukti</label>
                    <div class="flex flex-wrap gap-3 mt-2">
                      <div v-if="selectedItemDetail.trade_in.photo_unit"
                        @click="openLightbox(storageUrl + '/storage/' + selectedItemDetail.trade_in.photo_unit)"
                        class="group relative w-20 h-20 sm:w-24 sm:h-24 rounded-xl bg-surface-800 border border-surface-700 overflow-hidden hover:border-amber-500/50 transition-all cursor-pointer">
                        <img :src="storageUrl + '/storage/' + selectedItemDetail.trade_in.photo_unit"
                          class="w-full h-full object-cover group-hover:scale-110 transition-transform duration-500"
                          alt="Unit" loading="lazy" />
                        <div
                          class="absolute inset-0 bg-black/40 opacity-0 group-hover:opacity-100 flex items-center justify-center transition-opacity">
                          <Eye :size="16" class="text-white" />
                        </div>
                        <span
                          class="absolute bottom-0 left-0 right-0 bg-black/60 text-[8px] text-white text-center py-0.5">Unit</span>
                      </div>
                      <div v-else
                        class="w-20 h-20 sm:w-24 sm:h-24 rounded-xl bg-surface-800 border border-surface-700 border-dashed flex flex-col items-center justify-center text-surface-600">
                        <Smartphone :size="20" />
                        <span class="text-[8px]">No Photo</span>
                      </div>

                      <div v-if="selectedItemDetail.trade_in.photo_customer"
                        @click="openLightbox(storageUrl + '/storage/' + selectedItemDetail.trade_in.photo_customer)"
                        class="group relative w-20 h-20 sm:w-24 sm:h-24 rounded-xl bg-surface-800 border border-surface-700 overflow-hidden hover:border-amber-500/50 transition-all cursor-pointer">
                        <img :src="storageUrl + '/storage/' + selectedItemDetail.trade_in.photo_customer"
                          class="w-full h-full object-cover group-hover:scale-110 transition-transform duration-500"
                          alt="Customer" />
                        <div
                          class="absolute inset-0 bg-black/40 opacity-0 group-hover:opacity-100 flex items-center justify-center transition-opacity">
                          <Eye :size="16" class="text-white" />
                        </div>
                        <span
                          class="absolute bottom-0 left-0 right-0 bg-black/60 text-[8px] text-white text-center py-0.5">Customer</span>
                      </div>
                      <div v-else
                        class="w-20 h-20 sm:w-24 sm:h-24 rounded-xl bg-surface-800 border border-surface-700 border-dashed flex flex-col items-center justify-center text-surface-600">
                        <UserCheck :size="20" />
                        <span class="text-[8px]">No Photo</span>
                      </div>
                    </div>
                  </div>
                </div>
              </div>
              <div v-if="selectedItemDetail.trade_in.notes" class="px-5 pb-5">
                <label class="text-[10px] font-bold text-text-secondary uppercase tracking-wider block mb-1">Catatan
                  Tambahan</label>
                <p class="text-xs text-text-primary bg-surface-800/50 p-3 rounded-xl border border-surface-700/50">{{
                  selectedItemDetail.trade_in.notes }}</p>
              </div>
            </div>

          </div>
        </div>

        <div class="p-6 border-t border-surface-800 bg-surface-800/30 flex justify-end">
          <button @click="showDetailModal = false" class="btn btn-secondary px-8">Tutup</button>
        </div>
      </div>
    </div>
    
    <!-- Edit Inventory Modal -->
    <div v-if="showEditModal" class="fixed inset-0 z-[60] flex items-center justify-center p-4 sm:p-6">
      <div class="absolute inset-0 bg-surface-950/80 backdrop-blur-sm" @click="showEditModal = false"></div>
      <div class="relative w-full max-w-lg bg-surface-900 border border-surface-800 rounded-3xl shadow-2xl overflow-hidden animate-in max-h-[92vh] flex flex-col">
        <div class="p-6 border-b border-surface-800 flex justify-between items-center bg-surface-800/50 shrink-0">
          <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-primary-500/20 flex items-center justify-center">
              <Pencil :size="20" class="text-primary-400" />
            </div>
            <div>
              <h3 class="text-xl font-bold text-text-primary">Edit Inventory</h3>
              <p class="text-xs text-text-secondary mt-0.5">{{ editingItem?.product?.name }}</p>
            </div>
          </div>
          <button @click="showEditModal = false" class="p-2 hover:bg-surface-700 rounded-xl transition-colors text-text-secondary">
            <X :size="20" />
          </button>
        </div>

        <div class="p-6 space-y-4 overflow-y-auto custom-scrollbar">
          <div>
            <label class="block text-xs font-bold text-text-secondary uppercase mb-1">IMEI</label>
            <input v-model="editForm.imei" type="text" class="input w-full font-mono opacity-50 cursor-not-allowed" disabled />
          </div>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label class="block text-xs font-bold text-text-secondary uppercase mb-1">Kapasitas / RAM</label>
              <input v-model="editForm.storage" type="text" class="input w-full opacity-50 cursor-not-allowed" disabled />
            </div>
            <div v-if="activeTab === 'hp' || editingItem?.imei">
              <label for="edit-inventory-color" class="block text-xs font-bold text-text-secondary uppercase mb-1">Warna</label>
              <input id="edit-inventory-color" v-model="editForm.color" type="text" maxlength="100"
                name="inventory_unit_color" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-form-type="other"
                :readonly="colorInputReadonly" @focus="colorInputReadonly = false" @mousedown="colorInputReadonly = false"
                list="inventory-edit-color-list" placeholder="Ketik atau pilih warna..."
                class="input w-full" />
              <datalist id="inventory-edit-color-list">
                <option v-for="c in editColorOptions" :key="c" :value="c" />
              </datalist>
            </div>
          </div>
          <div v-if="(activeTab === 'hp' || editingItem?.imei) && editColorOptions.length > 0" class="flex flex-wrap gap-1.5">
            <button v-for="c in editColorOptions" :key="'chip-' + c" type="button"
              @click="editForm.color = c"
              class="px-2.5 py-1 rounded-lg text-xs font-medium border transition-colors"
              :class="(editForm.color || '').toLowerCase() === c.toLowerCase()
                ? 'bg-primary-600/20 border-primary-500 text-primary-300'
                : 'bg-surface-800 border-surface-700 text-text-secondary hover:text-text-primary hover:bg-surface-700'">
              {{ c }}
            </button>
          </div>
          <div class="grid grid-cols-2 gap-4">
            <div>
              <label class="block text-xs font-bold text-text-secondary uppercase mb-1">Harga Modal (Rp)</label>
              <div class="relative">
                <span class="absolute left-3 top-1/2 -translate-y-1/2 text-xs font-bold text-text-secondary">Rp</span>
                <input v-model="displayCostPrice" type="text" class="input w-full pl-10" placeholder="0" :disabled="isInventoryUser" />
              </div>
            </div>
            <div>
              <label class="block text-xs font-bold text-text-secondary uppercase mb-1">Harga Jual (Rp)</label>
              <div class="relative">
                <span class="absolute left-3 top-1/2 -translate-y-1/2 text-xs font-bold text-text-secondary">Rp</span>
                <input v-model="displaySellingPrice" type="text"
                  class="input w-full pl-10"
                  :class="{ 'opacity-50 cursor-not-allowed': isSellingPriceLocked }"
                  placeholder="0" :disabled="isSellingPriceLocked" />
              </div>
              <p v-if="isSellingPriceLocked" class="text-[10px] text-amber-400 mt-1">
                Harga sudah terisi — hanya Warna yang dapat diubah.
              </p>
            </div>
          </div>
          <div>
            <label class="block text-xs font-bold text-text-secondary uppercase mb-1">Status</label>
            <select v-model="editForm.status" class="input w-full" :disabled="isInventoryUser">
              <option value="available">Tersedia (Available)</option>
              <option value="sold">Terjual (Sold)</option>
              <option value="retur">Retur / Service</option>
              <option value="missing">Hilang (Missing)</option>
            </select>
          </div>

          <div v-if="isInventoryUser" class="relative">
            <label class="block text-xs font-bold text-text-secondary uppercase mb-1">Pilih Akun CS (Wajib)</label>
            <button @click="isAccountDropdownOpen = !isAccountDropdownOpen" type="button"
              class="input w-full border-emerald-500/30 bg-emerald-500/5 flex items-center justify-between text-left transition-all hover:bg-emerald-500/10"
              :class="{ 'ring-2 ring-emerald-500/50 border-emerald-500': isAccountDropdownOpen }">
              <span class="truncate font-medium" :class="!editForm.inventory_user_id ? 'text-text-secondary' : 'text-emerald-400'">
                {{ selectedAccountLabel }}
              </span>
              <ChevronDown :size="16" class="text-text-secondary transition-transform duration-300" :class="{ 'rotate-180': isAccountDropdownOpen }" />
            </button>
            
            <div v-if="isAccountDropdownOpen" 
              class="absolute z-[70] mt-2 w-full bg-surface-800 border border-surface-700 rounded-2xl shadow-2xl overflow-hidden animate-in fade-in slide-in-from-top-2">
              <div class="max-h-60 overflow-y-auto py-2 custom-scrollbar">
                <button v-for="u in myInventoryUsers" :key="u.id" @click="selectAccount(u)"
                  type="button"
                  class="w-full text-left px-4 py-2.5 hover:bg-surface-700 transition-colors flex flex-col gap-0.5 border-b border-surface-700/50 last:border-0"
                  :disabled="!u"
                  :class="{ 'opacity-50 grayscale cursor-not-allowed': !u, 'bg-emerald-500/10': editForm.inventory_user_id === u.id }">
                  <span class="text-sm font-bold" :class="editForm.inventory_user_id === u.id ? 'text-emerald-400' : 'text-text-primary'">
                    {{ u.name }} ({{ u.username }})
                  </span>
                  <span class="text-[10px] uppercase tracking-wider text-text-secondary">
                    Gunakan Akun Ini
                  </span>
                </button>
                <div v-if="myInventoryUsers.length === 0" class="px-4 py-6 text-center text-text-secondary text-sm">
                  Tidak ada akun CS ditemukan
                </div>
              </div>
            </div>
            <p class="text-[10px] text-text-secondary mt-1">Silakan pilih akun untuk melanjutkan.</p>
          </div>

          <div v-if="!isInventoryUser">
            <label class="block text-xs font-bold text-text-secondary uppercase mb-1">Catatan</label>
            <textarea v-model="editForm.notes" class="input w-full h-24 py-2" placeholder="Catatan tambahan..."></textarea>
          </div>

          <div v-if="isInventoryUser">
            <label for="edit-cs-password" class="block text-xs font-bold text-text-secondary uppercase mb-1">Password Akun CS (Wajib)</label>
            <input id="edit-cs-password" v-model="editForm.password" type="password"
              name="cs_verify_secret" autocomplete="new-password" data-lpignore="true" data-1p-ignore="true" data-form-type="other"
              :readonly="csPasswordReadonly" @focus="csPasswordReadonly = false" @mousedown="csPasswordReadonly = false"
              class="input w-full text-center text-base sm:text-lg font-bold min-h-[44px] py-3 bg-surface-800 border-emerald-500/20 focus:border-emerald-500"
              placeholder="Masukkan password akun CS" />
            <p class="text-[10px] text-text-secondary mt-2">
              Gunakan password login dari akun CS yang dipilih di atas.
            </p>
          </div>
        </div>

        <div class="p-6 border-t border-surface-800 bg-surface-800/30 flex gap-3 shrink-0">
          <button @click="showEditModal = false" class="btn btn-secondary flex-1">Batal</button>
          <button @click="saveInventoryUpdate" :disabled="isSavingUpdate" class="btn btn-primary flex-1 gap-2">
            <Loader2 v-if="isSavingUpdate" :size="18" class="animate-spin" />
            <Save v-else :size="18" />
            {{ isSavingUpdate ? 'Menyimpan...' : 'Simpan Perubahan' }}
          </button>
        </div>
      </div>
    </div>


    <!-- Image Lightbox Modal -->
    <div v-if="showLightbox"
      class="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-black/95 transition-all animate-in"
      @click="showLightbox = false">
      <button @click="showLightbox = false"
        class="absolute top-6 right-6 p-3 bg-white/10 hover:bg-white/20 rounded-full text-white transition-all">
        <X :size="24" />
      </button>
      <img :src="lightboxSource" class="max-w-full max-h-[90vh] object-contain shadow-2xl rounded-lg" @click.stop />
    </div>

    <!-- Stock Out Modal Component -->
    <StockOutModal :show="showStockOutModal" :selectedItems="selectedItems" :activeTab="activeTab"
      @close="showStockOutModal = false" @success="handleStockOutSuccess" />
  </div>
</template>

<style scoped>
.animate-in {
  animation: fadeIn 0.3s ease-out;
}

@keyframes fadeIn {
  from {
    opacity: 0;
  }

  to {
    opacity: 1;
  }
}

.inv-checkbox {
  width: 1.25rem !important;
  height: 1.25rem !important;
  border-radius: 0.375rem !important;
  border: 2px solid #64748b !important;
  background-color: transparent !important;
  cursor: pointer !important;
  appearance: none !important;
  -webkit-appearance: none !important;
  position: relative !important;
  display: inline-block !important;
  flex-shrink: 0 !important;
  transition: all 0.2s ease;
}

.inv-checkbox:hover {
  border-color: var(--color-primary-400) !important;
}

.inv-checkbox:checked {
  background-color: var(--color-primary-500) !important;
  border-color: var(--color-primary-500) !important;
  background-image: url("data:image/svg+xml,%3csvg viewBox='0 0 16 16' fill='white' xmlns='http://www.w3.org/2000/svg'%3e%3cpath d='M12.207 4.793a1 1 0 010 1.414l-5 5a1 1 0 01-1.414 0l-2-2a1 1 0 011.414-1.414L6.5 9.086l4.293-4.293a1 1 0 011.414 0z'/%3e%3c/svg%3e") !important;
  background-size: 100% 100% !important;
  background-position: center !important;
  background-repeat: no-repeat !important;
}

.inv-checkbox:indeterminate {
  background-color: var(--color-primary-500) !important;
  border-color: var(--color-primary-500) !important;
  background-image: url("data:image/svg+xml,%3csvg viewBox='0 0 16 16' fill='white' xmlns='http://www.w3.org/2000/svg'%3e%3crect x='4' y='7' width='8' height='2' rx='1'/%3e%3c/svg%3e") !important;
  background-size: 100% 100% !important;
  background-position: center !important;
  background-repeat: no-repeat !important;
}

.label {
  display: block;
  color: rgb(var(--color-text-secondary));
  margin-bottom: 0.5rem;
  font-weight: 600;
  font-size: 0.875rem;
}

.inventory-table-container {
  content-visibility: auto;
  min-height: 600px;
}

.animate-in {
  animation: fadeIn 0.4s ease-out forwards;
}
</style>
