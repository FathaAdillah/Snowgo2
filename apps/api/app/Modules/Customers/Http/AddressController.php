<?php

namespace App\Modules\Customers\Http;

use App\Modules\Customers\Addresses\AddressBook;
use App\Modules\Customers\Addresses\ShippingLocations;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiResponse;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\IgnoreResponse;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AddressController
{
    private const ONE = 'array{success:bool,message:string,data:'.CustomerResponse::ADDRESS.',meta:array{request_id:string}}';

    public const REQUIRED = [
        'recipient' => 'required|string|max:120', 'phone' => 'required|string|'.CustomerResponse::PHONE,
        'district_code' => 'required|string|max:48', 'line1' => 'required|string|max:255', 'postal_code' => 'required|string|max:12',
    ];

    public const OPTIONAL = ['line2' => 'sometimes|nullable|string|max:255', 'is_default' => 'sometimes|required|boolean',
        'location' => 'sometimes|required|array:scope,country,province,city,district,sub-district,locality,search_id', 'location.search_id' => 'sometimes|string|max:18',
        'location.scope' => 'required_with:location|string|in:domestic,international', 'location.locality' => 'sometimes|string|max:120',
        'location.province' => 'sometimes|string|max:18', 'location.city' => 'sometimes|string|max:18', 'location.district' => 'sometimes|string|max:18',
        'location.sub-district' => 'sometimes|string|max:18', 'location.country' => 'sometimes|string|max:18'];

    #[Response(200, 'Shipping destination choices', type: 'array{success:bool,message:string,data:list<array{id:string,name:string,zip:string}>,meta:array{request_id:string}}')]
    public function locations(Request $request): JsonResponse
    {
        $data = $request->validate(['level' => 'required|string|in:country,domestic,province,city,district,sub-district',
            'parent' => 'required_if:level,city,district,sub-district|prohibited_if:level,country,province,domestic|string|regex:/^\d{1,18}$/D',
            'q' => 'required_if:level,country,domestic|prohibited_unless:level,country,domestic|string|min:2|max:80']);

        return CustomerResponse::ok(ShippingLocations::options($data['level'], $data['parent'] ?? '', $data['q'] ?? ''));
    }

    #[Response(200, 'Own addresses', type: CustomerResponse::ADDRESSES)]
    #[Response(403, 'Verified customer session required', type: ApiResponse::ERROR_SCHEMA)]
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(ApiInput::PAGE);
        ApiInput::fields($request, $filters);

        return CustomerResponse::page(AddressBook::listing($request->user()->id), $filters);
    }

    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[IgnoreResponse(200)]
    #[Response(201, 'New address', type: self::ONE)]
    #[Response(403, 'Verified customer session required', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(419, 'CSRF token mismatch', type: ApiResponse::ERROR_SCHEMA)]
    public function create(Request $request, AddressBook $addresses): JsonResponse
    {
        $data = $request->validate([...self::REQUIRED, 'district_code' => 'required_without:location|prohibits:location|string|max:48', ...self::OPTIONAL]);
        ApiInput::fields($request, $data);

        return CustomerResponse::ok($addresses->save($request->user()->id, $data), 201);
    }

    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(404, 'Address not found', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(200, 'Updated address', type: self::ONE)]
    #[Response(403, 'Verified customer session required', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(419, 'CSRF token mismatch', type: ApiResponse::ERROR_SCHEMA)]
    public function update(Request $request, AddressBook $addresses, string $id): JsonResponse
    {
        $data = $request->validate([
            'recipient' => 'sometimes|'.self::REQUIRED['recipient'], 'phone' => 'sometimes|'.self::REQUIRED['phone'],
            'district_code' => 'sometimes|'.self::REQUIRED['district_code'], 'line1' => 'sometimes|'.self::REQUIRED['line1'],
            'postal_code' => 'sometimes|'.self::REQUIRED['postal_code'], ...self::OPTIONAL,
        ]);
        ApiInput::fields($request, $data);

        return CustomerResponse::ok($addresses->save($request->user()->id, $data, $id));
    }

    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(404, 'Address not found', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(200, 'Archived address', type: ApiResponse::ACK_SCHEMA)]
    #[Response(403, 'Verified customer session required', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(419, 'CSRF token mismatch', type: ApiResponse::ERROR_SCHEMA)]
    public function destroy(Request $request, AddressBook $addresses, string $id): JsonResponse
    {
        ApiInput::fields($request, []);
        $addresses->archive($request->user()->id, $id);

        return CustomerResponse::ok();
    }
}
