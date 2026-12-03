<?php
// Unified Single-Page Referral Hub — the legacy dashboard view is now an alias
// that opens the overview panel. (The old dashboard page was never routed and
// referenced data structures that never existed.)
$_GET['section'] = 'overview';
include view_path('user.referral.index');
