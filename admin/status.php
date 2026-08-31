<?php
/**
 * admin/status.php -- live JSON for the console's lamp and feed.
 * Admin cookie required. Polled every few seconds by admin/index.php.
 */
define('PORTAL_ROOT', dirname(__DIR__));
require_once dirname(__DIR__) . '/lib/auth.php';
require_once dirname(__DIR__) . '/lib/health.php';

if (!admin_is_authed()) {
    json_out(array('ok' => false, 'error' => 'not signed in'), 401);
}
$cfg  = config_load();
$st   = beacon_state();
$h    = beacon_health();
$live = sessions_live();
$gated = 0;
foreach ($live as $s) { if (!empty($s['aprs_opt'])) { $gated++; } }

json_out(array(
    'ok'     => true,
    'time'   => gmdate('H:i:s') . 'Z',
    'station'=> $cfg['object_name'],
    'health' => array(
        'state'  => $h['state'],
        'label'  => $h['label'],
        'detail' => $h['detail'],
        'next'   => $h['next'],
        'age'    => $h['age'],
        'page_open' => $h['page_open'],
        'page_age'  => $h['page_age'],
    ),
    'link' => array(
        'enabled'     => !empty($cfg['aprs_enabled']),
        'login'       => aprs_login_call($cfg),
        'host'        => $cfg['aprs_host'] . ':' . (int)$cfg['aprs_port'],
        'server'      => (string)$st['last_server'],
        'banner'      => (string)$st['last_banner'],
        'logresp'     => (string)$st['last_logresp'],
        'last_tx_at'  => (int)$st['last_tx_at'],
        'last_tx_ago' => (int)$st['last_tx_at'] ? human_ago($st['last_tx_at']) : 'never',
        'last_tx'     => is_array($st['last_tx']) ? $st['last_tx'] : array(),
        'next_in'     => (int)$st['last_beacon'] ? max(0, (int)$cfg['beacon_every'] - (time() - (int)$st['last_beacon'])) : 0,
        'packets'     => (int)$st['count'],
        'errors'      => (int)$st['errors'],
        'last_error'  => (string)$st['last_error'],
    ),
    'ops'   => count($live),
    'gated' => $gated,
    'log'   => portal_log_tail(50),
));
