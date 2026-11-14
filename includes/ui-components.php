<?php
declare(strict_types=1);

/**
 * Shared page parts styled by assets/css/pms-ui.css. Every value is escaped here.
 */
if (!function_exists('pmsUiPill')) {
    function pmsUiEscape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /** @param string $tone neutral, success, danger, warning, or info */
    function pmsUiPill(string $label, string $tone = 'neutral', ?string $icon = null, bool $dot = false): string
    {
        $mark = $icon !== null ? '<i class="ti ' . pmsUiEscape($icon) . '" aria-hidden="true"></i>' : ($dot ? '<span class="pms-pill__dot" aria-hidden="true"></span>' : '');
        return '<span class="pms-pill pms-pill--' . pmsUiEscape($tone) . '">' . $mark . pmsUiEscape($label) . '</span>';
    }

    /** @param array{label:string,value:string,icon:string,foot?:string,footIcon?:string,tone?:string,href?:?string} $card */
    function pmsUiStat(array $card): string
    {
        $tone = $card['tone'] ?? 'primary';
        $tag = !empty($card['href']) ? 'a' : 'div';
        $href = $tag === 'a' ? ' href="' . pmsUiEscape($card['href']) . '"' : '';
        $foot = '';
        if (!empty($card['foot'])) {
            $footIcon = !empty($card['footIcon']) ? '<i class="ti ' . pmsUiEscape($card['footIcon']) . '" aria-hidden="true"></i>' : '';
            $foot = '<div class="pms-stat__foot">' . $footIcon . '<span>' . pmsUiEscape($card['foot']) . '</span></div>';
        }
        return '<' . $tag . $href . ' class="pms-stat pms-stat--' . pmsUiEscape($tone) . '"><div class="pms-stat__top"><div>'
            . '<span class="pms-stat__label">' . pmsUiEscape($card['label']) . '</span>'
            . '<span class="pms-stat__value">' . pmsUiEscape($card['value']) . '</span></div>'
            . '<span class="pms-stat__icon"><i class="ti ' . pmsUiEscape($card['icon']) . '" aria-hidden="true"></i></span></div>'
            . $foot . '</' . $tag . '>';
    }

    /**
     * @param array{page:int,page_size:int,total_records:int,total_pages:int} $pagination
     * @param callable(int,int):string $url Builds the link for a page and page size.
     * @param int[] $sizes
     */
    function pmsUiPager(array $pagination, callable $url, array $sizes = [10, 25, 50], string $label = 'Pages'): string
    {
        $page = (int) $pagination['page'];
        $pages = (int) $pagination['total_pages'];
        $size = (int) $pagination['page_size'];
        $options = '';
        foreach ($sizes as $option) {
            $options .= '<option value="' . pmsUiEscape($url(1, $option)) . '"' . ($option === $size ? ' selected' : '') . '>' . $option . ' records</option>';
        }
        $link = static function (int $target, string $text, string $aria = '') use ($page, $pages, $size, $url): string {
            if ($target < 1 || $target > $pages) {
                return '<li><span class="pms-pager__page is-off" aria-hidden="true">' . $text . '</span></li>';
            }
            if ($target === $page && $aria === '') {
                return '<li><span class="pms-pager__page is-current" aria-current="page">' . $text . '</span></li>';
            }
            return '<li><a class="pms-pager__page" href="' . pmsUiEscape($url($target, $size)) . '"' . ($aria !== '' ? ' aria-label="' . pmsUiEscape($aria) . '"' : '') . '>' . $text . '</a></li>';
        };
        $items = $link($page - 1, '<i class="ti ti-chevron-left" aria-hidden="true"></i>', 'Previous page');
        $from = max(1, $page - 2);
        $to = min($pages, $page + 2);
        if ($from > 1) {
            $items .= $link(1, '1') . ($from > 2 ? '<li aria-hidden="true">…</li>' : '');
        }
        for ($number = $from; $number <= $to; $number++) {
            $items .= $link($number, (string) $number);
        }
        if ($to < $pages) {
            $items .= ($to < $pages - 1 ? '<li aria-hidden="true">…</li>' : '') . $link($pages, (string) $pages);
        }
        $items .= $link($page + 1, '<i class="ti ti-chevron-right" aria-hidden="true"></i>', 'Next page');
        return '<div class="pms-pager pms-no-print"><div class="pms-pager__info"><span>Showing page ' . number_format(max($page, 1)) . ' of ' . number_format(max($pages, 1))
            . ' (' . number_format((int) $pagination['total_records']) . ' items)</span>'
            . '<label class="pms-pager__size">Rows per page: <select class="form-select" data-pms-go>' . $options . '</select></label></div>'
            . '<nav aria-label="' . pmsUiEscape($label) . '"><ul class="pms-pager__pages">' . $items . '</ul></nav></div>';
    }
}
