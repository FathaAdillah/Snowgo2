<?php

namespace App\Modules\Invoicing\Http;

use App\Modules\Foundation\Files\StoredFiles;
use App\Modules\Invoicing\InvoiceDirectory;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiResponse;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class InvoiceController
{
    #[Response(200, 'Invoices', type: InvoiceDirectory::PAGE)]
    #[Response(403, 'Verified identity and read access required', type: ApiResponse::ERROR_SCHEMA)]
    public function index(Request $request): JsonResponse
    {
        $owner = $this->owner($request);
        $data = $request->validate([...ApiInput::PAGE, 'order' => 'sometimes|required|string|max:40', 'status' => 'sometimes|required|string|in:ISSUED,VOID,PAID',
            'from' => 'sometimes|required|date_format:Y-m-d', 'to' => 'sometimes|required|date_format:Y-m-d',
            'group' => 'sometimes|required|string|in:payment,tax,shipping', 'summary' => 'sometimes|required|string|in:1']);
        ApiInput::fields($request, $data);
        if (isset($data['from'],$data['to']) && $data['to'] < $data['from']) {
            throw ValidationException::withMessages(['to' => 'Must not precede from.']);
        }
        $rows = InvoiceDirectory::rows($owner)->when($data['order'] ?? null, fn ($q, $s) => $q->where('o.number', $s));
        if ($from = $request->date('from', tz: 'Asia/Jakarta')) {
            $rows->where('i.issued_at', '>=', $from->startOfDay()->toIso8601String());
        }
        if ($to = $request->date('to', tz: 'Asia/Jakarta')) {
            $rows->where('i.issued_at', '<', $to->startOfDay()->addDay()->toIso8601String());
        }
        $meta = [];
        if (isset($data['summary'])) {
            $counts = (clone $rows)->select('i.status')->selectRaw('count(*) as n')->groupBy('i.status')->pluck('n', 'i.status');
            $meta['summary'] = ['total' => (int) $counts->sum(), 'issued' => (int) $counts->get('ISSUED', 0), 'paid' => (int) $counts->get('PAID', 0)];
        }
        $types = match ($data['group'] ?? null) {
            'payment' => ['PRODUCT'],
            'tax' => ['IMPORT_TAX', 'INTERNATIONAL_SHIPPING'],
            'shipping' => ['DOMESTIC_SHIPPING'],
            default => [],
        };
        if ($types !== []) {
            $rows->whereExists(fn ($q) => $q->selectRaw('1')->from('invoice_items as item')->whereColumn('item.invoice_id', 'i.id')->whereIn('item.line_type', $types));
        }
        if (($data['group'] ?? null) === 'shipping') {
            $rows->whereIn('o.selling_method', ['PREORDER', 'REQUEST_ORDER'])->where('i.purpose', 'ADDITIONAL_CHARGE');
        }
        $p = $rows->when($data['status'] ?? null, fn ($q, $s) => $q->where('i.status', $s))->orderByDesc('i.id')
            ->paginate((int) ($data['per_page'] ?? 20), page: (int) ($data['page'] ?? 1));

        return ApiResponse::success(array_map(InvoiceDirectory::data(...), $p->items()), meta: $meta + ['page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total(), 'last_page' => $p->lastPage()])->header('Cache-Control', 'private, no-store');
    }

    #[Response(200, 'Invoice snapshot', type: InvoiceDirectory::ONE)]
    #[Response(403, 'Verified identity and read access required', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(404, 'Not found', type: ApiResponse::ERROR_SCHEMA)]
    public function show(Request $request, string $number): JsonResponse
    {
        ApiInput::fields($request, []);

        return self::one($number, $this->owner($request));
    }

    public static function one(string $number, ?int $owner): JsonResponse
    {
        $row = InvoiceDirectory::rows($owner)->addSelect('i.order_id')->where('i.number', $number)->first() ?? abort(404);

        $orderId = $row->order_id;
        unset($row->order_id);
        $data = InvoiceDirectory::data($row);
        if ($owner === null && $row->purpose === 'DEPOSIT' && $row->status === 'PAID' && $row->order_status === 'CONFIRMED') {
            $data['balance_preview'] = \App\Modules\Invoicing\BalanceInvoices::preview($orderId);
        }

        return ApiResponse::success($data)->header('Cache-Control', 'private, no-store');
    }

    #[Response(200, 'Five-minute private URL', type: InvoiceDirectory::DOWNLOAD)]
    #[Response(403, 'Verified identity and download access required', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(404, 'Not found', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(409, 'FILE_NOT_READY', type: ApiResponse::ERROR_SCHEMA)]
    public function pdf(Request $request, string $number, StoredFiles $files): JsonResponse
    {
        ApiInput::fields($request, []);
        $row = InvoiceDirectory::rows($this->owner($request))->where('i.number', $number)->select('i.id', 'd.file_id')->first() ?? abort(404);

        return ApiResponse::success($files->downloadBound($row->file_id, 'invoice', $row->id, 'invoice_pdf', $request->user()->id))->header('Cache-Control', 'private, no-store');
    }

    private function owner(Request $request): ?int
    {
        return $request->routeIs('invoices.staff.*') ? null : $request->user()->id;
    }
}
