<?php
$title = 'مرکز پشتیبانی';
$hideSidebar = true;
$tickets = $tickets ?? [];
$total = (int)($total ?? count($tickets));
$unreadCount = (int)($unreadCount ?? 0);
$status = $status ?? '';
$page = (int)($page ?? 1);
$totalPages = (int)($totalPages ?? 1);
$categories = $categories ?? [];

use App\Enums\TicketStatus;
use App\Enums\TicketPriority;

// 🛡️ تکمیل معماری هاب تک‌صفحه‌ای پشتیبانی: لیست تیکت‌ها و فرم ایجاد به‌صورت
// پنل‌های همین صفحه تعریف می‌شوند؛ روت قدیمی /tickets/create فقط alias است.
$allowedSections = ['tickets', 'create'];
$initialSection  = in_array(($_GET['section'] ?? ''), $allowedSections, true) ? (string)$_GET['section'] : 'tickets';

/* 🛡️ FIX-T30-34: نشان/شمار «پاسخ جدید» از پیام‌های خوانده‌نشدهٔ واقعی — قبلاً
   last_reply_by با خواندن پاک نمی‌شد و نشان کهنه می‌ماند. */
$newReplies = 0;
foreach ($tickets as $ticket) {
    $newReplies += (int)($ticket->unread_admin_messages ?? 0);
}
/* 🛡️ FIX-T30-20: کارت‌های آمار از «کل» تیکت‌های کاربر — نه فقط صفحهٔ جاری
   (قبلاً با صفحه‌بندی اعداد ناقص/گمراه‌کننده بود).
   🛡️ FIX-T30-20 (تکمیل، بازبینی نهایی): total_all کنترلر (شمارش بدون فیلتر)
   مقدم بر total (شمارشِ فیلترشده) خوانده می‌شود — قبلاً با ?status=open
   کارت «تیکت‌های باز» از total فیلترشده ساخته می‌شد و عدد غلط می‌داد. */
$totalAll    = max(0, (int)($total_all ?? $total ?? count($tickets)));
$totalClosed = (int)($total_closed ?? 0);
$openCount   = max(0, $totalAll - $totalClosed);
$closedCount = $totalClosed;

ob_start();
?>

