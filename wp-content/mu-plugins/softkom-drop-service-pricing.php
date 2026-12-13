<?php
/**
 * Plugin Name: Softkom Drop Service Pricing
 * Description: Private quotation economics calculator; no payment or quote creation.
 */
defined('ABSPATH') || exit;

function softkom_ds_parse_cents($value) {
    if (!is_string($value) || !preg_match('/^[0-9]{1,7}(?:\.[0-9]{1,2})?$/D', $value)) return null;
    $parts = explode('.', $value, 2);
    return ((int)$parts[0])*100 + (int)str_pad($parts[1] ?? '', 2, '0');
}
add_action('admin_menu', function () {
    add_menu_page('Drop servicing pricing', 'Service pricing', 'manage_options', 'softkom-ds-pricing', 'softkom_ds_pricing_page', 'dashicons-calculator');
});
function softkom_ds_pricing_page() {
    if (!current_user_can('manage_options')) wp_die('Access denied', '', ['response'=>403]);
    $fields = ['price'=>'Customer price excluding VAT','supplier'=>'Partner delivery cost excluding VAT','commission'=>'Referral commission amount','other'=>'Other direct costs','deposit'=>'Customer deposit excluding VAT','upfront'=>'Supplier upfront payment'];
    $values = array_fill_keys(array_keys($fields), '0.00');
    $result = null;
    $error = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        check_admin_referer('softkom_ds_pricing');
        $cents = [];
        foreach ($fields as $key=>$label) {
            $raw = isset($_POST[$key]) && is_string($_POST[$key]) ? wp_unslash($_POST[$key]) : '';
            $parsed = softkom_ds_parse_cents($raw);
            if ($parsed === null) { $error = 'Enter non-negative amounts with at most two decimal places.'; break; }
            $values[$key] = $raw;
            $cents[$key] = $parsed;
        }
        if (!$error && ($cents['price'] <= 0 || $cents['deposit'] > $cents['price'] || $cents['upfront'] > $cents['supplier'])) $error = 'Price must be positive; deposit and upfront payment cannot exceed their respective totals.';
        if (!$error) {
            $profit = $cents['price'] - $cents['supplier'] - $cents['commission'] - $cents['other'];
            $result = [$profit, 100*$profit/$cents['price'], $cents['deposit']-$cents['upfront']];
        }
    }
    echo '<div class="wrap"><h1>Service quotation economics</h1><p>Internal estimates in ZAR, excluding VAT. Nothing is saved or sent to customers.</p>';
    if ($error) echo '<div class="notice notice-error"><p>'.esc_html($error).'</p></div>';
    echo '<form method="post">';
    wp_nonce_field('softkom_ds_pricing');
    echo '<table class="form-table">';
    foreach ($fields as $key=>$label) {
        echo '<tr><th scope="row"><label for="ds-'.esc_attr($key).'">'.esc_html($label).'</label></th><td><input required type="text" inputmode="decimal" id="ds-'.esc_attr($key).'" name="'.esc_attr($key).'" value="'.esc_attr($values[$key]).'"></td></tr>';
    }
    echo '</table>';
    submit_button('Calculate');
    echo '</form>';
    if ($result !== null) {
        echo '<h2>Estimated contribution</h2><p>R '.esc_html(number_format($result[0]/100,2)).' ('.esc_html(number_format($result[1],2)).'%)</p>';
        echo '<p>Deposit less supplier upfront payment: R '.esc_html(number_format($result[2]/100,2)).'</p>';
        if ($result[0] <= 0 || $result[2] < 0) echo '<div class="notice notice-warning inline"><p>Review pricing or funding before committing to this project.</p></div>';
        echo '<p>Excludes overheads and tax. Deposit coverage excludes other upfront expenses. This is not an invoice or an approval.</p>';
    }
    echo '</div>';
}
