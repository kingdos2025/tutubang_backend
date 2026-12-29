<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\CreativeRunResource;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\CreativeEvent;
use App\Models\CreativeItem;
use App\Models\CreativeRun;
use App\Services\CreativeRunService;
use App\Services\MiniMaxMediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CreativeRunController extends ApiController
{
    public function __construct(protected CreativeRunService $runs) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'message_id' => ['nullable', 'integer'],
            'session_id' => ['nullable', 'integer'],
            'type' => ['nullable', Rule::in(CreativeRunService::TYPES)],
        ]);
        $query = CreativeRun::query()
            ->with('items')
            ->where('user_id', $this->user()->id);
        if ($request->filled('message_id')) {
            $query->where('chat_message_id', (int) $request->integer('message_id'));
        }
        if ($request->filled('session_id')) {
            $query->where('chat_session_id', (int) $request->integer('session_id'));
        }
        if ($request->filled('type')) {
            $query->where('type', (string) $request->string('type'));
        }
        $rows = $query->orderByDesc('id')->limit(30)->get();

        return $this->success(CreativeRunResource::collection($rows)->resolve($request));
    }

    public function store(Request $request, int $chat, int $message): JsonResponse
    {
        $session = ChatSession::query()->where('user_id', $this->user()->id)->findOrFail($chat);
        $source = ChatMessage::query()->where('session_id', $session->id)->findOrFail($message);
        $data = $request->validate([
            'type' => ['required', Rule::in(CreativeRunService::TYPES)],
            'shot_count' => ['nullable', 'integer', 'min:1', 'max:4'],
            'style' => ['nullable', 'string', Rule::in(['anime', 'cinematic', 'illustration', 'watercolor', 'manga', 'color'])],
            'aspect_ratio' => ['nullable', Rule::in(MiniMaxMediaService::ASPECT_RATIOS)],
            'page_count' => ['nullable', 'integer', 'min:1', 'max:3'],
            'panels_per_page' => ['nullable', 'integer', 'min:2', 'max:6'],
            'language' => ['nullable', Rule::in(['auto', 'zh', 'en', 'ja'])],
            'max_clips' => ['nullable', 'integer', 'min:1', 'max:8'],
            'image_model' => ['nullable', 'string', 'max:128'],
            'tts_model' => ['nullable', 'string', 'max:128'],
        ]);
        $params = ['type' => $data['type']];
        if ($data['type'] === CreativeRunService::TYPE_STORYBOARD) {
            $params += [
                'shot_count' => (int) ($data['shot_count'] ?? 2),
                'style' => in_array($data['style'] ?? '', ['anime', 'cinematic', 'illustration', 'watercolor'], true) ? $data['style'] : 'anime',
                'aspect_ratio' => $data['aspect_ratio'] ?? '1:1',
            ];
        } elseif ($data['type'] === CreativeRunService::TYPE_MANGA) {
            $params += [
                'page_count' => (int) ($data['page_count'] ?? 1),
                'panels_per_page' => (int) ($data['panels_per_page'] ?? 4),
                'style' => in_array($data['style'] ?? '', ['manga', 'color'], true) ? $data['style'] : 'manga',
            ];
        } else {
            $params += [
                'language' => $data['language'] ?? 'auto',
                'max_clips' => (int) ($data['max_clips'] ?? 6),
            ];
        }
        if (! empty($data['image_model'])) {
            $params['image_model'] = $data['image_model'];
        }
        if (! empty($data['tts_model'])) {
            $params['tts_model'] = $data['tts_model'];
        }
        $run = $this->runs->create($session, $source, $data['type'], $params);

        return $this->success(new CreativeRunResource($run->load('items')), 'AI 创作任务已创建', 202);
    }

    public function show(int $run): JsonResponse
    {
        return $this->success(new CreativeRunResource($this->ownedRun($run)->load('items')));
    }

    public function generate(Request $request, int $run): JsonResponse
    {
        $data = $request->validate([
            'item_ids' => ['nullable', 'array', 'max:30'],
            'item_ids.*' => ['integer'],
        ]);
        $updated = $this->runs->generate(
            $this->ownedRun($run),
            isset($data['item_ids']) && $data['item_ids'] !== [] ? array_map('intval', $data['item_ids']) : null,
        );

        return $this->success(new CreativeRunResource($updated->load('items')), '已开始生成', 202);
    }

    public function updateItem(Request $request, int $item): JsonResponse
    {
        $row = CreativeItem::with('run')->findOrFail($item);
        if (! $row->run || (int) $row->run->user_id !== (int) $this->user()->id) {
            abort(404);
        }
        if (in_array($row->status, ['queued', 'running'], true)) {
            throw ValidationException::withMessages(['item' => ['这一项正在生成，暂时不能编辑']]);
        }
        $data = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:160'],
            'prompt' => ['sometimes', 'nullable', 'string', 'max:1500'],
            'negative' => ['sometimes', 'nullable', 'string', 'max:600'],
            'caption' => ['sometimes', 'nullable', 'string', 'max:300'],
            'script' => ['sometimes', 'nullable', 'string', 'max:500'],
            'speaker' => ['sometimes', 'nullable', 'string', 'max:60'],
            'dialogue' => ['sometimes', 'nullable', 'array', 'max:4'],
            'dialogue.*.speaker' => ['nullable', 'string', 'max:60'],
            'dialogue.*.text' => ['required', 'string', 'max:100'],
            'dialogue.*.kind' => ['nullable', Rule::in(['speech', 'thought', 'narration'])],
        ]);

        $specBefore = $row->spec ?: [];
        $spec = $specBefore;
        if (array_key_exists('caption', $data)) {
            $spec['caption'] = trim((string) ($data['caption'] ?? ''));
        }
        if (array_key_exists('speaker', $data)) {
            $spec['speaker'] = trim((string) ($data['speaker'] ?? ''));
        }
        if (array_key_exists('script', $data)) {
            $script = trim(preg_replace('/\s+/u', ' ', (string) ($data['script'] ?? '')) ?? '');
            if ($script === '') {
                throw ValidationException::withMessages(['script' => ['台词不能为空']]);
            }
            $spec['script'] = $script;
        }
        if (array_key_exists('dialogue', $data)) {
            $dialogue = [];
            foreach (array_slice(is_array($data['dialogue']) ? $data['dialogue'] : [], 0, 4) as $line) {
                $text = trim((string) ($line['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $kind = (string) ($line['kind'] ?? 'speech');
                $dialogue[] = [
                    'speaker' => mb_substr(trim((string) ($line['speaker'] ?? '')), 0, 60),
                    'text' => mb_substr($text, 0, 100),
                    'kind' => in_array($kind, ['speech', 'thought', 'narration'], true) ? $kind : 'speech',
                ];
            }
            $spec['dialogue'] = $dialogue;
        }
        $updates = ['spec' => $spec];
        if (array_key_exists('title', $data)) {
            $updates['title'] = mb_substr(trim((string) ($data['title'] ?? '')), 0, 160) ?: $row->title;
        }
        $visualChanged = false;
        foreach (['prompt', 'negative'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = $field === 'prompt'
                    ? mb_substr(trim((string) ($data[$field] ?? '')), 0, 1500)
                    : mb_substr(trim((string) ($data[$field] ?? '')), 0, 600);
                if ($value !== (string) $row->{$field}) {
                    $visualChanged = $row->artifact_type === 'image';
                    $updates[$field] = $value;
                }
            }
        }
        $audioChanged = $row->artifact_type === 'audio'
            && (($spec['script'] ?? '') !== ($specBefore['script'] ?? '') || ($spec['speaker'] ?? '') !== ($specBefore['speaker'] ?? ''));
        $staleFile = null;
        if ($visualChanged || $audioChanged) {
            $updates = array_merge($updates, [
                'status' => 'pending',
                'artifact_type' => null,
                'file' => null,
                'billed_points' => 0,
                'error' => null,
                'started_at' => null,
                'finished_at' => null,
            ]);
            if ($row->file) {
                $staleFile = [$row->artifact_type, (string) $row->file];
            }
        }
        // 先落库再删除旧文件：避免 DB 更新失败时文件已被删、记录仍指向不存在的文件。
        $row->update($updates);
        if ($staleFile !== null) {
            $this->runs->deleteArtifactFile($staleFile[0], $staleFile[1]);
        }
        $run = $row->run;
        $this->runs->appendEvent($run, 'run.updated', ['item_id' => $row->id], $row->id);
        Log::info('creative.item.updated', [
            'run_id' => $run->id,
            'item_id' => $row->id,
            'user_id' => $this->user()->id,
            'visual_changed' => $visualChanged,
            'audio_changed' => $audioChanged,
        ]);
        $fresh = ($visualChanged || $audioChanged) ? $this->runs->syncProgress($run->id) : $run->fresh(['items']);

        return $this->success(new CreativeRunResource($fresh), '已保存修改');
    }

    public function cancel(int $run): JsonResponse
    {
        $updated = $this->runs->cancel($this->ownedRun($run));

        return $this->success(new CreativeRunResource($updated->load('items')), '任务已取消');
    }

    public function events(Request $request, int $run): StreamedResponse
    {
        $row = $this->ownedRun($run);
        $runId = (int) $row->id;
        $after = max(0, (int) $request->query('after', 0));

        return response()->stream(function () use ($runId, $after): void {
            // 不启用 ignore_user_abort(true)：客户端断开后应尽快释放 PHP-FPM worker，
            // 避免共享主机被大量僵尸 SSE 长连接耗尽（资源耗尽 DoS）。
            @set_time_limit(0);
            $cursor = $after;
            $lastPing = time();
            $deadline = time() + 120;
            echo "retry: 1500\n\n";
            $this->flushChunk();
            while (! connection_aborted()) {
                $events = CreativeEvent::query()
                    ->where('creative_run_id', $runId)
                    ->where('seq', '>', $cursor)
                    ->orderBy('seq')
                    ->limit(200)
                    ->get();
                foreach ($events as $event) {
                    $cursor = (int) $event->seq;
                    $payload = [
                        'seq' => $cursor,
                        'type' => $event->type,
                        'run_id' => $runId,
                        'item_id' => $event->creative_item_id,
                        'payload' => $event->payload ?: [],
                        'at' => optional($event->created_at)->toISOString(),
                    ];
                    echo 'id: '.$cursor."\n";
                    echo 'event: '.$event->type."\n";
                    echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
                    $this->flushChunk();
                }

                $status = CreativeRun::query()->whereKey($runId)->value('status');
                // 只有排队 / 解析 / 生成中才需要保持连接；planned 表示等待下一次用户触发生成。
                if (! in_array($status, ['queued', 'planning', 'generating'], true)) {
                    break;
                }
                if (time() >= $deadline) {
                    break;
                }
                if (time() - $lastPing >= 15) {
                    echo ": ping\n\n";
                    $this->flushChunk();
                    $lastPing = time();
                }
                usleep(500_000);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    protected function ownedRun(int $run): CreativeRun
    {
        return CreativeRun::query()
            ->where('user_id', $this->user()->id)
            ->findOrFail($run);
    }

    protected function flushChunk(): void
    {
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        @flush();
    }
}
