<?php

/*
| Business domains of the modular monolith, in dependency order.
| Each module lives in app/Modules/<Name> and may contain:
|   Database/Migrations/  (loaded automatically; global ordering is by filename)
|   Routes/api_v1.php     (mounted under /api/v1, see App\Core\Modules\ModuleRegistry)
|   Models/, Http/, Services/, Events/, Listeners/, Policies/
| Modules talk to each other through services and events, never through each other's tables.
*/

return [
    'Identity',
    'Customers',
    'Companies',
    'Catalog',
    'Pricing',
    'Orders',
    'Billing',
    'Payments',
    'Subscriptions',
    'Wallets',
    'Domains',
    'Hosting',
    'Compute',
    'Servers',
    'Gpu',
    'EmailServices',
    'Providers',
    'Provisioning',
    'Support',
    'Notifications',
    'Status',
    'Ai',
    'Management',
    'Integrations',
    'Marketing',
    'Cms',
    'Affiliates',
    'Analytics',
    'Security',
    'Administration',
    'Portal', // customer control panel API: organisation-scoped read models and self-service actions
];
