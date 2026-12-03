<?php
// Unified Single-Page Support Hub — automatically opens the create-ticket panel
$_GET['section'] = 'create';
include view_path('user.tickets.index');
