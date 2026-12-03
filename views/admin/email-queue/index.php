<?php
/** @var array $emails لیست ایمیل‌ها */
/** @var array $stats آمار */
/** @var int $total */
/** @var int $page */
/** @var int $totalPages */
$title = 'صف ایمیل';
// مقادیر filter — fallback امن از superglobal (منطبق بر نام فیلدهای فرم)
$filterStatus = $_GET['status'] ?? '';
$filterSearch = $search ?? ($_GET['search'] ?? '');
ob_start();
?>


<!-- 🛡️ FIX-ADMIN-PAGE-JS-DATA: بوت‌استرپ JSON برای JS صفحه (استخراج‌شده CSP) -->
<script nonce="<?= e(csp_nonce()) ?>" type="application/json" id="email-queue-index-data"><?= json_encode([csrf_token(), url('/admin/email-queue/process'), url('/admin/email-queue/retry-failed'), url('/admin/email-queue')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<div class="main-content">
<div class="container-fluid py-4">

    <div class="d-flex justify-content-between align-items-center mb-4">
        <h4 class="mb-0">📧 مدیریت صف ایمیل</h4>
        <div class="d-flex gap-2">
            <button class="btn btn-primary btn-sm" data-click="processQueue">
                <span class="material-icons align-middle">send</span>
                پردازش صف
            </button>
            <button class="btn btn-outline-danger btn-sm" data-click="retryFailed">
                <span class="material-icons align-middle">replay</span>
                تلاش مجدد ناموفق‌ها
            </button>
        </div>
    </div>

    <!-- آمار -->
    <div class="row g-3 mb-4">
        <?php
        $statCards = [
            ['pending', 'در انتظار',    'hourglass_empty', 'warning'],
            ['sending', 'در حال ارسال', 'send',             'info'],
            ['sent',    'ارسال شده',    'check_circle',     'success'],
            ['failed',  'ناموفق',       'error',            'danger'],
        ];
        foreach ($statCards as [$key, $label, $icon, $color]):
            $val = $stats[$key] ?? 0;
        ?>
        <div class="col-md-3 col-6">
            <div class="card border-0 shadow-sm">
                <div class="card-body text-center py-3">
                    <span class="material-icons text-<?= e($color) ?> fs-3"><?= e($icon) ?></span>
                    <h4 class="mb-0 mt-1"><?= fa_number(number_format($val)) ?></h4>
                    <small class="text-muted"><?= e($label) ?></small>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- فیلتر -->
    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body py-2">
            <form method="GET" class="d-flex gap-2 flex-wrap align-items-center">
                <select name="status" class="form-select form-select-sm">
                    <option value="">همه وضعیت‌ها</option>
                    <option value="pending"  <?= $filterStatus==='pending'  ? 'selected':'' ?>>در انتظار</option>
                    <option value="sending"  <?= $filterStatus==='sending'  ? 'selected':'' ?>>در حال ارسال</option>
                    <option value="sent"     <?= $filterStatus==='sent'     ? 'selected':'' ?>>ارسال شده</option>
                    <option value="failed"   <?= $filterStatus==='failed'   ? 'selected':'' ?>>ناموفق</option>
                </select>
                <input type="text" name="search" class="form-control form-control-sm" placeholder="جستجو ایمیل یا موضوع..." value="<?= e($filterSearch) ?>">
                <button class="btn btn-secondary btn-sm" type="submit">فیلتر</button>
                <a href="<?= url('/admin/email-queue') ?>" class="btn btn-outline-secondary btn-sm">پاک‌سازی</a>
            </form>
        </div>
    </div>

    <!-- جدول -->
    <div class="card border-0 shadow-sm">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover mb-0 small">
                    <thead class="table-light">
                        <tr>
                            <th>#</th>
                            <th>گیرنده</th>
                            <th>موضوع</th>
                            <th>اولویت</th>
                            <th>تلاش</th>
                            <th>وضعیت</th>
                            <th>ارسال</th>
                            <th>خطا</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($emails)): ?>
                            <tr><td colspan="9" class="text-center py-4 text-muted">موردی یافت نشد</td></tr>
                        <?php else: ?>
                        <?php foreach ($emails as $email): ?>
                        <tr>
                            <td class="text-muted"><?= (int)$email->id ?></td>
                            <td>
                                <?php /* FIX-S32 (email-queue): ستون to_name در email_queue وجود ندارد
                                       (SELECT * بدون JOIN) — نمایش مستقیم to_email */ ?>
                                <div><?= e($email->to_email) ?></div>
                            </td>
                            <td class="text-truncate"><?= e($email->subject) ?></td>
                            <td>
                                <?php /* FIX-T4D-01: email_queue.priority ستون INT است (low→1, normal→5,
                                       high→10 — EmailDeliveryStore::saveToDatabase). نگاشت رشته‌ای
                                       قبلی هیچ‌وقت برقرار نمی‌شد و عدد خام رندر می‌شد؛ آستانه‌ای: */
                                      $p = (int)($email->priority ?? 5);
                                      if ($p === 1)             { $pClass = 'light';     $pLabel = 'پایین'; }
                                      elseif ($p >= 2 && $p <= 6) { $pClass = 'secondary'; $pLabel = 'معمولی'; }
                                      elseif ($p >= 7)          { $pClass = $p >= 10 ? 'danger' : 'warning'; $pLabel = 'بالا'; }
                                      else                      { $pClass = 'secondary'; $pLabel = (string)($email->priority ?? ''); } ?>
                                <span class="badge bg-<?= $pClass ?>">
                                    <?= e($pLabel) ?>
                                </span>
                            </td>
                            <td><?= (int)$email->attempts ?>/3</td>
                            <td>
                                <?php $sc = ['pending'=>'warning','sending'=>'info','sent'=>'success','failed'=>'danger'];
                                      $sl = ['pending'=>'در انتظار','sending'=>'ارسال','sent'=>'ارسال شد','failed'=>'ناموفق']; ?>
                                <span class="badge bg-<?= $sc[$email->status] ?? 'secondary' ?>">
                                    <?= e($sl[$email->status] ?? (string)$email->status) ?>
                                </span>
                            </td>
                            <?php /* FIX-S32 (email-queue): sent_at وجود ندارد — updated_at زمان تغییر وضعیت
                                   (برای ارسال‌شده = زمان ارسال) و برای صفِ آینده scheduled_at */ ?>
                            <td class="text-muted"><?= $email->status === 'sent' && $email->updated_at
                                ? to_jalali($email->updated_at)
                                : ($email->scheduled_at ? to_jalali($email->scheduled_at) : '-') ?></td>
                            <td class="text-danger small text-truncate" title="<?= e($email->last_error ?? '') ?>">
                                <?= e(mb_substr((string)($email->last_error ?? ''), 0, 40)) ?>
                            </td>
                            <td>
                                <?php if (in_array($email->status, ['pending','failed'])): ?>
                                <button class="btn btn-xs btn-outline-primary"
                                        data-click="retrySingle" data-args="<?= (int)$email->id ?>"
                                        title="تلاش مجدد">
                                    <span class="material-icons">replay</span>
                                </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php if (($totalPages ?? 1) > 1): ?>
        <div class="card-footer bg-white">
            <?php include BASE_PATH . '/views/partials/pagination.php'; ?>
        </div>
        <?php endif; ?>
    </div>
</div>
</div>
<?php
$content = ob_get_clean();
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/emailqueueindex.js') . '"></script>';
include view_path('layouts.admin');
?>
