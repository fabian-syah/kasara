import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '../store/auth'

// Layouts
import MainLayout from '../layouts/MainLayout.vue'

// Auth Views
import Login from '../views/auth/Login.vue'
import UnderConstruction from '../views/audit/UnderConstruction.vue'
import AuditProfit from '../views/audit/AuditProfit.vue'
import AuditStockIn from '../views/audit/AuditStockIn.vue'
import AuditStockOut from '../views/audit/AuditStockOut.vue'

// Lazy-loaded Views
const Dashboard = () => import('../views/admin/Dashboard.vue')
const POS = () => import('../views/cashier/POS.vue')
const Inventory = () => import('../views/inventory/Inventory.vue')
const Products = () => import('../views/products/Products.vue')
const Users = () => import('../views/users/Users.vue')

const Audit = () => import('../views/audit/Audit.vue')
const Reports = () => import('../views/reports/Reports.vue')

const routes = [
    // Auth Routes (Public)
    {
        path: '/login',
        name: 'Login',
        component: Login,
        meta: { requiresGuest: true }
    },

    // TV Dashboard (Fullscreen, uses paired read-only TV device token)
    {
        path: '/tv',
        name: 'TvDashboard',
        component: () => import('../views/tv/TvDashboard.vue'),
        meta: { title: 'TV Dashboard Kasara' }
    },
    // TV QR Activation (mobile-first confirmation page)
    {
        path: '/tv/activate',
        name: 'TvActivate',
        component: () => import('../views/tv/TvActivate.vue'),
        meta: { title: 'Aktivasi Kasara TV' }
    },

    // Main App Routes (Protected)
    {
        path: '/',
        component: MainLayout,
        meta: { requiresAuth: true },
        children: [
            {
                path: '',
                name: 'Dashboard',
                component: Dashboard,
                meta: { title: 'Dashboard', menu: 'dashboard' }
            },
            {
                path: 'pos',
                name: 'POS',
                component: POS,
                meta: {
                    title: 'Kasir (POS)',
                    menu: 'pos',
                    permissions: ['pos.access']
                }
            },
            {
                path: 'reports/brand',
                name: 'BrandReport',
                component: () => import('../views/reports/BrandReport.vue'),
                meta: {
                    title: 'Laporan Brand',
                    menu: 'reports',
                    permissions: ['inventory.view'] // Allow all who can view products for now
                }
            },
            {
                path: 'reports/type',
                name: 'TypeReport',
                component: () => import('../views/reports/TypeReport.vue'),
                meta: {
                    title: 'Laporan Tipe',
                    menu: 'reports',
                    permissions: ['inventory.view']
                }
            },
            {
                path: 'reports/sales',
                name: 'SalesReport',
                component: () => import('../views/reports/SalesReport.vue'),
                meta: {
                    title: 'Laporan Penjualan',
                    menu: 'reports',
                    permissions: ['inventory.view', 'reports.view']
                }
            },
            {
                path: 'reports/profit-history',
                name: 'ProfitHistory',
                component: () => import('../views/reports/ProfitHistory.vue'),
                meta: {
                    title: 'Riwayat Profit',
                    menu: 'analysis_group',
                    permissions: ['reports.profit', 'super_admin', 'analist', 'leader', 'audit']
                }
            },
            {
                path: 'reports/riwayat-profit',
                redirect: { name: 'ProfitHistory' }
            },
            {
                path: 'reports/ranking',
                name: 'BranchRanking',
                component: () => import('../views/reports/BranchRanking.vue'),
                meta: {
                    title: 'Ranking Cabang',
                    menu: 'reports',
                    permissions: ['super_admin', 'analist']
                }
            },
            {
                path: 'admin/leagues',
                name: 'BranchLeague',
                component: () => import('../views/admin/BranchLeague.vue'),
                meta: {
                    title: 'Liga Cabang',
                    menu: 'branch_league',
                    permissions: ['super_admin']
                }
            },
            {
                path: 'distributor/monitoring',
                name: 'DistributorMonitoring',
                component: () => import('../views/distributor/StockMonitoring.vue'),
                meta: {
                    title: 'Monitoring Stok',
                    menu: 'distributor_monitoring',
                    permissions: ['distributor.monitoring']
                }
            },

            {
                path: 'monitoring/online',
                name: 'OnlineStockMonitoring',
                component: () => import('../views/monitoring/OnlineStockMonitoring.vue'),
                meta: {
                    title: 'Monitoring Stok Online',
                    menu: 'online_monitoring',
                    permissions: ['online.monitoring', 'distributor.monitoring']
                }
            },
            {
                path: 'monitoring/warehouse',
                name: 'WarehouseStockMonitoring',
                component: () => import('../views/monitoring/WarehouseStockMonitoring.vue'),
                meta: {
                    title: 'Monitoring Stok Gudang',
                    menu: 'warehouse_monitoring',
                    permissions: ['warehouse.monitoring', 'distributor.monitoring']
                }
            },
            {
                path: 'monitoring/summary',
                name: 'StockSummary',
                component: () => import('../views/monitoring/StockSummary.vue'),
                meta: {
                    title: 'Ringkasan Stok',
                    menu: 'stock_summary',
                    permissions: ['distributor.monitoring', 'online.monitoring', 'warehouse.monitoring']
                }
            },
            {
                path: 'inventory',
                name: 'Inventory',
                component: Inventory,
                meta: {
                    title: 'Inventory',
                    menu: 'inventory',
                    permissions: ['inventory.view', 'audit.view']
                }
            },
            {
                path: 'inventory/history/in',
                name: 'StockInHistory',
                component: () => import('../views/inventory/StockInHistory.vue'),
                meta: {
                    title: 'Daftar Stok Masuk',
                    menu: 'reports',
                    permissions: ['inventory.view', 'audit.view']
                }
            },
            {
                path: 'inventory/failed-inputs',
                name: 'FailedInputHistory',
                component: () => import('../views/inventory/FailedInputHistory.vue'),
                meta: {
                    title: 'Riwayat Gagal Input',
                    menu: 'inventory',
                    permissions: ['inventory.view', 'audit.view']
                }
            },
            {
                path: 'inventory/history/out',
                name: 'StockOutHistory',
                component: () => import('../views/inventory/StockOutHistory.vue'),
                meta: {
                    title: 'Daftar Stok Keluar',
                    menu: 'reports',
                    permissions: ['inventory.view', 'audit.view']
                }
            },
            {
                path: 'inventory/stock-opname',
                alias: ['inventory/data-stok', 'inventory/stok-data'],
                name: 'StockOpname',
                component: () => import('../views/inventory/StockOpname.vue'),
                meta: {
                    title: 'Data Stok',
                    menu: 'inventory_opname',
                    permissions: ['inventory.view', 'audit.view', 'inventory']
                }
            },
            {
                path: 'inventory/opname',
                name: 'StockOpnameRun',
                component: () => import('../views/inventory/StockOpnameRun.vue'),
                meta: {
                    title: 'SO',
                    menu: 'opname_run',
                    permissions: ['inventory.view', 'audit.view', 'inventory']
                }
            },
            {
                path: 'inventory/opname/history',
                name: 'StockOpnameHistory',
                component: () => import('../views/inventory/StockOpnameHistory.vue'),
                meta: {
                    title: 'History Stok Opname',
                    menu: 'opname_history',
                    permissions: ['inventory.view', 'audit.view', 'inventory']
                }
            },
            {
                path: 'inventory/stock-analysis',
                name: 'StockAnalysis',
                component: () => import('../views/inventory/StockAnalysis.vue'),
                meta: {
                    title: 'Analisa Stok',
                    menu: 'stock_analysis',
                    permissions: ['inventory.view', 'audit.view']
                }
            },
            {
                path: 'inventory/sold-analysis',
                name: 'SoldProductsAnalysis',
                component: () => import('../views/inventory/SoldProductsAnalysis.vue'),
                meta: {
                    title: 'Analisa Produk Terjual',
                    menu: 'sold_analysis',
                    permissions: ['inventory.view', 'audit.view']
                }
            },
            {
                path: 'inventory/download-center',
                name: 'DownloadCenter',
                component: () => import('../views/inventory/DownloadCenter.vue'),
                meta: {
                    title: 'Download Center',
                    menu: 'inventory',
                    permissions: ['inventory.view', 'audit.view']
                }
            },
            {
                path: 'inventory/stock-in',
                name: 'StockIn',
                component: () => import('../views/inventory/StockIn.vue'),
                meta: {
                    title: 'Input Barang Masuk',
                    menu: 'inventory', // Highlight Inventory menu
                    permissions: ['inventory.view', 'inventory.manage', 'inventory.stock_in', 'audit.view']
                }
            },
            {
                path: 'inventory/stock-out',
                name: 'StockOut',
                component: () => import('../views/inventory/StockOut.vue'),
                meta: {
                    title: 'Pengeluaran Stok',
                    menu: 'inventory',
                    permissions: ['inventory.manage', 'inventory.stock_in', 'inventory.stock_out', 'audit.view']
                }
            },
            {
                path: 'security-scan/history',
                name: 'SecurityHistory',
                component: () => import('../views/security/SecurityHistory.vue'),
                meta: {
                    title: 'History Security',
                    menu: 'security_history'
                }
            },
            {
                path: 'security-scan/start',
                name: 'SecurityScanStart',
                component: () => import('../views/security/ScanQR.vue'),
                meta: {
                    title: 'Mulai Scan Security',
                    menu: 'security_scan'
                }
            },
            {
                path: 'security-scan/:id',
                name: 'SecurityScan',
                component: () => import('../views/security/SecurityScan.vue'),
                meta: {
                    title: 'Security Check',
                    menu: 'security_scan'
                }
            },
            {
                path: 'track',
                name: 'TrackStock',
                component: () => import('../views/inventory/TrackStock.vue'),
                meta: {
                    title: 'Lacak Barang',
                    menu: 'track'
                }
            },
            {
                path: 'inventory/change-type',
                name: 'ChangeDeviceType',
                component: () => import('../views/inventory/ChangeDeviceType.vue'),
                meta: {
                    title: 'Rubah Tipe HP (IMEI)',
                    menu: 'change_device_type',
                    permissions: ['super_admin']
                }
            },
            {
                path: 'admin/change-device-type',
                redirect: { name: 'ChangeDeviceType' }
            },
            {
                path: 'balancing/change-type',
                redirect: { name: 'ChangeDeviceType' }
            },
            {
                path: 'inventory/monitoring-otw',
                name: 'InventoryMonitoringHub',
                component: () => import('../views/inventory/InventoryMonitoringHub.vue'),
                meta: {
                    title: 'Monitoring Transfer (OTW)',
                    menu: 'inventory',
                    permissions: ['inventory.view', 'audit.view']
                }
            },
            {
                path: 'inventory/incoming-transfers',
                name: 'IncomingTransfers',
                component: () => import('../views/inventory/IncomingTransfers.vue'),
                meta: {
                    title: 'Barang Masuk Transfer',
                    menu: 'inventory',
                    permissions: ['inventory.manage', 'inventory.stock_in', 'audit.view']
                }
            },
            {
                path: 'inventory/incoming-history',
                name: 'incoming_transfer_history',
                component: () => import('../views/inventory/IncomingTransferHistory.vue'),
                meta: {
                    title: 'Riwayat Transfer Masuk',
                    menu: 'inventory',
                    permissions: ['inventory.view', 'audit.view']
                }
            },
            {
                path: 'inventory/outgoing-history',
                name: 'outgoing_transfer_history',
                component: () => import('../views/inventory/OutgoingTransferHistory.vue'),
                meta: {
                    title: 'Riwayat Transfer Keluar',
                    menu: 'inventory',
                    permissions: ['inventory.view', 'audit.view']
                }
            },
            {
                path: 'inventory/failed-otw',
                name: 'failed_transfers',
                component: () => import('../views/inventory/FailedTransfers.vue'),
                meta: {
                    title: 'Gagal Kirim (OTW)',
                    menu: 'inventory',
                    permissions: ['inventory.view', 'audit.view']
                }
            },
            {
                path: 'inventory/outgoing-transfers',
                name: 'outgoing_transfers',
                component: () => import('../views/inventory/OutgoingTransfers.vue'),
                meta: {
                    title: 'Menunggu Konfirmasi (OTW)',
                    menu: 'inventory',
                    permissions: ['inventory.view', 'audit.view']
                }
            },
            {
                path: 'retur-items',
                name: 'ReturItems',
                component: () => import('../views/inventory/ReturItems.vue'),
                meta: {
                    title: 'Retur Masuk',
                    menu: 'retur_items',
                    permissions: ['inventory.view', 'inventory.manage']
                }
            },
            {
                path: 'questions',
                name: 'Questions',
                component: () => import('../views/questions/Index.vue'),
                meta: {
                    title: 'Daftar Pertanyaan',
                    menu: 'questions',
                    permissions: ['questions.manage']
                }
            },
            {
                path: 'products',
                name: 'Products',
                component: Products,
                meta: {
                    title: 'Produk',
                    menu: 'products',
                    permissions: ['products.view']
                }
            },
            {
                path: 'users',
                name: 'Users',
                component: Users,
                meta: {
                    title: 'Staff & Role',
                    menu: 'users',
                    permissions: ['users.view']
                }
            },
            {
                path: 'audit/photo-approvals',
                name: 'AuditPhotoApprovals',
                component: Audit,
                meta: {
                    title: 'Persetujuan Foto',
                    menu: 'audit_photo_approvals',
                    permissions: ['audit.view']
                }
            },

            {
                path: 'audit',
                redirect: '/audit/report',
                meta: { title: 'Audit', menu: 'audit', permissions: ['audit.view'] }
            },
            {
                path: 'audit/report',
                name: 'AuditSalesReport',
                component: () => import('../views/audit/AuditSales.vue'),
                meta: { title: 'Audit Penjualan', menu: 'audit_sales_report', permissions: ['audit.view'] }
            },
            {
                path: 'audit/input-transfer',
                name: 'AuditInputTransfer',
                component: () => import('../views/audit/AuditInputTransfer.vue'),
                meta: { title: 'Kirim Cabang', menu: 'audit_input_transfer', permissions: ['audit.view'] }
            },
            {
                path: 'audit/sales',
                name: 'AuditSalesTab',
                component: () => import('../views/audit/Sales.vue'),
                meta: { title: 'Penjualan', menu: 'audit_sales', permissions: ['audit.view'] }
            },
            // Direct redirects for underscored versions
            { path: 'audit/uc/profit', name: 'AuditProfitUC', component: AuditProfit, meta: { title: 'Audit Profit', menu: 'audit_profit_uc', permissions: ['audit.view'] } },
            { path: 'audit/uc/profit_', redirect: 'audit/uc/profit' },
            { path: 'audit/uc/stock-in', name: 'AuditStockIn', component: AuditStockIn, meta: { title: 'Audit Barang Masuk', menu: 'audit_stock_in_uc', permissions: ['audit.view'] } },
            { path: 'audit/uc/stock_in', redirect: 'audit/uc/stock-in' },
            { path: 'audit/uc/stock-out', name: 'AuditStockOutUC', component: AuditStockOut, meta: { title: 'Audit Barang Keluar', menu: 'audit_stock_out_uc', permissions: ['audit.view'] } },
            { path: 'audit/uc/stock_out', redirect: 'audit/uc/stock-out' },

            // Working Routes for Standalone Menus
            {
                path: 'audit/sales-list', // Changed path to avoid conflict
                name: 'AuditSalesList',
                component: () => import('../views/audit/Sales.vue'),
                meta: { title: 'Audit Penjualan', menu: 'audit_sales', permissions: ['audit.view'] }
            },
            {
                path: 'audit/inventory',
                name: 'AuditInventory',
                component: () => import('../views/audit/Inventory.vue'),
                meta: { title: 'Audit Inventory', menu: 'audit_inventory', permissions: ['audit.view'] }
            },
            {
                path: 'audit/analysis',
                name: 'AuditAnalysis',
                component: () => import('../views/audit/Profit.vue'),
                meta: { title: 'Analisa Cabang', menu: 'audit_analysis', permissions: ['audit.view'] }
            },
            {
                path: 'reports',
                name: 'Reports',
                component: Reports,
                meta: {
                    title: 'Laporan',
                    menu: 'reports',
                    permissions: ['reports.view']
                }
            },
            {
                path: 'settings',
                name: 'Settings',
                component: () => import('../views/settings/Settings.vue'),
                meta: {
                    title: 'Pengaturan Toko',
                    menu: 'settings'
                }
            },
            {
                path: 'settings/inventory-account',
                name: 'SettingsInventory',
                component: () => import('../views/settings/SettingsInventory.vue'),
                meta: {
                    title: 'Pengaturan Akun CS',
                    menu: 'settings_inventory'
                }
            },
            {
                path: 'settings/profile-inventory',
                name: 'ProfileInventory',
                component: () => import('../views/settings/ProfileInventory.vue'),
                meta: {
                    title: 'Pengaturan Pribadi',
                    menu: 'profile_inventory'
                }
            },
            {
                path: 'settings/payments',
                name: 'PaymentMethods',
                component: () => import('../views/settings/PaymentMethods.vue'),
                meta: {
                    title: 'Pengaturan Pembayaran',
                    menu: 'payment_methods',
                    permissions: ['super_admin'] // Only super admin
                }
            },
            {
                path: 'settings/nota',
                name: 'NotaSettings',
                component: () => import('../views/settings/NotaSettings.vue'),
                meta: {
                    title: 'Setting Nota',
                    menu: 'settings_nota'
                }
            },

            // Master Data Routes (Super Admin)
            {
                path: 'warehouses',
                name: 'Warehouses',
                component: () => import('../views/warehouses/Index.vue'),
                meta: {
                    title: 'Data Gudang',
                    menu: 'warehouses',
                    permissions: ['master.view']
                }
            },
            {
                path: 'locations', // Keeping purely for backward compat if sidebar uses it, or redirect?
                // Actually let's assume locations might be something else later (Zoning?), but for now user asked for Gudang.
                // Let's just Add Warehouses and update sidebar. 
                redirect: 'warehouses'
            },
            {
                path: 'distributors',
                name: 'Distributors',
                component: () => import('../views/master/Distributors.vue'),
                meta: {
                    title: 'Distributor',
                    menu: 'distributors',
                    permissions: ['master.view']
                }
            },
            {
                path: 'online-shops',
                name: 'OnlineShops',
                component: () => import('../views/online-shop/Index.vue'),
                meta: {
                    title: 'Toko Online',
                    menu: 'online_shops',
                    permissions: ['master.view']
                }
            },
            {
                path: 'brands',
                name: 'Brands',
                component: () => import('../views/master/brands/Index.vue'),
                meta: {
                    title: 'Data Merek',
                    menu: 'brands',
                    permissions: ['master.view']
                }
            },
            {
                path: 'types',
                name: 'ProductTypes',
                component: () => import('../views/master/types/Index.vue'),
                meta: {
                    title: 'Tipe Produk',
                    menu: 'types',
                    permissions: ['master.view']
                }
            },
            {
                path: 'prices',
                name: 'ProductPrices',
                component: () => import('../views/master/prices/Index.vue'),
                meta: {
                    title: 'Data Harga',
                    menu: 'prices',
                    permissions: ['master.view']
                }
            },
            {
                path: 'colors',
                name: 'ProductColors',
                component: () => import('../views/master/colors/Index.vue'),
                meta: {
                    title: 'Tambah Warna',
                    menu: 'colors',
                    permissions: ['master.view']
                }
            },
            {
                path: 'categories',
                name: 'Categories',
                component: () => import('../views/master/Categories.vue'),
                meta: {
                    title: 'Kategori & Jenis',
                    menu: 'categories',
                    permissions: ['master.view']
                }
            },
            {
                path: 'branches',
                name: 'Branches',
                component: () => import('../views/branches/Index.vue'),
                meta: {
                    title: 'Cabang Fisik',
                    menu: 'branches',
                    permissions: ['branches.view']
                }
            },

            // Online Shop Routes
            {
                path: 'online-shop/scan',
                name: 'OnlineScan',
                component: () => import('../views/online-shop/OrderScan.vue'),
                meta: {
                    title: 'Scan Pesanan',
                    menu: 'online_scan',
                    permissions: ['online.scan']
                }
            },
            {
                path: 'online-shop/inventory',
                // Reuse existing inventory path? User said "inventory gudangnya... inventory distributornya".
                // But specifically for 'toko_online', they might use this view.
                // Actually, the user might want the STANDARD inventory view but filtered?
                // "inventory tuh cuman bisa lihat history bulan ini dan bulan lalu doang" -> This specific view checks that.
                // Let's protect this route or map '/inventory' to this component IF role is 'toko_online'?
                // For simplicity, let's use a explicit route.
                name: 'OnlineInventory',
                component: () => import('../views/online-shop/InventoryHistory.vue'),
                meta: {
                    title: 'History Inventory',
                    menu: 'inventory',
                    permissions: ['inventory.view']
                }
            },
            {
                path: 'online-shop/analysis',
                name: 'OnlineAnalysis',
                component: () => import('../views/online-shop/Analytics.vue'),
                meta: {
                    title: 'Analisa Shopee',
                    menu: 'online_analysis',
                    permissions: ['online.analysis']
                }
            },
            {
                path: 'online-shop/sales',
                name: 'OnlineSales',
                component: () => import('../views/online-shop/OnlineSales.vue'),
                meta: {
                    title: 'Penjualan Online',
                    menu: 'online_sales',
                    permissions: ['online.orders']
                }
            },
            {
                path: 'online-shop/history',
                name: 'ShopeeHistory',
                component: () => import('../views/online-shop/ShopeeHistory.vue'),
                meta: {
                    title: 'History Shopee',
                    menu: 'shopee_history',
                    permissions: ['online.scan', 'online.analysis']
                }
            },
            {
                path: 'sales/create',
                name: 'SalesCreateSale',
                component: () => import('../views/sales/CreateSale.vue'),
                meta: {
                    title: 'Buat Penjualan',
                    menu: 'sales_create',
                    permissions: ['pos.access', 'transactions.create', 'inventory']
                }
            },
            {
                path: 'sales/check',
                name: 'SalesCheckSales',
                component: () => import('../views/sales/CheckSales.vue'),
                meta: {
                    title: 'Cek Penjualan',
                    menu: 'sales_check',
                    permissions: ['transactions.view', 'inventory']
                }
            },
            {
                path: 'sales/custom-nota',
                name: 'CustomNota',
                component: () => import('../views/sales/CustomNota.vue'),
                meta: {
                    title: 'Custom Nota',
                    menu: 'custom_nota',
                    permissions: ['super_admin']
                }
            },
            {
                path: 'sales/ranking',
                name: 'SalesRankingHistory',
                component: () => import('../views/sales/RankingHistory.vue'),
                meta: {
                    title: 'Peringkat Penjualan',
                    menu: 'sales_ranking',
                    permissions: ['transactions.view']
                }
            },
            {
                path: 'sales/imei-history',
                name: 'ImeiHistory',
                component: () => import('../views/sales/ImeiHistory.vue'),
                meta: {
                    title: 'Lacak & History IMEI',
                    menu: 'imei_history',
                    permissions: ['audit.view', 'online.scan', 'pos.access', 'products.view']
                }
            },

            // Balancing (Super Admin, Audit, Leader)
            {
                path: 'balancing',
                name: 'BalancingMenu',
                component: () => import('../views/balancing/BalancingMenu.vue'),
                meta: {
                    title: 'Balancing',
                    menu: 'balancing_group',
                    permissions: ['super_admin', 'audit', 'leader']
                }
            },
            {
                path: 'balancing/history',
                name: 'BalancingHistory',
                component: () => import('../views/balancing/BalancingHistory.vue'),
                meta: {
                    title: 'History Balancing',
                    menu: 'balancing_history',
                    permissions: ['super_admin', 'audit', 'leader']
                }
            },
            {
                path: 'balancing/payment-method',
                name: 'BalancingPaymentBranchSelect',
                component: () => import('../views/balancing/BalancingBranchSelect.vue'),
                props: { balancingType: 'payment-method' },
                meta: {
                    title: 'Pilih Cabang - Balancing Pembayaran',
                    menu: 'balancing_payment',
                    permissions: ['super_admin']
                }
            },
            {
                path: 'balancing/payment-method/form',
                name: 'BalancingPaymentMethodForm',
                component: () => import('../views/balancing/BalancingPaymentMethod.vue'),
                meta: {
                    title: 'Form Balancing Metode Pembayaran',
                    menu: 'balancing_payment',
                    permissions: ['super_admin']
                }
            },
            {
                path: 'balancing/missed-sale',
                name: 'BalancingMissedSaleBranchSelect',
                component: () => import('../views/balancing/BalancingBranchSelect.vue'),
                props: { balancingType: 'missed-sale' },
                meta: {
                    title: 'Pilih Cabang - Balancing Penjualan Terlewat',
                    menu: 'balancing_missed',
                    permissions: ['super_admin']
                }
            },
            {
                path: 'balancing/missed-sale/form',
                name: 'BalancingMissedSaleForm',
                component: () => import('../views/balancing/BalancingMissedSale.vue'),
                meta: {
                    title: 'Form Balancing Penjualan Terlewat',
                    menu: 'balancing_missed',
                    permissions: ['super_admin']
                }
            },

            {
                path: 'system-status',
                name: 'SystemStatus',
                component: () => import('../views/admin/SystemStatus.vue'),
                meta: {
                    title: 'VPS Status',
                    menu: 'system_status',
                }
            },
            {
                path: 'admin/tv-monitoring',
                name: 'TvMonitoring',
                component: () => import('../views/admin/TvMonitoring.vue'),
                meta: {
                    title: 'Monitoring TV',
                    menu: 'tv_monitoring',
                    permissions: ['super_admin']
                }
            }
        ]
    },

    // 404 Catch-all
    {
        path: '/:pathMatch(.*)*',
        redirect: '/'
    }
]

