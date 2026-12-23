<?php

namespace App\Support;

/**
 * Single source of truth for permissions and the default role templates
 * seeded into every new tenant. Permission names are "<resource>.<action>".
 *
 * Run `php artisan permissions:sync` after changing this file.
 */
final class Permissions
{
    /**
     * resource => [module, label, [action => label]]
     *
     * @return array<string, array{module: string, label: string, actions: array<string, string>}>
     */
    public static function catalog(): array
    {
        $crud = ['view' => __('Baxış'), 'create' => __('Yaratmaq'), 'update' => __('Redaktə'), 'delete' => __('Silmək')];

        return [
            // Core
            'users' => ['module' => Modules::CORE, 'label' => __('İstifadəçilər'), 'actions' => $crud],
            'roles' => ['module' => Modules::CORE, 'label' => __('Rollar və icazələr'), 'actions' => ['view' => __('Baxış'), 'manage' => __('İdarə etmək')]],
            'settings' => ['module' => Modules::CORE, 'label' => __('Şirkət ayarları'), 'actions' => ['manage' => __('İdarə etmək')]],
            'audit_log' => ['module' => Modules::CORE, 'label' => __('Audit jurnalı'), 'actions' => ['view' => __('Baxış')]],
            'warehouses' => ['module' => Modules::CORE, 'label' => __('Anbarlar / depolar'), 'actions' => $crud],
            'customers' => ['module' => Modules::CORE, 'label' => __('Müştərilər'), 'actions' => $crud + ['import' => __('İdxal')]],
            'items' => ['module' => Modules::CORE, 'label' => __('Məhsullar'), 'actions' => $crud + ['import' => __('İdxal')]],
            'reasons' => ['module' => Modules::CORE, 'label' => __('Səbəb kodları'), 'actions' => $crud],

            // RMS
            'orders' => ['module' => Modules::RMS, 'label' => __('Sifarişlər'), 'actions' => $crud + ['import' => __('İdxal'), 'cancel' => __('Ləğv etmək')]],
            'zones' => ['module' => Modules::RMS, 'label' => __('Çatdırılma zonaları'), 'actions' => $crud],
            'regions' => ['module' => Modules::RMS, 'label' => __('Regionlar'), 'actions' => $crud],
            'drivers' => ['module' => Modules::RMS, 'label' => __('Sürücülər'), 'actions' => $crud],
            'vehicles' => ['module' => Modules::RMS, 'label' => __('Nəqliyyat vasitələri'), 'actions' => $crud],
            'trips' => ['module' => Modules::RMS, 'label' => __('Reyslər / marşrutlar'), 'actions' => $crud + ['plan' => __('Planlaşdırmaq'), 'dispatch' => __('Yola salmaq')]],
            'tracking' => ['module' => Modules::RMS, 'label' => __('Canlı izləmə'), 'actions' => ['view' => __('Baxış')]],
            'payments' => ['module' => Modules::RMS, 'label' => __('Ödəniş toplama (COD)'), 'actions' => ['view' => __('Baxış'), 'reconcile' => __('Təhvil qəbulu')]],
            'messages' => ['module' => Modules::RMS, 'label' => __('Müştəri bildirişləri (SMS / WhatsApp)'), 'actions' => ['view' => __('Baxış'), 'manage' => __('İdarə etmək')]],
            'costs' => ['module' => Modules::RMS, 'label' => __('Xərclər, tariflər və mənfəət'), 'actions' => ['view' => __('Baxış'), 'manage' => __('İdarə etmək')]],
            'rms_reports' => ['module' => Modules::RMS, 'label' => __('RMS hesabatları'), 'actions' => ['view' => __('Baxış')]],

            // Fleet
            'fleet' => ['module' => Modules::FLEET, 'label' => __('Avtopark (yanacaq, təmir, sənədlər)'), 'actions' => $crud],
            'inspections' => ['module' => Modules::FLEET, 'label' => __('Texniki baxış (DVIR)'), 'actions' => ['view' => __('Baxış'), 'update' => __('Redaktə')]],

            // WMS
            'locations' => ['module' => Modules::WMS, 'label' => __('Anbar yerləri (bin)'), 'actions' => $crud],
            'stock' => ['module' => Modules::WMS, 'label' => __('Stok'), 'actions' => ['view' => __('Baxış'), 'adjust' => __('Düzəliş'), 'transfer' => __('Transfer')]],
            'receipts' => ['module' => Modules::WMS, 'label' => __('Qəbul (inbound)'), 'actions' => $crud + ['receive' => __('Qəbul etmək')]],
            'picking' => ['module' => Modules::WMS, 'label' => __('Yığım (picking)'), 'actions' => ['view' => __('Baxış'), 'manage' => __('İdarə etmək'), 'execute' => __('İcra etmək')]],
            'counts' => ['module' => Modules::WMS, 'label' => __('İnventarizasiya'), 'actions' => ['view' => __('Baxış'), 'manage' => __('İdarə etmək'), 'execute' => __('Saymaq')]],
            'wms_reports' => ['module' => Modules::WMS, 'label' => __('WMS hesabatları'), 'actions' => ['view' => __('Baxış')]],

            // Mobile
            'mobile_driver' => ['module' => Modules::MOBILE, 'label' => __('Mobil: sürücü tətbiqi'), 'actions' => ['use' => __('İstifadə')]],
            'mobile_warehouse' => ['module' => Modules::MOBILE, 'label' => __('Mobil: anbardar tətbiqi'), 'actions' => ['use' => __('İstifadə')]],

            // Integrations
            'integrations' => ['module' => Modules::INTEGRATIONS, 'label' => __('API açarları və webhook-lar'), 'actions' => ['view' => __('Baxış'), 'manage' => __('İdarə etmək')]],
            'imports' => ['module' => Modules::INTEGRATIONS, 'label' => __('Excel / CSV idxal'), 'actions' => ['run' => __('İcra etmək')]],
        ];
    }

