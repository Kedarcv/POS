<?php

declare(strict_types=1);

namespace App\Libraries;

use Throwable;

/**
 * The Messages page still calls this. Messages go out on WhatsApp.
 */
class Sms_lib
{
    public function sendSMS(string $phone, string $message): bool
    {
        if ($phone === '' || $message === '') {
            return false;
        }

        try {
            service('whatsapp')->text($phone, $message);

            return true;
        } catch (Throwable $e) {
            log_message('error', '[WhatsApp] ' . $e->getMessage());

            return false;
        }
    }
}
