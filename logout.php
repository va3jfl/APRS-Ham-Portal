<?php
define('PORTAL_ROOT', __DIR__);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';

$call = '';
$s = current_session();
if ($s) { $call = $s['call']; }
logout_operator();

page_head('Signed out');
?>
<div class="wrap wrap-narrow" style="max-width:560px">
  <div class="card accent" style="margin-top:40px">
    <div class="card-body center" style="padding:34px 24px">
      <h1 style="margin-bottom:10px">73<?= $call ? ', ' . h($call) : '' ?></h1>
      <p class="muted">
        You are off the roster and any APRS gating has stopped.
        Your WiFi connection is untouched &mdash; this page only ends your portal session.
      </p>
      <a href="index.php" class="btn btn-primary btn-lg" style="margin-top:14px">Sign back in</a>
    </div>
  </div>
</div>
<?php page_foot(); ?>