    /** @return list<string> */
    public static function all(): array
    {
        $names = [];
        foreach (self::catalog() as $resource => $def) {
            foreach (array_keys($def['actions']) as $action) {
                $names[] = "{$resource}.{$action}";
            }
        }

        return $names;
    }

    public static function moduleOf(string $permission): ?string
    {
        $resource = strstr($permission, '.', true) ?: $permission;

        return self::catalog()[$resource]['module'] ?? null;
    }

    /**
     * Default roles created for each new tenant. Tenants may edit them or add
     * their own; "admin" always receives every permission.
     *
     * @return array<string, array{label: string, permissions: list<string>|'*'}>
     */
    public static function roleTemplates(): array
    {
        $view = fn (string ...$resources): array => array_map(fn ($r) => "{$r}.view", $resources);

        return [
            'admin' => ['label' => __('Administrator'), 'permissions' => '*'],
            'dispatcher' => ['label' => __('Dispetçer / logist'), 'permissions' => [
                ...$view('warehouses', 'customers', 'items', 'reasons', 'drivers', 'vehicles', 'zones', 'regions', 'tracking', 'payments', 'rms_reports', 'messages'),
                'orders.view', 'orders.create', 'orders.update', 'orders.cancel', 'orders.import',
                'customers.update', 'zones.create', 'zones.update',
                'trips.view', 'trips.create', 'trips.update', 'trips.delete', 'trips.plan', 'trips.dispatch',
            ]],
            'fleet_manager' => ['label' => __('Sürücü rəhbəri / avtopark'), 'permissions' => [
                ...$view('warehouses', 'trips', 'tracking', 'orders', 'rms_reports', 'inspections'),
                'drivers.view', 'drivers.create', 'drivers.update',
                'vehicles.view', 'vehicles.create', 'vehicles.update',
                'fleet.view', 'fleet.create', 'fleet.update', 'fleet.delete', 'inspections.update',
                'payments.view', 'payments.reconcile',
            ]],
            'warehouse_manager' => ['label' => __('Anbar müdiri'), 'permissions' => [
                ...$view('warehouses', 'items', 'customers', 'orders', 'trips', 'wms_reports'),
                'items.create', 'items.update', 'items.import',
                'locations.view', 'locations.create', 'locations.update', 'locations.delete',
                'stock.view', 'stock.adjust', 'stock.transfer',
                'receipts.view', 'receipts.create', 'receipts.update', 'receipts.delete', 'receipts.receive',
                'picking.view', 'picking.manage', 'picking.execute',
                'counts.view', 'counts.manage', 'counts.execute',
                'mobile_warehouse.use',
            ]],
            'warehouse_worker' => ['label' => __('Anbardar'), 'permissions' => [
                'items.view', 'locations.view', 'stock.view', 'receipts.view', 'receipts.receive',
                'picking.view', 'picking.execute', 'counts.view', 'counts.execute', 'mobile_warehouse.use',
            ]],
            'driver' => ['label' => __('Sürücü'), 'permissions' => ['mobile_driver.use']],
            'viewer' => ['label' => __('Müşahidəçi (yalnız baxış)'), 'permissions' => [
                ...$view('warehouses', 'customers', 'items', 'orders', 'trips', 'regions', 'tracking', 'rms_reports', 'stock', 'wms_reports'),
            ]],
        ];
    }
}
