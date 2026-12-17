<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use KHQR\BakongKHQR;

/** Asks the Bakong Open API whether a KHQR code was really paid. */
class BakongService
{
    /**
     * The payment for this QR (by its MD5), or null when it is not paid, the token is not set
     * or Bakong can't be reached. "null" means "not confirmed yet", never "refused".
     */
    public function findPayment(string $md5): ?array
    {
        $token = (string) config('services.bakong.token');
        if ($token === '') {
            return null; // demo: no token, so nothing can be confirmed
        }

        try {
            $answer = (new BakongKHQR($token))->checkTransactionByMD5($md5);
        } catch (\Throwable $e) {
            Log::warning('Bakong could not be reached: ' . $e->getMessage());

            return null;
        }

        return ($answer['responseCode'] ?? null) === 0 && ! empty($answer['data']) ? (array) $answer['data'] : null;
    }

    /**
     * Is this payment the right amount, in dollars, and paid to OUR account?
     * The QR is made in the browser, so without the account check somebody could pay themselves.
     */
    public function matches(?array $payment, float $amount): bool
    {
        if (! $payment) {
            return false;
        }

        $account = (string) config('services.bakong.account_id');
        $problem = match (true) {
            $account === ''                                                   => 'BAKONG_ACCOUNT_ID is not set',
            strcasecmp((string) ($payment['toAccountId'] ?? ''), $account) !== 0 => 'paid to another account',
            strtoupper((string) ($payment['currency'] ?? '')) !== 'USD'          => 'not in USD',
            abs((float) ($payment['amount'] ?? 0) - $amount) >= 0.01             => 'wrong amount',
            default                                                           => null,
        };

        if ($problem) {
            Log::warning("Bakong payment not accepted: {$problem}", [
                'expected' => $amount, 'amount' => $payment['amount'] ?? null, 'currency' => $payment['currency'] ?? null,
            ]);
        }

        return $problem === null;
    }
}
