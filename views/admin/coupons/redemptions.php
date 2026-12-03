<?php
$title = 'تاریخچه مصرف کوپن‌ها';
ob_start();
?>

<div class="container-fluid py-4">
    <div class="row">
        <div class="col-12">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0">تاریخچه مصرف کوپن‌های تخفیف</h5>
                </div>
                <div class="card-body">
                    <!-- 🛡️ FIX-COUPON-ADMIN-JS: فیلتر سریع سمت کلاینت (جایگزین سبک DataTables) -->
                    <div class="mb-3">
                        <input type="text" id="redemptionsFilter" class="form-control form-control-sm"
                               placeholder="جستجوی سریع در نتایج (کد، کاربر، IP، نوع)...">
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover" id="redemptionsTable">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>کد کوپن</th>
                                    <th>کاربر</th>
                                    <th>مبلغ اصلی</th>
                                    <th>تخفیف</th>
                                    <th>مبلغ نهایی</th>
                                    <th>ارز</th>
                                    <th>نوع</th>
                                    <th>IP</th>
                                    <th>تاریخ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($redemptions)): ?>
                                    <tr><td colspan="10"><?php $icon = 'local_offer'; $title = 'مصرفی ثبت نشده'; $text = 'هنوز هیچ کوپنی مصرف نشده است.'; include view_path('partials.empty-state'); ?></td></tr>
                                <?php else: ?>
                                <?php foreach ($redemptions as $redemption): ?>
                                    <tr>
                                        <td><?= e($redemption->id) ?></td>
                                        <td>
                                            <span class="badge bg-gradient-info"><?= e($redemption->code ?? 'N/A') ?></span>
                                        </td>
                                        <td><?= e($redemption->username ?? 'ناشناس') ?></td>
                                        <td><?= fa_number(number_format($redemption->original_amount)) ?></td>
                                        <td class="text-danger">-<?= fa_number(number_format($redemption->discount_amount)) ?></td>
                                        <td><strong><?= fa_number(number_format($redemption->final_amount)) ?></strong></td>
                                        <td>
                                            <span class="badge bg-gradient-<?= $redemption->currency === 'usdt' ? 'success' : 'primary' ?>">
                                                <?= e(strtoupper($redemption->currency)) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php
                                            $typeLabels = [
                                                'task' => 'تسک',
                                                'investment' => 'سرمایه‌گذاری',
                                                'vip' => 'VIP',
                                                'story_order' => 'استوری'
                                            ];
                                            ?>
                                            <span class="badge bg-gradient-secondary">
                                                <?= e($typeLabels[$redemption->entity_type] ?? $redemption->entity_type) ?>
                                            </span>
                                        </td>
                                        <td><small><?= e($redemption->ip_address) ?></small></td>
                                        <td><?= jdate('Y/m/d H:i', strtotime($redemption->created_at)) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>



<?php
$content = ob_get_clean();
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/couponsredemptions.js') . '"></script>';
include view_path('layouts.admin');
?>
