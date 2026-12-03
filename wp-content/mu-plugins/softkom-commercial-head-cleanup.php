<?php
/**
 * Plugin Name: Softkom Commercial Head Cleanup
 * Description: Normalize primary SEO tags on the commercial sitemap pages.
 */
if (!defined('ABSPATH')) exit;
add_action('template_redirect', function () {
    if (is_admin() || is_feed() || wp_doing_ajax() || !is_page() || !function_exists('aioseo') || !function_exists('softkom_search_money_slugs')) return;
    $slug = get_post_field('post_name', get_queried_object_id());
    if (!in_array($slug, softkom_search_money_slugs(), true)) return;
    $descriptions = array(
        'ai-automation-for-smes-south-africa' => 'Practical AI automation for South African SMEs. Reduce repetitive admin, improve customer service and connect existing tools with a focused implementation plan.',
        'business-system-integration-south-africa' => 'Connect CRM, ERP, accounting and operational systems to reduce duplicate data capture and improve information flow across your South African business.',
        'whatsapp-customer-service-automation-south-africa' => 'Automate routine WhatsApp customer enquiries, status updates and service workflows while keeping human support available when customers need it.',
        'automate-manual-business-processes' => 'Learn which manual business processes to automate first, how to reduce repetitive work and how to introduce reliable workflows without unnecessary disruption.',
        'replace-spreadsheets-manual-processes-south-africa' => 'Move shared operational workflows beyond spreadsheets. Connect approvals, tasks and reporting in a business system designed around your team.',
        'custom-software-vs-spreadsheets' => 'Compare custom software and spreadsheets for growing businesses. Understand costs, collaboration, control and when a dedicated system makes sense.',
    );
    $priority = function_exists('softkom_search_priority_meta') ? softkom_search_priority_meta() : array();
    $description = $descriptions[$slug] ?? ($priority[$slug]['description'] ?? '');
    $canonical = get_permalink();
    ob_start(function ($html) use ($description, $canonical) {
        if (!is_string($html) || !$canonical) return $html;
        return preg_replace_callback('~<head\\b[^>]*>.*?</head\\s*>~is', function ($match) use ($description, $canonical) {
            $head = $match[0];
            $seen = array('canonical' => false, 'description' => false);
            $head = preg_replace_callback('~<!--.*?-->|<script\\b[^>]*>.*?</script\\s*>|<style\\b[^>]*>.*?</style\\s*>|<(?:meta|link)\\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~is', function ($tag) use (&$seen, $description, $canonical) {
                $value = $tag[0];
                if (preg_match('~^<link\\b~i', $value) && preg_match('~\\srel\\s*=\\s*(["\'])canonical\\1~i', $value)) {
                    if ($seen['canonical']) return '';
                    $seen['canonical'] = true;
                    return '<link rel="canonical" href="' . esc_url($canonical) . '">';
                }
                if (preg_match('~^<meta\\b~i', $value) && preg_match('~\\sname\\s*=\\s*(["\'])description\\1~i', $value)) {
                    if ($seen['description']) return '';
                    $seen['description'] = true;
                    return $description ? '<meta name="description" content="' . esc_attr($description) . '">' : $value;
                }
                return $value;
            }, $head);
            return $head ?? $match[0];
        }, $html, 1) ?? $html;
    });
}, 0);
