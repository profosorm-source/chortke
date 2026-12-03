<?php
$title = 'تیکت #' . ($ticket->id ?? ''); /* 🛡️ FIX-T30-41: شمارهٔ تیکت در عنوان */
ob_start();
use App\Enums\TicketStatus;
use App\Enums\TicketPriority;
$priorityMap = ['low'=>'badge-muted','normal'=>'badge-info','high'=>'badge-warning','urgent'=>'badge-danger'];
$priorityLabel = ['low'=>'کم','normal'=>'معمولی','high'=>'زیاد','urgent'=>'فوری'];
?>

<!-- PAGE HEADER -->
<!-- FIX-X126: پیکربندی زندهٔ پاسخ/وضعیت برای ticketsshow.js — قبلاً این المان و خودِ
     اسکریپت هر دو غایب بودند → فرم «ارسال پاسخ» ادمین مرده بود (submit → GET کور).
     FIX-R15B (Low-28): nonce اضافه شد (قرارداد بوت‌استرپ JSON صفحات ادمین مثل features/index)
     و آرگومان سوم json_encode که اشتباهاً JSON_HEX_TAG به‌عنوان depth=1 پاس می‌شد حذف شد. -->
<script nonce="<?= e(csp_nonce()) ?>" type="application/json" id="tickets-show-data"><?= json_encode([
    url('/admin/tickets/reply'),
    csrf_token(),
    url('/admin/tickets/change-status'),
    csrf_token(),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<div class="bx-page-header">
  <div class="bx-page-header__left">
    <div class="bx-page-header__icon bx-page-header__icon--blue"><i class="material-icons">support_agent</i></div>
    <div>
      <h1 class="bx-page-header__title"><?= e($ticket->subject ?? 'تیکت') /* 🛡️ FIX-T30-09: خام در ذخیره + e() در خروجی */ ?></h1>
      <p class="bx-page-header__sub">
        تیکت <strong>#<?= e($ticket->id) ?></strong>
        &nbsp;·&nbsp; <?= e($ticket->category_name ?? '—') ?>
        &nbsp;·&nbsp; <?= to_jalali($ticket->created_at ?? '') ?>
      </p>
    </div>
  </div>
  <a href="<?= url('/admin/tickets') ?>" class="bx-btn bx-btn--secondary bx-btn--sm">
    <i class="material-icons">arrow_forward</i>بازگشت
  </a>
</div>

<div class="bx-review-layout">

  <!-- SIDEBAR -->
  <div class="bx-review-layout__side">

    <!-- Ticket Info -->
    <div class="bx-info-card">
      <div class="bx-info-card__header">
        <i class="material-icons">info</i><h6>اطلاعات تیکت</h6>
      </div>
      <div class="bx-info-card__body bx-info-card__body--p0">
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">شماره</span>
          <code>#<?= e($ticket->id) ?></code>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">وضعیت</span>
          <span class="bx-badge badge-info" id="ticketStatusBadge"><?= TicketStatus::label($ticket->status ?? '') ?></span>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">اولویت</span>
          <span class="bx-badge <?= $priorityMap[$ticket->priority ?? 'normal'] ?? 'badge-muted' ?>">
            <?= $priorityLabel[$ticket->priority ?? 'normal'] ?? '—' ?>
          </span>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">دسته</span>
          <span><?= e($ticket->category_name ?? '—') ?></span>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">تاریخ ایجاد</span>
          <span><?= to_jalali($ticket->created_at ?? '') ?></span>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">آخرین پاسخ</span>
          <span><?= to_jalali($ticket->updated_at ?? '') ?></span>
        </div>
      </div>
    </div>

    <!-- User Info -->
    <div class="bx-info-card">
      <div class="bx-info-card__header">
        <i class="material-icons">person</i><h6>کاربر</h6>
      </div>
      <div class="bx-info-card__body">
        <div class="bx-user-profile">
          <div class="bx-user-profile__avatar">
            <?= e(mb_substr($ticket->user_name ?? 'ک', 0, 1, 'UTF-8')) ?>
          </div>
          <div class="bx-user-profile__info">
            <strong><?= e($ticket->user_name ?? '—') ?></strong>
            <small><?= e($ticket->user_email ?? '—') ?></small>
          </div>
        </div>
      </div>
    </div>

    <!-- Change Status -->
    <div class="bx-info-card">
      <div class="bx-info-card__header">
        <i class="material-icons">settings</i><h6>مدیریت وضعیت</h6>
      </div>
      <div class="bx-info-card__body">
        <div class="bx-field-group">
          <label>تغییر وضعیت تیکت</label>
          <select class="bx-input" id="statusSelect">
            <?php foreach (TicketStatus::all() as $sv): ?>
            <option value="<?= e($sv) ?>" <?= $ticket->status === $sv ? 'selected' : '' ?>>
              <?= TicketStatus::label($sv) ?>
            </option>
            <?php endforeach; ?>
          </select>
        </div>
        <button class="bx-btn bx-btn--primary" data-click="changeStatus" data-args="<?= e($ticket->id) ?>">
          <i class="material-icons">save</i>ذخیره وضعیت
        </button>
      </div>
    </div>

    <?php /* 🛡️ FIX-T30-18: فرم ارجاع — مسیر /admin/tickets/assign در هیچ ویویی
       ارجاع نداشت (فرم + لغو ارجاع). فقط با مجوز tickets.assign رندر می‌شود. */ ?>
    <?php if (!empty($assignableAdmins)): ?>
    <div class="bx-info-card">
      <div class="bx-info-card__header">
        <i class="material-icons">person_assign</i><h6>ارجاع تیکت</h6>
      </div>
      <div class="bx-info-card__body">
        <div class="bx-field-group">
          <label>مسئول بررسی</label>
          <select class="bx-input" id="assignSelect">
            <option value="0">— بدون مسئول (لغو ارجاع) —</option>
            <?php foreach ($assignableAdmins as $adm): $admId = (int)($adm->id ?? 0); $admName = str_value($adm->full_name ?? ''); ?>
            <option value="<?= $admId ?>" <?= (int)($ticket->assigned_to ?? 0) === $admId ? 'selected' : '' ?>>
              <?= e($admName !== '' ? $admName : ('#' . $admId)) ?>
            </option>
            <?php endforeach; ?>
          </select>
        </div>
        <button class="bx-btn bx-btn--secondary" id="assignBtn" data-ticket-id="<?= e($ticket->id) ?>">
          <i class="material-icons">how_to_reg</i>ثبت ارجاع
        </button>
      </div>
    </div>
    <?php endif; ?>

  </div><!-- /side -->

  <!-- MAIN: Messages + Reply -->
  <div class="bx-review-layout__main">

    <div class="bx-info-card">
      <div class="bx-info-card__header">
        <i class="material-icons">chat</i>
        <h6>گفتگو</h6>
        <span class="bx-badge badge-muted"><?= count($messages ?? []) ?> پیام</span>
      </div>
      <div class="bx-info-card__body">

        <!-- Messages -->
        <div class="bx-chat-thread" id="messagesContainer">
          <?php foreach ($messages ?? [] as $message): ?>
          <div class="bx-chat-msg bx-chat-msg--<?= $message->is_admin ? 'admin' : 'user' ?>">
            <div class="bx-chat-msg__meta">
              <div class="bx-chat-msg__avatar bx-chat-msg__avatar--<?= $message->is_admin ? 'gold' : 'blue' ?>">
                <?= e($message->is_admin ? 'A' : mb_substr($message->full_name ?? 'ک', 0, 1, 'UTF-8')) ?>
              </div>
              <div>
                <strong><?= $message->is_admin ? 'پشتیبانی' : e($message->full_name) ?></strong>
                <time><?= to_jalali($message->created_at) ?></time>
              </div>
            </div>
            <div class="bx-chat-msg__bubble">
              <?= nl2br(e($message->message)) ?>
              <?php if ($message->attachments): $atts = json_decode($message->attachments, true); if (!empty($atts)): ?>
              <div class="bx-chat-attachments">
                <?php foreach ($atts as $file): ?>
                <a href="<?= url('/admin/tickets/attachments/' . rawurlencode(basename((string)($file['path'] ?? '')))) ?>" rel="noopener noreferrer" target="_blank" class="bx-attach-link">
                  <i class="material-icons">attach_file</i><?= e($file['name']) ?>
                </a>
                <?php endforeach; ?>
              </div>
              <?php endif; endif; ?>
            </div>
          </div>
          <?php endforeach; ?>
        </div>

        <!-- Reply Form -->
        <div class="bx-reply-form">
          <div class="bx-reply-form__label"><i class="material-icons">reply</i>ارسال پاسخ</div>
          <form id="replyForm">
  <input type="hidden" name="_csrf_token" value="<?= csrf_token() ?>">
            <input type="hidden" name="ticket_id" value="<?= e($ticket->id) ?>">
            <input type="hidden" name="idempotency_key" value="<?= e('tickrepl_' . bin2hex(random_bytes(16))) ?>"><?php /* 🛡️ FIX-T30-04: کلید یکتا در هر رندر — دبل‌سابمیت replay، متنِ تکراریِ جدا = پیام جدید */ ?>
            <textarea name="message" class="bx-input" rows="4" placeholder="پاسخ خود را بنویسید..." required></textarea>
            <div >
              <button type="submit" class="bx-btn bx-btn--primary">
                <i class="material-icons">send</i>ارسال پاسخ
              </button>
            </div>
          </form>
        </div>

      </div>
    </div>

  </div><!-- /main -->

</div>




<?php /* 🛡️ FIX-T30-18: JS ارجاع (CSP-safe، nonce از layout) */ ob_start(); ?>
<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('DOMContentLoaded', function () {
    var btn = document.getElementById('assignBtn');
    if (!btn) return;
    btn.addEventListener('click', function () {
        if (btn.dataset.sending === '1') return;
        btn.dataset.sending = '1';
        var select = document.getElementById('assignSelect');
        var csrfField = document.querySelector('[name="_csrf_token"]');
        var csrf = (csrfField ? csrfField.value : '');
        fetch('<?= url('/admin/tickets/assign') ?>', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify({ ticket_id: parseInt(btn.dataset.ticketId, 10), admin_id: parseInt(select.value, 10) || 0 })
        }).then(function (r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        }).then(function (data) {
            if (typeof notyf !== 'undefined') { (data.success ? notyf.success : notyf.error)(data.message || (data.success ? 'انجام شد' : 'خطا')); }
            if (data.success) setTimeout(function () { location.reload(); }, 900);
        }).catch(function () {
            if (typeof notyf !== 'undefined') notyf.error('خطا در ارتباط با سرور');
        }).finally(function () { btn.dataset.sending = ''; });
    });
});
</script>
<?php $assignScript = ob_get_clean();
$scripts = ($scripts ?? '') . $assignScript; ?>
<?php $content = ob_get_clean();
// FIX-X126: لود اسکریپت صفحه (قرارداد استاندارد صفحات ادمین) — بدون این، فرم پاسخ و تغییر وضعیت wire ندارند
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/ticketsshow.js') . '"></script>';
include view_path('layouts.admin'); ?>

