<?php
/**
 * lib/tools.php -- the local services registry.
 *
 * Anything else you host on this box -- the speed test, Ham Radio Studio, a
 * wiki, a webcam, Pat, a file dump -- is described here and rendered as a
 * launch card on the portal. Everything is editable in the admin UI, so
 * adding a tool later never means editing code.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/util.php';

/** Shape one config row into a complete tool record. */
function tool_normalize($t)
{
    $d = array(
        'id'           => '',
        'name'         => '',
        'url'          => '',
        'blurb'        => '',
        'icon'         => 'link',
        'enabled'      => true,
        'newtab'       => true,
        'members_only' => false,   // hide from the welcome page, show once signed in
        'pass_station' => false,   // hand over callsign / grid / position on launch
        'featured'     => false,   // also show as a big card on the Station tab
        'badge'        => '',
    );
    $t = array_merge($d, is_array($t) ? $t : array());
    $t['id'] = preg_replace('/[^a-z0-9_\-]/', '', strtolower((string)$t['id']));
    if ($t['id'] === '') {
        $t['id'] = substr(preg_replace('/[^a-z0-9]/', '', strtolower((string)$t['name'])), 0, 20);
    }
    foreach (array('enabled', 'newtab', 'members_only', 'pass_station', 'featured') as $b) {
        $t[$b] = !empty($t[$b]);
    }
    return $t;
}

/**
 * Every configured tool, normalised.
 *
 * Built-in entries (speed test, File Drop, Ham Radio Studio) are appended if
 * they are missing from the saved list -- a config saved by an older version
 * must not silently lose a tool that was added later. A built-in the sysop
 * deliberately removed is remembered in 'tools_removed' and stays gone.
 */
function tools_all()
{
    $raw     = cfg('tools', array());
    $removed = array_map('strval', (array)cfg('tools_removed', array()));
    $out     = array();
    $seen    = array();
    foreach ((array)$raw as $t) {
        $t = tool_normalize($t);
        if ($t['name'] === '' || $t['url'] === '') { continue; }
        $out[] = $t;
        $seen[$t['id']] = true;
    }
    foreach ((array)portal_defaults()['tools'] as $d) {
        $d = tool_normalize($d);
        if (isset($seen[$d['id']]) || in_array($d['id'], $removed, true)) { continue; }
        $out[] = $d;
    }
    return $out;
}

/** Built-in tools the sysop has removed (so the admin can offer to restore them). */
function tools_removed_builtins()
{
    $removed = array_map('strval', (array)cfg('tools_removed', array()));
    $out = array();
    foreach ((array)portal_defaults()['tools'] as $d) {
        if (in_array($d['id'], $removed, true)) { $out[] = tool_normalize($d); }
    }
    return $out;
}

/**
 * The tools a given viewer should see.
 * $session = null means "not signed in" (the welcome page).
 */
function tools_visible($session = null)
{
    $out = array();
    foreach (tools_all() as $t) {
        if (!$t['enabled']) { continue; }
        if ($t['members_only'] && !$session) { continue; }
        $out[] = $t;
    }
    return $out;
}

function tool_by_id($id)
{
    foreach (tools_all() as $t) {
        if ($t['id'] === $id) { return $t; }
    }
    return null;
}

/**
 * The launch URL for a tool.
 *
 * When pass_station is on, the operator's station details ride along in the
 * query string so the target app can prefill its own settings instead of
 * asking for them a second time. Ham Radio Studio keeps callsign, grid,
 * latitude and longitude in its Station panel -- these are exactly those
 * fields.
 */
function tool_url($tool, $session = null)
{
    $url = trim((string)$tool['url']);
    if ($url === '') { return '#'; }
    if (!$tool['pass_station'] || !$session) { return $url; }

    $q = array('call' => $session['call']);
    if (!empty($session['name']))                       { $q['name'] = $session['name']; }
    if (!empty($session['grid']))                       { $q['grid'] = $session['grid']; }
    if (isset($session['lat']) && $session['lat'] !== null) {
        $q['lat'] = sprintf('%.6f', (float)$session['lat']);
        $q['lon'] = sprintf('%.6f', (float)$session['lon']);
    }
    $q['gw']  = cfg('object_name');
    $q['src'] = 'hamportal';

    return $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($q);
}

/** Inline SVG icons. Stroke-based so they inherit currentColor. */
function tool_icon($name, $size = 22)
{
    $paths = array(
        'gauge'   => '<path d="M12 21a9 9 0 1 0-9-9"/><path d="M3 12h3"/><path d="M12 3v3"/><path d="M18.4 5.6l-2.1 2.1"/><path d="M12 12l4.5-3"/><circle cx="12" cy="12" r="1.6" fill="currentColor" stroke="none"/>',
        'radio'   => '<circle cx="12" cy="12" r="2.5"/><path d="M7.8 7.8a6 6 0 0 0 0 8.4"/><path d="M16.2 16.2a6 6 0 0 0 0-8.4"/><path d="M4.9 4.9a10 10 0 0 0 0 14.2"/><path d="M19.1 19.1a10 10 0 0 0 0-14.2"/>',
        'globe'   => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a15 15 0 0 1 0 18a15 15 0 0 1 0-18z"/>',
        'server'  => '<rect x="3" y="4" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 7.5h.01M7 16.5h.01"/>',
        'terminal'=> '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M7 9l3 3-3 3"/><path d="M13 15h4"/>',
        'camera'  => '<path d="M3 8a2 2 0 0 1 2-2h2l1.5-2h7L17 6h2a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><circle cx="12" cy="13" r="3.5"/>',
        'chart'   => '<path d="M3 3v18h18"/><path d="M7 15l3.5-4 3 2.5L20 7"/>',
        'book'    => '<path d="M4 4.5A2.5 2.5 0 0 1 6.5 2H20v18H6.5A2.5 2.5 0 0 0 4 22z"/><path d="M4 17.5A2.5 2.5 0 0 1 6.5 15H20"/>',
        'wrench'  => '<path d="M14.7 6.3a4 4 0 0 0 5 5l-9.4 9.4a2.1 2.1 0 0 1-3-3z"/><path d="M14.7 6.3L18 3"/>',
        'mail'    => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
        'folder'  => '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
        'link'    => '<path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/>',
    );
    $d = isset($paths[$name]) ? $paths[$name] : $paths['link'];
    return '<svg viewBox="0 0 24 24" width="' . (int)$size . '" height="' . (int)$size . '"'
         . ' fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"'
         . ' stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
}

function tool_icon_names()
{
    return array('link','gauge','radio','globe','server','terminal','camera','chart','book','wrench','mail','folder');
}
