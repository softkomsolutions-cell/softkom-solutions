<?php
/**
 * Plugin Name: Softkom Sitemap Discovery
 */
if (!defined('ABSPATH')) exit;
add_filter('robots_txt', function ($output, $public) {
    if (!$public) return $output;
    $lines = preg_split('/\r\n|\r|\n/', trim((string) $output));
    $lines = array_filter($lines, function ($line) {
        return stripos(trim($line), 'Sitemap:') !== 0;
    });
    $lines[] = 'Sitemap: ' . home_url('/sitemap.xml');
    $lines[] = 'Sitemap: ' . home_url('/softkom-sitemap.xml');
    return implode("\n", $lines) . "\n";
}, PHP_INT_MAX, 2);
