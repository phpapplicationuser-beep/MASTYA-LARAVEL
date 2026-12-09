<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [

            /*
            |--------------------------------------------------------------------------
            | Dashboard
            |--------------------------------------------------------------------------
            */
            ['dashboard', 'view'],

            /*
            |--------------------------------------------------------------------------
            | Roles
            |--------------------------------------------------------------------------
            */
            ['roles', 'view'],
            ['roles', 'add'],
            ['roles', 'edit'],
            ['roles', 'delete'],
            ['roles', 'assign-permission'],

            /*
            |--------------------------------------------------------------------------
            | Permissions
            |--------------------------------------------------------------------------
            */
            ['permissions', 'view'],
            ['permissions', 'add'],
            ['permissions', 'edit'],
            ['permissions', 'delete'],

            /*
            |--------------------------------------------------------------------------
            | Categories
            |--------------------------------------------------------------------------
            */
            ['categories', 'view'],
            ['categories', 'add'],
            ['categories', 'edit'],
            ['categories', 'delete'],

            /*
            |--------------------------------------------------------------------------
            | Products
            |--------------------------------------------------------------------------
            */
            ['products', 'view'],
            ['products', 'add'],
            ['products', 'edit'],
            ['products', 'delete'],
            ['products', 'change-status'],

            /*
            |--------------------------------------------------------------------------
            | Banners
            |--------------------------------------------------------------------------
            */
            ['banners', 'view'],
            ['banners', 'add'],
            ['banners', 'edit'],
            ['banners', 'delete'],

            /*
            |--------------------------------------------------------------------------
            | Users
            |--------------------------------------------------------------------------
            */
            ['users', 'view'],
            ['users', 'delete'],
            ['users', 'change-status'],

            /*
            |--------------------------------------------------------------------------
            | Delivery Agents
            |--------------------------------------------------------------------------
            */
            ['delivery-agents', 'view'],
            ['delivery-agents', 'add'],
            ['delivery-agents', 'edit'],
            ['delivery-agents', 'delete'],

            /*
            |--------------------------------------------------------------------------
            | Delivery Zones
            |--------------------------------------------------------------------------
            */
            ['delivery-zones', 'view'],
            ['delivery-zones', 'add'],
            ['delivery-zones', 'edit'],
            ['delivery-zones', 'delete'],

            /*
            |--------------------------------------------------------------------------
            | Delivery Slots
            |--------------------------------------------------------------------------
            */
            ['delivery-slots', 'view'],
            ['delivery-slots', 'add'],
            ['delivery-slots', 'edit'],
            ['delivery-slots', 'delete'],

            /*
            |--------------------------------------------------------------------------
            | Coupons
            |--------------------------------------------------------------------------
            */
            ['coupons', 'view'],
            ['coupons', 'add'],
            ['coupons', 'edit'],
            ['coupons', 'delete'],

            /*
            |--------------------------------------------------------------------------
            | Complaints
            |--------------------------------------------------------------------------
            */
            ['complaints', 'view'],
            ['complaints', 'reply'],
            ['complaints', 'change-status'],
            ['complaints', 'delete'],

            /*
            |--------------------------------------------------------------------------
            | Support Requests
            |--------------------------------------------------------------------------
            */
            ['support-requests', 'view'],
            ['support-requests', 'change-status'],

            /*
            |--------------------------------------------------------------------------
            | Callback Requests
            |--------------------------------------------------------------------------
            */
            ['callback-requests', 'view'],
            ['callback-requests', 'change-status'],

            /*
            |--------------------------------------------------------------------------
            | Cutting Styles
            |--------------------------------------------------------------------------
            */
            ['cutting-styles', 'view'],
            ['cutting-styles', 'add'],
            ['cutting-styles', 'edit'],
            ['cutting-styles', 'delete'],

            /*
            |--------------------------------------------------------------------------
            | Web Settings
            |--------------------------------------------------------------------------
            */
            ['web-settings', 'view'],
            ['web-settings', 'edit'],

            /*
            |--------------------------------------------------------------------------
            | Orders
            |--------------------------------------------------------------------------
            */
            ['orders', 'view'],
            ['orders', 'stats'],
            ['orders', 'edit'],
            ['orders', 'change-status'],
            ['orders', 'assign-agent'],
            ['orders', 'update-address'],
            ['orders', 'update-pricing'],
            ['orders', 'add-product'],
            ['orders', 'update-item'],
            ['orders', 'remove-item'],
            ['orders', 'export-excel'],
            ['orders', 'export-pdf'],

            /*
            |--------------------------------------------------------------------------
            | Dropdown APIs
            |--------------------------------------------------------------------------
            */
            ['order-form-data', 'view'],
            ['delivery-agents-list', 'view'],
            ['products-list', 'view'],
            ['categories-list', 'view'],
            ['products-by-category', 'view'],

        ];

        foreach ($permissions as [$module, $action]) {

            Permission::updateOrCreate(

                [
                    'name' => $module . '.' . $action,
                    'guard_name' => 'admin-api',
                ],

                [
                    'module' => $module,
                    'action' => $action,
                ]

            );
        }
    }
}