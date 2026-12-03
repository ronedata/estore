<?php
/**
 * admin/permission_labels.php — permission identifier → মেনুর বাংলা নাম + গ্রুপ
 *
 * সাইডবারের (admin/header.php) সাথে মিলিয়ে রাখা হয়েছে। নতুন মেনু যোগ করলে
 * এখানেও একটি এন্ট্রি দিন — নাহলে identifier-ই দেখাবে (fallback)।
 */

/* সরাসরি অ্যাক্সেস ব্লক — এটি শুধু include করার helper, স্বতন্ত্র পেজ নয় */
if (!defined('BASE_URL')) { http_response_code(403); exit; }

if (!function_exists('permission_label')) {
  function permission_label_map(): array {
    return [
      'view_dashboard'       => ['label' => 'Dashboard',            'icon' => 'fa-gauge-high',        'group' => 'General'],
      'manage_orders'        => ['label' => 'Orders',    'icon' => 'fa-list-check',        'group' => 'Sales'],
      'payments'             => ['label' => 'Payments',               'icon' => 'fa-credit-card',       'group' => 'Sales'],
      'manage_delivery'      => ['label' => 'Delivery Charge',          'icon' => 'fa-location-dot',      'group' => 'Sales'],
      'manage_courier'       => ['label' => 'Courier',                'icon' => 'fa-truck-fast',        'group' => 'Sales'],
      'manage_customers'     => ['label' => 'Customer List',              'icon' => 'fa-user-group',        'group' => 'Customers'],
      'manage_reviews'       => ['label' => 'Reviews',                'icon' => 'fa-star-half-stroke',  'group' => 'Customers'],
      'manage_messages'      => ['label' => 'Messages',                 'icon' => 'fa-envelope',          'group' => 'Customers'],
      'manage_products'      => ['label' => 'Products',      'icon' => 'fa-box',               'group' => 'Products & Catalog'],
      'manage_products_quick'=> ['label' => 'Quick Add Product',        'icon' => 'fa-mobile-screen-button','group' => 'Products & Catalog'],
      'manage_categories'    => ['label' => 'Categories',             'icon' => 'fa-tags',              'group' => 'Products & Catalog'],
      'manage_purchases'     => ['label' => 'Purchases',                   'icon' => 'fa-cart-flatbed',      'group' => 'Purchase & Accounts'],
      'manage_expenses'      => ['label' => 'Expenses',                   'icon' => 'fa-wallet',            'group' => 'Purchase & Accounts'],
      'view_reports'         => ['label' => 'Sales Report',        'icon' => 'fa-chart-line',        'group' => 'Reports'],
      'view_stock_report'    => ['label' => 'Stock Report',          'icon' => 'fa-warehouse',         'group' => 'Reports'],
      'view_page_views'      => ['label' => 'Page Views',            'icon' => 'fa-chart-simple',      'group' => 'Reports'],
      'manage_sliders'       => ['label' => 'Sliders',              'icon' => 'fa-images',            'group' => 'Site Design'],
      'manage_home_sections' => ['label' => 'Home Sections',             'icon' => 'fa-table-cells-large', 'group' => 'Site Design'],
      'manage_announcements' => ['label' => 'Announcements',                  'icon' => 'fa-bullhorn',          'group' => 'Site Design'],
      'manage_pages'         => ['label' => 'Pages',                   'icon' => 'fa-file-lines',        'group' => 'Site Design'],
      'settings'             => ['label' => 'Settings',                'icon' => 'fa-gear',              'group' => 'System'],
      'manage_admin_users'   => ['label' => 'Users & Roles',           'icon' => 'fa-users-gear',        'group' => 'System'],
    ];
  }

  /** permission identifier থেকে বাংলা মেনু-নাম */
  function permission_label(string $name): string {
    $map = permission_label_map();
    return $map[$name]['label'] ?? $name;
  }

  /** permission identifier থেকে FontAwesome আইকন ক্লাস */
  function permission_icon(string $name): string {
    $map = permission_label_map();
    return $map[$name]['icon'] ?? 'fa-key';
  }

  /** permission identifier থেকে গ্রুপ নাম */
  function permission_group(string $name): string {
    $map = permission_label_map();
    return $map[$name]['group'] ?? 'Others';
  }

  /** গ্রুপ অনুযায়ী সাজানো (গ্রুপের ক্রম ম্যাপে যেভাবে এসেছে সেভাবেই) */
  function permission_grouped(array $permissions): array {
    $order = [];
    foreach (permission_label_map() as $v) {
      if (!in_array($v['group'], $order, true)) $order[] = $v['group'];
    }
    $out = [];
    foreach ($order as $g) $out[$g] = [];

    $extra = [];
    foreach ($permissions as $p) {
      $g = permission_group((string)$p['name']);
      if (isset($out[$g])) $out[$g][] = $p;
      else $extra[] = $p;
    }
    if ($extra) $out['Others'] = $extra;

    // খালি গ্রুপ বাদ
    return array_filter($out, fn($rows) => !empty($rows));
  }

  /** যে permission গুলো সাইডবারে নেই (নতুন যোগ হয়েছে কিন্তু ম্যাপে নেই) */
  function permission_unmapped(array $permissions): array {
    $map = permission_label_map();
    return array_values(array_filter($permissions, fn($p) => !isset($map[(string)$p['name']])));
  }
}
