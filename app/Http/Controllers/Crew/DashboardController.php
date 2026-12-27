<?php

namespace App\Http\Controllers\Crew;

use App\Http\Controllers\Controller;
use App\Domains\Auth\Models\User;
use App\Models\Category;
use App\Models\OrderItem;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function incoming(Request $request)
    {
        abort_unless($request->user() && $request->user()->active && $request->user()->isType(User::TYPE_CREW), 403);

        return view('crew.incoming-online.index');
    }

    function index() {
        return view('frontend.user.dashboard');
    }

    public function target() {

        $categories = Category::all();

        $crew = auth()->user();

        $actualSellingValue = [];
        $actualSellingQty = [];
        $targetsValue = [];

        foreach ($categories as $value) {
            $actualSellingValue[$value->name] = 0;
            $actualSellingQty[$value->name] = 0;
            $targetsValue[$value->name] = 0;
        }

        $actualSellingValue['Semi Custom Shirt'] = 0;
        $actualSellingQty['Semi Custom Shirt'] = 0;

        $actualSellingValue['Semi Custom Outer'] = 0;
        $actualSellingQty['Semi Custom Outer'] = 0;

        $actualSellingValue['Semi Custom Light Jacket'] = 0;
        $actualSellingQty['Semi Custom Light Jacket'] = 0;


        $totalActualSellingValue = 0;
        $totalActualSellingQty = 0;
        $totalTargetAmount = 0;


        $targets = $crew->targetSettings()
            ->with(['category'])
            ->where('month', date('Y-m'))
            ->where('store_id', $crew->store_id)
            ->get();

        if ($targets->count() > 0) {

            $totalTargetAmount = $targets->sum('target');

            foreach ($targets as $target) {

                if (!$target->isSemiCustom()) {
                    if ($target->category) {
                        $targetsValue[$target->category->name] = $target->target;
                    }else{
                        $targetsValue['UNDEFINED_CATEGORY'] = $target->target;
                    }
                }else {
                    if ($target->isSemiCustomCategory()) {
                        $targetsValue['Semi Custom Shirt'] = $target->target;
                    } elseif ($target->isSemiCustomOuterCategory()) {
                        $targetsValue['Semi Custom Outer'] = $target->target;
                    } elseif ($target->isSemiCustomLightJacketCategory()) {
                        $targetsValue['Semi Custom Light Jacket'] = $target->target;
                    }
                }

            }
        }

        $readyToWear = $this->getReadtoWear($crew->id, $crew->store_id, date('m'), date('Y'));
        if ($readyToWear->count() > 0) {
            foreach ($readyToWear as $item) {
                $actualSellingQty[$item->product_rtw->category->name] += $item->quantity;
                $actualSellingValue[$item->product_rtw->category->name] += $item->total_price;
            }
            $totalActualSellingQty = collect($actualSellingQty)->sum();
            $totalActualSellingValue = collect($actualSellingValue)->sum();
        }

        $semiCustom = $this->getSemiCustom($crew->id, $crew->store_id, date('m'), date('Y'));
        if ($semiCustom->count() > 0) {
            foreach ($semiCustom as $item) {
                $actualSellingQty['Semi Custom Shirt'] += $item->quantity;
                $actualSellingValue['Semi Custom Shirt'] += $item->price;
            }
            $totalActualSellingQty = collect($actualSellingQty)->sum();
            $totalActualSellingValue = collect($actualSellingValue)->sum();
        }

        $semiCustomOuter = $this->getSemiCustomOuter($crew->id, $crew->store_id, date('m'), date('Y'));
        if ($semiCustomOuter->count() > 0) {
            foreach ($semiCustomOuter as $item) {
                $actualSellingQty['Semi Custom Outer'] += $item->quantity;
                $actualSellingValue['Semi Custom Outer'] += $item->price;
            }
            $totalActualSellingQty = collect($actualSellingQty)->sum();
            $totalActualSellingValue = collect($actualSellingValue)->sum();
        }

        $semiCustomLightJacket = $this->getSemiCustomLightJacket($crew->id, $crew->store_id, date('m'), date('Y'));
        if ($semiCustomLightJacket->count() > 0) {
            foreach ($semiCustomLightJacket as $item) {
                $actualSellingQty['Semi Custom Light Jacket'] += $item->quantity;
                $actualSellingValue['Semi Custom Light Jacket'] += $item->price;
            }
            $totalActualSellingQty = collect($actualSellingQty)->sum();
            $totalActualSellingValue = collect($actualSellingValue)->sum();
        }


        return view('frontend.user.target', compact('targets', 'totalTargetAmount', 'totalActualSellingValue', 'totalActualSellingQty', 'actualSellingValue', 'actualSellingQty', 'targetsValue'));
    }

    protected function getReadtoWear($crewId, $store, $month, $year)
    {
        $trans = OrderItem::with([
            'order',
            'product_rtw',
            'product_rtw.category',
            'order.user' => function ($query) {
                $query->withTrashed();
            }
            ])
            ->whereHas('order', function ($query) use ($store, $month, $year, $crewId) {
                return $query->whereMonth('order_date', $month)
                    ->whereYear('order_date', $year)
                    ->where('store_id', $store)
                    ->where('status', config('enums.order_status.completed'))
                    ->where('user_id', $crewId);
            })
            ->readyToWear()
            ->get();


        return $trans;
    }

    protected function getSemiCustom($crewId, $store, $month, $year)
    {
        $trans = OrderItem::with([
            'order',
            'product_sc',
            'order.user' => function ($query) {
                $query->withTrashed();
            }
            ])
            ->whereHas('order', function ($query) use ($store, $month, $year, $crewId) {
                return $query->whereMonth('order_date', $month)
                    ->whereYear('order_date', $year)
                    ->where('store_id', $store)
                    ->where('status', config('enums.order_status.completed'))
                    ->where('user_id', $crewId);
            })
            ->semiCustom()
            ->get();

        return $trans;
    }

    protected function getSemiCustomOuter($crewId, $store, $month, $year)
    {
        $trans = OrderItem::with([
            'order',
            'product_sco',
            'order.user' => function ($query) {
                $query->withTrashed();
            }
            ])
            ->whereHas('order', function ($query) use ($store, $month, $year, $crewId) {
                return $query->whereMonth('order_date', $month)
                    ->whereYear('order_date', $year)
                    ->where('store_id', $store)
                    ->where('status', config('enums.order_status.completed'))
                    ->where('user_id', $crewId);
            })
            ->semiCustomOuter()
            ->get();

        return $trans;
    }

    protected function getSemiCustomLightJacket($crewId, $store, $month, $year)
    {
        $trans = OrderItem::with([
            'order',
            'product_sclj',
            'order.user' => function ($query) {
                $query->withTrashed();
            }
            ])
            ->whereHas('order', function ($query) use ($store, $month, $year, $crewId) {
                return $query->whereMonth('order_date', $month)
                    ->whereYear('order_date', $year)
                    ->where('store_id', $store)
                    ->where('status', config('enums.order_status.completed'))
                    ->where('user_id', $crewId);
            })
            ->semiCustomLightJacket()
            ->get();

        return $trans;
    }
}
