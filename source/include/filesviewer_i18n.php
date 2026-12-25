<?php
/* ============================================================================
   FILES VIEWER
   Copyright (C) 2026-27 Lazaros Chalkidis
   License: GPLv3
   ========================================================================= */

function fv_i18n_init($locale): string
{
    global $fv_messages, $fv_locale;
    $fv_messages = [];
    $fv_locale   = '';
    if (!is_string($locale) || !preg_match('/^[a-z]{2,3}_[A-Z]{2}$/D', $locale)) return '';

    $raw  = (string)@file_get_contents(dirname(__DIR__) . '/languages/' . $locale . '.js');
    $from = strpos($raw, '{');
    $all  = $from === false ? null : json_decode(substr($raw, $from, strrpos($raw, '}') - $from + 1), true);
    if (!is_array($all)) return '';

    $fv_messages = array_filter($all, 'is_string');
    $fv_locale   = $locale;
    return substr($locale, 0, strpos($locale, '_'));
}

function fv_fill(string $text, array $params): string
{
    $to = [];
    foreach ($params as $k => $v) $to['{' . $k . '}'] = (string)$v;
    return strtr($text, $to);
}

function fv_t(string $message, array $params = []): string
{
    global $fv_messages;
    return fv_fill($fv_messages[$message] ?? $message, $params);
}

function fv_e(string $message, array $params = []): string
{
    return htmlspecialchars(fv_t($message, $params), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fv_h(string $message, array $params = []): string
{
    return fv_fill(fv_e($message), $params);
}

function fv_i18n_script(string $v): string
{
    global $fv_locale;
    $dir = '/plugins/filesviewer/';
    return ($fv_locale ? '<script src="' . $dir . 'languages/' . $fv_locale . '.js' . $v . '"></script>' . "\n" : '')
        . '<script src="' . $dir . 'js/filesviewer-i18n.js' . $v . '"></script>' . "\n";
}
