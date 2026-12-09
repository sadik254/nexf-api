<?php

$permissions = [
    'dashboard.view' => ['admin', 'seller', 'seller_staff', 'reseller'], 'analytics.view' => ['admin', 'seller', 'seller_staff'], 'activity_log.view' => ['admin', 'seller'], 'commission.view' => ['reseller'],
    'orders.view' => ['admin', 'seller', 'seller_staff', 'moderator'], 'orders.manage' => ['admin', 'seller', 'seller_staff', 'moderator'], 'orders.take' => ['moderator'], 'orders.special_discount' => ['moderator'], 'orders.own_stats' => ['moderator'], 'payments.view' => ['admin'], 'payments.confirm' => ['admin'], 'payments.delete' => ['admin'], 'returns.manage' => ['admin', 'seller', 'seller_staff'], 'fraud.check' => ['admin', 'seller', 'seller_staff', 'moderator'], 'fraud_guard.manage' => ['admin', 'seller', 'seller_staff'],
    'products.view' => ['admin', 'seller', 'seller_staff', 'moderator', 'reseller'], 'products.edit' => ['admin', 'seller', 'seller_staff'], 'products.delete' => ['admin', 'seller'], 'inventory.adjust' => ['admin', 'seller', 'seller_staff'], 'taxonomy.manage' => ['admin'], 'collections.manage' => ['admin', 'seller', 'seller_staff'], 'size_charts.manage' => ['admin', 'seller', 'seller_staff'], 'media.manage' => ['admin', 'seller', 'seller_staff'],
    'discounts.manage' => ['admin', 'seller', 'seller_staff'], 'offers.review' => ['admin'], 'stores.view' => ['admin'], 'stores.manage' => ['admin'], 'stores.delete' => ['admin'], 'store.profile' => ['seller'], 'store.default_order_note' => ['seller', 'seller_staff'], 'staff.manage' => ['admin', 'seller'], 'resellers.manage' => ['admin'], 'customers.view' => ['admin'], 'customers.lookup' => ['moderator'], 'customers.manage' => ['admin'], 'admins.manage' => [], 'team.manage' => ['admin'],
    'support.reply' => ['admin', 'seller', 'seller_staff', 'reseller'], 'chats.reply' => ['admin', 'seller', 'seller_staff'], 'reviews.moderate' => ['admin'], 'reviews.reply' => ['admin', 'seller', 'seller_staff'], 'questions.moderate' => ['admin'], 'questions.answer' => ['admin', 'seller', 'seller_staff'], 'reports.action' => ['admin'], 'withdrawals.settle' => ['admin'],
    'storefront.edit' => ['admin'], 'homepage_layout.edit' => [], 'store_layout.edit' => ['admin', 'seller'], 'site_info.edit' => ['admin'], 'delivery_charges.edit' => ['admin', 'seller'], 'payment_methods.manage' => ['admin'], 'shipping_methods.manage' => ['admin'], 'rewards.manage' => ['admin'], 'marketing_pixels.manage' => ['admin'], 'commission.edit' => ['admin'],
];
$all = array_keys($permissions);

return [
    'permissions' => $permissions,
    'defaults' => [
        'admin' => array_values(array_filter($all, fn ($p) => in_array('admin', $permissions[$p], true))),
        'seller' => array_values(array_filter($all, fn ($p) => in_array('seller', $permissions[$p], true))),
        'seller_staff' => array_values(array_filter($all, fn ($p) => in_array('seller_staff', $permissions[$p], true))),
        'moderator' => ['orders.view', 'orders.take', 'orders.special_discount', 'orders.own_stats', 'products.view', 'fraud.check', 'customers.lookup'],
        'reseller' => ['dashboard.view', 'commission.view', 'products.view', 'support.reply'],
    ],
];
