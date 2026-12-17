<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\BillFeedback;
use App\Models\Setting;

/** What the receipt shows (outlet settings, permission settings.printer). One place, so paper, preview and ESC/POS agree. */
class ReceiptOptions
{
    public const CHECKS = ['logo', 'address', 'contact', 'cashier', 'table', 'tax', 'wifi', 'qr'];

    /** The eight checks as booleans. */
    public static function checks(): array
    {
        return collect(self::CHECKS)->mapWithKeys(fn ($c) => [$c => (bool) Setting::get("receipt_$c")])->all();
    }

    /** The Wi-Fi name and password, only while the check is on and a network is set: they leave the server with a receipt or the printer preview and nowhere else. */
    public static function wifi(): ?array
    {
        return Setting::get('receipt_wifi') && filled(Setting::get('wifi_name')) ? ['name' => Setting::get('wifi_name'), 'password' => (string) Setting::get('wifi_password')] : null;
    }

    /** For the receipt of one bill: the checks, the Wi-Fi when on, and the bill's feedback link when on and the bill is still paid (split receipts share it). */
    public static function forReceipt(Bill $bill): array
    {
        $checks = self::checks();

        return [
            'logo' => $checks['logo'], 'address' => $checks['address'], 'contact' => $checks['contact'], 'cashier' => $checks['cashier'], 'table' => $checks['table'], 'tax' => $checks['tax'],
            'wifi' => self::wifi(),
            'feedback_url' => $checks['qr'] && $bill->status === 'paid' ? BillFeedback::forBill($bill)->url() : null,
        ];
    }
}
