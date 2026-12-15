<?php

namespace App\Http\Controllers;

use App\Models\Banner;
use App\Support\StorefrontCache;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function index(): View
    {
        $banners = Banner::active()->get();
        $heroBanners = $banners->where('position', Banner::POSITION_HERO)->values();
        $promoBanners = $banners->where('position', Banner::POSITION_PROMO)->values();
        $homeData = StorefrontCache::homeData();

        return view('storefront.home', [
            'banners' => $heroBanners->isNotEmpty() ? $heroBanners : $banners,
            'promoBanners' => $promoBanners,
            'categories' => $homeData['categories'],
            'featuredProducts' => $homeData['featuredProducts'],
        ]);
    }
}
