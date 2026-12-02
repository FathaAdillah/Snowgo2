<?php

namespace App\Modules\Procurement;

use App\Models\User;
use App\Modules\Foundation\Files\FileOwnerPolicy;
use Illuminate\Support\Facades\DB;

final class VendorReceiptArchive implements FileOwnerPolicy
{
    public function forUpload(User $actor, bool $staff, string $reference, string $collection): ?int
    {
        if (! ctype_digit($reference) || ! $actor->can('procurement.batch.manage')) {
            return null;
        }

        return $this->canView($actor, $staff, (int) $reference, $collection) ? (int) $reference : null;
    }

    public function canView(User $actor, bool $staff, int $ownerId, string $collection): bool
    {
        return $staff && $collection === 'vendor_receipt' && $actor->can('procurement.batch.view')
            && DB::table('procurement_vendor_shipments')->where('id', $ownerId)->exists();
    }
}
