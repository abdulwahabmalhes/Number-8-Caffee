<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Table;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function checkout(Request $request)
    {
        $request->validate([
            'session_id' => 'required|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.special_instructions' => 'nullable|string|max:255',
            'table_id' => 'nullable|integer|exists:tables,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'order_type' => 'nullable|string',
            'payment_method' => 'nullable|string|in:cash,wallet,pay_at_cashier',
            'notes' => 'nullable|string|max:500',
            'coupon_code' => 'nullable|string|max:50',
            'redeem_loyalty' => 'nullable|boolean',
        ]);

        try {
            return DB::transaction(function () use ($request) {
            $totalAmount = 0;
            $unitPrices = [];
            // First pass to calculate total
            foreach ($request->items as $item) {
                $product = \App\Models\Product::find($item['product_id']);
                $itemBase = (float) ($product ? $product->price : 0);
                if (!empty($item['options'])) {
                    foreach ($item['options'] as $opt) {
                        $optId = is_array($opt) ? ($opt['id'] ?? null) : $opt;
                        if ($optId) {
                            $optModel = \App\Models\Option::find($optId);
                            if ($optModel) {
                                $itemBase += (float) $optModel->additional_price;
                            }
                        }
                    }
                }
                $totalAmount += $itemBase * $item['quantity'];
                for ($u = 0; $u < (int) $item['quantity']; $u++) {
                    $unitPrices[] = $itemBase;
                }
            }

            $vehicleId = null;
            if ($request->order_type === 'car' && $request->has('vehicle_details') && is_array($request->vehicle_details)) {
                try {
                    $vDetails = $request->vehicle_details;
                    $plateNumber = trim($vDetails['plate_number'] ?? '');
                    if (!empty($plateNumber)) {
                        $vehicle = \App\Models\Vehicle::firstOrCreate(
                            ['plate_number' => $plateNumber],
                            [
                                'plate_emirate' => $vDetails['plate_emirate'] ?? null,
                                'vehicle_type' => $vDetails['vehicle_type'] ?? null,
                                'vehicle_model' => $vDetails['vehicle_model'] ?? null,
                                'vehicle_color' => $vDetails['vehicle_color'] ?? null,
                            ]
                        );
                        $vehicleId = $vehicle->id;
                    }
                } catch (\Throwable $e) {
                    \Log::warning('OrderController: Vehicle record error: ' . $e->getMessage());
                }
            }

            // Determine branch_id and table_id
            // (ids already validated with exists:); fall back to the first real row, never a hard-coded 1
            $branchId = $request->branch_id ?? \App\Models\Branch::query()->value('id');
            $tableId = $request->order_type === 'table' ? ($request->table_id ?? \App\Models\Table::query()->value('id')) : null;

            // Determine customer_id from authenticated sanctum customer
            $customer = $request->user();
            $customerId = $customer ? $customer->id : null;

            $serviceFee = $request->order_type === 'table' ? 2.0 : 0.0;
            $discounts = app(\App\Services\Orders\OrderDiscounts::class)->calculate(
                $customer instanceof \App\Models\Customer ? $customer : null,
                round($totalAmount, 2), $unitPrices, $request->coupon_code, $request->boolean('redeem_loyalty')
            );

            $order = Order::create([
                'branch_id' => $branchId,
                'table_id' => $tableId,
                'vehicle_id' => $vehicleId,
                'customer_id' => $customerId,
                'order_type' => $request->order_type ?? 'table',
                'order_number' => Order::newNumber(),
                'status' => 'new',
                'payment_method' => $request->payment_method ?? 'cash',
                // Offline orders are collected at the counter. Online payments must go through
                // /payments/checkout so the provider confirms them; a client can no longer
                // mark an order "paid" just by sending a payment_method or reference.
                'payment_status' => 'pending',
                'notes' => $request->notes ?? null,
                'subtotal' => round($totalAmount, 2),
                'discount_amount' => $discounts['total'],
                'coupon_code' => $discounts['coupon_code'],
                'loyalty_discount' => $discounts['loyalty_discount'],
                'grand_total' => round($totalAmount - $discounts['total'] + $serviceFee, 2),
                'tax_amount' => 0,
                'session_id' => $request->session_id,
            ]);

            foreach ($request->items as $item) {
                $product = \App\Models\Product::find($item['product_id']);
                $itemBase = (float) ($product ? $product->price : 0);
                $optionsToAttach = [];
                if (!empty($item['options'])) {
                    foreach ($item['options'] as $opt) {
                        $optId = is_array($opt) ? ($opt['id'] ?? null) : $opt;
                        if ($optId) {
                            $optModel = \App\Models\Option::find($optId);
                            if ($optModel) {
                                $itemBase += (float) $optModel->additional_price;
                                $optionsToAttach[] = $optModel;
                            }
                        }
                    }
                }

                $orderItem = OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'quantity' => $item['quantity'],
                    'unit_price' => $itemBase,
                    'total_price' => $itemBase * $item['quantity'],
                    'special_instructions' => $item['special_instructions'] ?? null,
                ]);

                foreach ($optionsToAttach as $optModel) {
                    \App\Models\OrderItemOption::create([
                        'order_item_id' => $orderItem->id,
                        'option_id' => $optModel->id,
                        'price' => $optModel->additional_price,
                    ]);
                }
            }

            // Dispatch event for WebSockets
            try {
                event(new \App\Events\OrderCreated($order));
            } catch (\Exception $e) {
                // Ignore event broadcast error if Reverb is not configured/running
            }

            return response()->json([
                'success' => true,
                'message' => 'Order placed successfully',
                'order_number' => $order->order_number,
            ]);
        });
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Log::error('OrderController checkout error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'success' => false,
                'message' => 'تعذر إتمام الطلب في الوقت الحالي، يرجى المحاولة مرة أخرى.',
            ], 500);
        }
    }

    public function status($order_number)
    {
        $order = Order::with(['items.product', 'items.options.option', 'table', 'vehicle'])
            ->where('order_number', $order_number)
            ->first();

        if (!$order) {
            return response()->json(['success' => false, 'message' => 'Order not found'], 404);
        }

        $base = [
            'success' => true,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'payment_method' => $order->payment_method,
        ];

        // Order numbers are short and guessable: full details (items, vehicle, table)
        // and the receipt link go only to the customer who owns the order.
        $viewer = auth('sanctum')->user();
        if ($viewer instanceof \App\Models\Customer && (int) $order->customer_id === (int) $viewer->id) {
            $base['order'] = $order;
            if ($order->status !== 'payment_pending') {
                $base['receipt_url'] = \Illuminate\Support\Facades\URL::signedRoute('public.receipt', ['order_number' => ltrim($order->order_number, '#')]);
            }
        }

        return response()->json($base);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated'
            ], 401);
        }

        // Fetch orders for this customer (excluding unpaid abandoned checkouts)
        $orders = Order::with(['items.product', 'items.options.option', 'table', 'vehicle'])
            ->where('customer_id', $user->id)
            ->where('status', '!=', 'payment_pending')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'orders' => $orders
        ]);
    }
}
