<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * 管理台图片上传：角色卡封面 / 头像、世界书封面等。
 * 文件落在 storage/app/uploads/{scope}/，通过公开只读路由访问（随机 UUID 文件名）。
 */
class MediaUploadController extends ApiController
{
    private const SCOPES = ['characters', 'worldbooks'];

    private const MIME_EXT = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    private const EXT_MIME = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
    ];

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => 'required|file|image|mimes:jpg,jpeg,png,webp,gif|max:8192',
            'scope' => 'nullable|string|in:characters,worldbooks',
        ]);

        $file = $request->file('file');
        $scope = $data['scope'] ?? 'characters';
        $user = $this->user();
        if (! $user) {
            abort(401, '请先登录');
        }
        // 普通登录用户只能上传自己的角色卡封面 / 头像素材；世界书封面等其它范围仍限管理员。
        if ($scope !== 'characters' && ! $user->isAdmin()) {
            abort(403, '仅管理员可上传该类型的图片');
        }
        $mime = (string) $file->getMimeType();
        $ext = self::MIME_EXT[$mime] ?? null;
        if ($ext === null) {
            return $this->fail('仅支持 JPG、PNG、WebP、GIF 图片', 422);
        }

        $name = Str::uuid()->toString().'.'.$ext;
        $dir = storage_path('app/uploads/'.$scope);
        $size = (int) $file->getSize();

        try {
            File::ensureDirectoryExists($dir);
            $file->move($dir, $name);
        } catch (Throwable $e) {
            return $this->fail('图片保存失败，请稍后重试', 500);
        }

        return $this->success([
            'url' => '/api/v1/media/uploads/'.$scope.'/'.$name,
            'scope' => $scope,
            'name' => $name,
            'size' => $size,
            'mime' => $mime,
        ], '图片已上传', 201);
    }

    public function show(string $scope, string $file): BinaryFileResponse|JsonResponse
    {
        if (
            ! in_array($scope, self::SCOPES, true)
            || ! preg_match('/^[a-f0-9-]{36}\.([a-z0-9]{3,4})$/i', $file, $matches)
        ) {
            return $this->fail('文件不存在', 404);
        }

        $ext = strtolower($matches[1]);
        if (! isset(self::EXT_MIME[$ext])) {
            return $this->fail('文件不存在', 404);
        }

        $path = storage_path('app/uploads/'.$scope.'/'.$file);
        if (! is_file($path)) {
            return $this->fail('文件不存在', 404);
        }

        return response()->file($path, [
            'Content-Type' => self::EXT_MIME[$ext],
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