<div class="sup-wrap">
    <section class="sup-hero">
        <div class="sup-hero__main">
            <div class="sup-hero__icon"><i class="material-icons">confirmation_number</i></div>
            <div>
                <div class="sup-hero__eyebrow">Support Hub</div>
                <h1 class="sup-hero__title">مرکز پشتیبانی</h1>
                <p class="sup-hero__sub">تیکت‌ها، اعلان‌ها، گزارش‌های مشکل و جستجو را از یک مرکز واحد مدیریت کنید.</p>
            </div>
        </div>
        <div class="sup-hero__side">
            <a href="<?= url('/dashboard') ?>" class="sup-btn sup-btn-panel"><i class="material-icons">dashboard</i> بازگشت به پنل کاربری</a>
            <a href="<?= url('/tickets/create') ?>" class="sup-btn sup-btn-primary" data-sup-section="create"><i class="material-icons">add</i> تیکت جدید</a>
        </div>
    </section>

    <!-- FIX-HUB-NAV-DEDUP: navigation = tab bar only; in-page sidebar removed -->
        <main class="sup-hub-main">

            <!-- تب‌های ناوبری هاب پشتیبانی (تک‌صفحه‌ای) -->
            <nav class="sup-hub-subnav" aria-label="بخش‌های هاب پشتیبانی" style="display:flex; gap:10px; margin-bottom:24px; border-bottom:1px solid var(--fin-border-soft,#181F2A); padding-bottom:14px; flex-wrap:wrap;">
                <button type="button" class="<?= $initialSection === 'tickets' ? 'active' : '' ?> sup-hub-tab" data-sup-section="tickets" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
                    <span class="material-icons" style="font-size:20px; color:#3b82f6;">support_agent</span> تیکت‌های من
                    <?php if ($unreadCount > 0): ?><span class="sup-badge sup-badge--success"><?= fa_number(number_format($unreadCount)) ?></span><?php endif; ?>
                </button>
                <button type="button" class="<?= $initialSection === 'create' ? 'active' : '' ?> sup-hub-tab" data-sup-section="create" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
                    <span class="material-icons" style="font-size:20px; color:#10b981;">add_comment</span> ایجاد تیکت جدید
                </button>
            </nav>
            <style nonce="<?= e(csp_nonce()) ?>">
                .sup-hub-panel{display:none;}
                .sup-hub-panel.active{display:block;}
                .sup-hub-tab.active{background:rgba(59,130,246,0.15)!important; color:#3b82f6!important;}
            </style>

      <!-- ═══════════════ پنل ۱: تیکت‌های من ═══════════════ -->
      <div class="sup-hub-panel <?= $initialSection === 'tickets' ? 'active' : '' ?>" data-sup-panel="tickets">
            <?php if ($unreadCount > 0): ?>
                <div class="sup-alert sup-alert-warning"><i class="material-icons">mark_chat_unread</i><span>شما <strong><?= fa_number(number_format($unreadCount)) ?></strong> پاسخ خوانده‌نشده دارید.</span></div>
            <?php endif; ?>

            <section class="sup-spoke-grid">
                <a href="<?= url('/bug-reports') ?>" class="sup-spoke-card"><span class="sup-spoke-card__icon"><i class="material-icons">bug_report</i></span><span class="sup-spoke-card__body"><strong>گزارش مشکل</strong><small>پیگیری خطاهای فنی</small></span><i class="material-icons">chevron_left</i></a>
                <a href="<?= url('/search') ?>" class="sup-spoke-card"><span class="sup-spoke-card__icon"><i class="material-icons">search</i></span><span class="sup-spoke-card__body"><strong>جستجو</strong><small>جستجو در تیکت‌ها و تراکنش‌ها</small></span><i class="material-icons">chevron_left</i></a>
            </section>

            <section class="sup-stats">
                <div class="sup-stat sup-stat--gold"><div class="sup-stat__icon"><i class="material-icons">confirmation_number</i></div><div><span class="sup-stat__lbl">کل تیکت‌ها</span><span class="sup-stat__val sup-num"><?= fa_number(number_format($totalAll)) ?><?php /* 🛡️ FIX-T30-20 (تکمیل): totalAll بی‌فیلتر — نه total فیلترشده */ ?></span><span class="sup-stat__unit">درخواست ثبت‌شده</span></div></div>
                <div class="sup-stat sup-stat--green"><div class="sup-stat__icon"><i class="material-icons">support_agent</i></div><div><span class="sup-stat__lbl">تیکت‌های باز</span><span class="sup-stat__val sup-num"><?= fa_number(number_format($openCount)) ?></span><span class="sup-stat__unit">نیازمند پیگیری</span></div></div>
                <div class="sup-stat sup-stat--blue"><div class="sup-stat__icon"><i class="material-icons">mark_chat_unread</i></div><div><span class="sup-stat__lbl">پاسخ جدید</span><span class="sup-stat__val sup-num"><?= fa_number(number_format($newReplies)) ?></span><span class="sup-stat__unit">از سمت پشتیبانی</span></div></div>
                <div class="sup-stat sup-stat--red"><div class="sup-stat__icon"><i class="material-icons">task_alt</i></div><div><span class="sup-stat__lbl">بسته/حل‌شده</span><span class="sup-stat__val sup-num"><?= fa_number(number_format($closedCount)) ?></span><span class="sup-stat__unit">آرشیو شده</span></div></div>
            </section>

            <form method="GET" action="<?= url('/tickets') ?>" class="sup-filter">
                <input type="hidden" name="section" value="tickets">
                <select name="status" class="sup-select" style="max-width:260px;">
                    <option value="">همه وضعیت‌ها</option>
                    <?php foreach (TicketStatus::all() as $s): ?>
                        <option value="<?= e($s) ?>" <?= $status === $s ? 'selected' : '' ?>><?= TicketStatus::label($s) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="sup-btn sup-btn-primary"><i class="material-icons">filter_list</i> فیلتر</button>
                <?php if (!empty($status)): ?><a href="<?= url('/tickets') ?>" class="sup-btn sup-btn-secondary"><i class="material-icons">close</i> حذف فیلتر</a><?php endif; ?>
            </form>

            <section class="sup-section">
                <div class="sup-section__header"><div class="sup-section__title"><i class="material-icons">confirmation_number</i> تیکت‌های پشتیبانی</div><span class="sup-badge sup-badge--info"><?= fa_number(number_format(count($tickets))) ?> مورد این صفحه</span></div>
                <div class="sup-section__body">
                    <?php if (empty($tickets)): ?>
                        <div class="sup-empty"><i class="material-icons">confirmation_number</i><h3>هنوز تیکتی ثبت نکرده‌اید</h3><p>برای ارتباط با تیم پشتیبانی، اولین تیکت خود را ثبت کنید.</p><a href="<?= url('/tickets/create') ?>" class="sup-btn sup-btn-primary" data-sup-section="create">ایجاد اولین تیکت</a></div>
                    <?php else: ?>
                        <div class="sup-ticket-list">
                            <?php foreach ($tickets as $ticket): ?>
                                <?php
                                $isNew = ((int)($ticket->unread_admin_messages ?? 0)) > 0; /* 🛡️ FIX-T30-34 */
                                $statusClass = in_array($ticket->status ?? '', ['closed','resolved'], true) ? 'sup-badge--muted' : (($ticket->status ?? '') === 'open' ? 'sup-badge--success' : 'sup-badge--info');
                                $priorityClass = match($ticket->priority ?? 'normal') { 'urgent','critical' => 'sup-badge--danger', 'high' => 'sup-badge--warning', 'low' => 'sup-badge--muted', default => 'sup-badge--info' };
                                ?>
                                <a href="<?= url('/tickets/show/' . (int)$ticket->id) ?>" class="sup-ticket-card <?= $isNew ? 'sup-ticket-card--new' : '' ?>">
                                    <div class="sup-ticket-head">
                                        <div class="sup-ticket-cat"><i class="material-icons"><?= e($ticket->category_icon ?? 'category') ?></i><?= e($ticket->category_name ?? 'عمومی') ?></div>
                                        <div><span class="sup-badge <?= $statusClass ?>"><?= TicketStatus::label($ticket->status) ?></span> <span class="sup-badge <?= $priorityClass ?>"><?= TicketPriority::label($ticket->priority) ?></span> <?php if ($isNew): ?><span class="sup-badge sup-badge--success">پاسخ جدید</span><?php endif; ?></div>
                                    </div>
                                    <div class="sup-ticket-subject"><?= e($ticket->subject ?? '') /* 🛡️ FIX-T30-09: خام در ذخیره + e() در خروجی (قرارداد واحد FIX-CH33) */ ?></div>
                                    <div class="sup-ticket-foot"><span class="sup-ticket-date"><i class="material-icons">schedule</i><?= to_jalali($ticket->updated_at) ?></span><span class="sup-ticket-id">#<?= e((string)$ticket->id) ?></span></div>
                                </a>
                            <?php endforeach; ?>
                        </div>

                        <?php if ($totalPages > 1): $__tkCur = max(1, (int)$page); $__tkFrom = max(1, $__tkCur - 2); $__tkTo = min($totalPages, $__tkCur + 2); /* FIX-R24: پنجرهٔ ±۲ + اول/آخر */ ?>
                            <div class="sup-actions" style="justify-content:center;">
                                <?php if ($__tkFrom > 1): ?><a class="sup-btn sup-btn-secondary" href="<?= url('/tickets?status=' . urlencode($status) . '&page=1') ?>">۱</a><?php if ($__tkFrom > 2): ?><span class="sup-btn sup-btn-secondary">…</span><?php endif; endif; ?>
                                <?php for ($i = $__tkFrom; $i <= $__tkTo; $i++): ?>
                                    <a class="sup-btn <?= $i === $__tkCur ? 'sup-btn-primary' : 'sup-btn-secondary' ?>" href="<?= url('/tickets?status=' . urlencode($status) . '&page=' . $i) ?>"><?= fa_number($i) ?></a>
                                <?php endfor; ?>
                                <?php if ($__tkTo < $totalPages): ?><?php if ($__tkTo < $totalPages - 1): ?><span class="sup-btn sup-btn-secondary">…</span><?php endif; ?><a class="sup-btn sup-btn-secondary" href="<?= url('/tickets?status=' . urlencode($status) . '&page=' . $totalPages) ?>"><?= fa_number($totalPages) ?></a><?php endif; ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </section>
      </div><!-- /sup-hub-panel tickets -->

      <!-- ═══════════════ پنل ۲: ایجاد تیکت جدید ═══════════════ -->
      <div class="sup-hub-panel <?= $initialSection === 'create' ? 'active' : '' ?>" data-sup-panel="create">
            <div class="sup-alert sup-alert-info"><i class="material-icons">info</i><div>برای مشکلات مالی و پرداخت، تیکت بهترین مسیر پیگیری رسمی است. فایل پیوست فقط JPG/PNG پذیرفته می‌شود.</div></div>

            <!-- 🛡️ OPT-IN REWARD VIDEO BANNER (تسریع در پاسخگویی تیکت) -->
            <?php
            /* 🛡️ FIX-T30-40 (گزینهٔ A — تصمیم کارفرما): نشان «اولویت فعال» روی خودِ فرم.
               پاپ‌آپ ویدیو در لحظهٔ موفقیت وعدهٔ «اولویت» می‌دهد ولی تیکتی هنوز ثبت نشده؛
               این نشان وعده را در مرز تصمیم (فرم ثبت) زنده نگه می‌دارد و مهلت اعتبار را
               شفاف می‌کند. داده از مرز شکل‌گیری می‌آید: boost_active/boost_remaining
               (helpers) — خطای کش = بدون نشان، فرم هرگز نمی‌شکند.
               🛡️ FIX-T30-R3-REV1 (بازبین مستقل): ① زمان باقی‌مانده با floor گرد می‌شود
               (نه ceil — بیش‌گویی تا یک ساعت خلاف صداقت نشانگر بود) و زیر یک ساعت با
               دقت دقیقه اعلام می‌شود؛ ② لحن «صدر صف» به «اولویت بررسی» تعدیل شد (urgent
               در مرتب‌سازی ادمین بالاتر از high است — ادعای مطلق ناصادق بود)؛ ③ متغیر
               مردهٔ $ticketVipSlaMinutes (config+setting = دو منبع برای یک مقدار) حذف شد. */
            $boostUid = (int) ($user->id ?? 0);
            $ticketBoostSlaMin = max(1, (int) setting('ticket_vip_sla_minutes', 30)); /* FIX-X121: وعدهٔ SLA هم‌منبع با ثبتِ سرویس (FIX-X125) */
            $ticketBoostRemainingSec = ($boostUid > 0 && boost_active('ticket', $boostUid)) ? boost_remaining('ticket', $boostUid) : 0;
            /* 🛡️ FIX-T30-40-R4 (هم‌الگوسازی): متن زمان از منبع واحد boost_validity_text()
               (helpers) — منطق floor/شاخهٔ دقیقه‌ای از ویو به مرز داده منتقل شد تا ۷ میزبان
               (تیکت + ۶ ناحیهٔ دیگر) از یک کپی بخوانند، نه ۷ کپی موازی بالقوهٔ دریفت.
               قرارداد REV1 دور R3 در همان تابع پابرجاست (floor نه ceil؛ دقیقه زیر یک ساعت). */
            $ticketBoostValidityText = e(boost_validity_text($ticketBoostRemainingSec));
            ?>
            <?php if ($ticketBoostRemainingSec > 0): ?>
                <div class="sup-alert sup-alert-success"><i class="material-icons">bolt</i><div><strong>اولویت پاسخگویی (پاداش ویدیو) فعال است.</strong> تیکتی که اکنون ثبت می‌کنید در اولویت بررسی و با وعدهٔ پاسخ کمتر از <?= e(fa_digits((string) $ticketBoostSlaMin)) ?> دقیقه قرار می‌گیرد — اعتبار پاداش: <?= $ticketBoostValidityText ?>.</div></div>
            <?php endif; ?>


            <!-- 🛡️ مودال امنیتی و شبیه‌ساز S2S تیکت -->


            <div class="sup-form-card">
                <div class="sup-form-card__head"><div class="sup-form-card__title"><i class="material-icons">edit_note</i> اطلاعات تیکت</div></div>
                <div class="sup-form-card__body">
                    <form method="POST" action="<?= url('/tickets/store') ?>" enctype="multipart/form-data" id="ticketCreateForm" data-draft="ticket">
                        <?= csrf_field() ?>

                        <div class="sup-form-row">
                            <div class="sup-form-group">
                                <!-- 🛡️ FIX-S30-20 (R78): کلید idempotency هر رندر فرم —
                                     قبلاً فرم کلید نمی‌فرستاد و سرویس از ticket_init_{uid}_{time()}
                                     پیش‌فرض می‌ساخت ⇒ دو ثبت در یک ثانیه = تصادم کلید و خطای ۵۰۰گونه.
                                     حالا دابل‌سابمیت همان کلید را می‌فرستد و پاسخ کش‌شده برمی‌گردد. -->
                                <input type="hidden" name="idempotency_key" value="<?= e(bin2hex(random_bytes(16))) ?>">
                                <label for="ticket-category">دسته‌بندی</label>
                                <?php if ($categories === []): ?>
                                    <?php /* 🛡️ FIX-T30-27 (تکمیل): حالت صریح «بدون دسته» — قبلاً fallback ساختگی،
                                       گزینه‌های غیرواقعی می‌ساخت که ثبتشان همیشه رد می‌شد. */ ?>
                                    <p class="text-sm text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2" role="alert">در حال حاضر دسته‌بندی فعالی برای تیکت تعریف نشده است؛ لطفاً بعداً تلاش کنید.</p>
                                    <input type="hidden" name="category_id" value="">
                                <?php else: ?>
                                <select id="ticket-category" name="category_id" class="sup-select" required>
                                    <option value="">انتخاب کنید...</option>
                                    <?php foreach ($categories as $category): ?>
                                        <option value="<?= e($category->id) ?>" <?= old('category_id') == $category->id ? 'selected' : '' ?>><?= e($category->name) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?php endif; ?>
                            </div>
                            <div class="sup-form-group">
                                <label for="ticket-subject">موضوع</label>
                                <input type="text" id="ticket-subject" name="subject" class="sup-input" value="<?= e(old('subject')) ?>" placeholder="مشکل یا سوال خود را خلاصه بنویسید" required minlength="5" maxlength="255" title="موضوع باید حداقل ۵ و حداکثر ۲۵۵ کاراکتر باشد">
                            </div>
                        </div>

                        <div class="sup-form-row one">
                            <div class="sup-form-group">
                                <label>اولویت</label>
                                <div class="sup-priority-grid">
                                    <?php
                                    // 🛡️ FIX-S30-19 (R77): فرم فقط low/normal — اولویت‌های
                                    // بالاتر را پشتیبانی تعیین می‌کند (سرور هم clamp می‌کند).
                                    $prLabels = ['low'=>'کم','normal'=>'معمولی'];
                                    $prIcons  = ['low'=>'arrow_downward','normal'=>'remove'];
                                    foreach (['low', 'normal'] as $p): $selected = old('priority', 'normal') === $p;
                                    ?>
                                        <label class="sup-priority-opt <?= $selected ? 'active' : '' ?>">
                                            <input type="radio" name="priority" value="<?= e($p) ?>" <?= $selected ? 'checked' : '' ?> required>
                                            <i class="material-icons"><?= e($prIcons[$p] ?? 'remove') ?></i><?= e($prLabels[$p] ?? $p) ?>
                                        </label>
                                    <?php endforeach; ?>
                                    <small class="sup-hint" style="flex-basis:100%;">اولویت‌های بالاتر (زیاد/فوری) را تیم پشتیبانی بر اساس بررسی تعیین می‌کند.</small>
                                </div>
                            </div>
                        </div>

                        <div class="sup-form-row one">
                            <div class="sup-form-group">
                                <label for="ticket-message">شرح مشکل</label>
                                <textarea id="ticket-message" name="message" class="sup-textarea" rows="7" placeholder="جزئیات مشکل، مراحل بروز خطا و هر اطلاعات مفیدی را بنویسید..." required minlength="20" maxlength="5000" title="شرح مشکل باید حداقل ۲۰ کاراکتر باشد"><?= e(old('message')) ?></textarea>
                            </div>
                        </div>

                        <div class="sup-form-row one">
                            <div class="sup-form-group">
                                <label>فایل پیوست اختیاری</label>
                                <input type="file" id="attachFiles" name="attachments[]" multiple accept="image/jpeg,image/png" class="sup-input">
                                <small class="sup-form-text">JPG یا PNG — حداکثر ۳ مگابایت برای هر فایل</small>
                                <div class="sup-file-preview" id="filePreview"></div>
                            </div>
                        </div>

                        <div class="sup-actions">
                            <button type="submit" class="sup-btn sup-btn-primary"><i class="material-icons">send</i> ارسال تیکت</button>
                            <a href="<?= url('/tickets') ?>" class="sup-btn sup-btn-secondary" data-sup-section="tickets"><i class="material-icons">close</i> انصراف</a>
                        </div>
                    </form>
                </div>
            </div>

            <section class="sup-spoke-grid" style="margin-top:16px;">
                <div class="sup-spoke-card"><span class="sup-spoke-card__icon"><i class="material-icons">payments</i></span><span class="sup-spoke-card__body"><strong>مشکلات مالی</strong><small>شماره تراکنش و مبلغ را ذکر کنید</small></span></div>
                <div class="sup-spoke-card"><span class="sup-spoke-card__icon"><i class="material-icons">screenshot_monitor</i></span><span class="sup-spoke-card__body"><strong>خطای صفحه</strong><small>اسکرین‌شات و مسیر صفحه را پیوست کنید</small></span></div>
                <div class="sup-spoke-card"><span class="sup-spoke-card__icon"><i class="material-icons">schedule</i></span><span class="sup-spoke-card__body"><strong>زمان پاسخ</strong><small>معمولاً کمتر از ۲۴ ساعت</small></span></div>
                <div class="sup-spoke-card"><span class="sup-spoke-card__icon"><i class="material-icons">security</i></span><span class="sup-spoke-card__body"><strong>موضوع امنیتی</strong><small>موضوع را دقیق توصیف کنید — اولویت بالا توسط تیم تعیین می‌شود</small></span></div><?php /* 🛡️ FIX-T30-31: فرم کاربر فقط low/normal دارد — راهنمای قبلی به اولویتی اشاره می‌کرد که در فرم نیست */ ?>
            </section>
      </div><!-- /sup-hub-panel create -->

        </main>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('DOMContentLoaded', function() {
    // 🛡️ هاب تک‌صفحه‌ای پشتیبانی: سوییچ پنل‌ها + همگام‌سازی URL (الگوی هاب تبلیغات)
    var panels = document.querySelectorAll('.sup-hub-panel[data-sup-panel]');
    var tabBtns = document.querySelectorAll('[data-sup-section]');

    function showSupSection(section) {
        panels.forEach(function(p) { p.classList.remove('active'); });
        var target = document.querySelector('.sup-hub-panel[data-sup-panel="' + section + '"]');
        if (!target) { target = document.querySelector('.sup-hub-panel[data-sup-panel="tickets"]'); section = 'tickets'; } /* 🛡️ FIX-T30-30: سکشن نامعتبر همهٔ پنل‌ها را مخفی نمی‌کند */
        if (target) target.classList.add('active');

        tabBtns.forEach(function(b) {
            if (b.classList.contains('sup-hub-tab')) {
                b.classList.toggle('active', b.getAttribute('data-sup-section') === section);
            }
        });
        try { window.scrollTo({ top: 0, behavior: 'smooth' }); } catch (err) {}
    }

    tabBtns.forEach(function(btn) {
        btn.addEventListener('click', function(e) {
            var section = btn.getAttribute('data-sup-section');
            if (!section || !document.querySelector('.sup-hub-panel[data-sup-panel="' + section + '"]')) {
                return; // لینک‌های بیرونی (گزارش مشکل/جستجو) به رفتار عادی مرورگر
            }
            e.preventDefault();
            showSupSection(section);
            try { history.pushState(null, '', '?section=' + section); } catch (err) {}
        });
    });

    // حالت اولیه از URL (پشتیبانی از لینک‌های ?section=)
    var urlSection = new URLSearchParams(window.location.search).get('section') || '<?= e($initialSection) ?>';
    if (urlSection !== 'tickets') {
        showSupSection(urlSection);
    }
});
</script>


            <?php /* U1/Round24-Wave3: بلوک FIX-X109 به views/partials/reward-video-popup.php منتقل شد — ids/markup/JS یکسان */
            /* FIX-X121: وعدهٔ SLA دیگر هاردکد نیست — از ticket_vip_sla_minutes می‌آید تا قول با تنظیم ادمین هم‌راستا بماند
               (FIX-T30-R3-REV1: انتساب تکراری حذف — مقدار یک‌بار در بلوک نشانگر فرم محاسبه می‌شود).
               🛡️ FIX-T30-40 (گزینهٔ A — تصمیم کارفرما): پیام‌های موفقیت پاپ‌آپ دیگر «تیکت شما
               در صف قرار گرفت» نمی‌گویند — در این لحظه تیکتی هنوز ثبت نشده و وعدهٔ واقعی:
               «تیکت بعدی شما تا پنجرهٔ اعتبار بوست، اولویت بررسی + وعدهٔ SLA». پنجره از boost_ttl()
               (منبع واحد helpers) می‌آید نه عدد هاردکد ویو، تا با TTL رجیستری هم‌مقیاس بماند.
               FIX-T30-R3-REV1: لحن «صدر صف» → «اولویت بررسی» (urgent بالاتر از high است). */
            $ticketBoostWindowHours = (int) round(boost_ttl('ticket') / 3600);
            $rvPrefix = 'ticket'; $rvArea = 'ticket'; $rvModalToken = 'ticket'; $rvStartFn = 'startTicketRewardedVideo'; $rvHideFn = 'hideTicketBoostPopupLocal';
            $rvAccent = '#3b82f6'; $rvAccentRgb = '37,99,235'; $rvHeading = '⚡ بررسی و پاسخ‌گویی فوری (VIP Support)'; $rvBadge = 'کاملاً اختیاری و هدیه';
            $rvCopyChunk = '<p style="font-size: 1.02rem; color: #cbd5e1; line-height: 1.8; margin-bottom: 30px;">آیا می‌خواهید با تماشای یک ویدیوی تبلیغاتی کوتاه، تیکتی که ثبت می‌کنید در اولویت بررسی قرار بگیرد و در کمتر از ' . (e(fa_digits((string) $ticketBoostSlaMin))) . ' دقیقه پاسخ داده شود؟ پاداش تا ' . (e(fa_digits((string) $ticketBoostWindowHours))) . ' ساعت پس از تماشا معتبر است.</p>';
            $rvPlayingTitle = 'در حال پخش ویدیوی تبلیغاتی...'; $rvDoneBody = 'نمایش ویدیو کامل و پاداش شما ثبت شد: تیکتی که تا ' . (e(fa_digits((string) $ticketBoostWindowHours))) . ' ساعت آینده ثبت کنید، در اولویت بررسی و با وعدهٔ پاسخ سریع (کمتر از ' . (e(fa_digits((string) $ticketBoostSlaMin))) . ' دقیقه) قرار می‌گیرد.'; $rvCloseLabel = 'متوجه شدم';
            $rvCloseJs = 'alert(\'پاداش شما ثبت شد: تیکتی که تا ' . fa_digits((string) $ticketBoostWindowHours) . ' ساعت آینده ثبت کنید، با اولویت بررسی می‌شود.\');';
            include view_path('partials.reward-video-popup');
            ?>
<?php
$content = ob_get_clean();
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/usersupport.css') . '">';
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/userticketscreate.js') . '"></script>';
include view_path('layouts.user');
?>
