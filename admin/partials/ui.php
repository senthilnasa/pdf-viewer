<?php
/**
 * Admin UI helpers: inline SVG icons and "keep the user's values" form helpers.
 * Included by every admin page (require_once — safe to include repeatedly).
 */

if (!function_exists('icon')) {
    /**
     * Inline SVG icon (24×24 outline set, uniform 1.75 stroke).
     * Paths are static strings — never user input.
     */
    function icon(string $name, int $size = 16, string $class = ''): string
    {
        static $paths = [
            'home'      => 'M3 10.5 12 3l9 7.5M5 9v10a1 1 0 0 0 1 1h4v-6h4v6h4a1 1 0 0 0 1-1V9',
            'document'  => 'M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5zM14 3v5h5M9 13h6M9 17h6',
            'folder'    => 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z',
            'chart'     => 'M4 20V10M10 20V4M16 20v-7M22 20H2',
            'report'    => 'M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5zM9 17v-3M12 17v-6M15 17v-2',
            'users'     => 'M16 19v-1a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v1M9 10a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM22 19v-1a4 4 0 0 0-3-3.87M16 3.13a3.5 3.5 0 0 1 0 6.75',
            'palette'   => 'M12 3a9 9 0 1 0 0 18c1.1 0 1.5-.9 1.5-1.6 0-.5-.2-.9-.5-1.2-.3-.3-.5-.7-.5-1.2 0-.9.7-1.5 1.6-1.5H16a5 5 0 0 0 5-5c0-4.2-4-7.5-9-7.5zM7.5 11.5h.01M10 7.5h.01M15 7.5h.01',
            'shield'    => 'M12 3 4 6v6c0 4.5 3.4 8.3 8 9 4.6-.7 8-4.5 8-9V6l-8-3zM9 12l2 2 4-4',
            'settings'  => 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z',
            'user'      => 'M20 21v-1a5 5 0 0 0-5-5H9a5 5 0 0 0-5 5v1M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z',
            'external'  => 'M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5',
            'logout'    => 'M15 17l5-5-5-5M20 12H9M12 20H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1h7',
            'bell'      => 'M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.7 21a2 2 0 0 1-3.4 0',
            'search'    => 'M11 18a7 7 0 1 0 0-14 7 7 0 0 0 0 14zM21 21l-4.35-4.35',
            'plus'      => 'M12 5v14M5 12h14',
            'upload'    => 'M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3M12 4v12M7 9l5-5 5 5',
            'download'  => 'M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3M12 4v12M7 11l5 5 5-5',
            'eye'       => 'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12zM12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z',
            'pencil'    => 'M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z',
            'link'      => 'M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7',
            'trash'     => 'M3 6h18M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2M19 6l-1 14a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1L5 6M10 11v6M14 11v6',
            'arrow-left'=> 'M19 12H5M12 19l-7-7 7-7',
            'chevron-right' => 'M9 6l6 6-6 6',
            'chevron-down'  => 'M6 9l6 6 6-6',
            'check'     => 'M20 6 9 17l-5-5',
            'x'         => 'M18 6 6 18M6 6l12 12',
            'mail'      => 'M4 5h16a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zM3 7l9 6 9-6',
            'lock'      => 'M6 11h12a1 1 0 0 1 1 1v8a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1v-8a1 1 0 0 1 1-1zM8 11V7a4 4 0 1 1 8 0v4',
            'globe'     => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18',
            'image'     => 'M4 4h16a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1zM8.5 10a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zM21 15l-5-5L5 20',
            'trend-up'  => 'M3 17l6-6 4 4 8-8M15 7h6v6',
            'trend-down'=> 'M3 7l6 6 4-4 8 8M15 17h6v-6',
            'dots'      => 'M12 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2zM19 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2zM5 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2z',
            'filter'    => 'M3 5h18l-7 8v6l-4 2v-8L3 5z',
            'refresh'   => 'M21 12a9 9 0 0 1-15.5 6.3L3 16M3 12a9 9 0 0 1 15.5-6.3L21 8M21 3v5h-5M3 21v-5h5',
            'copy'      => 'M9 9h10a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H9a1 1 0 0 1-1-1V10a1 1 0 0 1 1-1zM5 15H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v1',
            'inbox'     => 'M22 12h-6l-2 3h-4l-2-3H2M5.5 5h13L22 12v6a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1v-6l3.5-7z',
            'clock'     => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 7v5l3 2',
            'info'      => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 16v-4M12 8h.01',
            'alert'     => 'M12 9v4M12 17h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z',
            'activity'  => 'M22 12h-4l-3 9L9 3l-3 9H2',
            'camera'    => 'M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2zM12 17a4 4 0 1 0 0-8 4 4 0 0 0 0 8z',
            'menu'      => 'M4 6h16M4 12h16M4 18h16',
            'key'       => 'M15 7a4 4 0 1 1-3.9 4.9L3 20v-3h3v-3h3l1.1-1.1A4 4 0 0 1 15 7zM16 9h.01',
            'layout'    => 'M4 4h16a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1zM3 9h18M9 20V9',
            'sun'       => 'M12 17a5 5 0 1 0 0-10 5 5 0 0 0 0 10zM12 1v2M12 21v2M4.22 4.22l1.42 1.42M18.36 18.36l1.42 1.42M1 12h2M21 12h2M4.22 19.78l1.42-1.42M18.36 5.64l1.42-1.42',
            'moon'      => 'M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z',
            'grid'      => 'M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z',
            'list'      => 'M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01',
            'book'      => 'M4 19.5A2.5 2.5 0 0 1 6.5 17H20V3H6.5A2.5 2.5 0 0 0 4 5.5v14zM4 19.5A2.5 2.5 0 0 0 6.5 22H20v-5',
        ];
        $d = $paths[$name] ?? $paths['document'];
        $cls = 'icon' . ($class !== '' ? ' ' . $class : '');
        return '<svg class="' . $cls . '" xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size
            . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="' . $d . '"/></svg>';
    }
}

