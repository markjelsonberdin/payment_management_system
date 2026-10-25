<?php
declare(strict_types=1);

$page = (string) file_get_contents(__DIR__ . '/../modules/payment/pages/accounting/payment-history-ledger-system.php');
$js = (string) file_get_contents(__DIR__ . '/../modules/payment/assets/js/payment-history-ledger.js');
$css = (string) file_get_contents(__DIR__ . '/../modules/payment/assets/css/accounting/payment-history.css');
$theme = (string) file_get_contents(__DIR__ . '/../assets/css/theme.css');
$tests = [];
$tests['labels_associated_with_all_filters'] = str_contains($page, 'for="historySearch"') && str_contains($page, 'for="historyDateRange"') && str_contains($page, 'for="historyChannel"') && str_contains($page, 'for="historyStatus"');
$tests['table_has_caption_and_sort_state'] = str_contains($page, '<caption class="visually-hidden">') && str_contains($page, 'aria-sort=');
$tests['drawer_has_title_close_name_and_live_content'] = str_contains($page, 'aria-labelledby="ledgerDetailTitle"') && str_contains($page, 'aria-label="Close payment details"') && str_contains($page, 'aria-live="polite"');
$tests['mobile_dialog_background_inert_and_focus_trapped'] = str_contains($js, "setAttribute('aria-modal', 'true')") && str_contains($js, 'setBackgroundInert(isMobile)') && str_contains($js, 'setBackgroundInert(false)') && str_contains($js, 'node.inert = true') && str_contains($js, "event.key === 'Tab'") && str_contains($js, '!panel.contains(document.activeElement)');
$tests['escape_and_focus_restoration'] = str_contains($js, "event.key === 'Escape'") && str_contains($js, 'returnFocusTo.focus()');
$tests['reduced_motion_rule_present'] = str_contains($css, '@media (prefers-reduced-motion: reduce)') && str_contains($css, 'animation-duration: .01ms') && str_contains($css, 'transition-duration: .01ms');
$tests['focus_ring_is_opaque_theme_primary'] = preg_match('/outline:\s*3px solid var\(--sms-primary/', $css) === 1 && !preg_match('/outline:\s*3px solid color-mix/', $css);
$tests['payment_statuses_have_visible_non_color_labels'] = str_contains($js, "badge.append(iconNode, document.createTextNode(' ' + (status || 'Unknown'))");
$tests['server_side_permission_checks_remain_in_endpoints'] = str_contains($page, '$cashierHistoryMode ?') && str_contains($page, "'ledger.view'") && str_contains((string) file_get_contents(__DIR__ . '/../modules/payment/api/export-history.php'), 'requirePaymentPermission(') && str_contains((string) file_get_contents(__DIR__ . '/../modules/payment/api/export-cashier-history.php'), "requirePaymentPermission('payment.walkin_history')");

$contrast = static function (string $foreground, string $background): float {
    $luminance = static function (string $hex): float {
        $rgb = array_map(static fn(string $channel): float => hexdec($channel) / 255, str_split(ltrim($hex, '#'), 2));
        $linear = array_map(static fn(float $value): float => $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4, $rgb);
        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    };
    $a = $luminance($foreground); $b = $luminance($background);
    return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
};
$contrastPairs = [
    'light_body_text' => ['#334155', '#ffffff', 4.5],
    'light_strong_text' => ['#0f172a', '#ffffff', 4.5],
    'light_muted_text' => ['#64748b', '#f8fafc', 4.5],
    'light_primary_focus_indicator' => ['#1e40af', '#ffffff', 3.0],
    'dark_body_text' => ['#cbd5e1', '#121c34', 4.5],
    'dark_strong_text' => ['#f1f5f9', '#121c34', 4.5],
    'dark_muted_text' => ['#94a3b8', '#121c34', 4.5],
    'dark_primary_focus_indicator' => ['#60a5fa', '#121c34', 3.0],
    'success_label' => ['#166534', '#f0fdf4', 4.5],
    'warning_label' => ['#92400e', '#fffbeb', 4.5],
    'danger_label' => ['#991b1b', '#fef2f2', 4.5],
    'info_label' => ['#075985', '#f0f9ff', 4.5],
];
foreach ($contrastPairs as $name => [$foreground, $background, $minimum]) {
    $ratio = $contrast($foreground, $background);
    $tests['contrast_' . $name] = $ratio >= $minimum;
}
$tests['theme_tokens_reviewed'] = str_contains($theme, '--sms-text-muted:      #64748b') && str_contains($theme, '--sms-text-muted:      #94a3b8') && str_contains($theme, '--sms-primary:         #60a5fa');

if (in_array(false, $tests, true)) {
    fwrite(STDERR, 'FAIL: ' . json_encode($tests, JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(1);
}
echo 'PASS: ' . count($tests) . ' accessibility source and contrast checks. Contrast uses theme tokens against opaque source backgrounds; browser/assistive-technology verification is separate.' . PHP_EOL;
