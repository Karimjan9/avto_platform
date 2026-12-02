<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ListingResource;
use App\Http\Resources\SellerReviewResource;
use App\Models\Listing;
use App\Services\SellerProfileService;
use Illuminate\Http\Request;

class SellerProfileController extends Controller
{
    public function show(string $kind, int $seller, SellerProfileService $service)
    {
        return response()->json(['data' => $service->profile($service->resolve($kind, $seller))]);
    }

    public function listings(Request $request, string $kind, int $seller, SellerProfileService $service)
    {
        $data = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,50'],
            'section' => ['sometimes', 'in:cars,parts,moto'],
            'exclude_listing_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = $service->listings($service->resolve($kind, $seller))->with(Listing::RELATIONS);
        if (isset($data['section'])) {
            $query->where('section', $data['section']);
        }
        if (isset($data['exclude_listing_id'])) {
            $query->where('id', '!=', $data['exclude_listing_id']);
        }

        return ListingResource::collection($query->latest('published_at')->latest('id')->paginate($data['per_page'] ?? 20)->withQueryString());
    }

    public function reviews(Request $request, string $kind, int $seller, SellerProfileService $service)
    {
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,50']]);
        $profile = $service->resolve($kind, $seller);

        return SellerReviewResource::collection($service->reviews($profile)->with('buyer:id,name')->latest('id')->paginate($data['per_page'] ?? 20)->withQueryString())
            ->additional(['summary' => $service->summary($profile)]);
    }

    public function eligibility(Request $request, string $kind, int $seller, SellerProfileService $service)
    {
        return response()->json(['data' => $service->eligibility($service->resolve($kind, $seller), $request->user())])->header('Cache-Control', 'private, no-store');
    }

    public function storeReview(Request $request, string $kind, int $seller, SellerProfileService $service)
    {
        $data = $request->validate([
            'order_id' => ['required', 'integer', 'min:1'],
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['required', 'string', 'max:2000'],
        ]);

        return (new SellerReviewResource($service->createReview($service->resolve($kind, $seller), $request->user(), $data)))
            ->response()->setStatusCode(201)->header('Cache-Control', 'private, no-store');
    }
}
