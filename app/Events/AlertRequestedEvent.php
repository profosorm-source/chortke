<?php

declare(strict_types=1);

namespace App\Events;

use Core\Event;

class AlertRequestedEvent extends Event
{
    /** @var array<string, mixed> */
    public array $alert;

    /**
     * 🛡️ FIX-S31-30d (بازبینی T31 — FIX-S31-RVA): حامل نتیجهٔ پردازشِ رویداد.
     * AlertDispatcher::dispatch نمونهٔ خودِ AlertDispatcher را می‌سازد و
     * AlertRequestListener از کانتینر «نمونهٔ دیگری» می‌گیرد — نتیجهٔ
     * instance-local (lastDispatchResult) در سیم‌کشی واقعی هرگز دیده نمی‌شد و
     * dispatch همیشه true برمی‌گرداند. شیءِ رویداد بین dispatch و listener
     * مشترک است، پس نتیجه باید روی خودِ رویداد جابه‌جا شود.
     *
     * @var array{sent: bool, reason: string, alert_id: int|null}|null
     */
    private ?array $dispatchResult = null;

    /**
     * @param array<string, mixed> $alert
     */
    public function __construct(array $alert) {
        parent::__construct($alert);
        $this->alert = $alert;
    }

    /** @param array{sent: bool, reason: string, alert_id: int|null} $result */
    public function setDispatchResult(array $result): void
    {
        $this->dispatchResult = $result;
    }

    /** @return array{sent: bool, reason: string, alert_id: int|null}|null */
    public function getDispatchResult(): ?array
    {
        return $this->dispatchResult;
    }
}
