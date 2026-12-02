<?php

namespace App\Modules\Procurement\Http;

use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Idempotency\IdempotentMutation;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Foundation\Outbox\Outbox;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiProblem;
use App\Support\Http\ApiResponse;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SupplierController
{
    private const ROW = 'array{id:int,code:string,name:string,country_code:string|null,contact_name:string|null,email:string|null,phone:string|null,website:string|null,notes:string|null,active:bool}';

    public const INPUT = [
        'code' => 'sometimes|required|string|alpha_dash:ascii|max:32',
        'name' => 'sometimes|required|string|max:160',
        'country_code' => 'sometimes|nullable|string|size:2',
        'contact_name' => 'sometimes|nullable|string|max:160',
        'email' => 'sometimes|nullable|email|max:160',
        'phone' => 'sometimes|nullable|string|max:60',
        'website' => 'sometimes|nullable|url|max:300',
        'notes' => 'sometimes|nullable|string|max:1000',
        'active' => 'sometimes|required|boolean',
    ];

    #[Response(200, type: 'array{success:bool,message:string,data:list<'.self::ROW.'>,meta:array{request_id:string,page:int,per_page:int,last_page:int,total:int}}')]
    public function index(Request $request): JsonResponse
    {
        $d = $request->validate([...ApiInput::PAGE, 'active' => 'sometimes|string|in:0,1,true,false', 'q' => 'sometimes|required|string|max:120']);
        ApiInput::fields($request, $d);
        $q = DB::table('suppliers')->when(isset($d['active']), fn ($q) => $q->where('active', $request->boolean('active')))
            ->when(isset($d['q']), fn ($q) => $q->where(fn ($q) => $q->where('code', 'ilike', '%'.$d['q'].'%')->orWhere('name', 'ilike', '%'.$d['q'].'%')))
            ->select('id', 'code', 'name', 'country_code', 'contact_name', 'email', 'phone', 'website', 'notes', 'active');
        $p = $q->orderBy('name')->paginate((int) ($d['per_page'] ?? 20), page: (int) ($d['page'] ?? 1));

        return ApiResponse::success($p->items(), meta: ['page' => $p->currentPage(), 'total' => $p->total(), 'per_page' => $p->perPage(), 'last_page' => $p->lastPage()]);
    }

    #[Response(200, type: 'array{success:bool,message:string,data:'.self::ROW.',meta:array{request_id:string}}')]
    #[Response(404, type: ApiResponse::ERROR_SCHEMA)]
    public function show(Request $request, int $id): JsonResponse
    {
        ApiInput::fields($request, []);

        return ApiResponse::success(DB::table('suppliers')->select('id', 'code', 'name', 'country_code', 'contact_name', 'email', 'phone', 'website', 'notes', 'active')->where('id', $id)->first() ?? abort(404));
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: 'array{success:bool,message:string,data:'.self::ROW.',meta:array{request_id:string}}')]
    #[Response(409, 'Duplicate supplier code', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(422, type: BatchController::INVALID)]
    public function create(Request $request): JsonResponse
    {
        $d = $request->validate([...self::INPUT, 'code' => 'required|string|alpha_dash:ascii|max:32', 'name' => 'required|string|max:160']);

        return $this->save($request, $d);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: 'array{success:bool,message:string,data:'.self::ROW.',meta:array{request_id:string}}')]
    #[Response(409, 'Duplicate supplier code', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(422, type: BatchController::INVALID)]
    public function update(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(self::INPUT);

        return $this->save($request, $d, $id);
    }

    /** @param array<string,mixed> $d */
    private function save(Request $request, array $d, ?int $id = null): JsonResponse
    {
        ApiInput::fields($request, $d);
        $actor = $request->user();

        return app(IdempotentMutation::class)->run($request, fn () => 'user:'.$actor->id, function () use ($d, $id, $actor) {
            $prev = $id ? DB::table('suppliers')->where('id', $id)->lockForUpdate()->first() ?? abort(404) : null;
            if (isset($d['code'])) {
                $d['code'] = strtoupper($d['code']);
            }
            if (isset($d['country_code'])) {
                $d['country_code'] = $d['country_code'] === null ? null : strtoupper($d['country_code']);
            }
            $d['updated_at'] = now();
            try {
                if ($prev) {
                    DB::table('suppliers')->where('id', $id)->update($d);
                } else {
                    $id = DB::table('suppliers')->insertGetId($d);
                }
            } catch (UniqueConstraintViolationException) {
                throw new ApiProblem(409, 'DUPLICATE_RESOURCE', 'Kode vendor sudah digunakan.');
            }
            $row = DB::table('suppliers')->select('id', 'code', 'name', 'country_code', 'contact_name', 'email', 'phone', 'website', 'notes', 'active')->where('id', $id)->firstOrFail();
            app(Journal::class)->audit('SupplierChanged', Subject::Supplier, $id, $actor->id, $prev ? (array) $prev : null, (array) $row);
            app(Outbox::class)->record('SupplierChanged', 'supplier', $id, ['active' => $row->active]);

            return ApiResponse::success($row);
        })->header('Cache-Control', 'private, no-store');
    }
}
