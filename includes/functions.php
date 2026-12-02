<?php

/**
 * Fungsi escape output HTML.
 * Digunakan bersama oleh seluruh halaman Admin.
 */

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars(
            (string) ($value ?? ''),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }
}