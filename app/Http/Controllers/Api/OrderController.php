<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderHistoryResource;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductActualStock;
use App\Models\SemiCustomOuterProduct;
use App\Models\SemiCustomProduct;
use App\Models\SemiCustomLightJacketProduct;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $store_id = $request->store_id;
        $orders = Order::with([
                'orderItems',
                'orderItems.product',
            ])
            ->when($store_id, function ($query) use ($store_id) {
                return $query->where('store_id', $store_id);
            })
            ->when($request->status, function ($query) use ($request) {
                switch ($request->status) {
                    case 'waiting':
                        return $query->whereIn('status', [
                            config('enums.order_status.pending'),
                        ]);
                    case 'confirm order':
                        return $query->whereIn('status', [
                            config('enums.order_status.processing'),
                        ]);
                    case 'rejected':
                        return $query->whereIn('status', [
                            config('enums.order_status.rejected'),
                        ]);
                    default:
                        return $query->where('status', $request->status);
                }
            })
            ->when($request->date, function ($query) use ($request) {
                $date = Carbon::parse($request->date);
                return $query->whereDate('created_at', $date);
            })
            ->when($request->keyword, function ($query) use ($request) {
                // we can search through customer name, email, phone
                return $query->where(function ($query) use ($request) {
                    $query->where('id', 'like', "%$request->keyword%")
                        ->orWhere('order_number', 'like', "%$request->keyword%")
                        ->orWhereHas('customer', function ($query) use ($request) {
                            $query->where('full_name', 'like', "%$request->keyword%")
                                ->orWhere('email', 'like', "%$request->keyword%")
                                ->orWhere('phone', 'like', "%$request->keyword%");
                        });
                });
            })
            ->where('crew_fulfillment', false)
            ->offline()
            ->orderBy('created_at', 'desc')
            ->paginate(5);

        $data = [
            'data' => OrderHistoryResource::collection($orders),
            'current_page' => $orders->currentPage(),
            'last_page' => $orders->lastPage(),
            'per_page' => $orders->perPage(),
            'total' => $orders->total(),
            'next_page_url' => $orders->nextPageUrl(),
            'prev_page_url' => $orders->previousPageUrl(),
            'from' => $orders->firstItem(),
            'to' => $orders->lastItem(),
            'total' => $orders->total(),
        ];

        return response()->json(
            $data
        );
    }

    public function store_payment(Request $request) {

        $request->validate([
            'payment' => 'required',
            'bank' => 'required_if:payment,manual-tf',
            'is_downpayment' => 'sometimes',
            'order_id' => 'required',
            'user_id' => 'required',
            'amount' => 'required',
            'transaction_number' => 'required',
        ]);


        $order = Order::where('crew_fulfillment', false)->findOrFail($request->order_id);

        if ($order->isPaymentComplete()) {
            return response()->json([
                'success' => false,
                'message' => 'Payment already completed',
            ], 422);
        }

        $amount = $request->amount;

        DB::beginTransaction();
        try {
            $payment = Payment::create([
                'order_id' => $order->id,
                'user_id' => $request->user_id,
                'payment' => $request->payment,
                'bank' => $request->bank,
                'amount' => $amount,
                'is_downpayment' => $request->is_downpayment ?? false,
                'trans_number' => $request->transaction_number,
            ]);

            if ($order->isPaymentComplete()) {
                $order->update([
                    'status' => config('enums.order_status.completed'),
                ]);
            }

            DB::commit();

        } catch (\Throwable $th) {
            //throw $th;
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => $th->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Payment success',
            'data' => $payment,
        ], 200);
    }

    function incoming_order(Request $request) {
        $store_id = $request->store_id;

        $orders = Order::with([
                'orderItems',
                'orderItems.product',
            ])
            ->when($store_id, function ($query) use ($store_id) {
                return $query->where('store_id', $store_id);
            })
            ->when($request->date, function ($query) use ($request) {
                $date = Carbon::parse($request->date);
                return $query->whereDate('created_at', $date);
            })
            ->when($request->keyword, function ($query) use ($request) {
                // we can search through customer name, email, phone
                return $query->where(function ($query) use ($request) {
                    $query->where('id', 'like', "%$request->keyword%")
                        ->orWhere('order_number', 'like', "%$request->keyword%")
                        ->orWhereHas('customer', function ($query) use ($request) {
                            $query->where('full_name', 'like', "%$request->keyword%")
                                ->orWhere('email', 'like', "%$request->keyword%")
                                ->orWhere('phone', 'like', "%$request->keyword%");
                        });
                });
            })
            ->where('crew_fulfillment', false)
            ->where('status', 'pending')
            ->orderBy('created_at', 'desc')
            ->paginate(10);

        return response()->json(
            OrderHistoryResource::collection($orders)
        );
    }

    public function show($id)
    {
        $order = Order::with('orderItems.product')
            ->where('crew_fulfillment', false)
            ->findOrFail($id);

        return response()->json($order);
    }


    public function storeSemiCustom(Request $request){

        return response()->json([
            'success' => true,
            'data' => $request->all(),
        ], 200);
    }

    function store(Request $request) {

        $request->validate([
            'products.*.sku' => 'required',
            'products.*.qty' => 'required',
            'customer' => 'sometimes|required_if:semi_custom,!=,null',
            'coupon' => 'sometimes',
            'semi_custom' => 'sometimes',
            'semi_custom_outer' => 'sometimes',
            'semi_custom_light_jacket' => 'sometimes',
            'user' => 'sometimes',
        ]);

        // check customer
        $storeId = $request->store_id;
        if ($request->customer) {
            $customer = Customer::find($request->customer);
            if (!$customer) {
                // return error validation
                return response()->json([
                    'success' => false,
                    'message' => 'Customer not found',
                ], 422);
            }

            if ($customer->store_id) {
                $storeId = $customer->store_id;
            }
        }

        $storeId = $storeId == 0 ? 1 : $storeId;

        list($date, $time) = explode(' ', $request->order_date);
        list($day, $month, $year) = explode('/', $date);
        list($hour, $minute) = explode(':', $time);
        $minute = str_pad($minute, 2, '0', STR_PAD_LEFT);
        $orderDate = Carbon::createFromFormat('d/m/Y H:i', "$day/$month/$year $hour:$minute")->format('Y-m-d H:i');

        DB::beginTransaction();

        try {
            $order = Order::create([
                'customer_id' => $request->customer ?? config('dummy.customer'),
                'store_id' => $storeId,
                'user_id' => $request->user ?? 3,
                'total_price' => 0,
                'discount_details' => [
                    'coupon' => (int) $request->coupon ?? null,
                    'discount_amount' => 0,
                ],
                'payment' => null,
                'bank' => null,
                'status' => config('enums.order_status.pending'),
                'order_date' => $orderDate
            ]);

            // insert order items type product
            foreach ($request->products as $product) {
                $dicsount = $product['discount'] ?? 0;
                $productdb = Product::sku($product['sku'])->first();

                $discountAmount = $productdb->price * $dicsount / 100;

                $dicsountDetail = [
                    'discount' => $dicsount,
                    'discount_amount' => $discountAmount,
                ];

                $orderItem = new OrderItem([
                    'quantity' => $product['qty'],
                    'price' => $productdb->price,
                    'discount' => $discountAmount,
                    'discount_detail' => $dicsountDetail,
                ]);

                $stock = ProductActualStock::where('product_id', $productdb->id)
                    ->where('store_id', $storeId)
                    ->lockForUpdate()
                    ->first();

                if ($stock->stock_quantity < $product['qty']) {
                    Log::info('Stock not enough on store ' . $storeId . ' for product ' . $product['sku'] . ' with qty ' . $product['qty'] . ' current stock ' . $stock->stock_quantity);
                }

                $stock->stock_quantity -= $product['qty'];
                $stock->save();

                $orderItem->product()->associate($productdb);
                $order->orderItems()->save($orderItem);
            }

            // insert order items type semi custom
            if ($request->semi_custom) {
                $semiCustom = $request->semi_custom;

                $customer = Customer::findOrFail($request->customer);

                foreach ($semiCustom as $sc) {
                    $semiCustomProuduct = SemiCustomProduct::create([
                        'name' => 'Semi Custom MTM' . "(" . $customer->full_name . ")",
                        'code' => config('enums.semi_custom_name'),
                        'customer_id' => $customer->id,
                        'basic_form' => $sc['basic_form'],
                        'base_price' => $sc['base_price'],
                        'base_discount' => $sc['base_discount'],
                        'option_form' => $sc['option_form'],
                        'option_total' => $sc['option_total'],
                        'option_additional_price' => $sc['option_additional_price'],
                        'option_discount' => $sc['option_discount'],
                        'size' => $sc['size'],
                        'base_note' => $sc['base_note'],
                        'option_note' => $sc['option_note'],
                        'address' => $sc['address']
                    ]);

                    $basePrice = $semiCustomProuduct->base_price - ($semiCustomProuduct->base_price * $semiCustomProuduct->base_discount / 100);
                    $optionPrice = ($semiCustomProuduct->option_total + $semiCustomProuduct->option_additional_price) - $semiCustomProuduct->option_discount;

                    $totalPrice = $basePrice + $optionPrice;

                    $orderItem = new OrderItem([
                        'quantity' => 1,
                        'price' => $totalPrice,
                    ]);

                    $orderItem->product()->associate($semiCustomProuduct);
                    $order->orderItems()->save($orderItem);
                }
            }

            // insert order items type semi custom outer
            if ($request->semi_custom_outer) {
                $semiCustomOuter = $request->semi_custom_outer;

                $customer = Customer::findOrFail($request->customer);

                foreach ($semiCustomOuter as $sco) {
                    $semiCustomOuterProduct = SemiCustomOuterProduct::create([
                        'name' => 'Semi Custom Outer MTM' . "(" . $customer->full_name . ")",
                        'code' => config('enums.semi_custom_outer_name'),
                        'customer_id' => $customer->id,
                        'basic_form' => $sco['basic_form'],
                        'base_price' => $sco['base_price'],
                        'base_discount' => $sco['base_discount'],
                        'basic_note' => $sco['basic_note'] ?? null,
                        'size' => $sco['size'],
                        'address' => $sco['address'] ?? null,
                    ]);

                    $totalPrice = $semiCustomOuterProduct->base_price - ($semiCustomOuterProduct->base_price * $semiCustomOuterProduct->base_discount / 100);

                    $orderItem = new OrderItem([
                        'quantity' => 1,
                        'price' => $totalPrice,
                    ]);

                    $orderItem->product()->associate($semiCustomOuterProduct);
                    $order->orderItems()->save($orderItem);
                }
            }

            // insert order items type semi custom light jacket
            if ($request->semi_custom_light_jacket) {
                $semiCustomLightJacket = $request->semi_custom_light_jacket;

                $customer = Customer::findOrFail($request->customer);

                foreach ($semiCustomLightJacket as $sclj) {
                    $semiCustomLightJacketProduct = SemiCustomLightJacketProduct::create([
                        'name'         => 'Semi Custom Light Jacket (' . $customer->full_name . ')',
                        'code'         => config('enums.semi_custom_light_jacket_name'),
                        'customer_id'  => $customer->id,
                        'basic_form'   => $sclj['basic_form'],
                        'base_price'   => $sclj['base_price'],
                        'base_discount'=> $sclj['base_discount'],
                        'option_form'  => [
                            'button_hole'   => $sclj['basic_form']['button_hole'] ?? null,
                            'button_sewing' => $sclj['basic_form']['button_sewing'] ?? null,
                            'embroidery'    => $sclj['basic_form']['embroidery'] ?? null,
                        ],
                        'option_total' => $sclj['option_price'] ?? 0,
                        'size'         => $sclj['size'],
                        'base_note'    => $sclj['base_note'] ?? null,
                        'address'      => $sclj['address'] ?? null,
                    ]);

                    $baseAfterDiscount = $semiCustomLightJacketProduct->base_price
                        - ($semiCustomLightJacketProduct->base_price * $semiCustomLightJacketProduct->base_discount / 100);
                    $itemTotal = $baseAfterDiscount + $semiCustomLightJacketProduct->option_total;

                    $orderItem = new OrderItem([
                        'quantity' => 1,
                        'price'    => $itemTotal,
                    ]);

                    $orderItem->product()->associate($semiCustomLightJacketProduct);
                    $order->orderItems()->save($orderItem);
                }
            }

            $totalPrice = 0;

            foreach ($order->orderItems as $item) {

                if ($item->isReadyToWear()) {
                    $multipyPrice = $item->price * $item->quantity;
                    $totalPrice += $multipyPrice - $item->discount * $item->quantity;
                }

                if ($item->isSemiCustom()) {
                    $totalPrice += $item->price;
                }

                if ($item->isSemiCustomOuter()) {
                    $totalPrice += $item->price;
                }

                if ($item->isSemiCustomLightJacket()) {
                    $totalPrice += $item->price;
                }
            }

            $orderCoupon = $order->discount_details['coupon'] ?? 0;

            $discountAmount = 0;
            if ($orderCoupon) {
                $discountAmount = $totalPrice * $orderCoupon / 100;
            }

            $totalPrice -= $discountAmount;

            $order->update([
                'total_price' => $totalPrice,
                'discount_details' => [
                    'coupon' => $request->coupon ?? null,
                    'discount_amount' => $discountAmount,
                ],
                'discount' => $discountAmount,
            ]);

        } catch (\Throwable $th) {

            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $th->getMessage(),
            ], 500);
        }
        $lastOrderByStore = Order::where('store_id', $order->store_id)->latest()->first();

        $store = $order->store->code;
        $order_number = $store . '-' . str_pad($lastOrderByStore->id + 1, 5, '0', STR_PAD_LEFT);

        $order->update([
            'order_number' => $order_number,
        ]);

        DB::commit();
        return response()->json([
            'success' => true,
            'data' => $order,
            'redirect' => route('frontend.user.order-payment', $order->uuid),
        ], 200);

    }

    function set_handling_date(Request $request) {

        $request->validate([
            'date' => 'required',
            'type' => 'required|in:SC,SCO,SCLJ',
            'id' => 'required',
        ]);

        // format date from '30/1/2025'
        list($day, $month, $year) = explode('/', $request->date);
        $date = Carbon::createFromFormat('d/m/Y', "$day/$month/$year")->format('Y-m-d');


        $semiCustomId = $request->id;

        switch ($request->type) {
            case 'SC':
                $semiCustom = SemiCustomProduct::findOrFail($semiCustomId);
                $semiCustom->update([
                    'handling_date' => $date,
                ]);
                break;
            case 'SCO':
                $semiCustomOuter = SemiCustomOuterProduct::findOrFail($semiCustomId);
                $semiCustomOuter->update([
                    'handling_date' => $date,
                ]);
                break;
            case 'SCLJ':
                $semiCustomLightJacket = SemiCustomLightJacketProduct::findOrFail($semiCustomId);
                $semiCustomLightJacket->update([
                    'handling_date' => $date,
                ]);
                break;
            default:
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid type',
                ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Handling date set',
        ], 200);

    }

    function set_status(Request $request)
    {
        $request->validate([
            'status' => 'required',
            'type' => 'required|in:SC,SCO',
            'id' => 'required',
        ]);

        $semiCustomId = $request->id;

        switch ($request->type) {
            case 'SC':
                $semiCustom = SemiCustomProduct::findOrFail($semiCustomId);
                break;
            case 'SCO':
                $semiCustom = SemiCustomOuterProduct::findOrFail($semiCustomId);
                break;
            default:
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid type',
                ], 422);
        }

        $semiCustom->update([
            'status' => $request->status,
            'finish_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Status updated',
        ], 200);
    }

}
