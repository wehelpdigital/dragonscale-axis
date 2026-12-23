<?php

namespace App\Http\Controllers\resortGuruAdmin;

use App\Http\Controllers\Controller;
use App\Models\RgMedia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Support\RgDb;

class RgMediaController extends Controller
{
    /**
     * Build a public URL for an rg_media row. Files live on the frontend app,
     * not this admin app, so we route through the configured frontend base URL.
     * Absolute http(s) paths in rg_media.path are returned as-is.
     */
    public static function mediaUrl(string $path): string
    {
        if (preg_match('#^https?://#i', $path)) return $path;
        return \App\Support\RgFrontend::urlFor('storage/' . ltrim($path, '/'));
    }

    public function index(Request $request)
    {
        if (!RgDb::schema()->hasTable('rg_media')) {
            return view('resortGuruAdmin.pending', ['title' => 'Media Library']);
        }
        $kind = $request->input('kind');
        $source = $request->input('source');
        $q = trim((string) $request->input('q', ''));

        $query = RgDb::table('rg_media')->orderByDesc('id');
        if ($kind) $query->where('kind', $kind);
        if ($source) $query->where('source', $source);
        if ($q !== '') {
            $query->where(function ($w) use ($q) {
                $w->where('filename', 'LIKE', "%$q%")
                  ->orWhere('alt', 'LIKE', "%$q%")
                  ->orWhere('caption', 'LIKE', "%$q%")
                  ->orWhere('credit', 'LIKE', "%$q%");
            });
        }
        $media = $query->paginate(48)->withQueryString();

        $stats = [
            'total' => RgDb::table('rg_media')->count(),
            'images' => RgDb::table('rg_media')->where('kind', 'image')->count(),
            'videos' => RgDb::table('rg_media')->where('kind', 'video')->count(),
            'size_mb' => round((int) RgDb::table('rg_media')->sum('size_bytes') / 1024 / 1024, 2),
        ];
        $sources = RgDb::table('rg_media')->select('source', DB::raw('COUNT(*) as c'))
            ->groupBy('source')->orderByDesc('c')->get();

        return view('resortGuruAdmin.media-library', compact('media', 'stats', 'sources', 'kind', 'source', 'q'));
    }

    public function show(Request $request)
    {
        $id = (int) $request->input('id');
        $item = RgDb::table('rg_media')->where('id', $id)->first();
        if (!$item) abort(404);
        // Where this image is used
        $usedIn = RgDb::table('rg_content_blocks')
            ->where('block_type', 'image')
            ->where('payload_json', 'LIKE', '%' . addslashes($item->path) . '%')
            ->get(['id', 'owner_type', 'owner_id', 'sort_order']);
        return view('resortGuruAdmin.media-show', compact('item', 'usedIn'));
    }

    public function upload(Request $request)
    {
        $request->validate(['file' => 'required|file|max:51200|mimes:jpg,jpeg,png,gif,webp,svg,mp4,webm,mov']);
        $file = $request->file('file');
        $folder = 'rg-media/uploads/' . date('Y/m');
        // the site's bucket when it is set, else the site's storage/app/public folder (App\Support\RgFiles)
        $saved = \App\Support\RgFiles::store($file, $folder, \App\Support\RgFiles::safeName($file->getClientOriginalName(), $file->getClientOriginalExtension() ?: 'jpg'));
        $path = $saved['path'];
        $kind = str_starts_with($saved['mime'], 'video/') ? 'video' : 'image';

        $id = RgDb::table('rg_media')->insertGetId([
            'filename' => $file->getClientOriginalName(),
            'path' => $path,
            'mime' => $saved['mime'],
            'size_bytes' => $saved['size'],
            'kind' => $kind,
            'width' => $saved['width'],
            'height' => $saved['height'],
            'meta_json' => $saved['meta_json'],
            'alt' => (string) $request->input('alt', ''),
            'caption' => (string) $request->input('caption', ''),
            'source' => 'admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'ok' => true,
            'id' => $id,
            'path' => $path,
            'url' => self::mediaUrl($path),
            'kind' => $kind,
        ]);
    }

    public function destroy(Request $request)
    {
        $id = (int) $request->input('id');
        $item = RgDb::table('rg_media')->where('id', $id)->first();
        if (!$item) abort(404);
        RgDb::table('rg_media')->where('id', $id)->delete();
        // A file this admin put in the site's bucket goes with its row (unless another row still
        // uses it). Library files in the site's deploy stay: removing one takes a commit there.
        $meta = json_decode((string) ($item->meta_json ?? ''), true);
        if (($meta['disk'] ?? '') === 'bucket' && !RgDb::table('rg_media')->where('path', $item->path)->exists()) {
            \App\Support\RgFiles::delete($item->path);
        }
        return response()->json(['ok' => true]);
    }

    public function updateMeta(Request $request)
    {
        $id = (int) $request->input('id');
        $data = $request->validate([
            'alt' => 'nullable|string|max:500',
            'caption' => 'nullable|string|max:500',
            'credit' => 'nullable|string|max:500',
        ]);
        $data['updated_at'] = now();
        RgDb::table('rg_media')->where('id', $id)->update($data);
        return response()->json(['ok' => true]);
    }
}
