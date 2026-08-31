<?php
/**
 * lib/layout.php -- shared page chrome.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/util.php';

function page_head($title, $opts = array())
{
    $cfg  = config_load();
    $live = isset($opts['live_count']) ? (int)$opts['live_count'] : null;
    $me   = isset($opts['me']) ? $opts['me'] : null;
    $base = isset($opts['base']) ? $opts['base'] : '';

    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    // Captive-portal clients sometimes probe for these; make our intent clear.
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="color-scheme" content="light">
<meta name="robots" content="noindex,nofollow">
<title><?= h($title) ?> &middot; <?= h($cfg['site_title']) ?></title>
<link rel="stylesheet" href="<?= h($base) ?>assets/style.css">
<link rel="icon" href="data:image/svg+xml,<?= rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect width="32" height="32" rx="6" fill="#211e1a"/><g stroke="#9c2b1e" stroke-width="2.2" fill="none" stroke-linecap="round"><path d="M16 19V9"/><path d="M11 24l5-5 5 5"/><path d="M9.5 12.5a9 9 0 0 1 13 0" opacity=".8"/><path d="M12 15a5.5 5.5 0 0 1 8 0" opacity=".8"/></g><circle cx="16" cy="8" r="2.6" fill="#9c2b1e"/></svg>') ?>">
</head>
<body>
<header class="masthead">
  <div class="masthead-in">
    <div class="brand">
      <div class="brand-mark">
        <svg viewBox="0 0 32 32" aria-hidden="true">
          <g stroke="#9c2b1e" stroke-width="2.2" fill="none" stroke-linecap="round">
            <path d="M16 21V10"/><path d="M10 26l6-5 6 5"/>
            <path d="M8.5 12a10 10 0 0 1 15 0" opacity=".75"/>
            <path d="M11.5 15a6 6 0 0 1 9 0" opacity=".75"/>
          </g>
          <circle cx="16" cy="8.5" r="2.8" fill="#9c2b1e"/>
        </svg>
      </div>
      <div class="brand-text">
        <div class="brand-call"><?= h($cfg['object_name'] !== '' ? $cfg['object_name'] : 'HamPortal') ?></div>
        <div class="brand-sub"><?= $cfg['site_subtitle'] !== '' ? $cfg['site_subtitle'] : 'amateur radio data network' ?></div>
      </div>
    </div>
    <div class="masthead-spacer"></div>
    <div class="masthead-meta">
      <?php if ($live !== null): ?>
        <span class="chip <?= $live > 0 ? 'live' : 'off' ?>"><span class="dot"></span><?= (int)$live ?> on the air</span>
      <?php endif; ?>
      <span class="chip"><?= h($cfg['network_band']) ?></span>
      <?php if ($me): ?>
        <span class="chip live"><span class="dot"></span><?= h($me['call']) ?></span>
        <a class="chip" href="<?= h($base) ?>logout.php" style="text-decoration:none">Sign out</a>
      <?php endif; ?>
    </div>
  </div>
</header>
<?php
}

/** Shown on every public page until the sysop has entered a callsign and position. */
function render_not_setup($base = '')
{
    page_head('Not set up yet', array('base' => $base));
    ?>
<div class="wrap wrap-narrow" style="max-width:560px">
  <div class="card accent" style="margin-top:40px">
    <div class="card-head"><h2>This portal has not been set up yet</h2></div>
    <div class="card-body">
      <p>The station's callsign and position have not been entered, so there is nothing to show operators yet.</p>
      <p class="small muted">Sysop: open the console, enter your callsign and click the map. That is all it needs.</p>
      <a href="<?= h($base) ?>admin/index.php" class="btn btn-primary">Open the sysop console</a>
    </div>
  </div>
</div>
    <?php
    page_foot(array('base' => $base));
    exit;
}

function page_foot($opts = array())
{
    $cfg  = config_load();
    $base = isset($opts['base']) ? $opts['base'] : '';
    ?>
<footer class="footer">
  <p>
    <?php if ($cfg['object_name'] !== ''): ?><span class="plate station"><?= h($cfg['object_name']) ?></span><?php endif; ?>
    &nbsp; <?= h($cfg['site_title']) ?><?php if ($cfg['sysop_call'] !== ''): ?> &middot; operated by
    <span class="plate"><?= h($cfg['sysop_call']) ?></span><?php endif; ?>
    <?= h($cfg['sysop_name']) ? ' (' . h($cfg['sysop_name']) . ')' : '' ?>
  </p>
  <p>
    <?php if ($cfg['lat'] !== null && $cfg['lat'] !== ''): ?>
    <?= format_dm($cfg['lat'], true) ?>
    &nbsp;<?= format_dm($cfg['lon'], false) ?>
    &nbsp;&middot;&nbsp; Grid <?= h(maidenhead($cfg['lat'], $cfg['lon'])) ?>
    <?php endif; ?>
    <?php if ($cfg['network_ssid'] !== ''): ?>&nbsp;&middot;&nbsp; SSID <span class="mono"><?= h($cfg['network_ssid']) ?></span><?php endif; ?>
  </p>
  <p class="small">
    This is an amateur radio experimental data network. Third-party traffic and
    business communications are not permitted. Keep it legal, keep it courteous,
    identify with your callsign.
  </p>
  <p class="small">
    <a href="<?= h($base) ?>admin/index.php">Sysop console</a>
    &nbsp;&middot;&nbsp;
    <a href="<?= h($base) ?>kiosk.php">Beacon page</a>
    &nbsp;&middot;&nbsp; <span class="muted">runs on HamPortal, free software for amateur data networks</span>
  </p>
</footer>
</body>
</html>
<?php
}
