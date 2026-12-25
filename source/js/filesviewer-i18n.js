/* ============================================================================
   FILES VIEWER
   Copyright (C) 2026-27 Lazaros Chalkidis
   License: GPLv3
   ========================================================================= */

window.FVI18n = (function () {
    'use strict';

    var CHARS = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };

    function own(o, k) { return Object.prototype.hasOwnProperty.call(o, k); }

    function find(message) {
        var all = window.fvI18nMessages || {};
        message = String(message);
        return own(all, message) && typeof all[message] === 'string' ? all[message] : message;
    }

    function fill(text, params) {
        if (!params) return text;
        return text.replace(/\{(\w+)\}/g, function (hole, k) { return own(params, k) ? String(params[k]) : hole; });
    }

    function esc(text) { return text.replace(/[&<>"']/g, function (c) { return CHARS[c]; }); }

    return {
        t: function (message, params) { return fill(find(message), params); },
        e: function (message, params) { return esc(fill(find(message), params)); },
        h: function (message, params) { return fill(esc(find(message)), params); }
    };
})();
