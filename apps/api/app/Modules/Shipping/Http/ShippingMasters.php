<?php

namespace App\Modules\Shipping\Http;

use App\Support\Http\ApiInput;
use App\Support\Http\ApiProblem;
use App\Support\Http\ApiResponse;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ShippingMasters
{
    private function index(Request $request, string $table): JsonResponse
    {
        $d = $request->validate([...ApiInput::PAGE, 'active' => 'sometimes|string|in:0,1,true,false', 'q' => 'sometimes|required|string|max:120']);
        ApiInput::fields($request, $d);
        $q = DB::table($table)->when(isset($d['active']), fn ($q) => $q->where($table.'.active', $request->boolean('active')));
        if (isset($d['q'])) {
            if ($table === 'shipping_rates') {
                $q->whereRaw($table.'.id::text=?', [$d['q']]);
            } else {
                $q->where(fn ($q) => $q->where($table.'.code', 'ilike', '%'.$d['q'].'%')->orWhere($table.'.name', 'ilike', '%'.$d['q'].'%'));
            }
        }
        // Human-readable relation names alongside the foreign keys staff used to type.
        if ($table === 'courier_services') {
            $q->leftJoin('couriers as c', 'c.id', '=', 'courier_services.courier_id')->select('courier_services.*')->addSelect('c.name as courier_name');
        }
        if ($table === 'shipping_rates') {
            $q->leftJoin('courier_services as svc', 'svc.id', '=', 'shipping_rates.service_id')
                ->leftJoin('couriers as sc', 'sc.id', '=', 'svc.courier_id')
                ->leftJoin('regions as ro', 'ro.id', '=', 'shipping_rates.origin_region_id')
                ->leftJoin('regions as rd', 'rd.id', '=', 'shipping_rates.destination_region_id')
                ->select('shipping_rates.*')
                ->addSelect(['svc.name as service_name', 'sc.name as courier_name', 'ro.name as origin_name', 'rd.name as destination_name']);
        }
        $p = $q->orderByDesc($table.'.id')->paginate((int) ($d['per_page'] ?? 20), page: (int) ($d['page'] ?? 1));

        return ApiResponse::success($p->items(), meta: ['page' => $p->currentPage(), 'total' => $p->total(), 'per_page' => $p->perPage(), 'last_page' => $p->lastPage()]);
    }

    /** @param array<string,mixed> $d */
    private function save(Request $request, string $table, string $key, array $d, ?int $id = null): JsonResponse
    {
        throw new ApiProblem(409, 'PROVIDER_MODE_INACTIVE', 'Referensi lama hanya dapat dibaca. Pengiriman memakai RajaOngkir.');
    }

    #[Response(200, type: 'array{success:bool,message:string,data:list<array{id:int,code:string,name:string,active:bool}>,meta:array{request_id:string,page:int,per_page:int,last_page:int,total:int}}')]
    public function listCourier(Request $request): JsonResponse
    {
        return $this->index($request, 'couriers');
    }

    #[Response(200, type: 'array{success:bool,message:string,data:array{id:int,code:string,name:string,active:bool},meta:array{request_id:string}}')]
    public function showCourier(Request $request, int $id): JsonResponse
    {
        ApiInput::fields($request, []);

        return ApiResponse::success(DB::table('couriers')->find($id) ?? abort(404));
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: 'array{success:bool,message:string,data:array{id:int,code:string,name:string,active:bool},meta:array{request_id:string}}')]
    public function createCourier(Request $request): JsonResponse
    {
        $d = $request->validate(['code' => 'required|string|alpha_dash:ascii|max:32', 'name' => 'required|string|max:120', 'active' => 'required|boolean']);

        return $this->save($request, 'couriers', 'courier', $d);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: 'array{success:bool,message:string,data:array{id:int,code:string,name:string,active:bool},meta:array{request_id:string}}')]
    public function updateCourier(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['code' => 'sometimes|required|string|alpha_dash:ascii|max:32', 'name' => 'sometimes|required|string|max:120', 'active' => 'sometimes|required|boolean']);

        return $this->save($request, 'couriers', 'courier', $d, $id);
    }

    #[Response(200, type: 'array{success:bool,message:string,data:list<array{id:int,courier_id:int,code:string,name:string,active:bool,courier_name:string|null}>,meta:array{request_id:string,page:int,per_page:int,last_page:int,total:int}}')]
    public function listService(Request $request): JsonResponse
    {
        return $this->index($request, 'courier_services');
    }

    #[Response(200, type: 'array{success:bool,message:string,data:array{id:int,courier_id:int,code:string,name:string,active:bool},meta:array{request_id:string}}')]
    public function showService(Request $request, int $id): JsonResponse
    {
        ApiInput::fields($request, []);

        return ApiResponse::success(DB::table('courier_services')->find($id) ?? abort(404));
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: 'array{success:bool,message:string,data:array{id:int,courier_id:int,code:string,name:string,active:bool},meta:array{request_id:string}}')]
    public function createService(Request $request): JsonResponse
    {
        $d = $request->validate(['courier_id' => 'required|integer|exists:couriers,id', 'code' => 'required|string|alpha_dash:ascii|max:32', 'name' => 'required|string|max:120', 'active' => 'required|boolean']);

        return $this->save($request, 'courier_services', 'service', $d);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: 'array{success:bool,message:string,data:array{id:int,courier_id:int,code:string,name:string,active:bool},meta:array{request_id:string}}')]
    public function updateService(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['courier_id' => 'sometimes|required|integer|exists:couriers,id', 'code' => 'sometimes|required|string|alpha_dash:ascii|max:32', 'name' => 'sometimes|required|string|max:120', 'active' => 'sometimes|required|boolean']);

        return $this->save($request, 'courier_services', 'service', $d, $id);
    }

    #[Response(200, type: 'array{success:bool,message:string,data:list<array{id:int,base_amount:int,amount_per_kg:int,origin_region_id:int,destination_region_id:int,eta_min_days:int,eta_max_days:int,service_id:int,active:bool,service_name:string|null,courier_name:string|null,origin_name:string|null,destination_name:string|null}>,meta:array{request_id:string,page:int,per_page:int,last_page:int,total:int}}')]
    public function listRate(Request $request): JsonResponse
    {
        return $this->index($request, 'shipping_rates');
    }

    #[Response(200, type: 'array{success:bool,message:string,data:array{id:int,base_amount:int,amount_per_kg:int,origin_region_id:int,destination_region_id:int,eta_min_days:int,eta_max_days:int,service_id:int,active:bool},meta:array{request_id:string}}')]
    public function showRate(Request $request, int $id): JsonResponse
    {
        ApiInput::fields($request, []);

        return ApiResponse::success(DB::table('shipping_rates')->find($id) ?? abort(404));
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: 'array{success:bool,message:string,data:array{id:int,base_amount:int,amount_per_kg:int,origin_region_id:int,destination_region_id:int,eta_min_days:int,eta_max_days:int,service_id:int,active:bool},meta:array{request_id:string}}')]
    public function createRate(Request $request): JsonResponse
    {
        $d = $request->validate(['base_amount' => 'required|integer|between:0,1000000000000', 'amount_per_kg' => 'required|integer|between:0,1000000000000', 'origin_region_id' => 'required|integer|min:1', 'destination_region_id' => 'required|integer|min:1', 'eta_min_days' => 'required|integer|between:0,3650', 'eta_max_days' => 'required|integer|between:0,3650', 'service_id' => 'required|integer|exists:courier_services,id', 'active' => 'required|boolean']);

        return $this->save($request, 'shipping_rates', 'rate', $d);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: 'array{success:bool,message:string,data:array{id:int,base_amount:int,amount_per_kg:int,origin_region_id:int,destination_region_id:int,eta_min_days:int,eta_max_days:int,service_id:int,active:bool},meta:array{request_id:string}}')]
    public function updateRate(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['base_amount' => 'sometimes|required|integer|between:0,1000000000000', 'amount_per_kg' => 'sometimes|required|integer|between:0,1000000000000', 'origin_region_id' => 'sometimes|required|integer|min:1', 'destination_region_id' => 'sometimes|required|integer|min:1', 'eta_min_days' => 'sometimes|required|integer|between:0,3650', 'eta_max_days' => 'sometimes|required|integer|between:0,3650', 'service_id' => 'sometimes|required|integer|exists:courier_services,id', 'active' => 'sometimes|required|boolean']);

        return $this->save($request, 'shipping_rates', 'rate', $d, $id);
    }
}
