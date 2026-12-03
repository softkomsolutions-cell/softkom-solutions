<?php
/**
 * Plugin Name: Softkom Legacy Business Redirects
 * Description: Recover retired commercial URLs without redirecting catalogue or valid pages.
 */
if (!defined('ABSPATH')) exit;
add_action('template_redirect', function () {
    if (!is_404() || is_admin() || wp_doing_ajax() || is_feed()) return;
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', array('GET', 'HEAD'), true)) return;
    $path = untrailingslashit((string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
    $map = array(
        '/about' => 'company',
        '/about-us' => 'company',
        '/about-9' => 'company',
        '/services-new' => 'services',
        '/ai-powered-business-solutions' => 'ai-automation-south-africa',
    );
    if (!isset($map[$path])) return;
    $page = get_page_by_path($map[$path], OBJECT, 'page');
    if (!$page || 'publish' !== $page->post_status || !empty($page->post_password)) return;
    $url = get_permalink($page);
    if (!$url || untrailingslashit((string) wp_parse_url($url, PHP_URL_PATH)) === $path) return;
    if (wp_safe_redirect($url, 301, 'Softkom Legacy Business Redirects')) exit;
}, 1);
