<?php
/**
 * The driving view's maneuver arrows, one <symbol> per shape, drawn in currentColor on a 48 x 48
 * grid. public_html/js/navigate.js picks one for each Maneuver::TYPES entry (MANEUVER_ICONS).
 * The faint strokes are the road not taken.
 */
?>
<svg xmlns="http://www.w3.org/2000/svg" hidden aria-hidden="true" focusable="false">
    <!-- The Mute button's two states, on Deck's 24 x 24 icon grid. -->
    <symbol id="nav-voice-on" viewBox="0 0 24 24">
        <g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 5 6 9H3v6h3l5 4Z"/><path d="M15.5 8.5a5 5 0 0 1 0 7"/><path d="M18.5 5.5a9 9 0 0 1 0 13"/></g>
    </symbol>
    <symbol id="nav-voice-off" viewBox="0 0 24 24">
        <g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 5 6 9H3v6h3l5 4Z"/><path d="m16 9 6 6"/><path d="m22 9-6 6"/></g>
    </symbol>
    <symbol id="mv-straight" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M24 42V8"/><path d="M14 18 24 8l10 10"/></g>
    </symbol>
    <symbol id="mv-start" viewBox="0 0 48 48">
        <path d="M24 5 38 41 24 32 10 41Z" fill="currentColor"/>
    </symbol>
    <symbol id="mv-right" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M14 42V26a8 8 0 0 1 8-8h18"/><path d="M31 9l9 9-9 9"/></g>
    </symbol>
    <symbol id="mv-left" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M34 42V26a8 8 0 0 0-8-8H8"/><path d="M17 9l-9 9 9 9"/></g>
    </symbol>
    <symbol id="mv-slight-right" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 42V28L36 10"/><path d="M24 9h12v12"/></g>
    </symbol>
    <symbol id="mv-slight-left" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M30 42V28L12 10"/><path d="M24 9H12v12"/></g>
    </symbol>
    <symbol id="mv-sharp-right" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M16 42V12l20 22"/><path d="M36 22v12H24"/></g>
    </symbol>
    <symbol id="mv-sharp-left" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M32 42V12L12 34"/><path d="M12 22v12h12"/></g>
    </symbol>
    <symbol id="mv-uturn-left" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M34 42V18a9 9 0 0 0-18 0v18"/><path d="M8 28l8 8 8-8"/></g>
    </symbol>
    <symbol id="mv-uturn-right" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M14 42V18a9 9 0 0 1 18 0v18"/><path d="M24 28l8 8 8-8"/></g>
    </symbol>
    <symbol id="mv-ramp-right" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 42V6" opacity=".35"/><path d="M18 42V30c0-8 6-12 16-18"/><path d="M25 9l10 2-3 10"/></g>
    </symbol>
    <symbol id="mv-ramp-left" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M30 42V6" opacity=".35"/><path d="M30 42V30c0-8-6-12-16-18"/><path d="M23 9 13 11l3 10"/></g>
    </symbol>
    <symbol id="mv-exit-right" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M14 42V6" opacity=".35"/><path d="M14 40c0-12 8-18 22-24"/><path d="M27 11l10 4-4 10"/></g>
        <rect x="30" y="31" width="14" height="11" rx="2" fill="currentColor"/>
    </symbol>
    <symbol id="mv-exit-left" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M34 42V6" opacity=".35"/><path d="M34 40c0-12-8-18-22-24"/><path d="M21 11l-10 4 4 10"/></g>
        <rect x="4" y="31" width="14" height="11" rx="2" fill="currentColor"/>
    </symbol>
    <symbol id="mv-keep-right" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M24 42V30L13 10" opacity=".35"/><path d="M24 42V30l11-20"/><path d="M27 10h8v8"/></g>
    </symbol>
    <symbol id="mv-keep-left" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M24 42V30l11-20" opacity=".35"/><path d="M24 42V30L13 10"/><path d="M21 10h-8v8"/></g>
    </symbol>
    <symbol id="mv-merge" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 42l12-16V8"/><path d="M36 42 24 26" opacity=".35"/><path d="M15 17l9-9 9 9"/></g>
    </symbol>
    <symbol id="mv-merge-right" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M14 42c0-10 16-12 16-24V8"/><path d="M30 42V8" opacity=".35"/><path d="M21 17l9-9 9 9"/></g>
    </symbol>
    <symbol id="mv-merge-left" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M34 42c0-10-16-12-16-24V8"/><path d="M18 42V8" opacity=".35"/><path d="M9 17l9-9 9 9"/></g>
    </symbol>
    <symbol id="mv-roundabout" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><circle cx="24" cy="22" r="8" opacity=".35"/><path d="M24 44V30a8 8 0 0 0 6-13l7-8"/><path d="M28 8h9v9"/></g>
    </symbol>
    <symbol id="mv-roundabout-exit" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><circle cx="20" cy="26" r="8" opacity=".35"/><path d="M26 21l12-12"/><path d="M29 9h9v9"/></g>
    </symbol>
    <symbol id="mv-destination" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linejoin="round"><path d="M24 44S10 30 10 19a14 14 0 0 1 28 0c0 11-14 25-14 25Z"/></g>
        <circle cx="24" cy="19" r="5" fill="currentColor"/>
    </symbol>
    <symbol id="mv-destination-right" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linejoin="round"><path d="M30 44S18 32 18 22a12 12 0 0 1 24 0c0 10-12 22-12 22Z"/></g>
        <circle cx="30" cy="22" r="4" fill="currentColor"/>
        <path d="M6 44V8" fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" opacity=".35"/>
    </symbol>
    <symbol id="mv-destination-left" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linejoin="round"><path d="M18 44S6 32 6 22a12 12 0 0 1 24 0c0 10-12 22-12 22Z"/></g>
        <circle cx="18" cy="22" r="4" fill="currentColor"/>
        <path d="M42 44V8" fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" opacity=".35"/>
    </symbol>
    <symbol id="mv-ferry" viewBox="0 0 48 48">
        <g fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 30h36l-6 10H12Z"/><path d="M24 30V8l12 16H24"/><path d="M4 44c4 0 4-2 8-2s4 2 8 2 4-2 8-2 4 2 8 2 4-2 8-2" stroke-width="3"/></g>
    </symbol>
</svg>
