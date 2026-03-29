<?php

namespace AwtTechnology\FilamentFileManager\Controllers;

use AwtTechnology\FilamentFileManager\Http\Middleware\AccessPanelPermission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FileManagerController
{
    /**
     * Register file manager routes.
     */
    public static function routes()
    {
        Route::middleware(['web', 'auth'])
            ->prefix('filament-filemanager')
            ->name('filament-filemanager.')
            ->group(function () {
                Route::get('/file-manager', [self::class, 'index'])->name('file-manager');
                Route::post('/file-manager/upload', [self::class, 'upload'])->name('upload');
                Route::post('/file-manager/rename', [self::class, 'rename'])->name('rename');
                Route::post('/file-manager/folder', [self::class, 'folder'])->name('folder');
                Route::delete('/file-manager/file', [self::class, 'delete'])->name('delete');
                Route::get('/file-manager/serve/{path}', [self::class, 'serveFile'])->where('path', '.*')->name('file-manager.serve');
                Route::get('/file-preview/{encodedPath}', function ($encodedPath) {
                    try {
                        $path = urldecode(base64_decode(strtr($encodedPath, '-_', '+/')));
                        $path = self::sanitizePath((string) $path);
                        $disk = config('filament-filemanager.disk', 'local');
                        $storage = Storage::disk($disk);

                        if ($path === null || $path === '') {
                            abort(403, 'Access denied');
                        }

                        if (!$storage->exists($path)) {
                            abort(404, 'File not found on disk: ' . $disk . ' path: ' . $path);
                        }

                        // For local disk, serve the file directly instead of redirecting
                        if ($disk === 'local') {
                            $mimeType = $storage->mimeType($path) ?: 'application/octet-stream';

                            return $storage->response($path, null, [
                                'Content-Type' => $mimeType,
                                'Cache-Control' => 'public, max-age=3600'
                            ]);
                        }

                        // For other disks, try to get the URL
                        try {
                            $url = $storage->url($path);
                            return redirect($url);
                        } catch (\Exception $e) {
                            // If URL generation fails, serve the file directly
                            $mimeType = $storage->mimeType($path) ?: 'application/octet-stream';
                            return $storage->response($path, null, [
                                'Content-Type' => $mimeType,
                                'Cache-Control' => 'public, max-age=3600'
                            ]);
                        }
                    } catch (\Exception $e) {
                        abort(500, 'File preview error: ' . $e->getMessage());
                    }
                })->where('encodedPath', '.*')->name('file-preview');

            });
    }

    /**
     * Display the file manager view with folders, files, and breadcrumbs.
     */
    public function index(Request $request)
    {
        $disk = config("filament-filemanager.disk", 'local');
        $storage = Storage::disk($disk);
        $type = $request->query('type');
        $path = self::sanitizePath((string) $request->query('path', ''));

        if ($path === null) {
            abort(403, 'Access denied');
        }

        if ($path !== '' && !$storage->directoryExists($path)) {
            $path = '';
        }

        $dirs = collect($storage->directories($path))
            ->map(function (string $directory) use ($storage) {
                return [
                    'name' => basename($directory),
                    'path' => $directory,
                    'size' => 0,
                    'mtime' => $this->lastModified($storage, $directory),
                ];
            })->values();

        $files = collect($storage->files($path))
            ->map(function (string $filePath) use ($disk, $storage) {
                $filename = basename($filePath);
                $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
                $normalized = ltrim(str_replace('\\', '/', $filePath), '/');
                $url = route('filament-filemanager.file-manager.serve', ['path' => $normalized]) . '?disk=' . urlencode($disk);

                return [
                    'name' => $filename,
                    'url' => $url,
                    'ext' => $ext,
                    'path' => $normalized,
                    'size' => $this->size($storage, $filePath),
                    'mtime' => $this->lastModified($storage, $filePath),
                ];
            })->values();

        if ($type === 'image') {
            $imageExts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            $files = $files->filter(fn($f) => in_array($f['ext'], $imageExts, true))->values();
        }
        $breadcrumbs = [];
        $acc = '';
        if ($path !== '') {
            foreach (explode('/', $path) as $seg) {
                $acc = ltrim($acc . '/' . $seg, '/');
                $breadcrumbs[] = ['name' => $seg, 'path' => $acc];
            }
        }
        return view('filament-filemanager::file-manager', [
            'type' => $type,
            'path' => $path,
            'breadcrumbs' => $breadcrumbs,
            'dirs' => $dirs,
            'files' => $files,
            'disk' => $disk,
        ]);
    }

    /**
     * Upload a file into the current storage path.
     */
    public function upload(Request $request)
    {
        $allowedMimes = config('filament-filemanager.allowed_mimes', []);
        $mimeRule = $allowedMimes ? ['mimes:' . implode(',', $allowedMimes)] : [];
        $request->validate([
            'file' => array_merge(['required', 'file'], $mimeRule),
            'path' => ['nullable', 'string'],
        ]);
        $file = $request->file('file');
        $path = self::sanitizePath((string) $request->string('path'));
        $disk = config('filament-filemanager.disk', 'local');
        $storage = Storage::disk($disk);

        if ($path === null || !$file) {
            return response()->json(['ok' => false, 'error' => 'Access denied'], 403);
        }

        if ($path !== '' && !$storage->directoryExists($path) && !$storage->makeDirectory($path)) {
            return response()->json(['ok' => false, 'error' => 'Failed to create directory'], 500);
        }

        $ext = strtolower($file->getClientOriginalExtension());
        $safeName = time() . '_' . Str::random(8) . ($ext ? '.' . $ext : '');

        $relPath = ($path ? trim($path, '/') . '/' : '') . $safeName;

        try {
            $storedPath = $storage->putFileAs($path, $file, $safeName);
            if ($storedPath === false) {
                throw new \RuntimeException('Upload failed.');
            }
        } catch (\Exception $e) {
            return response()->json(['ok' => false, 'error' => 'Failed to upload file: ' . $e->getMessage()], 500);
        }

        $size = $this->size($storage, $relPath);
        $mtime = $this->lastModified($storage, $relPath);

        // Build a public URL for the file if the disk supports it, otherwise fall back to serve route
        try {
            $publicUrl = Storage::disk($disk)->url(str_replace('\\', '/', $relPath));
        } catch (\Throwable $e) {
            $publicUrl = route('filament-filemanager.file-manager.serve', ['path' => $relPath, 'disk' => $disk]);
        }

        return response()->json([
            'ok' => true,
            'name' => $safeName,
            'path' => $relPath,
            'url' => $publicUrl,
            'ext' => $ext,
            'size' => $size,
            'mtime' => $mtime,
        ]);
    }

    /**
     * Rename a file or directory on the configured disk.
     */
    public function rename(Request $request)
    {
        $request->validate([
            'path' => ['required', 'string'],
            'name' => ['required', 'string', 'regex:/^[A-Za-z0-9_\-\.]+$/'],
        ]);
        $disk = config('filament-filemanager.disk', 'local');
        $storage = Storage::disk($disk);
        $rel = self::sanitizePath((string) $request->path);

        if ($rel === null || $rel === '') {
            return response()->json(['ok' => false, 'error' => 'Access denied'], 403);
        }

        $parent = trim(str_replace('\\', '/', dirname($rel)), '/');
        if ($parent === '.') {
            $parent = '';
        }

        $dst = $parent !== '' ? $parent . '/' . $request->name : $request->name;

        if (!$storage->exists($rel) && !$storage->directoryExists($rel)) {
            return response()->json(['ok' => false, 'error' => 'File/folder not found'], 404);
        }

        if ($storage->exists($dst) || $storage->directoryExists($dst)) {
            return response()->json(['ok' => false, 'error' => 'Target already exists'], 409);
        }

        try {
            if (!$storage->move($rel, $dst)) {
                throw new \Exception('Rename failed');
            }
        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'error' => 'Rename failed: ' . $e->getMessage(),
                'src' => $rel,
                'dst' => $dst,
            ], 422);
        }
        $newName = basename($dst);
        return response()->json(['ok' => true, 'name' => $newName]);
    }

    /**
     * Create a new directory in the requested storage path.
     */
    public function folder(Request $request)
    {
        $request->validate([
            'name' => ['required', 'string', 'regex:/^[A-Za-z0-9_\-\.]+$/'],
            'path' => ['nullable', 'string'],
        ]);
        $disk = config('filament-filemanager.disk', 'local');
        $storage = Storage::disk($disk);
        $path = self::sanitizePath((string) $request->string('path'));

        if ($path === null) {
            return response()->json(['ok' => false, 'error' => 'Access denied'], 403);
        }

        $dir = ($path ? trim($path, '/') . '/' : '') . $request->name;

        if ($storage->directoryExists($dir) || $storage->exists($dir)) {
            return response()->json(['ok' => false, 'error' => 'Folder already exists'], 409);
        }

        try {
            if (!$storage->makeDirectory($dir)) {
                throw new \Exception('Failed to create folder');
            }
        } catch (\Exception $e) {
            return response()->json(['ok' => false, 'error' => 'Failed to create folder: ' . $e->getMessage()], 500);
        }
        return response()->json(['ok' => true]);
    }

    /**
     * Delete a file or directory from the configured disk.
     */
    public function delete(Request $request)
    {
        try {
            $request->validate([
                'path' => ['required', 'string'],
            ]);
            $disk = config('filament-filemanager.disk', 'local');
            $storage = Storage::disk($disk);
            $rel = self::sanitizePath((string) $request->path);

            if ($rel === null || $rel === '') {
                return response()->json(['ok' => false, 'error' => 'Access denied'], 403);
            }

            $isFile = $storage->exists($rel);
            $isDirectory = $storage->directoryExists($rel);

            if (!$isFile && !$isDirectory) {
                return response()->json(['ok' => false, 'error' => 'File or directory not found'], 404);
            }

            if ($isDirectory) {
                if (!$storage->deleteDirectory($rel)) {
                    throw new \Exception('Failed to delete directory');
                }
            } else {
                if (!$storage->delete($rel)) {
                    throw new \Exception('Failed to delete file');
                }
            }

            return response()->json(['ok' => true]);
        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'error' => 'Failed to delete file or directory: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Stream a stored file response by sanitized relative path.
     */
    public function serveFile(Request $request, $path)
    {
        $disk = config('filament-filemanager.disk', 'local');
        $storage = Storage::disk($disk);
        $normalizedPath = self::sanitizePath((string) $path);

        if ($normalizedPath === null || $normalizedPath === '' || !$storage->exists($normalizedPath)) {
            abort(404, 'File not found');
        }

        $mime = $storage->mimeType($normalizedPath) ?: 'application/octet-stream';

        return $storage->response($normalizedPath, null, ['Content-Type' => $mime]);
    }

    /**
     * Normalize and validate a relative path; returns null when invalid.
     */
    private static function sanitizePath(string $path): ?string
    {
        $normalized = trim(str_replace('\\', '/', $path), '/');

        if ($normalized === '') {
            return '';
        }

        $segments = explode('/', $normalized);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        return implode('/', $segments);
    }

    /**
     * Read file size from storage with a safe fallback.
     */
    private function size($storage, string $path): int
    {
        try {
            return (int) $storage->size($path);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Read last modified timestamp from storage with a safe fallback.
     */
    private function lastModified($storage, string $path): ?int
    {
        try {
            return (int) $storage->lastModified($path);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
