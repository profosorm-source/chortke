<?php
$title = 'تأیید رمز عبور — اتصال حساب';
ob_start();
?>
<div class="container py-5" style="max-width:480px;margin:0 auto">
    <div class="card">
        <div class="card-header text-center">
            <span class="material-icons" style="font-size:48px;color:var(--primary)">lock</span>
            <h4 class="mt-2">تأیید رمز عبور</h4>
            <p class="text-muted small mb-0">برای اتصال حساب <?= e($provider ?? '') ?>، لطفاً رمز عبور خود را وارد کنید</p>
        </div>
        <div class="card-body">
            <?php /* FIX-M-VIEW-FLASH: استفاده از $flashError که view() از قبل extract کرده — flash('error') اینجا همیشه null می‌داد */ ?>
            <?php if (!empty($flashError)): ?>
            <div class="alert alert-danger"><?= e($flashError) ?></div>
            <?php endif; ?>
            
            <form method="POST" action="<?= url('auth/oauth-confirm') ?>">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label for="oauth-confirm-password" class="form-label">رمز عبور</label>
                    <input type="password" name="password" id="oauth-confirm-password" class="form-control" required autofocus 
                           placeholder="رمز عبور خود را وارد کنید" minlength="8" aria-describedby="oauth-password-hint">
                    <?php /* FIX-R36-W3 (F-A8-01): minlength کلاینت از ۱۲ به ۸ هم‌ترازِ سیاست سرور min:8 شد —
                       رمزهای ۸-۱۱ کاراکتریِ ست‌شده از reset-password دیگر قادر به تکمیل OAuth هستند؛
                       سرور هش را verify می‌کند و ورود در هر صورت سمت سرور گیت می‌شود. */ ?>
                    <small id="oauth-password-hint" class="text-muted d-block mt-1">رمز عبور فعلی حساب خود را وارد کنید</small>
                </div>
                <button type="submit" class="btn btn-primary w-100">تأیید و اتصال حساب</button>
            </form>
            
            <div class="text-center mt-3">
                <a href="<?= url('login') ?>" class="text-muted small">انصراف و بازگشت به ورود</a>
            </div>
        </div>
    </div>
</div>
<?php
$content = ob_get_clean();
include view_path('layouts.auth');
