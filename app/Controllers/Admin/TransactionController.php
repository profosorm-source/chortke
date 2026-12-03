<?php

namespace App\Controllers\Admin;
use App\Services\User\UserService;

use App\Contracts\WalletServiceInterface;
use App\Controllers\Admin\BaseAdminController;

class TransactionController extends BaseAdminController
{
    protected UserService $userService;
    // $userService inherited from parent
    private WalletServiceInterface $walletService;
    // BUGFIX-CTRL-RAW-SQL-2026-06: lookup of single transactions by surrogate
    // id moved out of inline SQL into Transaction::findById().
    private \App\Models\Transaction $transactionModel;
    // 🛡️ FIX-S18-6L (S18.6 — وحدت اعلان‌ها): اعلان برگشت تراکنش از درِ واحد
    // notification.requested (outbox) عبور می‌کند.
    private ?\App\Contracts\OutboxServiceInterface $outbox;

    public function __construct(UserService $userService,
        WalletServiceInterface $walletService,
        \App\Models\Transaction $transactionModel,
        ?\App\Contracts\LoggerInterface $logger = null,
        ?\App\Contracts\OutboxServiceInterface $outbox = null) {
        parent::__construct(null, null, null, null, $logger);
        $this->userService = $userService;
        $this->walletService = $walletService;
        $this->transactionModel = $transactionModel;
        $this->outbox = $outbox;
    }

