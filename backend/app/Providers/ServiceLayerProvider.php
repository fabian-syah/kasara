<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Registers all service layer classes as singletons in the container.
 * This ensures consistent state and efficient memory usage across requests.
 */
class ServiceLayerProvider extends ServiceProvider
{
    /**
     * Register service bindings.
     */
    public function register(): void
    {
        // Inventory services
        $this->app->singleton(
            \App\Services\Inventory\InventoryFilterService::class
        );

        $this->app->singleton(
            \App\Services\Inventory\InventoryService::class,
            function ($app) {
                return new \App\Services\Inventory\InventoryService(
                    $app->make(\App\Services\Inventory\InventoryFilterService::class)
                );
            }
        );

        $this->app->singleton(
            \App\Services\Inventory\StockInService::class
        );

        $this->app->singleton(
            \App\Services\Inventory\InventoryExportService::class,
            function ($app) {
                return new \App\Services\Inventory\InventoryExportService(
                    $app->make(\App\Services\Inventory\InventoryFilterService::class)
                );
            }
        );

        // Stock-out service
        $this->app->singleton(
            \App\Services\StockOut\StockOutService::class
        );

        // Transfer service
        $this->app->singleton(
            \App\Services\Transfer\TransferService::class
        );

        // Audit service
        $this->app->singleton(
            \App\Services\Audit\AuditService::class
        );

        // Report service
        $this->app->singleton(
            \App\Services\Report\ReportService::class
        );

        $this->app->singleton(
            \App\Services\Report\SalesCalculationService::class
        );

        $this->app->singleton(
            \App\Services\TvDashboard\TvDashboardService::class,
            function ($app) {
                return new \App\Services\TvDashboard\TvDashboardService(
                    $app->make(\App\Services\Report\SalesCalculationService::class)
                );
            }
        );

        // Notification service
        $this->app->singleton(
            \App\Services\Notification\NotificationService::class
        );

        // Cache service
        $this->app->singleton(
            \App\Services\Cache\CacheService::class
        );
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        \App\Models\StockOut::observe(\App\Observers\TvSummaryStockOutObserver::class);

        if (class_exists(\App\Models\TukarTambah::class)) {
            \App\Models\TukarTambah::observe(\App\Observers\TvSummaryExchangeObserver::class);
        }
        if (class_exists(\App\Models\Downgrade::class)) {
            \App\Models\Downgrade::observe(\App\Observers\TvSummaryExchangeObserver::class);
        }
        if (class_exists(\App\Models\StockOutItem::class)) {
            \App\Models\StockOutItem::observe(\App\Observers\TvSummaryStockOutItemObserver::class);
        }
    }
}
