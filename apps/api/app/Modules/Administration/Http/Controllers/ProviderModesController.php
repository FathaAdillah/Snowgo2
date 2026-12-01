<?php

namespace App\Modules\Administration\Http\Controllers;

use App\Modules\Administration\ProviderModes;
use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Foundation\Idempotency\IdempotentMutation;
use App\Modules\Foundation\Outbox\Outbox;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiProblem;
use App\Support\Http\ApiResponse;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class ProviderModesController
{
    private const LABELS = [
        'payment' => [
            'manual' => 'Manual (transfer + verifikasi staf)',
            'rajaongkir' => 'RajaOngkir (VA & QRIS)',
        ],
        'shipping' => [
            'api_co_id' => 'api.co.id (ongkir realtime, resi manual)',
            'rajaongkir' => 'RajaOngkir penuh (AWB, pickup, label, tracking)',
        ],
    ];

    #[Response(200, type: 'array{success:bool,message:string,data:array{payment:array{value:string,revision:int,options:list<array{value:string,label:string,ready:bool,reasons:list<string>}>},shipping:array{value:string,revision:int,options:list<array{value:string,label:string,ready:bool,reasons:list<string>}>}},meta:array{request_id:string}}')]
    public function index(ProviderModes $modes): JsonResponse
    {
        $rows = DB::table('provider_modes')->pluck('revision', 'key');

        return ApiResponse::success([
            'payment' => $this->area($modes, 'payment', $modes->payment()->value, (int) $rows->get('payment', 0)),
            'shipping' => $this->area($modes, 'shipping', $modes->shipping()->value, (int) $rows->get('shipping', 0)),
        ]);
    }

    #[Response(200, type: 'array{success:bool,message:string,data:array{payment:string,shipping:string},meta:array{request_id:string}}')]
    public function publicModes(ProviderModes $modes): JsonResponse
    {
        return ApiResponse::success([
            'payment' => $modes->payment()->value,
            'shipping' => $modes->shipping()->value,
        ]);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: 'array{success:bool,message:string,data:array{value:string,revision:int},meta:array{request_id:string}}')]
    public function update(Request $request, string $area, ProviderModes $modes, IdempotentMutation $guard): JsonResponse
    {
        $allowed = match ($area) {
            'payment' => ['manual', 'rajaongkir'],
            'shipping' => ['api_co_id', 'rajaongkir'],
            default => abort(404),
        };
        $data = $request->validate([
            'value' => ['required', 'string', Rule::in($allowed)],
            'revision' => 'required|integer|min:0',
        ]);
        ApiInput::fields($request, $data);
        $authorize = function () use ($request) {
            $actor = $request->user();
            abort_unless($actor->can('admin.setting.view') && $actor->can('admin.setting.manage'), 403);
            if ($request->session()->get('staff.step_up', 0) <= now()->subMinutes(10)->timestamp) {
                throw new ApiProblem(403, 'STEP_UP_REQUIRED', 'Confirm password and a fresh TOTP code');
            }

            return 'user:'.$actor->id;
        };

        return $guard->run($request, $authorize, function () use ($request, $area, $data, $modes) {
            $row = DB::table('provider_modes')->where('key', $area)->lockForUpdate()->firstOrFail();
            if ((int) $row->revision !== (int) $data['revision']) {
                return ApiResponse::error('REVISION_CONFLICT', 'Mode telah berubah. Muat ulang sebelum menyimpan.', 409);
            }
            $reasons = $modes->readiness($area, $data['value']);
            if ($reasons !== []) {
                return ApiResponse::error('PROVIDER_NOT_READY', 'Provider belum siap digunakan.', 409, ['reasons' => $reasons]);
            }
            $revision = (int) $row->revision + 1;
            DB::table('provider_modes')->where('key', $area)->update(['value' => $data['value'], 'revision' => $revision]);
            $actorId = $request->user()->id;
            app(Journal::class)->audit('ProviderModeChanged', Subject::Setting, null, $actorId,
                ['key' => $area, 'value' => $row->value], ['key' => $area, 'value' => $data['value']]);
            app(Outbox::class)->record('ProviderModeChanged', 'provider_mode', $area === 'payment' ? 1 : 2,
                ['key' => $area, 'value' => $data['value'], 'revision' => $revision]);

            return ApiResponse::success(['value' => $data['value'], 'revision' => $revision]);
        });
    }

    /** @return array{value:string,revision:int,options:list<array{value:string,label:string,ready:bool,reasons:list<string>}>} */
    private function area(ProviderModes $modes, string $key, string $value, int $revision): array
    {
        $options = [];
        foreach (self::LABELS[$key] as $option => $label) {
            $reasons = $modes->readiness($key, $option);
            $options[] = ['value' => $option, 'label' => $label, 'ready' => $reasons === [], 'reasons' => $reasons];
        }

        return ['value' => $value, 'revision' => $revision, 'options' => $options];
    }
}
