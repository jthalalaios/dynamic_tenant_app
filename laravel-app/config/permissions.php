<?php

/*
|--------------------------------------------------------------------------
| Permission registry
|--------------------------------------------------------------------------
|
| Single source of truth for every permission the API understands. Run
| `php artisan permissions:sync` after editing to upsert them into the
| database. Permissions are grouped by "scope": `common` ones are usable
| by every tenant, the others only by tenants of that type.
|
| `roles` lists the system roles seeded for each new tenant of a type.
| Admin roles implicitly hold every permission available to the tenant.
|
*/

return [

    'cache_ttl' => (int) env('PERMISSIONS_CACHE_TTL', 3600),

    'permissions' => [
        'common' => [
            'users' => [
                'users.view' => 'View team members',
                'users.create' => 'Invite team members',
                'users.update' => 'Edit team members and their roles',
                'users.delete' => 'Remove team members',
            ],
            'roles' => [
                'roles.view' => 'View roles',
                'roles.create' => 'Create roles',
                'roles.update' => 'Edit roles and their permissions',
                'roles.delete' => 'Delete roles',
            ],
            // Live chat. Moderation never reaches administrators unless the actor is one too.
            'chat' => [
                'chat.view' => 'Use the live chat (read and send messages)',
                'chat.mute' => 'Mute and unmute members (never administrators)',
                'chat.manage' => 'Create, edit and delete chat rooms',
            ],
        ],
        'doctor' => [
            'patients' => [
                'patients.view' => 'View patients',
                'patients.create' => 'Register patients',
                'patients.update' => 'Edit patients',
                'patients.delete' => 'Delete patients',
            ],
            'appointments' => [
                'appointments.view' => 'View appointments',
                'appointments.create' => 'Book appointments',
                'appointments.update' => 'Reschedule, complete or cancel appointments',
                'appointments.delete' => 'Delete appointments',
                // Acting on anyone's visit (staff). Patients use appointments.self for their own visits
                'appointments.check-in' => 'Check any patient in or undo it (requires being online)',
                'appointments.self' => 'Check in, undo the check-in or cancel your own appointments',
                'appointments.pay' => 'Collect visit fees online (card checkout)',
            ],
            'presence' => [
                'presence.toggle' => 'Go online / offline',
            ],
            'reports' => [
                'reports.view' => 'View clinic reports',
            ],
        ],
        'marketplace' => [
            'products' => [
                'products.view' => 'View products',
                'products.create' => 'Create products',
                'products.update' => 'Edit products and stock',
                'products.delete' => 'Delete products',
            ],
            'orders' => [
                'orders.view' => 'View orders',
                'orders.create' => 'Place orders',
                'orders.update' => 'Change order status',
                'orders.pay' => 'Take online payments for orders (card checkout)',
            ],
            'marketing' => [
                'marketing.view' => 'View marketing insights',
            ],
            // Storefront customers: their own cart and orders, never anyone else's
            'shop' => [
                'shop.cart' => 'Keep a shopping cart, check out and pay or cancel your own orders',
            ],
        ],
    ],

    'roles' => [
        'doctor' => [
            'admin' => ['name' => 'Administrator', 'is_admin' => true, 'permissions' => []],
            // Self-registered users start here (tenancy.registration.role) until an admin promotes them
            // Patients: a member linked to a patient record manages their own visits only
            'member' => ['name' => 'Member', 'is_admin' => false, 'permissions' => ['chat.view', 'appointments.self']],
            'doctor' => [
                'name' => 'Doctor',
                'is_admin' => false,
                'permissions' => [
                    'patients.view', 'patients.create', 'patients.update',
                    'appointments.view', 'appointments.create', 'appointments.update', 'appointments.check-in', 'appointments.self', 'appointments.pay',
                    'presence.toggle', 'reports.view',
                    'chat.view', 'chat.mute',
                ],
            ],
            'receptionist' => [
                'name' => 'Receptionist',
                'is_admin' => false,
                'permissions' => [
                    'patients.view', 'patients.create', 'patients.update',
                    // Front desk books and reschedules; checking other people in is the doctors' call
                    'appointments.view', 'appointments.create', 'appointments.update', 'appointments.self', 'appointments.pay',
                    'presence.toggle',
                    'chat.view',
                ],
            ],
        ],
        'marketplace' => [
            'admin' => ['name' => 'Administrator', 'is_admin' => true, 'permissions' => []],
            // Self-registered customers: shop with their own cart and chat with the team
            'member' => ['name' => 'Member', 'is_admin' => false, 'permissions' => ['chat.view', 'shop.cart']],
            'manager' => [
                'name' => 'Store manager',
                'is_admin' => false,
                'permissions' => [
                    'products.view', 'products.create', 'products.update', 'products.delete',
                    'orders.view', 'orders.create', 'orders.update', 'orders.pay', 'marketing.view',
                    'shop.cart', 'chat.view', 'chat.mute',
                ],
            ],
            'sales' => [
                'name' => 'Sales associate',
                'is_admin' => false,
                'permissions' => ['products.view', 'orders.view', 'orders.create', 'orders.pay', 'shop.cart', 'chat.view'],
            ],
        ],
    ],

];
