<?php
$title = $title ?? 'Audit Trail';
ob_start();
$logs = $logs ?? []; $total = $total ?? 0; $page = $page ?? 1; $perPage = $perPage ?? 50; $totalPages = $totalPages ?? 1; $filters = $filters ?? [];
?>
<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="h4 mb-0">Audit Trail</h1>
        <div class="d-flex gap-2">
            <a href="<?= url('/admin/logs') ?>" class="btn btn-sm btn-outline-primary">همه لاگ‌ها</a>
            <a href="<?= url('/admin/logs/dashboard') ?>" class="btn btn-sm btn-outline-primary">داشبورد</a>
            <a href="<?= url('/admin/logs/security') ?>" class="btn btn-sm btn-outline-primary">امنیتی</a>
            <a href="<?= url('/admin/logs/system') ?>" class="btn btn-sm btn-outline-primary">سیستمی</a>
        </div>
    </div>
    <div class="card"><div class="table-responsive"><table class="table table-sm mb-0">
        <thead><tr><th>#</th><th>رویداد</th><th>بستر (Context)</th><th>کاربر</th><th>عامل</th><th>IP</th><th>زمان</th></tr></thead>
        <tbody>
            <?php if (empty($logs)): ?><tr><td colspan="7" class="text-center text-muted py-4">لاگی یافت نشد.</td></tr>
            <?php else: $i = ($page - 1) * $perPage; foreach ($logs as $log): $i++;
                // FIX-X214: ستون‌های واقعی audit_trail (event/context/actor) — ویوی قبلی type/message
                // می‌خواند که در این جدول وجود ندارد و ردیف‌ها خالی رندر می‌شدند.
                $ctx = $log->context ?? null;
                $ctxDecoded = is_string($ctx) ? json_decode($ctx, true) : (is_array($ctx) ? $ctx : null);
                $ctxShort = $ctxDecoded ? mb_substr(json_encode($ctxDecoded, JSON_UNESCAPED_UNICODE), 0, 90) : '—';
                $who = $log->user_name ?? ($log->user_email ?? ($log->user_id ?? 'مهمان'));
                $actor = $log->actor_name ?? ($log->actor_email ?? (($log->actor_id ?? 0) === 0 ? 'سیستم' : ($log->actor_id ?? '—')));
            ?>
            <tr><td><?= fa_number($i) ?></td><td><code><?= e($log->event ?? '—') ?></code></td>
                <td><small class="text-muted" title="<?= e($ctx ?? '') ?>"><?= e($ctxShort) ?></small></td>
                <td><?= e(is_string($who) ? $who : (string)$who) ?></td>
                <td><?= e(is_string($actor) ? $actor : (string)$actor) ?></td>
                <td><code><?= e($log->ip_address ?? '—') ?></code></td>
                <td><small dir="ltr"><?= e($log->created_at ? to_jalali($log->created_at, 'Y/m/d H:i:s') : '—') ?></small></td></tr>
            <?php endforeach; endif; ?>
        </tbody>
    </table></div></div>
    <?php /* 🛡️ FIX-S31-RVB-4: صفحه‌بندی — کنترلر total/totalPages/page را پاس می‌داد
           ولی ویو نادیده می‌گرفت؛ partial فیلترهای GET (event/user_id/search/…) را حفظ می‌کند. */ ?>
    <?php if ((int)($totalPages ?? 1) > 1): include view_path('partials.pagination'); endif; ?>
</div>
<?php $content = ob_get_clean(); include view_path('layouts.admin'); ?>
