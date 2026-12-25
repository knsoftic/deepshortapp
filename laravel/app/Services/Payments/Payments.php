<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Models\User;
use App\Services\Subscriptions;
use Illuminate\Support\Facades\DB;

/** Turns a confirmed payment into an active plan, exactly once. */
class Payments
{
    public static function markPaid(Payment $payment, ?User $reviewer = null, array $extra = []): Payment
    {
        return DB::transaction(function () use ($payment, $reviewer, $extra) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'paid') {
                return $locked; // second callback or double click: nothing more to do
            }

            $plan = $locked->plan;
            $subscription = $locked->purpose !== 'device_transfer' && $plan && ! $plan->is_free
                ? Subscriptions::grant($locked->user, $plan, 'Payment '.$locked->reference)
                : null;

            $locked->update($extra + [
                'status' => 'paid',
                'paid_at' => now(),
                'subscription_id' => $subscription?->id,
                'reviewed_by' => $reviewer?->id,
                'reviewed_at' => $reviewer ? now() : null,
            ]);

            if ($locked->purpose === 'device_transfer') {
                \App\Services\DeviceTransfer::complete($locked);
            } elseif ($locked->user) {
                \App\Services\Push\Notices::toUser($locked->user, 'payment', 'Payment approved',
                    $subscription ? "{$locked->plan_name} plan is active until {$subscription->ends_at->format('d M Y')}. Enjoy!" : 'Thank you, your payment was received.', route('account', [], false));
            }

            if ($reviewer === null) {
                \App\Services\Push\AdminAlerts::send('payment', 'Paid: Rs '.number_format($locked->amount), ($locked->user?->name ?? 'User').' · '.$locked->plan_name.' · '.$locked->channelLabel(), route('admin.payments.show', $locked, false));
            }

            return $locked;
        });
    }

    /** Only open payments can be rejected; a paid one stays paid. */
    public static function reject(Payment $payment, string $status, ?User $reviewer = null, ?string $note = null, array $extra = []): bool
    {
        return DB::transaction(function () use ($payment, $status, $reviewer, $note, $extra) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->isFinal()) {
                return false;
            }

            $locked->update($extra + [
                'status' => $status,
                'admin_note' => $note ?? $locked->admin_note,
                'reviewed_by' => $reviewer?->id,
                'reviewed_at' => $reviewer ? now() : null,
            ]);

            if ($reviewer !== null && $locked->user) {
                \App\Services\Push\Notices::toUser($locked->user, 'payment', 'Payment not approved',
                    $note ?: 'Please check your payment details and try again, or message us in chat.', route('payments.show', $locked, false));
            }

            return true;
        });
    }
}
