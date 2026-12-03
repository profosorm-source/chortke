<?php $title = 'پیام‌های تماس با ما'; ob_start(); ?>
<!-- 🛡️ FIX-S30-10 (R75): صندوق ادمین پیام‌های «تماس با ما» — تاکنون ویوی مصرفی وجود نداشت.
     🛡️ FIX-T30-N13: قرارداد واحد FIX-CH33 — خام در ذخیره + e() در خروجی
     ⇒ این ویو نباید دوباره e() کند (double-escape). email/ip/user_agent با e(). -->

<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <h5 class="mb-0">صندوق پیام‌های «تماس با ما» <span class="badge bg-secondary"><?= e((string)($total ?? 0)) ?></span></h5>
        <div class="btn-group btn-group-sm">
            <a class="btn btn-outline-secondary <?= ($is_read ?? '') === '' ? 'active' : '' ?>" href="<?= url('/admin/contact-messages') ?>">همه</a>
            <a class="btn btn-outline-warning <?= ($is_read ?? '') === '0' ? 'active' : '' ?>" href="<?= url('/admin/contact-messages?is_read=0') ?>">خوانده‌نشده</a>
            <a class="btn btn-outline-success <?= ($is_read ?? '') === '1' ? 'active' : '' ?>" href="<?= url('/admin/contact-messages?is_read=1') ?>">خوانده‌شده</a>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-body table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>فرستنده</th>
                        <th>موضوع</th>
                        <th>وضعیت</th>
                        <th>IP</th>
                        <th>تاریخ</th>
                        <th></th>
                    </tr>
                    <!-- 🛡️ FIX-T30-32 (T30R2): ستون وضعیت badge «پاسخ داده شده» هم نشان می‌دهد (replied_at از migration جدید) -->
                </thead>
                <tbody>
                <?php if (empty($messages)): ?>
                    <tr><td colspan="7" class="text-center text-muted py-4">پیامی ثبت نشده است.</td></tr>
                <?php else: foreach ($messages as $m): $senderName = $m->full_name ?? '—'; /* 🛡️ FIX-T30-N13: خام در ذخیره + e() در خروجی */ ?>
                    <tr class="<?= empty($m->is_read) ? 'table-warning' : '' ?>">
                        <td><code>#<?= e((string)$m->id) ?></code></td>
                        <td><?= e($senderName) ?><br><small class="text-muted" dir="ltr"><?= e($m->email ?? '') ?></small></td>
                        <td><?= e($m->subject ?? '—') ?></td>
                        <td><span class="badge <?= empty($m->is_read) ? 'bg-warning text-dark' : 'bg-success' ?>"><?= empty($m->is_read) ? 'خوانده‌نشده' : 'خوانده‌شده' ?></span><?php if (!empty($m->replied_at)): ?> <span class="badge bg-info">پاسخ داده شده</span><?php endif; ?></td>
                        <td><code dir="ltr"><?= e($m->ip_address ?? '—') ?></code></td>
                        <td><?= e(to_jalali($m->created_at ?? '')) ?></td>
                        <td><a class="btn btn-sm btn-primary" href="<?= url('/admin/contact-messages/' . (int)$m->id) ?>">مشاهده</a></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if (($totalPages ?? 1) > 1): ?>
    <nav>
        <ul class="pagination justify-content-center">
            <?php for ($p = 1; $p <= (int)$totalPages; $p++): ?>
                <li class="page-item <?= $p === ($page ?? 1) ? 'active' : '' ?>">
                    <a class="page-link" href="<?= url('/admin/contact-messages?page=' . $p . (($is_read ?? '') !== '' ? '&is_read=' . urlencode((string)$is_read) : '')) ?>"><?= e((string)$p) ?></a>
                </li>
            <?php endfor; ?>
        </ul>
    </nav>
    <?php endif; ?>
</div>

<?php $content = ob_get_clean(); include view_path('layouts.admin'); ?>
