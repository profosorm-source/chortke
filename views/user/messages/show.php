<?php
$title = 'چت با کاربر';
ob_start();
?>
<div class="tw container mx-auto px-4 py-8"> <?php /* FIX-T30-N2: کلاس ریشهٔ tw جا افتاده بود — همهٔ ۱۴۴ قاعدهٔ tailwind-lite.css زیر scope .tw هستند و بدون آن صفحهٔ چت بدون استایل رندر می‌شد (هم‌شکل index.php) */ ?>
    <div class="max-w-4xl mx-auto">
        <!-- Header with user info -->
        <div class="bg-white rounded-lg shadow-sm border p-6 mb-6">
            <div class="flex justify-between items-center">
                <div class="flex items-center gap-4">
                    <div class="w-16 h-16 rounded-full bg-gradient-to-br from-blue-400 to-blue-600 flex items-center justify-center text-white text-2xl font-bold">
                        <?php echo e(mb_substr($other_user['full_name'], 0, 1, 'UTF-8')); // 🛡️ FIX-N9 (R78): mb_substr — substr بایتی حرف اول فارسی را می‌برید (�) | FIX-S21-3: e() حفظ شد ?>
                    </div>
                    <div>
                        <h1 class="text-2xl font-bold text-gray-900"><?php echo e($other_user['full_name']); ?></h1>
                        <?php /* 🛡️ FIX-S30-09 (R75): مسدودسازی/رفع مسدودی کاربر — فرم سادهٔ POST بدون نیاز به JS */ ?>
                        <form method="POST" action="<?= url('/messages/' . (empty($blocked_by_me) ? 'block' : 'unblock')) ?>" class="mt-2">
                            <?= csrf_field() ?>
                            <input type="hidden" name="user_id" value="<?= e($other_user['id']) ?>">
                            <button type="submit" class="text-xs px-3 py-1 rounded border <?= empty($blocked_by_me) ? 'bg-red-50 text-red-600 border-red-200 hover:bg-red-100' : 'bg-green-50 text-green-700 border-green-200 hover:bg-green-100' ?>">
                                <?= empty($blocked_by_me) ? 'مسدود کردن کاربر' : 'رفع مسدودی کاربر' ?>
                            </button>
                        </form>
                        <p class="text-gray-600 text-sm" id="typing-indicator"></p>
                    </div>
                </div>
                <?php /* 🛡️ FIX-T30-41: دو دکمهٔ بی‌عمل حذف شدند — هیچ behavior ای نداشتند */ ?>
            </div>
        </div>

        <!-- Messages Container -->
        <div class="bg-white rounded-lg shadow-sm border mb-6 flex flex-col h-96">
            <!-- Message History -->
            <div class="flex-1 overflow-y-auto p-6 space-y-4" id="messages-container" data-current-user-id="<?php echo e((string)user_id()); ?>"><?php /* 🛡️ FIX-T30-17 (T30R2): شناسهٔ کاربر جاری برای JS — تشخیص شاخهٔ ارسالی/دریافتی حین append زنده */ ?>
                <?php /* 🛡️ FIX-T30-17 (تکمیل، بازبینی نهایی): ناوبری پیام‌های قدیمی‌تر —
                     پیام‌ها صفحه‌بندی DESC هستند (صفحهٔ ۱ = ۵۰ پیام جدیدتر)؛ بدون این
                     کنترل، پیام‌های قدیمی‌تر از ۵۰ اخیر فقط با دست‌کاری ?page= قابل
                     دیدن بودند. */ ?>
                <?php $chatPage = max(1, (int)($page ?? 1)); $chatBaseUrl = url('messages/' . (int)($other_user['id'] ?? 0)); ?>
                <?php if ($chatPage > 1 || !empty($has_older)): ?>
                    <div class="flex items-center justify-between gap-2 pb-2 border-b border-gray-100 mb-2" id="dm-history-nav">
                        <?php if ($chatPage > 1): ?>
                            <a class="text-xs text-blue-600 hover:underline" href="<?= e($chatBaseUrl . '?page=' . ($chatPage - 1)) ?>">→ پیام‌های جدیدتر</a>
                        <?php else: ?><span class="text-xs text-gray-300">→</span><?php endif; ?>
                        <?php if (!empty($has_older)): ?>
                            <a class="text-xs text-blue-600 hover:underline" href="<?= e($chatBaseUrl . '?page=' . ($chatPage + 1)) ?>">پیام‌های قدیمی‌تر ←</a>
                        <?php else: ?><span class="text-xs text-gray-300">←</span><?php endif; ?>
                        <span class="text-xs text-gray-400">صفحهٔ <?php echo e((string)$chatPage); ?></span>
                    </div>
                <?php endif; ?>
                <?php if (empty($messages)): ?>
                    <div class="text-center text-gray-500 py-12" id="dm-empty-state"><?php /* 🛡️ FIX-T30-17 (T30R2): JS با رسیدن اولین پیام زنده، همین placeholder را برمی‌دارد */ ?>
                        <svg class="mx-auto h-12 w-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 12h.01M12 12h.01M16 12h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                        <p class="mt-2">هیچ پیامی هنوز ارسال نشده</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($messages as $msg): ?>
                        <div class="message-group" data-message-id="<?php echo e($msg['id']); ?>">
                            <?php if ((int)$msg['sender_id'] === (int)user_id()): ?>
                                <!-- Sent Message -->
                                <div class="flex justify-end">
                                    <div class="bg-blue-500 text-white rounded-lg px-4 py-2 max-w-xs">
                                        <p class="text-sm"><?php echo e($msg['message']); /* 🛡️ FIX-T30R2: یکسان‌سازی قرارداد FIX-CH33 — خام در ذخیره + e() در خروجی (هم‌الگوی تیکت/باگ/تماس)؛ قبلاً FIX-S30-12 escape-در-ذخیره بود */ ?></p>
                                        <?php /* 🛡️ FIX-R77-O1 (R78): لینک دانلود پیوست — مجوز در سرور چک می‌شود */ ?>
                                        <?php foreach (($attachments_by_message[(int)$msg['id']] ?? []) as $att): ?>
                                            <a class="text-xs underline block mt-1" href="<?= e(url('messages/attachments/' . (int)$att->id)) ?>">📎 <?= e($att->filename) ?> (<?= e(number_format((float)$att->file_size / 1024, 1)) ?> KB)</a>
                                        <?php endforeach; ?>
                                        <div class="text-xs mt-1 opacity-70 flex justify-between items-center gap-2 dm-send-meta"><?php /* 🛡️ FIX-T30-17 (T30R2): نشانگر شاخهٔ ارسالی — JS receipt خوانده‌شدن را همین‌جا روشن می‌کند */ ?>
                                            <span><?php echo format_time($msg['created_at']); ?></span>
                                            <?php /* 🛡️ FIX-S30-38 (R78): دکمهٔ حذف پیام خود */ ?>
                                            <button type="button" class="dm-delete-btn underline" data-message-id="<?php echo e($msg['id']); ?>">حذف</button>
                                            <?php if ($msg['read_at']): ?>
                                                <svg class="w-4 h-4 dm-read-tick" fill="currentColor" viewBox="0 0 20 20"><path d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z"></path></svg>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php else: ?>
                                <!-- Received Message -->
                                <div class="flex justify-start">
                                    <div class="bg-gray-200 text-gray-900 rounded-lg px-4 py-2 max-w-xs">
                                        <p class="text-sm"><?php echo e($msg['message']); /* 🛡️ FIX-T30R2: یکسان‌سازی قرارداد FIX-CH33 — خام در ذخیره + e() در خروجی */ ?></p>
                                        <?php /* 🛡️ FIX-T30-05: پیوست‌ها در شاخهٔ دریافتی هم رندر می‌شوند —
                                           قبلاً فقط فرستنده لینک می‌دید و گیرنده هرگز پیوست را نمی‌دید. */ ?>
                                        <?php foreach (($attachments_by_message[(int)$msg['id']] ?? []) as $att): ?>
                                            <a class="text-xs underline block mt-1 break-all" href="<?= e(url('messages/attachments/' . (int)$att->id)) ?>">📎 <?= e($att->filename) ?> (<?= e(number_format((float)$att->file_size / 1024, 1)) ?> KB)</a>
                                        <?php endforeach; ?>
                                        <div class="text-xs mt-1 opacity-70">
                                            <?php echo format_time($msg['created_at']); ?>
                                        </div>
                                    </div>
                                </div>
                                <!-- R88 (راند ۸۸): دکمهٔ «گزارش این پیام» — فقط روی پیام‌های دریافتی
                                     (بک‌اند وصل است: POST /messages/{id}/report — فرستنده نمی‌تواند
                                     پیام خودش را گزارش کند و نباید هم دکمه‌ای ببیند) -->
                                <div class="mt-1 flex justify-start">
                                    <button type="button"
                                            class="text-xs text-gray-400 hover:text-red-600 transition-colors"
                                            data-report-message="<?php echo e($msg['id']); ?>"
                                            title="گزارش این پیام">🚩 گزارش</button>
                                </div>
                            <?php endif; ?>

                            <!-- Reactions -->
                            <?php if (!empty($msg['reactions'])): ?>
                                <div class="flex gap-1 mt-1 flex-wrap">
                                    <?php foreach ($msg['reactions'] as $emoji => $count): ?>
                                        <span class="bg-gray-100 rounded-full px-2 py-1 text-sm cursor-pointer hover:bg-gray-200">
                                            <?php echo e($emoji); ?> <span class="text-xs"><?php echo e($count); ?></span>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <!-- Compose Area -->
            <div class="border-t p-4 bg-gray-50 rounded-b-lg">
                <?php /* 🛡️ FIX-T30-05: ورودی پیوست (تا ۵ فایل تصویر/PDF) — فرم قبلاً فایل
                   نمی‌گرفت و JS فقط JSON می‌فرستاد؛ بک‌اند از ابتدا پیوست را پشتیبانی
                   می‌کرد (handleAttachments) ولی از UI دست‌ناپذیر بود. الگوی تیکت. */ ?>
                <form id="message-form" class="flex gap-2 items-center" enctype="multipart/form-data">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="recipient_id" value="<?php echo e($other_user['id']); ?>">

                    <label for="dm-attach" class="cursor-pointer text-gray-500 hover:text-blue-600 p-2 rounded-lg" title="پیوست (حداکثر ۵ فایل تصویر/PDF)"><svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"></path></svg><span class="sr-only">پیوست</span></label>
                    <input type="file" id="dm-attach" name="attachments[]" multiple accept="image/jpeg,image/png,application/pdf" class="hidden">

                    <textarea name="message" id="message-input" placeholder="پیام خود را بنویسید..."
                              class="flex-1 border border-gray-300 rounded-lg px-3 py-2 resize-none h-10 focus:outline-none focus:ring-2 focus:ring-blue-500"
                              maxlength="5000"></textarea>

                    <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-lg font-medium">
                        ارسال
                    </button>
                </form>
                <div id="dm-file-preview" class="text-xs text-gray-600 mt-1 flex flex-wrap gap-2"></div>
                <?php /* 🛡️ FIX-T30-06: خطای سرور (بلاک/ریت‌لیمیت/محتوای ممنوع/ولیدیشن) نمایش داده می‌شود — قبلاً بی‌صدا */ ?>
                <div id="dm-send-error" class="hidden text-xs text-red-600 bg-red-50 border border-red-200 rounded-lg px-3 py-2 mt-2"></div>
                <div class="text-xs text-gray-500 mt-2 flex justify-between">
                    <span id="char-count">0 / 5000</span>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
// 🛡️ FIX-N5 (R78): همان FIX-X107ِ index — صفحه پیش‌تر بدون استایل رندر می‌شد
// (کلاس‌های Tailwind خام؛ دکمه‌های native/مودال همیشه‌نما).
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/tailwind-lite.css') . '">';
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/usermessagesshow.js') . '?v=' . asset_ver() . '"></script>'; /* 🛡️ FIX-T30-17 (T30R2): cache-bust با asset_ver() — الگوی layouts/admin؛ بدون آن مرورگر JS قدیمی را از کش می‌خواند و رندر/رفتار جدید چت نمی‌آید */
include view_path('layouts.user');
?>
