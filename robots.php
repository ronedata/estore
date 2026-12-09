<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/seo.php';

header('Content-Type: text/plain; charset=utf-8');
echo "User-agent: *\n";
echo 'Disallow: ' . BASE_URL . "/admin/\n";
echo 'Sitemap: ' . seo_origin() . BASE_URL . "/sitemap.xml\n";
