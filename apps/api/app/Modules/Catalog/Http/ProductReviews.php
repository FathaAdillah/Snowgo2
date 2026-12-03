<?php

namespace App\Modules\Catalog\Http;

use App\Modules\Catalog\ProductDirectory;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiResponse;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProductReviews
{
    private const PAGE = 'meta:array{request_id:string,page:int,last_page:int,total:int}';

    private const ROW = 'rating:int,comment:string,submitted_at:string';

    private const RESULT = 'array{success:bool,message:string,data:array{status:string},meta:array{request_id:string}}';

    private function product(string $slug): int
    {
        return ProductDirectory::published()->where('slug', $slug)->value('id') ?? abort(404);
    }

    private function purchased(int $product, int $user): ?int
    {
        return DB::table('order_items as i')->join('orders as o', 'o.id', '=', 'i.order_id')
            ->join('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->where(['v.product_id' => $product, 'o.user_id' => $user, 'o.status' => 'COMPLETED'])
            ->whereColumn('i.qty', '>', 'i.cancelled_qty')->orderBy('i.id')->value('i.id');
    }

    #[Response(200, 'Approved buyer reviews', type: 'array{success:bool,message:string,data:list<array{'.self::ROW.'}>,'.self::PAGE.'}')]
    public function index(Request $request, string $slug): JsonResponse
    {
        $input = $request->validate(ApiInput::PAGE);
        $p = DB::table('product_reviews')->where(['product_id' => $this->product($slug), 'status' => 'APPROVED'])
            ->orderByDesc('id')->paginate($input['per_page'] ?? 10, ['rating', 'comment', 'submitted_at'], page: $input['page'] ?? 1);

        return ApiResponse::success($p->items(), meta: ['page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'total' => $p->total()]);
    }

    #[Response(200, 'Own eligibility', type: 'array{success:bool,message:string,data:array{eligible:bool,status:string|null},meta:array{request_id:string}}')]
    public function mine(Request $request, string $slug): JsonResponse
    {
        $product = $this->product($slug);
        $user = $request->user()->id;
        $status = DB::table('product_reviews')->where(['product_id' => $product, 'user_id' => $user])->value('status');

        return ApiResponse::success(['eligible' => $status === null && $this->purchased($product, $user) !== null, 'status' => $status])->header('Cache-Control', 'private, no-store');
    }

    #[Response(200, 'Submitted for moderation', type: self::RESULT)]
    public function submit(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate(['rating' => 'required|integer|between:1,5', 'comment' => 'required|string|max:1500']);
        ApiInput::fields($request, $data);
        $product = $this->product($slug);
        $user = $request->user()->id;
        $item = $this->purchased($product, $user) ?? abort(403, 'Ulasan hanya untuk pembeli dengan pesanan selesai.');
        $inserted = DB::table('product_reviews')->insertOrIgnore($data + ['product_id' => $product, 'user_id' => $user, 'order_item_id' => $item]);
        abort_unless($inserted, 409, 'Kamu sudah mengirim ulasan untuk produk ini.');

        return ApiResponse::success(['status' => 'PENDING'])->header('Cache-Control', 'private, no-store');
    }

    #[Response(200, 'Pending product reviews', type: 'array{success:bool,message:string,data:list<array{id:int,'.self::ROW.'}>,'.self::PAGE.'}')]
    public function queue(Request $request, int $product): JsonResponse
    {
        $input = $request->validate(ApiInput::PAGE);
        $p = DB::table('product_reviews')->where(['product_id' => $product, 'status' => 'PENDING'])
            ->orderBy('id')->paginate($input['per_page'] ?? 20, ['id', 'rating', 'comment', 'submitted_at'], page: $input['page'] ?? 1);

        return ApiResponse::success($p->items(), meta: ['page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'total' => $p->total()])->header('Cache-Control', 'private, no-store');
    }

    #[Response(200, 'Moderation decision recorded', type: self::RESULT)]
    public function decide(Request $request, int $product, int $review): JsonResponse
    {
        $data = $request->validate(['status' => 'required|string|in:APPROVED,REJECTED']);
        ApiInput::fields($request, $data);
        $changed = DB::table('product_reviews')->where(['product_id' => $product, 'id' => $review, 'status' => 'PENDING'])
            ->update($data + ['moderated_by' => $request->user()->id, 'moderated_at' => now()]);
        abort_unless($changed, 409, 'Ulasan tidak lagi menunggu moderasi.');

        return ApiResponse::success($data)->header('Cache-Control', 'private, no-store');
    }
}
