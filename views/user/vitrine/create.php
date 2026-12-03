<?php
// Unified Single-Page Vitrine Hub — automatically opens the create panel.
// حالت اولیه فرم (فروش/خرید) از $listingType پاس‌داده‌شده توسط کنترلر می‌آید:
// /vitrine/sell/create → sell و /vitrine/wanted/create → buy
$_GET['section'] = 'create';
include view_path('user.vitrine.index');
