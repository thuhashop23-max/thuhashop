<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GitHubDeployWebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        $secret = (string) config('services.github_deploy.secret', '');
        if ($secret === '') {
            return response()->json(['status' => 'disabled'], 503);
        }

        $signature = (string) $request->header('X-Hub-Signature-256', '');
        $payload = $request->getContent();
        $expected = 'sha256=' . hash_hmac('sha256', $payload, $secret);

        if ($signature === '' || !hash_equals($expected, $signature)) {
            return response()->json(['status' => 'unauthorized'], 403);
        }

        $event = (string) $request->header('X-GitHub-Event', '');
        if ($event === 'ping') {
            return response()->json(['status' => 'pong']);
        }

        if ($event !== 'push') {
            return response()->json(['status' => 'ignored', 'event' => $event]);
        }

        $data = json_decode($payload, true) ?: [];
        $branch = (string) config('services.github_deploy.branch', 'main');
        $expectedRef = 'refs/heads/' . $branch;

        if (($data['ref'] ?? '') !== $expectedRef) {
            return response()->json(['status' => 'ignored', 'reason' => 'branch_mismatch']);
        }

        $triggerPath = (string) config('services.github_deploy.trigger_path', '');
        if ($triggerPath === '') {
            $triggerPath = dirname(base_path(), 2) . '/.main-env/deploy.trigger';
        }

        $dir = dirname($triggerPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $meta = json_encode([
            'queued_at' => now()->toIso8601String(),
            'ref' => $data['ref'] ?? '',
            'after' => $data['after'] ?? '',
            'pusher' => $data['pusher']['name'] ?? '',
        ], JSON_UNESCAPED_SLASHES);

        if (@file_put_contents($triggerPath, $meta . "\n", LOCK_EX) === false) {
            return response()->json(['status' => 'error', 'message' => 'Could not write trigger file'], 500);
        }

        return response()->json([
            'status' => 'queued',
            'commit' => $data['after'] ?? null,
        ], 202);
    }
}
