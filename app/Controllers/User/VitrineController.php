<?php

declare(strict_types=1);

namespace App\Controllers\User;

use App\Models\VitrineListing;
use App\Models\VitrineRequest;
use App\Services\VitrineService;
use App\Services\FeatureFlagService;

/**
 * VitrineController — پنل کاربری سرویس ویترین
 *
 * تمام آگهی‌ها متن‌محور هستند — هیچ تصویری پذیرفته نمی‌شود
 */
class VitrineController extends BaseUserController
{
    private VitrineService  $service;

    private \App\Models\VitrineRequest $requestModel;

    public function __construct(
        VitrineService $service,
        \App\Models\VitrineRequest $requestModel,
        ?\App\Contracts\LoggerInterface $logger = null
    ) {
        // 🛡️ FIX-PS-C2: $listing هرگز خوانده نمی‌شد (dead) — حذف شد
        parent::__construct(null, null, null, null, $logger);
        $this->service      = $service;
        $this->requestModel = $requestModel;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // لودر مشترک داده‌های هاب تک‌صفحه‌ای ویترین
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * لودر مشترک داده‌های هاب تک‌صفحه‌ای ویترین.
     * 🛡️ تکمیل معماری هاب (الگوی هاب تبلیغات/رفرال): همه اکشن‌های نمای این
     * ماژول همان ویو هاب را رندر می‌کنند؛ داده‌ی همه پنل‌ها (بازار فروش،
     * خریداران، آگهی‌های من، خریدهای من، درخواست‌ها و فرم ثبت) از یک لودر
     * واحد تأمین می‌شود تا هیچ پنل خالی نباشد.
     *
     * فیلترهای GET فقط برای سکشن مرور فعال (market/wanted) خوانده می‌شوند تا
     * پارامترهای هم‌نام دو پنل با هم تداخل نکنند.
     *
     * @return array<string, mixed>
     */
    private function hubData(int $userId, string $section = 'market', string $listingType = 'sell'): array
    {
        $perPage = 20;

        // پنل «بازار فروش»
        $marketFilters = [
            'category'    => '',
            'platform'    => '',
            'search'      => '',
            'min_price'   => '',
            'max_price'   => '',
            'min_members' => '',
            'sort'        => 'newest',
        ];
        if ($section === 'market') {
            foreach ($marketFilters as $k => $default) {
                $v = $this->request->get($k);
                $marketFilters[$k] = is_scalar($v) && $v !== '' ? (string)$v : $default;
            }
        }
        $marketPage = $section === 'market' ? max(1, $this->request->int('page', 1)) : 1;
        $market = $this->service->getListings($marketFilters, $perPage, ($marketPage - 1) * $perPage);

        // پنل «خریداران (متقاضیان)»
        $wantedFilters = ['category' => '', 'platform' => '', 'search' => ''];
        if ($section === 'wanted') {
            foreach ($wantedFilters as $k => $default) {
                $v = $this->request->get($k);
                $wantedFilters[$k] = is_scalar($v) && $v !== '' ? (string)$v : $default;
            }
        }
        $wantedPage = $section === 'wanted' ? max(1, $this->request->int('page', 1)) : 1;
        $wanted = $this->service->getWantedListings($wantedFilters, $perPage, ($wantedPage - 1) * $perPage);

        // پنل «آگهی‌های من»
        $mine = $this->service->getUserDashboard($userId);

        // پنل «خریدهای من»
        $purchases = $this->service->getUserPurchases($userId);

        // پنل «درخواست‌های من»
        $requests = $this->requestModel->getByRequester($userId);

        // پنل «ثبت آگهی/درخواست» — بدون ریدایرکت؛ پیام قفل به‌صورت inline
        $canTrade = $this->service->canTrade($userId);

        return [
            'listingType'    => $listingType,
            'canTrade'       => $canTrade,
            'filters'        => $marketFilters,
            'page'           => $marketPage,
            'pages'          => (int) ceil(($market['total'] ?? 0) / $perPage),
            'listings'       => $market['listings']   ?? [],
            'total'          => $market['total']      ?? 0,
            'wantedFilters'  => $wantedFilters,
            'wantedPage'     => $wantedPage,
            'wantedPages'    => (int) ceil(($wanted['total'] ?? 0) / $perPage),
            'wantedListings' => $wanted['listings']   ?? [],
            'wantedTotal'    => $wanted['total']      ?? 0,
            'myListings'     => $mine['listings']     ?? [],
            'purchases'      => $purchases['listings'] ?? [],
            'requests'       => $requests,
            'categories'     => $market['categories'] ?? [],
            'platforms'      => $market['platforms']  ?? [],
            'statuses'       => $mine['statuses']     ?? [],
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // لیست آگهی‌های فروش
    // ─────────────────────────────────────────────────────────────────────────

    public function index(): void
    {
        // 🛡️ هاب تک‌صفحه‌ای: ?section= پنل اولیه را تعیین می‌کند
        // X160: خواندن ورودی از لایهٔ Request (نه superglobal خام) — همان گیت ورودی مرکزی.
        $section = str_value($this->request->get('section') ?? 'market');
        if (!in_array($section, ['market', 'wanted'], true)) {
            $section = 'market';
        }

        $this->view('user/vitrine/index', array_merge($this->hubData((int) user_id(), $section), [
            'title' => 'ویترین — بازار دیجیتال',
        ]));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // لیست درخواست‌های خریداران
    // ─────────────────────────────────────────────────────────────────────────

    public function wantedIndex(): void
    {
        // 🛡️ هاب تک‌صفحه‌ای: alias همان هاب — پنل خریداران باز می‌شود
        $this->view('user/vitrine/wanted', array_merge($this->hubData((int) user_id(), 'wanted'), [
            'title' => 'ویترین — خریداران (متقاضیان)',
        ]));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // فرم ثبت آگهی
    // ─────────────────────────────────────────────────────────────────────────

    public function create(): void
    {
        $userId = (int) user_id();
        $check  = $this->service->canTrade($userId);
        if (!$check['ok']) {
            $this->session->setFlash('error', $check['message']);
            redirect(url('/vitrine'));
        }

        // 🛡️ هاب تک‌صفحه‌ای: alias همان هاب — پنل ثبت در حالت «فروش»
        $this->view('user/vitrine/create', array_merge($this->hubData($userId, 'create', 'sell'), [
            'title' => 'ثبت آگهی فروش در ویترین',
        ]));
    }

    public function createWanted(): void
    {
        $userId = (int) user_id();
        $check  = $this->service->canTrade($userId);
        if (!$check['ok']) {
            $this->session->setFlash('error', $check['message']);
            redirect(url('/vitrine'));
        }

        // 🛡️ هاب تک‌صفحه‌ای: alias همان هاب — پنل ثبت در حالت «خرید»
        $this->view('user/vitrine/create', array_merge($this->hubData($userId, 'create', 'buy'), [
            'title' => 'ثبت درخواست خرید در ویترین',
        ]));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // ذخیره آگهی جدید
    // ─────────────────────────────────────────────────────────────────────────

    public function store(): void
    {
        $userId = (int) user_id();
        $data   = $this->request->body();

        $request = new \App\Validators\Requests\CreateVitrineListingRequest($data);

        if (!$request->validate()) {
            $errors = $request->errors();
            $firstError = reset($errors);
            $msg = is_array($firstError) ? reset($firstError) : $firstError;
            $this->session->setFlash('error', $msg ?: 'اطلاعات ورودی نامعتبر است.');
            redirect(url('/vitrine/' . (($data['listing_type'] ?? '') === 'buy' ? 'wanted/create' : 'sell/create')));
        }

        $validatedData = $request->safeValidated();
        $price = str_value($validatedData['price_usdt'] ?? '0');
        $minPrice = str_value(setting('vitrine_min_price_usdt', '1'));
        $maxPrice = str_value(setting('vitrine_max_price_usdt', '100000'));

        if (!is_numeric($price) || bccomp($price, $minPrice, 8) < 0 || bccomp($price, $maxPrice, 8) > 0) {
            $this->session->setFlash('error', "قیمت باید بین {$minPrice} و {$maxPrice} USDT باشد.");
            redirect(url('/vitrine/' . (($validatedData['listing_type'] ?? '') === 'buy' ? 'wanted/create' : 'sell/create')));
        }

        // ✅ Store raw data (Escaping should be done in the View layer)
        $result = $this->service->createListing($userId, [
            'listing_type'   => in_array($validatedData['listing_type'] ?? 'sell', ['sell', 'buy'], true) ? $validatedData['listing_type'] : 'sell',
            'category'       => $validatedData['category'] ?? '',
            'platform'       => $validatedData['platform'] ?? '',
            'title'          => trim(str_value($validatedData['title'])),
            'description'    => trim(str_value($validatedData['description'])),
            'specs'          => !empty($validatedData['specs']) ? trim(str_value($validatedData['specs'])) : null,
            'username'       => !empty($validatedData['username']) ? trim(str_value($validatedData['username'])) : null,
            'member_count'   => max(0, int_value($validatedData['member_count'] ?? 0)),
            'creation_date'  => !empty($validatedData['creation_date']) ? $validatedData['creation_date'] : null,
            'price_usdt'     => $price,
            'min_price_usdt' => ($validatedData['listing_type'] ?? 'sell') === 'buy' ? null : (!empty($validatedData['min_price_usdt']) ? (is_numeric($validatedData['min_price_usdt']) && bccomp((string)$validatedData['min_price_usdt'], '0', 8) > 0 ? str_value($validatedData['min_price_usdt']) : '0') : null),
        ]);

        if ($result['success']) {
            $this->session->setFlash('success', 'آگهی شما ثبت شد و پس از بررسی توسط تیم ویترین منتشر می‌شود.');
            redirect(url('/vitrine/my-listings'));
        } else {
            $this->session->setFlash('error', $result['message'] ?? 'خطا در ثبت آگهی.');
            redirect(url('/vitrine/' . (($validatedData['listing_type'] ?? '') === 'buy' ? 'wanted/create' : 'sell/create')));
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // صفحه آگهی
    // ─────────────────────────────────────────────────────────────────────────

    public function show(int $id): void
    {
        $userId  = (int) user_id();
        
        $data = $this->service->getListingDetails($id, $userId);
        /** @var object{status:string,title?:mixed}|null $listing */
        $listing = is_array($data) && ($data['listing'] ?? null) instanceof \stdClass
            ? $data['listing']
            : null;

        if (!$listing || in_array((string)$listing->status, [
            VitrineListing::STATUS_REJECTED,
            VitrineListing::STATUS_CANCELLED,
        ], true)) {
            $this->session->setFlash('error', 'آگهی یافت نشد.');
            redirect(url('/vitrine'));
        }

        $this->view('user/vitrine/show', array_merge(is_array($data) ? $data : [], [
            'title' => str_value($listing->title ?? 'آگهی') . ' — ویترین'
        ]));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // آگهی‌های من
    // ─────────────────────────────────────────────────────────────────────────

    public function myListings(): void
    {
        // 🛡️ هاب تک‌صفحه‌ای: alias همان هاب — پنل آگهی‌های من
        $this->view('user/vitrine/my-listings', array_merge($this->hubData((int) user_id(), 'listings'), [
            'title' => 'آگهی‌های من — ویترین'
        ]));
    }

    public function myPurchases(): void
    {
        // 🛡️ هاب تک‌صفحه‌ای: alias همان هاب — پنل خریدهای من
        $this->view('user/vitrine/my-purchases', array_merge($this->hubData((int) user_id(), 'purchases'), [
            'title' => 'خریدهای من — ویترین'
        ]));
    }

    public function myRequests(): void
    {
        // 🛡️ هاب تک‌صفحه‌ای: alias همان هاب — پنل درخواست‌های من
        $this->view('user/vitrine/my-requests', array_merge($this->hubData((int) user_id(), 'requests'), [
            'title'    => 'درخواست‌های من — ویترین',
        ]));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // اقدامات AJAX
    // ─────────────────────────────────────────────────────────────────────────

    /** ثبت درخواست خرید با قیمت پیشنهادی */
    public function sendRequest(): void
    {
        $userId    = (int) user_id();
        $listingId = (int) $this->request->param('id');
        $data      = $this->request->body();

        $result = $this->service->sendRequest($userId, $listingId, [
            'offer_price' => isset($data['offer_price']) && is_scalar($data['offer_price']) ? (string)$data['offer_price'] : null,
            'message'     => trim(str_value($data['message'] ?? '')),
        ]);

        $this->response->json($result);
    }

    /** پذیرش درخواست توسط فروشنده */
    public function acceptRequest(): void
    {
        $userId    = (int) user_id();
        $requestId = (int) $this->request->param('rid');
        $result    = $this->service->acceptRequest($userId, $requestId);
        $this->response->json($result);
    }

    /** رد درخواست توسط فروشنده */
    public function rejectRequest(): void
    {
        $userId    = (int) user_id();
        $requestId = (int) $this->request->param('rid');
        $result    = $this->service->rejectRequest($userId, $requestId);
        $this->response->json($result);
    }

    /** قفل اسکرو — خریدار پرداخت می‌کند */
    public function buy(): void
    {
        $userId    = (int) user_id();
        $listingId = (int) $this->request->param('id');
        try {
            $result = $this->service->lockEscrow($userId, $listingId);
            $this->response->json($result);
        } catch (\Core\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Core\Exceptions\BusinessException | \Core\Exceptions\ApplicationException | \Core\Exceptions\NotFoundException $e) {
            // فقط استثناهای دامنه‌ای با پیام فارسی امن به کاربر نشان داده می‌شوند (T26-13)؛
            // PDOException و سایر RuntimeException ها به GlobalExceptionMiddleware واگذار می‌شوند.
            $this->response->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /** تایید دریافت توسط خریدار */
    public function confirmDelivery(): void
    {
        $userId    = (int) user_id();
        $listingId = (int) $this->request->param('id');
        $result    = $this->service->confirmDelivery($userId, $listingId);
        $this->response->json($result);
    }

    /** ثبت اختلاف */
    public function dispute(): void
    {
        $userId    = (int) user_id();
        $listingId = (int) $this->request->param('id');
        $reason    = trim(str_value($this->request->post('reason') ?? ''));

        if (mb_strlen($reason) < 10) {
            $this->response->json(['success' => false, 'message' => 'لطفاً دلیل اختلاف را با جزئیات بنویسید (حداقل ۱۰ کاراکتر).']);
            return;
        }

        $result = $this->service->openDispute($userId, $listingId, $reason);
        $this->response->json($result);
    }

    /**
     * دریافت پیام‌های پرونده‌ی اختلاف ویترین
     * GET /vitrine/{id}/dispute/messages
     */
    public function disputeMessages(): void
    {
        $listingId = (int) $this->request->param('id');
        $userId = (int) user_id();
        $messages = $this->service->getDisputeMessages($listingId, $userId);
        $this->response->json(['success' => true, 'messages' => $messages]);
    }

    /**
     * ارسال پیام در پرونده‌ی اختلاف ویترین
     * POST /vitrine/{id}/dispute/message
     */
    public function disputeMessage(): void
    {
        $userId    = (int) user_id();
        $listingId = (int) $this->request->param('id');
        $rawMessage = $this->request->post('message');
        $message   = trim(is_scalar($rawMessage) ? (string)$rawMessage : '');
        $rawAttachment = $this->request->post('attachment');
        $attachment = $rawAttachment !== null && is_scalar($rawAttachment) ? (string)$rawAttachment : null;

        if (mb_strlen((string)$message) < 1) {
            $this->response->json(['success' => false, 'message' => 'متن پیام الزامی است.']);
            return;
        }

        $result = $this->service->sendDisputeMessage($listingId, $userId, $message, $attachment);
        $this->response->json($result);
    }

    /** لغو آگهی توسط فروشنده */
    public function cancel(): void
    {
        $userId    = (int) user_id();
        $listingId = (int) $this->request->param('id');
        $result    = $this->service->cancelListing($userId, $listingId);
        $this->response->json($result);
    }

    /** درخواست اثبات مالکیت حساب توسط خریدارِ پذیرفته‌شده */
    public function requestOwnershipProof(): void
    {
        $this->response->json($this->service->requestOwnershipProof((int) user_id(), (int) $this->request->param('id')));
    }

    /** تأیید فروشنده که کد اثبات مالکیت را در حساب قرار داده است */
    public function confirmOwnershipCode(): void
    {
        $this->response->json($this->service->confirmOwnershipCode((int) user_id(), (int) $this->request->param('id')));
    }

    /** علاقه‌مندی / نشانه‌گذاری */
    public function watch(): void
    {
        $userId    = (int) user_id();
        $listingId = (int) $this->request->param('id');
        
        $result = $this->service->toggleWatch($userId, $listingId);
        $this->response->json($result);
    }

    /**
     * Master E2E Functional Verification Specifically for Section 12 Vitrine Bounded Domain Operations 🆕 (VT-01 to VT-09) Trapped sequence
     */

}
