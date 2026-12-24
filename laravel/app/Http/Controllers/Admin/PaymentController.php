<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Payments\HaoxPay;
use App\Services\Payments\Payments;
use App\Support\PaymentSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

/** Every deposit in one place: approve hand-sent payments, check gateway orders. */
class PaymentController extends Controller
{
    public const TABS = [
        'review' => 'Needs approval',
        'pending' => 'Not paid yet',
        'paid' => 'Paid',
        'closed' => 'Rejected / failed',
        'all' => 'All',
    ];

    public function index(Request $request): View
    {
        $tab = $request->query('tab');
        if (! isset(self::TABS[$tab])) {
            $tab = Payment::where('status', 'review')->exists() ? 'review' : 'all';
        }
        $search = trim((string) $request->query('q', ''));

        $payments = Payment::with(['user', 'plan'])
            ->when($tab === 'closed', fn ($q) => $q->whereIn('status', ['rejected', 'failed']))
            ->when(in_array($tab, ['review', 'pending', 'paid'], true), fn ($q) => $q->where('status', $tab))
            ->when($request->query('method'), fn ($q, $m) => $q->where('method', $m === 'gateway' ? 'gateway' : 'manual'))
            ->when($search !== '', function ($q) use ($search) {
                $digits = preg_replace('/\D/', '', $search);
                $q->where(function ($q) use ($search, $digits) {
                    $q->where('reference', 'like', '%'.addcslashes(strtoupper($search), '%_').'%')
                        ->orWhere('transaction_id', 'like', '%'.addcslashes(strtoupper($search), '%_').'%')
                        ->orWhereHas('user', fn ($u) => $u->where('name', 'like', '%'.addcslashes($search, '%_').'%')
                            ->when(strlen($digits) >= 4, fn ($u) => $u->orWhere('whatsapp', 'like', '%'.$digits.'%')));
                });
            })
            ->latest()
            ->paginate(30)
            ->withQueryString();

        $paid = Payment::where('status', 'paid');

        return view('admin.payments.index', [
            'payments' => $payments,
            'tab' => $tab,
            'search' => $search,
            'counts' => Payment::selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'stats' => [
                'today' => (clone $paid)->where('paid_at', '>=', now()->startOfDay())->sum('amount'),
                'month' => (clone $paid)->where('paid_at', '>=', now()->startOfMonth())->sum('amount'),
                'total' => (clone $paid)->sum('amount'),
            ],
        ]);
    }

    public function show(Payment $payment): View
    {
        return view('admin.payments.show', [
            'payment' => $payment->load(['user', 'plan', 'reviewer', 'subscription']),
            'duplicates' => $payment->duplicates(),
            'history' => Payment::where('user_id', $payment->user_id)->whereKeyNot($payment->id)->latest()->limit(8)->get(),
        ]);
    }

    public function approve(Request $request, Payment $payment): RedirectResponse
    {
        abort_if($payment->isFinal() && $payment->status !== 'failed', 422);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null;

        if ($payment->status === 'failed') {
            $payment->update(['status' => 'review']); // admin confirmed the money arrived after all
        }

        $payment = Payments::markPaid($payment, $request->user(), $note ? ['admin_note' => $note] : []);
        $sub = $payment->subscription;

        return back()->with('status', 'Approved. '.($sub ? "{$payment->plan_name} plan active until {$sub->ends_at->format('d M Y')}." : ''));
    }

    public function reject(Request $request, Payment $payment): RedirectResponse
    {
        $note = $request->validate(['note' => ['required', 'string', 'max:255']], ['note.required' => 'Write why it was rejected; the user sees this.'])['note'];

        if (! Payments::reject($payment, 'rejected', $request->user(), $note)) {
            return back()->withErrors(['note' => 'This payment is already closed.']);
        }

        return back()->with('status', 'Payment rejected.');
    }

    public function check(Payment $payment, HaoxPay $gateway): RedirectResponse
    {
        abort_unless($payment->isGateway(), 404);

        try {
            $status = $gateway->status($payment);
        } catch (RuntimeException $e) {
            return back()->withErrors(['check' => $e->getMessage()]);
        }

        $label = [0 => 'not paid yet', 1 => 'paid', 2 => 'failed'][$status['stat']] ?? 'unknown';

        return back()->with('status', "Gateway says: {$label}, Rs ".number_format($status['amount'] / 100, 2).'.');
    }
}
