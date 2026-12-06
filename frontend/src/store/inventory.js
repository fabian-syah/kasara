import { defineStore } from 'pinia'
import { ref, computed } from 'vue'

export const useInventoryStore = defineStore('inventory', () => {
    // State
    const products = ref([])
    const categories = ref([])
    const isLoading = ref(false)
    const searchQuery = ref('')
    const selectedCategory = ref(null)
    const sortBy = ref('name')
    const sortOrder = ref('asc')
    const pagination = ref({
        current_page: 1,
        last_page: 1,
        total: 0,
        per_page: 20
    })
    const stateTotalValue = ref(0)

    // Mock data for demo
    // ... (keep mockProducts and mockCategories as is, they are not used in main flow but good for valid js)

    // Getters
    const filteredProducts = computed(() => {
        let result = [...products.value]

        // Filter by search
        if (searchQuery.value) {
            const query = searchQuery.value.toLowerCase()
            result = result.filter(item =>
                item.imei?.toLowerCase().includes(query) ||
                item.product?.name?.toLowerCase().includes(query) ||
                item.product?.sku?.toLowerCase().includes(query) ||
                item.product?.brand?.toLowerCase().includes(query)
            )
        }

        // Filter by category
        if (selectedCategory.value) {
            result = result.filter(item => item.product?.category === selectedCategory.value)
        }

        // Sort
        result.sort((a, b) => {
            let comparison = 0
            if (sortBy.value === 'name') {
                const nameA = a.product?.name || '';
                const nameB = b.product?.name || '';
                comparison = nameA.localeCompare(nameB)
            } else if (sortBy.value === 'price') {
                comparison = (a.selling_price || 0) - (b.selling_price || 0)
            }
            return sortOrder.value === 'asc' ? comparison : -comparison
        })

        return result
    })

    const lowStockProducts = computed(() => []) // Not applicable for granular items
    const outOfStockProducts = computed(() => []) // Not applicable

    const totalProducts = computed(() => pagination.value.total)

    const totalValue = computed(() => stateTotalValue.value)

    // Actions
    let latestFetchId = 0
    async function fetchProducts(params = {}, silent = false) {
        const fetchId = ++latestFetchId
        if (!silent) {
            isLoading.value = true
        }
        try {
            const m = await import('../api/axios');
            const response = await m.inventory.list(params);

            if (fetchId !== latestFetchId) return

            // Backend returns pagination object { current_page, data: [...], ... }
            if (response.data.data) {
                products.value = response.data.data
                pagination.value = {
                    current_page: response.data.current_page,
                    last_page: response.data.last_page,
                    total: response.data.total,
                    per_page: response.data.per_page,
                    from: response.data.from,
                    to: response.data.to
                }
                // Set Global Total Value from Backend
                stateTotalValue.value = response.data.total_value || 0
            } else {
                products.value = response.data
                // Reset pagination if array returned (should not happen with standard Laravel paginate)
            }

            // Categories logic (optional or separate API)
            // categories.value = ...
        } catch (error) {
            if (error?.code === 'ERR_CANCELED' || error?.name === 'CanceledError' || error?.name === 'AbortError') {
                return
            }
            console.error('Failed to fetch products:', error)
        } finally {
            if (fetchId === latestFetchId) {
                isLoading.value = false
            }
        }
    }

    function setSearchQuery(query) {
        searchQuery.value = query
    }

    function setCategory(category) {
        selectedCategory.value = category
    }

    function setSorting(field, order = 'asc') {
        sortBy.value = field
        sortOrder.value = order
    }

    function updateStock(productId, newStock) {
        const product = products.value.find(p => p.id === productId)
        if (product) {
            product.stock = newStock
        }
    }

    function addProduct(productData) {
        const newId = Math.max(...products.value.map(p => p.id)) + 1
        products.value.push({ ...productData, id: newId })
    }

    function updateProduct(productId, updates) {
        const index = products.value.findIndex(p => p.id === productId)
        if (index > -1) {
            products.value[index] = { ...products.value[index], ...updates }
        }
    }

    function deleteProduct(productId) {
        const index = products.value.findIndex(p => p.id === productId)
        if (index > -1) {
            products.value.splice(index, 1)
        }
    }

    // Real-time Actions
    function pushNewProduct(newProduct) {
        if (!newProduct) return;
        const isNonHp = newProduct.imei === undefined && newProduct.quantity !== undefined;

        if (isNonHp) {
            const index = products.value.findIndex(p =>
                p.product_id === newProduct.product_id &&
                String(p.placement_type || '') === String(newProduct.placement_type || '') &&
                String(p.placement_id || '') === String(newProduct.placement_id || '') &&
                String(p.user_id || '') === String(newProduct.user_id || '')
            );
            if (index > -1) {
                const curr = products.value[index];
                const newQty = Number(newProduct.total_quantity ?? newProduct.quantity ?? 0);
                products.value[index] = {
                    ...curr,
                    ...newProduct,
                    quantity: newQty,
                    total_quantity: newQty,
                };
                return;
            }
        }

        const index = products.value.findIndex(p => p.id === newProduct.id);

        if (index > -1) {
            products.value[index] = { ...products.value[index], ...newProduct };
        } else {
            products.value.unshift(newProduct);
        }
    }

    function handleStockOut(data) {
        if (!data) return;

        // For HP items (items relation)
        if (Array.isArray(data.items)) {
            data.items.forEach(item => {
                updateProduct(item.id, {
                    status: item.status,
                    placement_type: item.placement_type,
                    placement_id: item.placement_id,
                });
            });
        }

        // Resolve source location from StockOut payload so Non-HP matches exact placement
        const sourceType = data.branch_id
            ? 'branch'
            : (data.online_shop_id ? 'online_shop' : (data.warehouse_id ? 'warehouse' : null));
        const sourceId = data.branch_id ?? data.online_shop_id ?? data.warehouse_id ?? null;

        // For Non-HP items
        let nonHpItems = data.non_hp_items;
        if (typeof nonHpItems === 'string') {
            try { nonHpItems = JSON.parse(nonHpItems); } catch (e) { nonHpItems = []; }
        }

        if (Array.isArray(nonHpItems)) {
            nonHpItems.forEach(item => {
                const productInStore = products.value.find(p => {
                    if (Number(p.product_id) !== Number(item.product_id)) return false;
                    if (sourceType && sourceId) {
                        return String(p.placement_type) === String(sourceType) && String(p.placement_id) === String(sourceId);
                    }
                    return true;
                });
                if (productInStore) {
                    const currentQty = parseInt(productInStore.total_quantity ?? productInStore.quantity ?? 0);
                    const newQty = Math.max(0, currentQty - parseInt(item.quantity || 0));
                    updateProduct(productInStore.id, { quantity: newQty, total_quantity: newQty });
                }
            });
        }
    }

    return {
        // State
        products,
        categories,
        isLoading,
        searchQuery,
        selectedCategory,
        sortBy,
        sortOrder,
        // Getters
        filteredProducts,
        lowStockProducts,
        outOfStockProducts,
        totalProducts,
        totalValue,
        // Actions
        fetchProducts,
        setSearchQuery,
        setCategory,
        setSorting,
        updateStock,
        addProduct,
        updateProduct,
        deleteProduct,
        pushNewProduct,
        handleStockOut,
        pagination
    }
})
