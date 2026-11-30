<?php

namespace Database\Seeders\Trial;

use App\Modules\Foundation\Files\MalwareScanner;
use App\Modules\Foundation\Files\ScanStoredFile;
use App\Modules\Foundation\Files\StoredFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class TrialImage
{
    public static function create(string $type, int $owner, string $collection, string $label, int $actor): string
    {
        $stream = tmpfile() ?: throw new RuntimeException('Cannot create trial image.');
        try {
            $image = imagecreatetruecolor(520, 300);
            $accent = hexdec(substr(hash('sha256', $label), 0, 6)) & 0x737373;
            imagefill($image, 0, 0, $accent);
            imagestring($image, 5, 26, 112, 'SNOWE GO  /  TRIAL', 0xFFFFFF);
            imagestring($image, 5, 26, 152, $label, 0xFFFFFF);
            imagepng($image, $stream);
            $upload = new UploadedFile(stream_get_meta_data($stream)['uri'], 'trial.png', 'image/png', test: true);
            $files = app(StoredFiles::class);
            $lease = (string) Str::uuid();
            $staged = $files->stage($upload, $collection);
            DB::afterRollBack(fn () => Storage::disk('private')->delete([$staged->key, "ready/$collection/$staged->publicId/$lease"]));
            $file = $files->register($staged, $type, $owner, $collection, $actor);
            DB::table('stored_files')->where('id', $file->id)->update(['status' => 'SCANNING', 'scan_token' => $lease]);
            (new ScanStoredFile($file->id, $lease))->handle(app(MalwareScanner::class));

            return $files->requireReady($file->public_id, $type, $owner, $collection)->public_id;
        } finally {
            fclose($stream);
        }
    }
}
