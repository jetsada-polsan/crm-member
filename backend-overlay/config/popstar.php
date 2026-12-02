<?php

return [
    // env() is used only in config: works after php artisan config:cache.
    'sync_api_token' => env('SYNC_API_TOKEN', ''),
    'local_bridge_token' => env('LOCAL_ERP_BRIDGE_TOKEN', ''),
    'local_bridge_url' => env('LOCAL_ERP_BRIDGE_URL', 'http://host.docker.internal:18900'),
    'erp_source_system' => env('ERP_SOURCE_SYSTEM', 'BPLUS'),
    // Office Bplus SQL Server, probed before scheduled bridge syncs (popstar:sync-erp).
    // Disabled by default so syncing runs strictly via HTTPS Push API without VPN.
    'vpn_pull_enabled' => filter_var(env('POPSTAR_VPN_PULL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'office_sql_host' => env('OFFICE_SQL_HOST', '192.168.88.200'),
    'office_sql_port' => (int) env('OFFICE_SQL_PORT', 1433),
    'line_channel_secret' => env('LINE_CHANNEL_SECRET', ''),
    'line_channel_access_token' => env('LINE_CHANNEL_ACCESS_TOKEN', ''),
    'line_only_members' => (bool) env('POPSTAR_LINE_ONLY_MEMBERS', true),
    'member_portal_url' => env('MEMBER_PORTAL_URL', 'https://crm.popstarmember.com/m/'),
    // Header printed on sales quotations; prices from the price book already include VAT.
    'quotation' => [
        'company_name' => env('QUOTE_COMPANY_NAME', 'POPSTAR'),
        'company_address' => env('QUOTE_COMPANY_ADDRESS', ''),
        'company_tax_id' => env('QUOTE_COMPANY_TAX_ID', ''),
        'company_phone' => env('QUOTE_COMPANY_PHONE', ''),
        'company_logo_url' => env('QUOTE_COMPANY_LOGO_URL', ''),
        'valid_days' => (int) env('QUOTE_VALID_DAYS', 7),
        'vat_rate' => 7,
    ],
];