const router = createRouter({
    history: createWebHistory(),
    routes
})

// Navigation Guards
router.beforeEach(async (to, from, next) => {
    const authStore = useAuthStore()

    // Check if route requires authentication
    if (to.meta.requiresAuth) {
        if (!authStore.isAuthenticated) {
            return next({ name: 'Login', query: { redirect: to.fullPath } })
        }

        // If authenticated but user profile is missing (e.g., page refresh)
        // Try to fetch user data
        if (!authStore.user) {
            try {
                await authStore.fetchUser()
                if (!authStore.user) {
                    // If still no user after fetch attempt, force logout/login
                    return next({ name: 'Login' })
                }
            } catch (error) {
                return next({ name: 'Login' })
            }
        }
    }

    // Check if route is for guests only (like login)
    if (to.meta.requiresGuest && authStore.isAuthenticated) {
        const redirect = to.query.redirect
        if (typeof redirect === 'string' && redirect.startsWith('/') && !redirect.startsWith('//')) {
            return next(redirect)
        }
        return next({ name: authStore.userRole === 'analist' ? 'BranchRanking' : 'Dashboard' })
    }

    // New check: prevent analist from accessing Dashboard route directly
    if (to.name === 'Dashboard' && authStore.userRole === 'analist') {
        return next({ name: 'BranchRanking' })
    }

    // Check permissions if defined
    if (to.meta.permissions && to.meta.permissions.length > 0) {
        // Super admin bypass
        if (authStore.userRole === 'super_admin') {
            return next()
        }

        const userPermissions = authStore.user?.permissions || []

        // Super admin has all permissions (legacy check)
        if (!userPermissions.includes('*')) {
            const hasPermission = to.meta.permissions.some(perm =>
                userPermissions.includes(perm) || authStore.userRole === perm
            )

            if (!hasPermission) {
                const fallbackRoute = authStore.userRole === 'analist' ? 'BranchRanking' : 'Dashboard';
                if (to.name === fallbackRoute) {
                    return next(false); // Abort to prevent infinite loop
                }
                return next({ name: fallbackRoute })
            }
        }
    }

    next()
})

// Update document title
router.afterEach((to) => {
    document.title = to.meta.title
        ? `${to.meta.title} | KASARA`
        : 'KASARA'
})

// Handle chunk load errors (e.g., after deployment)
router.onError((error, to) => {
    if (error.message.includes('Failed to fetch dynamically imported module') || error.message.includes('Importing a module script failed')) {
        if (!to?.path) return

        // Prevent infinite reload loop
        const targetPath = to.fullPath
        const reloadKey = `reload-${targetPath}`
        const lastReload = sessionStorage.getItem(reloadKey)
        const now = Date.now()

        if (!lastReload || now - parseInt(lastReload) > 10000) {
            sessionStorage.setItem(reloadKey, now.toString())
            window.location.assign(targetPath)
        }
    }
})

export default router