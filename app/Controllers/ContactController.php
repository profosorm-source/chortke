<?php
namespace App\Controllers;

use App\Controllers\BaseController;
use App\Validators\Requests\ContactMessageRequest;

/**
 * Contact Form Controller
 */
class ContactController extends BaseController
{
    private \App\Services\ContactService $contactService;

    public function __construct(\App\Services\ContactService $contactService, ?\App\Contracts\LoggerInterface $logger = null) {
        parent::__construct(null, null, null, null, $logger);
        $this->contactService = $contactService;
    }

    /**
     * ارسال پیام تماس
     */
    public function send(): void
    {
        $this->validateCsrf();

        // 🛡️ MED-03 + 🛡️ FIX-S30-28 (R78): نام‌های هانی‌پات نباید با autofill مرورگر
        // یکی باشند — «user_name/address/confirm_email» را مرورگر برای کاربر واقعی
        // پر می‌کرد و پیامِ سالم با پاسخ کاذب «موفق» دور ریخته می‌شد. نام‌های
        // پسوند‌دار برای بات همچنان فریبنده‌اند ولی autofillشان نمی‌شناسد.
        $honeypots = ['contact_pref_x', 'delivery_note_x', 'fax_extension_x', 'referrer_code_x'];
        foreach ($honeypots as $field) {
            if (!empty($this->request->input($field))) {
                // لاگ آی‌پی بات
                $ip = $this->request->ip();
                $this->logger->warning('honeypot_triggered', ['ip' => $ip, 'field' => $field]);
                
                // بازگشت پاسخ موفق دروغین به بات‌ها
                $this->response->json([
                    'success' => true,
                    'message' => 'پیام شما با موفقیت ارسال شد. به زودی پاسخ خواهیم داد.'
                ]);
            }
        }

        $formRequest = new ContactMessageRequest($this->request->all());
        if (!$formRequest->validate()) {
            $errors = $formRequest->errors();
            $first = reset($errors);
            $firstError = is_array($first) ? reset($first) : $first;
            $this->response->json([
                'success' => false,
                'message' => $firstError ?: 'اطلاعات ورودی نامعتبر است',
                'errors'  => $errors,
            ], 422);
            return;
        }
        $validated = $formRequest->safeValidated();
        $name    = str_value($validated['name'] ?? '');
        $subject = str_value($validated['subject'] ?? '');
        $email   = str_value($validated['email'] ?? '');
        $message = str_value($validated['message'] ?? '');

        $data = [
            'name' => $name,
            'email' => $email,
            'subject' => $subject,
            'message' => $message,
            // 🛡️ FIX-S30-10 (R75): IP و UA سمت سرور برای صندوق ادمین و ردیابی اسپم
            'ip_address' => str_value($this->request->ip()),
            'user_agent' => mb_substr(str_value($this->request->header('User-Agent') ?? ''), 0, 500),
            'website' => $this->request->input('website'),
            'captcha_token' => $this->request->input('captcha_token'),
            'captcha_response' => $this->request->input('captcha_response'),
        ];

        $result = $this->contactService->sendMessage($data);

        if (!$result['success']) {
            $statusCode = int_value($result['status_code'] ?? 422);
            $this->response->json(['success' => false, 'message' => $result['message'], 'errors' => $result['errors'] ?? []], $statusCode);
            return;
        }

        $this->response->json(['success' => true, 'message' => $result['message']]);
    }
}