if (!function_exists('formKeep')) {
    /**
     * Turn "keep the submitted values" on for the rest of the request — call it
     * when a POST failed server-side validation. Optionally restrict it to the
     * form whose hidden _action / _tab field matches $action (pages with several
     * forms only re-populate the one that was submitted).
     */
    function formKeep(bool $on = true, ?string $action = null): void
    {
        $GLOBALS['__formKeep'] = $on ? ['action' => $action] : null;
    }

    /** Was keep-values switched on (for the given form action, if any)? */
    function formKeeping(?string $action = null): bool
    {
        $k = $GLOBALS['__formKeep'] ?? null;
        if (!$k) return false;
        return $action === null || $k['action'] === null || $k['action'] === $action;
    }

    /**
     * The value to show in a field: what the user submitted (when keep-values
     * is on and the field was posted as a string), otherwise $fallback.
     * Never use this for password fields.
     */
    function old(string $key, mixed $fallback = '', ?string $action = null): mixed
    {
        if (formKeeping($action) && isset($_POST[$key]) && is_string($_POST[$key])) {
            return $_POST[$key];
        }
        return $fallback;
    }

    /** Checkbox state: posted-or-not when keeping values, otherwise $fallback. */
    function oldChecked(string $key, bool $fallback, ?string $action = null): bool
    {
        if (formKeeping($action)) {
            $v = $_POST[$key] ?? '0';
            return is_string($v) && $v !== '' && $v !== '0';
        }
        return $fallback;
    }

    /** ' selected' when $value matches the current (kept or fallback) value. */
    function selectedIf(mixed $current, mixed $value): string
    {
        return (string)$current === (string)$value ? ' selected' : '';
    }
}

if (!function_exists('pageHeader')) {
    /**
     * Consistent page header: title, optional subtitle and an actions slot.
     * $actionsHtml is trusted markup built by the page.
     */
    function pageHeader(string $title, string $subtitle = '', string $actionsHtml = '', string $extraClass = ''): string
    {
        $h  = '<div class="page-header' . ($extraClass ? ' ' . e($extraClass) : '') . '">';
        $h .= '<div class="page-header-text"><h1>' . e($title) . '</h1>';
        if ($subtitle !== '') $h .= '<p class="page-subtitle">' . e($subtitle) . '</p>';
        $h .= '</div>';
        if ($actionsHtml !== '') $h .= '<div class="page-actions">' . $actionsHtml . '</div>';
        return $h . '</div>';
    }
}

if (!function_exists('alertBox')) {
    /** Inline alert (error / success / info / warning) with an icon; $message is plain text. */
    function alertBox(string $type, string $message, string $extraHtml = ''): string
    {
        if ($message === '') return '';
        $ico = ['error' => 'alert', 'success' => 'check', 'warning' => 'alert', 'info' => 'info'][$type] ?? 'info';
        return '<div class="alert alert-' . e($type) . '" role="' . ($type === 'error' ? 'alert' : 'status') . '">'
            . icon($ico, 16) . '<div>' . e($message) . $extraHtml . '</div></div>';
    }
}

if (!function_exists('reqMark')) {
    /** Visual "required" marker for labels (the input itself carries `required`). */
    function reqMark(): string
    {
        return '<span class="req" aria-hidden="true">*</span>';
    }
}