    /**
     * لیست تمام تراکنش‌ها
     */
    public function index(): void
{
    
    $page = max(1, $this->request->int('page', 1));
    if ($page < 1) $page = 1;

    $status = $this->request->str('status') !== '' ? $this->request->str('status') : null;
    $type = $this->request->str('type') !== '' ? $this->request->str('type') : null;
    $currency = $this->request->str('currency') !== '' ? $this->request->str('currency') : null;

    $limit = 50;
    $offset = ($page - 1) * $limit;

    try {
        // FIX-R16B (ITEM 7): مرتب‌سازی سمت سرور — فقط کلیدهای whitelistِ مدل
        // (normalizeAdminSort) به SQL می‌رسند؛ ورودی نامعتبر/غایب = ترتیب فعلی.
        $orderBy = \App\Models\Transaction::normalizeAdminSort($this->request->str('sort'), $this->request->str('dir'));
        // WalletServiceInterface هنوز امضای پنج‌پارامتری تاریخی را اعلام می‌کند؛
        // پیاده‌سازی فعلی پارامتر whitelist‌شدهٔ مرتب‌سازی را نیز می‌پذیرد.
        $transactions = call_user_func(
            [$this->walletService, 'getAllTransactions'],
            $status,
            $type,
            $currency,
            $limit,
            $offset,
            $orderBy
        );
        $total = $this->walletService->countAllTransactions($status, $type, $currency);
        $totalPages = (int) \ceil($total / $limit);

        $this->view('admin/transactions/index', [
            'transactions' => $transactions,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'total' => $total,
            'status' => $status,
            'type' => $type,
            'currency' => $currency,
            'pageTitle' => 'تراکنش‌های مالی',
            // FIX-R16B (ITEM 7): برای ساخت لینک‌های سرستول مرتب‌سازی در ویو
            'sort' => $orderBy['column'] ?? '',
            'dir' => $orderBy['direction'] ?? '',
        ]);
        return;

    } catch (\Throwable $e) {
    try {
        $this->logger->error('admin.transactions.index.failed', [
            'channel' => 'admin',
            'error' => $e->getMessage(),
            'exception' => get_class($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);
    } catch (\Throwable $ignore) { /* intentional: non-blocking operation */ }

        $this->session->setFlash('error', 'خطا در دریافت لیست تراکنش‌ها');

        // ✅ به جای redirect به داشبورد، همان صفحه را با لیست خالی نشان بده
        $this->view('admin/transactions/index', [
            'transactions' => [],
            'currentPage' => 1,
            'totalPages' => 1,
            'total' => 0,
            'status' => $status,
            'type' => $type,
            'currency' => $currency,
            'pageTitle' => 'تراکنش‌های مالی',
            'sort' => '',
            'dir' => '',
        ]);
        return;
    }
}

    /**
     * نمایش جزئیات تراکنش
     */
    public function show(): void
    {
                $transactionId = $this->request->int('id');

        try {
            $transaction = $this->walletService->findTransactionById($transactionId);

            if (!$transaction) {
                $this->session->setFlash('error', 'تراکنش یافت نشد');
                redirect('/admin/transactions');
            }

            // دریافت اطلاعات کاربر
            $user = $this->userService->find($transaction->user_id);

            // تبدیل metadata از JSON
            $metadata = null;
            if ($transaction->metadata) {
                $metadata = \json_decode($transaction->metadata, true);
            }

            $this->view('admin/transactions/show', [
                'transaction' => $transaction,
                'user' => $user,
                'metadata' => $metadata,
                'pageTitle' => 'جزئیات تراکنش'
            ]);

        } catch (\Core\Exceptions\HttpResponseException $e) {
            // FIX-18Q: redirect()/view() خودشان HttpResponseException می‌پرانند (send→throw؛ core/Response.php).
            // بدون این گارد، پاسخ redirect در catch عمومی پایین بلعیده و فلشِ «خطا در دریافت اطلاعات»
            // روی یک مسیر عادی نمایش داده می‌شد — الگوی X186 (WithdrawalController).
            throw $e;
        } catch (\Exception $e) {
    $this->logger->error('admin.transaction.show.failed', [
        'channel' => 'admin',
        'transaction_id' => $transactionId,
        'error' => $e->getMessage(),
        'exception' => get_class($e),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);

            $this->session->setFlash('error', 'خطا در دریافت اطلاعات');
            redirect('/admin/transactions');
        }
    }
    public function reverse(): void
    {
        $id = $this->request->int('id');
        $reason = trim($this->request->str('reason'));
        if ($id <= 0 || $reason === '') {
            $this->response->json(['success' => false, 'message' => 'شناسه تراکنش و علت برگشت الزامی است.'], 422);
            return;
        }

        try {
            // BUGFIX-CTRL-RAW-SQL-2026-06: lookup moved to Transaction::findById().
            $tx = $this->transactionModel->findById((int)$id);
            if (!$tx) {
                $this->response->json(['success' => false, 'message' => 'تراکنش یافت نشد.'], 404);
                return;
            }
            if (($tx->status ?? '') === 'reversed') {
                $this->response->json(['success' => false, 'message' => 'این تراکنش قبلاً برگشت داده شده است.'], 422);
                return;
            }

            $adminId = $this->requireAdminId();
            $ok = $this->walletService->reverseTransaction((string)$tx->transaction_id, $adminId, $reason);
            if (!$ok) {
                $this->response->json(['success' => false, 'message' => 'امکان برگشت این تراکنش وجود ندارد.'], 422);
                return;
            }

            $this->auditLog('transaction_reversed', 'transaction', $id, ['status' => $tx->status], ['status' => 'reversed', 'reason' => $reason]);

            // 🛡️ FIX-S18-14 → FIX-S18-6L (S18.6): اعلان in-app برگشت تراکنش به مالک آن
            // از درِ واحد notification.requested (outbox). غیرمسدودکننده: شکست اعلان
            // هرگز پاسخ موفقِ برگشت را fail نمی‌کند.
            if (isset($tx->user_id) && (int)$tx->user_id > 0 && $this->outbox !== null) {
                try {
                    $safeReason = mb_substr(strip_tags($reason), 0, 200);
                    $this->outbox->record(
                        'transaction',
                        (string)$tx->transaction_id,
                        'notification.requested',
                        [
                            'user_id'    => (int)$tx->user_id,
                            'type'       => 'transaction.reversed',
                            'title'      => 'برگشت تراکنش',
                            'message'    => "تراکنش #" . $tx->transaction_id . " به مبلغ " . ($tx->amount ?? '0') . " "
                                . strtolower((string)($tx->currency ?? 'irt')) . " برگشت داده شد."
                                . ($safeReason !== '' ? " علت: " . $safeReason : ''),
                            'data'       => ['transaction_id' => (string)$tx->transaction_id],
                            'action_url' => '/wallet/history',
                        ]
                    );
                } catch (\Throwable $notifyError) {
                    $this->logger->error('admin.transaction.reverse.notification_failed', [
                        'transaction_id' => $id,
                        'error' => $notifyError->getMessage(),
                    ]);
                }
            }

            $this->response->json(['success' => true, 'message' => 'تراکنش با موفقیت برگشت داده شد.']);
        } catch (\Core\Exceptions\HttpResponseException $e) {
            // FIX-18Q (الگوی X186): response->json() (موفق ۲۰۰ و همچنین ۴۰۴/۴۲۲ خط‌های بالا)
            // خودش HttpResponseException می‌پرانند؛ catch عمومی \Throwable پایین آن‌ها را
            // می‌گرفت و برگشتِ موفقِ تراکنش همیشه «خطا در برگشت تراکنش» ۵۰۰ نشان داده می‌شد.
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('admin.transaction.reverse.failed', [
                'transaction_id' => $id,
                'error' => $e->getMessage(),
            ]);
            $this->response->json(['success' => false, 'message' => 'خطا در برگشت تراکنش.'], 500);
        }
    }
}
