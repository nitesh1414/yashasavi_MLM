<?php
/** Sidebar navigation for the CMS admin area. Set $activeKey before include. */
$newEnq = (int)q_val("SELECT COUNT(*) FROM enquiries WHERE status = 'new'");
$nav = [
    ['icon' => '<i class="fas fa-home" aria-hidden="true"></i>', 'label' => 'Dashboard', 'href' => 'index.php', 'active' => $activeKey === 'dashboard'],
    ['label2' => 'Website Content'],
    ['icon' => '<i class="fas fa-file-alt" aria-hidden="true"></i>', 'label' => 'Pages', 'href' => 'pages.php', 'active' => $activeKey === 'pages'],
    ['icon' => '<i class="fas fa-images" aria-hidden="true"></i>', 'label' => 'Home Slider', 'href' => 'sliders.php', 'active' => $activeKey === 'sliders'],
    ['icon' => '<i class="fas fa-bullhorn" aria-hidden="true"></i>', 'label' => 'Ad Banner Popup', 'href' => 'ad_banner.php', 'active' => $activeKey === 'ad_banner'],
    ['icon' => '<i class="fas fa-star" aria-hidden="true"></i>', 'label' => 'Testimonials', 'href' => 'testimonials.php', 'active' => $activeKey === 'testimonials'],
    ['icon' => '<i class="fas fa-file-download" aria-hidden="true"></i>', 'label' => 'Legal Docs & Downloads', 'href' => 'documents.php', 'active' => $activeKey === 'documents'],
    ['label2' => 'Catalogue'],
    ['icon' => '<i class="fas fa-shopping-bag" aria-hidden="true"></i>', 'label' => 'Products', 'href' => 'products.php', 'active' => $activeKey === 'products'],
    ['icon' => '<i class="fas fa-folder-open" aria-hidden="true"></i>', 'label' => 'Categories', 'href' => 'categories.php', 'active' => $activeKey === 'categories'],
    ['label2' => 'Communication'],
    ['icon' => '<i class="fas fa-envelope" aria-hidden="true"></i>', 'label' => 'Enquiries', 'href' => 'enquiries.php', 'active' => $activeKey === 'enquiries', 'count' => $newEnq],
    ['label2' => 'Configuration'],
    ['icon' => '<i class="fas fa-cog" aria-hidden="true"></i>', 'label' => 'Site Settings', 'href' => 'settings.php', 'active' => $activeKey === 'settings'],
    ['icon' => '<i class="fas fa-user" aria-hidden="true"></i>', 'label' => 'My Account', 'href' => 'profile.php', 'active' => $activeKey === 'profile'],
];
