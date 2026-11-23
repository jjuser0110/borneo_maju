<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Spatie\Browsershot\Browsershot;
use Illuminate\Http\Request;
use App\Models\Order;
use App\Models\PointHistory;
use App\Models\OrderDetail;
use App\Models\User;
use App\Models\Cost;
use Bouncer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use App\Models\RunningNumber;
use Carbon\Carbon;
use App\Models\Bank;
use App\Models\BankLog;
use App\Models\BankSetting;
use App\Models\Stock;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $date_from = $request->date_from
            ? Carbon::parse($request->date_from)->startOfDay()
            : Carbon::now()->startOfDay();

        $date_to = $request->date_to
            ? Carbon::parse($request->date_to)->endOfDay()
            : Carbon::now()->endOfDay();

        $loginUser = Auth::user();
        if($loginUser->role_id!=3){
            if($request->user_id > 0) {
                $order = Order::where('user_id', $request->user_id)->whereBetween('order_datetime', [$date_from, $date_to])->get();
            } else {
                $order = Order::whereBetween('order_datetime', [$date_from, $date_to])->get();
            }
        }else{
            $order = Order::where('user_id', $loginUser->id)->whereBetween('order_datetime', [$date_from, $date_to])->get();
        }
        $agent = User::where('role_id', 3)->get();

        return view('order.index', [
            'order'    => $order,
            'agent'    => $agent,
            'user_id' => $request->user_id,
            'date_from' => $date_from->format('Y-m-d'),
            'date_to'   => $date_to->format('Y-m-d'),
        ]);
    }

    public function pending(Request $request)
    {
        $loginUser = Auth::user();
        $pending = true;

        // Order no starts with the agent username, so filter by its prefix.
        // The chosen filter is remembered in session so it survives handling an order.
        $prefixes = Order::PENDING_PREFIXES;
        if ($request->has('prefix')) {
            $prefix = in_array($request->prefix, $prefixes, true) ? $request->prefix : null;
            session(['pending_prefix' => $prefix]);
        } else {
            $prefix = session('pending_prefix');
            $prefix = in_array($prefix, $prefixes, true) ? $prefix : null;
        }

        $allPending = Order::with(['user', 'bank'])
            ->whereIn('status', ["pending", "processing"])
            ->get();

        $prefixCounts = ['all' => $allPending->count()];
        foreach ($prefixes as $p) {
            $prefixCounts[$p] = $allPending->filter(fn ($o) => str_starts_with((string) $o->order_no, $p))->count();
        }

        $order = $prefix
            ? $allPending->filter(fn ($o) => str_starts_with((string) $o->order_no, $prefix))->values()
            : $allPending;

        $orderByBank = $order->groupBy('bank_id')
            ->map(function ($group) {
                return [
                    'bank_id' => $group->first()->bank_id,
                    'bank_name' => $group->first()->bank?->bank_name ?? '-',
                    'total_idr_amount' => $group->sum('idr_amount')
                ];
            });
        return view('order.pending')
            ->with('order', $order)
            ->with('pending', $pending)
            ->with('orderByBank', $orderByBank)
            ->with('prefixes', $prefixes)
            ->with('prefix', $prefix)
            ->with('prefixCounts', $prefixCounts);
    }

    public function view(Request $request, Order $order)
    {
        $loginUser = Auth::user();
        if ($order->status == 'pending') {
            $order->update(['status'=>'processing']);
        }
        $bankSettings = BankSetting::where('is_active', 1)
            ->orderBy('position', 'ASC')
            ->get();
        $cost = Cost::all();

        return view('order.view')->with('order',$order)->with('bankSettings', $bankSettings)->with('cost', $cost);
    }

    public function view_details(Request $request, Order $order)
    {
        $loginUser = Auth::user();
        abort_if($loginUser->role_id == 3 && (int) $order->user_id !== (int) $loginUser->id, 403);
        $view = true;

        $order->load(['stock_logs', 'profit']);

        $bankSettings = BankSetting::where('is_active', 1)
            ->orderBy('position', 'ASC')
            ->get();
        $cost = Cost::all();

        return view('order.view')->with('order',$order)->with('bankSettings', $bankSettings)->with('cost', $cost)->with('view', $view);
    }

    public function create()
    {
        $loginUser = Auth::user();
        $year = Carbon::now()->format('y');
        $month = Carbon::now()->month;

        $check = RunningNumber::where('name', 'order')->where('code', $loginUser->username)
            ->where('year', $year)
            ->where('month', $month)
            ->first();

        if (!$check) {
            $check = RunningNumber::create([
                'code' => $loginUser->username,
                'name' => 'order',
                'year' => $year,
                'month' => $month,
                'no_of_digit_behind' => 4,
                'running_no' => 1,
            ]);
        }

        $order_no = $check->code .
            $check->year .
            sprintf('%02d', $check->month) .
            sprintf('%0' . $check->no_of_digit_behind . 'd', $check->running_no);

        $bank = Bank::all();
        return view('order.create', [
            'order_no' => $order_no,
            'code' => $check->code,
            'year' => $check->year,
            'month' => $check->month,
            'bank' => $bank,
        ]);
    }

    public function store(Request $request)
    {
        $loginUser = Auth::user();

        $existingOrder = Order::where('order_no', $request->order_no)->first();
        if ($existingOrder) {
            return redirect()->route('order.index')->withError('This order has already been submitted.');
        }

        $idr_max = Auth::user()->idr_rate;
        $idr_limit = Auth::user()->idr_limit ?? 0;
        $idr_min = $idr_max - $idr_limit;

        $request->validate([
            'order_no'        => 'required|string|max:100',
            'myr_amount'      => 'required|numeric|min:0|max:' . (Auth::user()->limit ?? 5000),
            'idr_rate'        => 'required|numeric|min:' . $idr_min . '|max:' . $idr_max,
            'idr_amount'      => 'required|numeric|min:0',
            'processing_fees' => 'required|numeric|min:' . (Auth::user()->processing_fees ?? 0),
            'bank_id'         => 'nullable|exists:banks,id',
            'order_datetime'  => 'nullable|date',
        ]);

        // Order numbers always start with the creator's own username.
        if (!str_starts_with((string) $request->order_no, (string) $loginUser->username)) {
            return redirect()->back()->withErrors('Invalid order number.')->withInput();
        }

        // IDR amount must match MYR x rate (allow 1 sen of rounding).
        if (!$this->idrAmountMatches($request)) {
            return redirect()->back()->withErrors('IDR amount does not match MYR amount x IDR rate.')->withInput();
        }

        return DB::transaction(function () use ($request) {
            $loginUser = User::lockForUpdate()->find(Auth::id());

            if ($loginUser->point < $request->myr_amount) {
                return redirect()->back()->withError('Insufficient point balance.');
            }

            if (Order::where('order_no', $request->order_no)->exists()) {
                return redirect()->route('order.index')->withError('This order has already been submitted.');
            }

            $total_amount = round($request->myr_amount + $request->processing_fees, 2);

            // Only form fields the agent is allowed to set; status, owner and totals are decided here.
            $order = Order::create(array_merge($this->orderFormFields($request), [
                'order_no'     => $request->order_no,
                'user_id'      => $loginUser->id,
                'total_amount' => $total_amount,
                'my_idr_rate'  => $loginUser->idr_rate,
                'status'       => 'pending',
            ]));

            $check = RunningNumber::where('name', 'order')
                ->where('code', $loginUser->username)
                ->where('year', $request->year)
                ->where('month', $request->month)
                ->first();

            if ($check) {
                $check->increment('running_no');
            }

            $point_before = $loginUser->point;
            $point_after = round($point_before - $request->myr_amount, 2);

            PointHistory::create([
                'agent_id' => $loginUser->id,
                'point_before' => $point_before,
                'point' => $request->myr_amount,
                'point_after' => $point_after,
                'description' => 'Order ' . $order->order_no
            ]);

            $loginUser->update(['point' => $point_after]);

            $idrAmount   = $order->idr_amount;
            $orderTotal  = $order->total_amount;

            // Start from order owner
            $currentUser = $order->user;
            $amount_received = 0;

            while ($currentUser) {
                if($currentUser->role_id == 1){
                    // Admin does not get commission
                    break;
                }
                $myrAmount = round($idrAmount / $currentUser->idr_rate, 2);
                $totalAmount = round($myrAmount + $currentUser->processing_fees, 2);
                $profit = round($orderTotal - $totalAmount, 2);

                $order_details = OrderDetail::create([
                    'order_id'         => $order->id,
                    'user_id'          => $currentUser->id,
                    'idr_amount'       => $idrAmount,
                    'idr_rate'         => $currentUser->idr_rate,
                    'myr_amount'       => $myrAmount,
                    'processing_fees'  => $currentUser->processing_fees,
                    'total_amount'     => $totalAmount,
                    'upline'           => $currentUser->upline,
                    'do_up'            => $totalAmount,
                    'profit'           => $profit,
                ]);

                // Move up
                $orderTotal = $totalAmount;
                $currentUser = $currentUser->uplineUser;

                if($currentUser && $currentUser->role_id != 1){
                    $myrAmount2 = round($idrAmount / $currentUser->idr_rate, 2);
                    $totalAmount2 = round($myrAmount2 + $currentUser->processing_fees, 2);
                    $order_details->update([
                        'agent_do_up' => $totalAmount2,
                    ]);
                } else {
                    $amount_received = $order_details->do_up;
                }
            }

            return redirect()->route('order.index')->withSuccess('Data saved');
        });
    }

    public function edit(Order $order)
    {
        abort_if((int) $order->user_id !== (int) Auth::id(), 403);

        $bank = Bank::all();
        return view('order.create', [
            'order' => $order,
            'bank' => $bank,
        ]);
    }

    public function update(Request $request, Order $order)
    {
        if($order->status != 'pending'){
            return redirect()->route('order.index')->withError('Only pending order can be updated');
        }

        $loginUser = Auth::user();
        if ($loginUser->id !== $order->user_id) {
            return redirect()->route('order.index')->withError('Only the creator can edit this order.');
        }

        $idr_max = $loginUser->idr_rate;
        $idr_limit = $loginUser->idr_limit ?? 0;
        $idr_min = $idr_max - $idr_limit;

        $request->validate([
            'myr_amount'      => 'required|numeric|min:0|max:' . ($loginUser->limit ?? 5000),
            'idr_rate'        => 'required|numeric|min:' . $idr_min . '|max:' . $idr_max,
            'idr_amount'      => 'required|numeric|min:0',
            'processing_fees' => 'required|numeric|min:' . ($loginUser->processing_fees ?? 0),
            'bank_id'         => 'nullable|exists:banks,id',
            'order_datetime'  => 'nullable|date',
        ]);

        if (!$this->idrAmountMatches($request)) {
            return redirect()->back()->withErrors('IDR amount does not match MYR amount x IDR rate.')->withInput();
        }

        try{
            return DB::transaction(function () use ($request, $order) {
                $loginUser = User::lockForUpdate()->find(Auth::id());

                $point_before = $loginUser->point;
                $total_amount = round($request->myr_amount + $request->processing_fees, 2);

                $old_myr_amount = $order->myr_amount;
                $new_myr_amount = $request->myr_amount;
                $adjustment = round($old_myr_amount - $new_myr_amount, 2);

                // Validate sufficient points if amount is being increased ($adjustment is negative)
                if ($adjustment < 0 && $point_before < abs($adjustment)) {
                    throw new \Exception('Insufficient point balance for the increased amount.');
                }

                $point_after = round($point_before + $adjustment, 2);

                $order = Order::lockForUpdate()->find($order->id);
                if ($order->status != 'pending') {
                    throw new \Exception('Only pending order can be updated');
                }
                $order->update(array_merge($this->orderFormFields($request), [
                    'total_amount' => $total_amount,
                ]));

                PointHistory::create([
                    'agent_id' => $loginUser->id,
                    'point_before' => $point_before,
                    'point' => $adjustment,
                    'point_after' => $point_after,
                    'description' => 'Update Order '.$order->order_no
                ]);

                $loginUser->update(['point' => $point_after]);

                // Recalculate all existing OrderDetail records
                $this->updateOrderDetails($order->fresh());

                return redirect()->route('order.index')->withSuccess('Data updated');
            });
        }catch (\Exception $e) {
            return back()->withErrors($e->getMessage());
        }
    }

    public function updateOrderDetails(Order $order)
    {
        $idrAmount   = $order->idr_amount;
        $orderTotal  = $order->total_amount;

        foreach ($order->details as $order_detail) {

            $currentUser = $order_detail->user;

             if (!$currentUser) {
                continue;
            }


            $idr_rate = $order_detail->idr_rate;
            $processing_fees = $order_detail->processing_fees;
            $myrAmount = round($idrAmount / $idr_rate, 2);
            $totalAmount = round($myrAmount + $processing_fees, 2);
            $profit = round($orderTotal - $totalAmount, 2);


            $order_detail->update([
                'idr_amount'       => $idrAmount,
                'idr_rate'         => $idr_rate,
                'myr_amount'       => $myrAmount,
                'processing_fees'  => $processing_fees,
                'total_amount'     => $totalAmount,
                'upline'           => $currentUser->upline,
                'do_up'            => $totalAmount,
                'profit'           => $profit,
            ]);

            $orderTotal = $totalAmount;
            $nextUser = $currentUser->uplineUser;

            if ($nextUser && $nextUser->role_id != 1) {
                $next_order_detail = $order->details()
                    ->where('user_id', $nextUser->id)
                    ->first();

                if ($next_order_detail) {
                    $myrAmount2 = round($idrAmount / $next_order_detail->idr_rate, 2);
                    $totalAmount2 = round($myrAmount2 + $next_order_detail->processing_fees, 2);
                    $order_detail->update([
                        'agent_do_up' => $totalAmount2,
                    ]);
                }
            }
        }

        return 'done';
    }

    public function destroy(Order $order)
    {
        $loginUser = Auth::user();
        if ($loginUser->id !== $order->user_id) {
            return redirect()->route('order.index')->withError('Only the creator can delete this order.');
        }

        if($order->status != 'pending'){
            return redirect()->route('order.index')->withError('Only pending order can be deleted');
        }

        return DB::transaction(function () use ($order, $loginUser) {
            // Re-check under lock so two clicks can't refund twice.
            $order = Order::lockForUpdate()->find($order->id);
            if (!$order || $order->status != 'pending') {
                return redirect()->route('order.index')->withError('Only pending order can be deleted');
            }
            $loginUser = User::lockForUpdate()->find($loginUser->id);

            $point_before = $loginUser->point;
            $refund_amount = $order->myr_amount;
            $point_after = round($point_before + $refund_amount, 2);

            PointHistory::create([
                'agent_id' => $loginUser->id,
                'point_before' => $point_before,
                'point' => $refund_amount,
                'point_after' => $point_after,
                'description' => 'Delete Order ' . $order->order_no . ' (Refunded)'
            ]);

            $loginUser->update(['point' => $point_after]);

            $order->details()->delete();

            $order->delete();

            return redirect()->route('order.index')->withSuccess('Order deleted and points refunded.');
        });
    }

    public function pending_update(Request $request, Order $order)
    {
        $request->validate([
            'status'                => 'nullable|in:pending,processing,completed,cancelled',
            'bank_setting_id'       => 'nullable|exists:bank_settings,id',
            'idr_cost_for_transfer' => 'nullable|numeric|min:0',
            'remarks'               => 'nullable|string|max:1000',
            'receipt'               => 'nullable|file|max:10240|mimes:' . implode(',', self::ALLOWED_UPLOAD_EXTENSIONS),
        ]);

        if ($request->has('status')) {
            if ($order->status === 'completed') {
                return redirect()->route('order.edit', $order)->withErrors('Order is completed.');
            }

            if ($order->status === 'cancelled') {
                return redirect()->route('order.edit', $order)->withErrors('Order is cancelled.');
            }
        }

        if ($request->status == 'completed') {

            try {
                DB::transaction(function () use ($request, $order) {
                    // if ($order->stock_logs()->exists()) {
                    //     throw new \Exception('Order stock already processed.');
                    // }
                    // if ($order->details()->exists()) {
                    //     throw new \Exception('Order commission already processed.');
                    // }
                    $this->processCompletedOrder($request, $order);
                });
            } catch (\Exception $e) {
                return back()->withErrors($e->getMessage());
            }

        } elseif ($request->status == 'cancelled') {

            try {
                DB::transaction(function () use ($request, $order) {
                    // Re-check under lock so the same order can't be refunded twice.
                    $order = Order::lockForUpdate()->find($order->id);
                    if (in_array($order->status, ['completed', 'cancelled'], true)) {
                        throw new \Exception('Order is already ' . $order->status . '.');
                    }

                    // Update order
                    $order->update([
                        'status'          => $request->status,
                        'status_at'       => now(),
                        'status_by_id'    => Auth::id(),
                        'bank_setting_id' => null,
                        'remarks'         => $request->remarks,
                    ]);

                    // Receipt upload
                    if ($request->hasFile('receipt')) {
                        $upload = $this->upload($request->receipt, 'receipt', $order->id);

                        $order->file_attachments()->create([
                            'file_name' => $upload['file_name'],
                            'file_path' => $upload['file_path'],
                            'file_type' => $upload['file_type'],
                        ]);
                    }

                    $user = User::lockForUpdate()->find($order->user_id);
                    $point_before = $user->point;
                    $refund_amount = $order->myr_amount;
                    $point_after = round($point_before + $refund_amount, 2);

                    PointHistory::create([
                        'agent_id' => $user->id,
                        'point_before' => $point_before,
                        'point' => $refund_amount,
                        'point_after' => $point_after,
                        'description' => 'Cancel Order ' . $order->order_no . ' (Refunded)'
                    ]);

                    $user->update(['point' => $point_after]);

                    $order->details()->delete();
                });
            } catch (\Exception $e) {
                return back()->withErrors($e->getMessage());
            }
        } else {

            // Update order
            $data = $request->only(['status', 'remarks', 'bank_setting_id', 'idr_cost_for_transfer']);
            if ($request->status) {
                $data['status_at']    = now();
                $data['status_by_id'] = Auth::id();
            }

            $order->update($data);

            // Receipt upload
            if ($request->hasFile('receipt')) {
                $upload = $this->upload($request->receipt, 'receipt', $order->id);

                $order->file_attachments()->create([
                    'file_name' => $upload['file_name'],
                    'file_path' => $upload['file_path'],
                    'file_type' => $upload['file_type'],
                ]);
            }
        }

        return redirect()->route('order.view_details', $order)->withSuccess('Data updated');
    }

    private function processCompletedOrder($request, $order, bool $revertingCancelled = false)
    {
        $order = Order::lockForUpdate()->find($order->id);
        // Normal flow: only pending/processing orders can be completed.
        // Admin revert flow: only a cancelled order can be completed.
        $blocked = $revertingCancelled
            ? $order->status !== 'cancelled'
            : in_array($order->status, ['completed', 'cancelled'], true);
        if ($blocked) {
            throw new \Exception('Order is already ' . $order->status . '.');
        }

        $bank_setting = BankSetting::lockForUpdate()->findOrFail($request->bank_setting_id);

        if ($bank_setting->amount < $order->idr_amount) {
            throw new \Exception('Amount in selected bank is less than order amount.');
        }

        // Update order
        $order->update([
            'status'          => $request->status,
            'status_at'       => now(),
            'status_by_id'    => Auth::id(),
            'bank_setting_id' => $request->bank_setting_id,
            'remarks'         => $request->remarks,
            'idr_cost_for_transfer'         => $request->idr_cost_for_transfer,
        ]);

        // Receipt upload
        if ($request->hasFile('receipt')) {
            $upload = $this->upload($request->receipt, 'receipt', $order->id);

            $order->file_attachments()->create([
                'file_name' => $upload['file_name'],
                'file_path' => $upload['file_path'],
                'file_type' => $upload['file_type'],
            ]);
        }

        $idrAmount   = $order->idr_amount;
        $orderTotal  = $order->total_amount;

        // Start from order owner
        // $currentUser = $order->user;
        // $amount_received = 0;

        // while ($currentUser) {
        //     if($currentUser->role_id == 1){
        //         // Admin does not get commission
        //         break;
        //     }
        //     $myrAmount = round($idrAmount / $currentUser->idr_rate, 2);
        //     $totalAmount = round($myrAmount + $currentUser->processing_fees, 2);
        //     $profit = round($orderTotal - $totalAmount, 2);

        //     $order_details = OrderDetail::create([
        //         'order_id'         => $order->id,
        //         'user_id'          => $currentUser->id,
        //         'idr_amount'       => $idrAmount,
        //         'idr_rate'         => $currentUser->idr_rate,
        //         'myr_amount'       => $myrAmount,
        //         'processing_fees'  => $currentUser->processing_fees,
        //         'total_amount'     => $totalAmount,
        //         'upline'           => $currentUser->upline,
        //         'do_up'            => $totalAmount,
        //         'profit'           => $profit,
        //     ]);

        //     // Move up
        //     $orderTotal = $totalAmount;
        //     $currentUser = $currentUser->uplineUser;

        //     if($currentUser && $currentUser->role_id != 1){
        //         $myrAmount2 = round($idrAmount / $currentUser->idr_rate, 2);
        //         $totalAmount2 = round($myrAmount2 + $currentUser->processing_fees, 2);
        //         $order_details->update([
        //             'agent_do_up' => $totalAmount2,
        //         ]);
        //     } else {
        //         $amount_received = $order_details->do_up;
        //     }
        // }

        $transferCost = $request->idr_cost_for_transfer ?? 0;
        $qty_needed = $idrAmount + $transferCost;

        $totalDeducted = 0;
        while ($qty_needed > 0) {
            $stock = Stock::where('bank_setting_id', $bank_setting->id)
                ->where('idr_balance', '>', 0)
                ->orderBy('idr_rate', 'ASC')
                ->lockForUpdate()
                ->first();

            if (!$stock) {
                $take = $qty_needed;

                $totalDeducted += $take;
                break;
            }

            $take = min($qty_needed, $stock->idr_balance);

            $stock->stock_logs()->create([
                'bank_setting_id' => $bank_setting->id,
                'order_id'        => $order->id,
                'idr_amount'      => $take,
                'stock_idr_rate'  => $stock->idr_rate,
                'capital_used'    => round($take / $stock->idr_rate, 2),
            ]);

            $stock->update([
                'idr_balance' => $stock->idr_balance - $take,
            ]);

            $totalDeducted += $take;
            $qty_needed -= $take;
        }

        $amount       = (float) $totalDeducted;
        $prev_amount  = (float) $bank_setting->amount;
        $after_amount = round($prev_amount - $amount, 2);

        $type = 'stock_out';

        $bank_setting->bank_logs()->create([
            'bank_setting_id' => $bank_setting->id,
            'order_id'        => $order->id,
            'type'            => $type,
            'remarks'         => 'Order ' . $order->order_no,
            'prev_amount'     => $prev_amount,
            'amount'          => abs($amount),
            'after_amount'    => $after_amount,
        ]);

        $bank_setting->update([
            'amount' => $after_amount,
        ]);

        $capital_used = $order->stock_logs()->sum('capital_used');
        $amount_received = OrderDetail::where('order_id', $order->id)->orderBy('id', 'desc')->first()->do_up ?? 0;
        $profit = round($amount_received - $capital_used, 2);
        $order->profit()->create([
            'amount_received' => $amount_received,
            'capital_used'    => $capital_used,
            'profit'          => $profit,
        ]);
    }

    public function revert_status(Request $request, Order $order)
    {
        // Admin only (also enforced by the role:1 route middleware)
        if ((int) Auth::user()->role_id !== 1) {
            abort(403, 'Access denied');
        }

        $request->validate([
            'status'                => 'required|in:completed,pending',
            'bank_setting_id'       => 'required_if:status,completed|nullable|exists:bank_settings,id',
            'idr_cost_for_transfer' => 'nullable|numeric|min:0',
            'remarks'               => 'nullable|string|max:1000',
            'receipt'               => 'nullable|file|max:10240|mimes:' . implode(',', self::ALLOWED_UPLOAD_EXTENSIONS),
        ]);

        if ($order->status == 'cancelled' && $request->status == 'completed') {
            try {
                DB::transaction(function () use ($request, $order) {
                    // Re-check under lock so the same order can't be reverted twice.
                    $order = Order::lockForUpdate()->find($order->id);
                    if ($order->status !== 'cancelled') {
                        throw new \Exception('Order is no longer cancelled.');
                    }

                    // Deduct refunded points
                    $user = User::lockForUpdate()->find($order->user_id);
                    $point_before = $user->point;
                    $revert_amount = $order->myr_amount;

                    // Ensure user has enough points before re-deducting
                    if ($point_before < $revert_amount) {
                        throw new \Exception('User has insufficient points balance to revert this cancelled order (points may have already been spent).');
                    }

                    $point_after = round($point_before - $revert_amount, 2);

                    PointHistory::create([
                        'agent_id' => $user->id,
                        'point_before' => $point_before,
                        'point' => $revert_amount,
                        'point_after' => $point_after,
                        'description' => 'Order ' . $order->order_no . ' (Cancelled to Completed)'
                    ]);

                    $user->update(['point' => $point_after]);

                    // Run the normal completed process
                    if ($order->stock_logs()->exists()) {
                        throw new \Exception('Order stock already processed.');
                    }
                    if ($order->details()->exists()) {
                        throw new \Exception('Order commission already processed.');
                    }

                    $order->details()->withTrashed()->restore();

                    $this->processCompletedOrder($request, $order, true);

                });
            } catch (\Exception $e) {
                return back()->withErrors($e->getMessage());
            }

            return redirect()->route('order.view_details', $order)->withSuccess('Data updated');

        } elseif ($order->status == 'completed' && $request->status == 'pending') {
            try {
                DB::transaction(function () use ($request, $order) {

                    /*
                    |--------------------------------------------------------------------------
                    | 1. Restore STOCK
                    |--------------------------------------------------------------------------
                    */
                    foreach ($order->stock_logs as $log) {
                        $stock = Stock::lockForUpdate()->find($log->stock_id);
                        if ($stock) {
                            $stock->increment('idr_balance', $log->idr_amount);
                        }
                        $log->delete();
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | 2. Restore BANK
                    |--------------------------------------------------------------------------
                    */
                    $bankLog = BankLog::where('bank_setting_id', $order->bank_setting_id)
                        ->where('type', 'stock_out')
                        ->where('remarks', 'Order ' . $order->order_no)
                        ->lockForUpdate()
                        ->orderBy('id', 'desc')
                        ->first();

                    if ($bankLog) {
                        $bank = BankSetting::lockForUpdate()->find($bankLog->bank_setting_id);

                        if ($bank) {
                            $prev_amount  = $bank->amount;
                            $amount       = $bankLog->amount;
                            $after_amount = $prev_amount + $amount;

                            // Restore balance
                            $bank->update([
                                'amount' => $after_amount,
                            ]);

                            // Create reversal log
                            $bank->bank_logs()->create([
                                'bank_setting_id' => $bank->id,
                                'order_id'        => $order->id,
                                'type'            => 'stock_in',
                                'remarks'         => 'Reversal of log #' . $bankLog->id,
                                'prev_amount'     => $prev_amount,
                                'amount'          => $amount,
                                'after_amount'    => $after_amount,
                            ]);
                        }
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | 3. Remove COMMISSION (Order Details)
                    |--------------------------------------------------------------------------
                    */
                    //$order->details()->delete();

                    /*
                    |--------------------------------------------------------------------------
                    | 4. Remove PROFIT
                    |--------------------------------------------------------------------------
                    */
                    $order->profit()->delete();

                    /*
                    |--------------------------------------------------------------------------
                    | 5. Reset ORDER
                    |--------------------------------------------------------------------------
                    */
                    $order->update([
                        'status'          => 'pending',
                        'status_at'       => null,
                        'status_by_id'    => null,
                        'remarks'         => $request->remarks,
                    ]);
                });
            } catch (\Exception $e) {
                return back()->withErrors($e->getMessage());
            }

            return redirect()->route('order.view_details', $order)->withSuccess('Data updated');
        }

        return back()->withErrors('This order cannot be reverted from ' . $order->status . ' to ' . $request->status . '.');
    }

    /** Fields an order creator may set from the form. */
    private function orderFormFields(Request $request): array
    {
        return $request->only([
            'order_datetime', 'bank_id', 'account_no', 'fullname',
            'idr_rate', 'myr_amount', 'idr_amount', 'processing_fees', 'order_remarks',
        ]);
    }

    /** IDR amount must equal MYR x rate, give or take 1 sen of MYR rounding. */
    private function idrAmountMatches(Request $request): bool
    {
        $expected = (float) $request->myr_amount * (float) $request->idr_rate;
        $tolerance = (float) $request->idr_rate * 0.01 + 1;

        return abs((float) $request->idr_amount - $expected) <= $tolerance;
    }
}
