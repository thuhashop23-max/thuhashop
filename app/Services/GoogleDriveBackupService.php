<?php

namespace App\Services;

use App\Models\Backup;
use App\Models\BackupSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class GoogleDriveBackupService
{
    private const AUTH_ENDPOINT = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    private const USERINFO_ENDPOINT = 'https://www.googleapis.com/oauth2/v2/userinfo';
    private const DRIVE_FILES_ENDPOINT = 'https://www.googleapis.com/drive/v3/files';
    private const DRIVE_UPLOAD_ENDPOINT = 'https://www.googleapis.com/upload/drive/v3/files';
    private const DRIVE_ABOUT_ENDPOINT = 'https://www.googleapis.com/drive/v3/about';
    private const REVOKE_ENDPOINT = 'https://oauth2.googleapis.com/revoke';

    // 4MB chunk size (exact multiple of 256KB required by Google Drive Resumable Upload API)
    private const UPLOAD_CHUNK_BYTES = 4 * 1024 * 1024;

    public function getRedirectUri(?string $requestRoot = null): string
    {
        $base = $requestRoot ? rtrim($requestRoot, '/') : rtrim((string) config('app.url', 'http://localhost'), '/');
        return $base . '/api/admin/backups/google-drive/callback';
    }

    /**
     * Build the "Continue with Google" OAuth 2.0 authorization URL.
     */
    public function buildAuthorizationUrl(int $adminUserId, ?string $requestRoot = null): string
    {
        $settings = BackupSetting::current();
        $clientId = $settings->getEffectiveGoogleClientId();
        $clientSecret = $settings->getGoogleClientSecret();

        if (empty($clientId) || empty($clientSecret)) {
            throw new RuntimeException('Google OAuth Client ID এবং Client Secret সেট করা নেই। অনুগ্রহ করে নিচের "Google OAuth Setup" সেকশনে Client ID ও Secret সংরক্ষণ করুন।');
        }

        $redirectUri = $this->getRedirectUri($requestRoot);
        $state = Str::random(48);

        Cache::put("gdrive_oauth_state:{$state}", [
            'user_id' => $adminUserId,
            'redirect_uri' => $redirectUri,
            'created_at' => now()->timestamp,
        ], now()->addMinutes(15));

        $params = [
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', [
                'https://www.googleapis.com/auth/drive.file',
                'https://www.googleapis.com/auth/userinfo.email',
                'https://www.googleapis.com/auth/userinfo.profile',
            ]),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ];

        return self::AUTH_ENDPOINT . '?' . http_build_query($params);
    }

    /**
     * Exchange OAuth callback code for access + refresh tokens and persist connected Google account.
     */
    public function handleOAuthCallback(string $code, string $state): BackupSetting
    {
        $cachedState = Cache::pull("gdrive_oauth_state:{$state}");
        if (! is_array($cachedState) || empty($cachedState['redirect_uri'])) {
            throw new RuntimeException('Invalid or expired Google authentication state. Please try "Continue with Google" again.');
        }

        $settings = BackupSetting::current();
        $clientId = $settings->getEffectiveGoogleClientId();
        $clientSecret = $settings->getGoogleClientSecret();

        if (empty($clientId) || empty($clientSecret)) {
            throw new RuntimeException('Google OAuth credentials are missing.');
        }

        $tokenResponse = Http::asForm()
            ->timeout(30)
            ->post(self::TOKEN_ENDPOINT, [
                'code' => $code,
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'redirect_uri' => $cachedState['redirect_uri'],
                'grant_type' => 'authorization_code',
            ]);

        if (! $tokenResponse->successful()) {
            $err = $tokenResponse->json('error_description') ?? $tokenResponse->json('error') ?? $tokenResponse->body();
            throw new RuntimeException("Google token exchange failed: {$err}");
        }

        $tokenData = $tokenResponse->json();
        $accessToken = $tokenData['access_token'] ?? null;
        $refreshToken = $tokenData['refresh_token'] ?? null;
        $expiresIn = (int) ($tokenData['expires_in'] ?? 3600);

        if (empty($accessToken)) {
            throw new RuntimeException('Google did not return an access token.');
        }

        // Fetch Google account profile
        $userInfoResponse = Http::withToken($accessToken)
            ->timeout(20)
            ->get(self::USERINFO_ENDPOINT);

        $userInfo = $userInfoResponse->successful() ? $userInfoResponse->json() : [];

        $settings->setGoogleAccessToken($accessToken);
        if (! empty($refreshToken)) {
            $settings->setGoogleRefreshToken($refreshToken);
        }
        $settings->google_token_expires_at = now()->addSeconds(max(60, $expiresIn - 60));
        $settings->google_connected = true;
        $settings->google_account_email = $userInfo['email'] ?? $settings->google_account_email;
        $settings->google_account_name = $userInfo['name'] ?? $settings->google_account_name;
        $settings->google_account_avatar = $userInfo['picture'] ?? $settings->google_account_avatar;
        $settings->save();

        // Ensure backup folder exists in Google Drive
        try {
            $this->ensureBackupFolder($settings, $accessToken);
        } catch (\Throwable $e) {
            Log::warning('Could not pre-create Google Drive backup folder: ' . $e->getMessage());
        }

        return $settings->fresh();
    }

    /**
     * Get a valid access token, automatically refreshing via refresh_token when expired.
     */
    public function getValidAccessToken(?BackupSetting $settings = null): string
    {
        $settings = $settings ?? BackupSetting::current();

        if (! $settings->google_connected) {
            throw new RuntimeException('Google Drive is not connected. Please click "Continue with Google" first.');
        }

        $accessToken = $settings->getGoogleAccessToken();
        $expiresAt = $settings->google_token_expires_at;

        if (! empty($accessToken) && $expiresAt && now()->addMinutes(5)->lt($expiresAt)) {
            return $accessToken;
        }

        $refreshToken = $settings->getGoogleRefreshToken();
        if (empty($refreshToken)) {
            throw new RuntimeException('Google Drive session expired and no refresh token is stored. Please reconnect Google Drive.');
        }

        $clientId = $settings->getEffectiveGoogleClientId();
        $clientSecret = $settings->getGoogleClientSecret();
        if (empty($clientId) || empty($clientSecret)) {
            throw new RuntimeException('Google OAuth Client ID/Secret missing; cannot refresh token.');
        }

        $response = Http::asForm()
            ->timeout(30)
            ->post(self::TOKEN_ENDPOINT, [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'refresh_token' => $refreshToken,
                'grant_type' => 'refresh_token',
            ]);

        if (! $response->successful()) {
            $err = $response->json('error_description') ?? $response->json('error') ?? $response->body();
            throw new RuntimeException("Failed to refresh Google Drive access token: {$err}");
        }

        $data = $response->json();
        $newAccessToken = $data['access_token'] ?? null;
        $expiresIn = (int) ($data['expires_in'] ?? 3600);

        if (empty($newAccessToken)) {
            throw new RuntimeException('Google token refresh returned an empty access token.');
        }

        $settings->setGoogleAccessToken($newAccessToken);
        if (! empty($data['refresh_token'])) {
            $settings->setGoogleRefreshToken($data['refresh_token']);
        }
        $settings->google_token_expires_at = now()->addSeconds(max(60, $expiresIn - 60));
        $settings->save();

        return $newAccessToken;
    }

    /**
     * Find or create the dedicated Google Drive folder for website backups.
     */
    public function ensureBackupFolder(BackupSetting $settings, ?string $accessToken = null): string
    {
        $accessToken = $accessToken ?? $this->getValidAccessToken($settings);
        $folderName = trim((string) ($settings->google_drive_folder_name ?: 'MonologueEdu Backups'));

        // Verify cached folder ID still exists and is not trashed
        if (! empty($settings->google_drive_folder_id)) {
            $check = Http::withToken($accessToken)
                ->timeout(20)
                ->get(self::DRIVE_FILES_ENDPOINT . '/' . $settings->google_drive_folder_id, [
                    'fields' => 'id,name,trashed',
                ]);

            if ($check->successful() && ! $check->json('trashed') && $check->json('name') === $folderName) {
                return (string) $check->json('id');
            }
        }

        // Search for an existing folder with that name
        $escapedName = str_replace("'", "\\'", $folderName);
        $search = Http::withToken($accessToken)
            ->timeout(20)
            ->get(self::DRIVE_FILES_ENDPOINT, [
                'q' => "mimeType='application/vnd.google-apps.folder' and name='{$escapedName}' and trashed=false",
                'fields' => 'files(id,name)',
                'pageSize' => 1,
            ]);

        if ($search->successful()) {
            $files = $search->json('files', []);
            if (! empty($files[0]['id'])) {
                $folderId = (string) $files[0]['id'];
                $settings->update(['google_drive_folder_id' => $folderId]);
                return $folderId;
            }
        }

        // Create the folder
        $create = Http::withToken($accessToken)
            ->timeout(20)
            ->post(self::DRIVE_FILES_ENDPOINT . '?fields=id,name', [
                'name' => $folderName,
                'mimeType' => 'application/vnd.google-apps.folder',
            ]);

        if (! $create->successful() || empty($create->json('id'))) {
            $err = $create->json('error.message') ?? $create->body();
            throw new RuntimeException("Could not create Google Drive folder '{$folderName}': {$err}");
        }

        $folderId = (string) $create->json('id');
        $settings->update(['google_drive_folder_id' => $folderId]);

        return $folderId;
    }

    /**
     * Upload a backup archive to Google Drive using chunked Resumable Upload API v3.
     * Streams directly from disk in 4MB chunks so even large backups use minimal RAM.
     */
    public function uploadBackup(Backup $backup, ?BackupSetting $settings = null): Backup
    {
        $settings = $settings ?? BackupSetting::current();
        $filePath = $backup->absoluteFilePath();

        if (! $filePath || ! is_file($filePath)) {
            throw new RuntimeException('Local backup file does not exist on disk.');
        }

        @set_time_limit(0);

        $fileSize = (int) filesize($filePath);
        if ($fileSize <= 0) {
            throw new RuntimeException('Backup file is empty and cannot be uploaded.');
        }

        $mimeType = str_ends_with($backup->filename, '.zip') ? 'application/zip' : 'application/gzip';

        try {
            $accessToken = $this->getValidAccessToken($settings);
            $folderId = $this->ensureBackupFolder($settings, $accessToken);

            // Step 1: Initiate Resumable Upload Session
            $initResponse = Http::withToken($accessToken)
                ->withHeaders([
                    'X-Upload-Content-Type' => $mimeType,
                    'X-Upload-Content-Length' => (string) $fileSize,
                ])
                ->timeout(30)
                ->post(self::DRIVE_UPLOAD_ENDPOINT . '?uploadType=resumable&fields=id,name,webViewLink,size', [
                    'name' => $backup->filename,
                    'parents' => [$folderId],
                    'description' => sprintf(
                        '%s backup (%s) created at %s',
                        config('app.name', 'Monologue Edu'),
                        $backup->scope,
                        optional($backup->created_at)->toIso8601String()
                    ),
                ]);

            if (! $initResponse->successful()) {
                $err = $initResponse->json('error.message') ?? $initResponse->body();
                throw new RuntimeException("Google Drive upload initialization failed: {$err}");
            }

            $uploadUri = $initResponse->header('Location');
            if (empty($uploadUri)) {
                throw new RuntimeException('Google Drive did not return a resumable upload Location URL.');
            }

            // Step 2: Stream file in 4MB chunks
            $handle = @fopen($filePath, 'rb');
            if (! $handle) {
                throw new RuntimeException("Unable to open backup file for Google Drive upload: {$filePath}");
            }

            $uploadedMeta = null;
            try {
                $offset = 0;
                while (! feof($handle) && $offset < $fileSize) {
                    $chunk = fread($handle, self::UPLOAD_CHUNK_BYTES);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }

                    $chunkLen = strlen($chunk);
                    $rangeEnd = $offset + $chunkLen - 1;

                    $chunkResponse = Http::withHeaders([
                        'Content-Length' => (string) $chunkLen,
                        'Content-Type' => $mimeType,
                        'Content-Range' => "bytes {$offset}-{$rangeEnd}/{$fileSize}",
                    ])
                        ->timeout(120)
                        ->withBody($chunk, $mimeType)
                        ->put($uploadUri);

                    $status = $chunkResponse->status();
                    if ($status === 200 || $status === 201) {
                        $uploadedMeta = $chunkResponse->json();
                        break;
                    }

                    if ($status !== 308) {
                        $err = $chunkResponse->json('error.message') ?? $chunkResponse->body();
                        throw new RuntimeException("Google Drive chunk upload failed (HTTP {$status}): {$err}");
                    }

                    $offset += $chunkLen;
                }
            } finally {
                fclose($handle);
            }

            if (empty($uploadedMeta['id'])) {
                throw new RuntimeException('Google Drive upload completed without returning a file ID.');
            }

            $fileId = (string) $uploadedMeta['id'];
            $webViewLink = $uploadedMeta['webViewLink'] ?? "https://drive.google.com/file/d/{$fileId}/view";

            $backup->update([
                'google_drive_uploaded' => true,
                'google_drive_file_id' => $fileId,
                'google_drive_file_url' => $webViewLink,
                'google_drive_error' => null,
                'google_drive_uploaded_at' => now(),
            ]);

            return $backup->fresh();
        } catch (\Throwable $e) {
            $backup->update([
                'google_drive_error' => Str::limit($e->getMessage(), 1000),
            ]);
            throw $e;
        }
    }

    /**
     * Delete a file from Google Drive.
     */
    public function deleteFile(string $fileId, ?BackupSetting $settings = null): bool
    {
        $settings = $settings ?? BackupSetting::current();
        if (! $settings->google_connected || empty($fileId)) {
            return false;
        }

        try {
            $accessToken = $this->getValidAccessToken($settings);
            $res = Http::withToken($accessToken)
                ->timeout(20)
                ->delete(self::DRIVE_FILES_ENDPOINT . '/' . $fileId);

            return $res->successful() || $res->status() === 404;
        } catch (\Throwable $e) {
            Log::warning("Failed to delete Google Drive file {$fileId}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Test active Google Drive connection and fetch storage quota info.
     */
    public function testConnection(?BackupSetting $settings = null): array
    {
        $settings = $settings ?? BackupSetting::current();
        $accessToken = $this->getValidAccessToken($settings);
        $folderId = $this->ensureBackupFolder($settings, $accessToken);

        $about = Http::withToken($accessToken)
            ->timeout(20)
            ->get(self::DRIVE_ABOUT_ENDPOINT, [
                'fields' => 'user(displayName,emailAddress,photoLink),storageQuota(limit,usage)',
            ]);

        if (! $about->successful()) {
            $err = $about->json('error.message') ?? $about->body();
            throw new RuntimeException("Google Drive API check failed: {$err}");
        }

        $data = $about->json();
        $quota = $data['storageQuota'] ?? [];

        return [
            'connected' => true,
            'account_name' => $data['user']['displayName'] ?? $settings->google_account_name,
            'account_email' => $data['user']['emailAddress'] ?? $settings->google_account_email,
            'folder_id' => $folderId,
            'folder_name' => $settings->google_drive_folder_name ?: 'MonologueEdu Backups',
            'storage_limit_bytes' => isset($quota['limit']) ? (int) $quota['limit'] : null,
            'storage_usage_bytes' => isset($quota['usage']) ? (int) $quota['usage'] : null,
        ];
    }

    /**
     * Disconnect Google Drive and clear stored OAuth tokens.
     */
    public function disconnect(?BackupSetting $settings = null): void
    {
        $settings = $settings ?? BackupSetting::current();
        $token = $settings->getGoogleRefreshToken() ?: $settings->getGoogleAccessToken();

        if (! empty($token)) {
            try {
                Http::asForm()->timeout(10)->post(self::REVOKE_ENDPOINT, ['token' => $token]);
            } catch (\Throwable $e) {
                // Best effort revoke
            }
        }

        $settings->update([
            'google_access_token_encrypted' => null,
            'google_refresh_token_encrypted' => null,
            'google_token_expires_at' => null,
            'google_connected' => false,
            'google_account_email' => null,
            'google_account_name' => null,
            'google_account_avatar' => null,
            'google_drive_folder_id' => null,
        ]);
    }

    /**
     * Enforce Google Drive retention count by deleting oldest Drive backup files.
     */
    public function enforceDriveRetention(BackupSetting $settings): int
    {
        if (! $settings->google_connected) {
            return 0;
        }

        $keepCount = max(1, (int) ($settings->drive_retention_count ?: 10));

        $driveBackups = Backup::where('status', Backup::STATUS_COMPLETED)
            ->where('google_drive_uploaded', true)
            ->whereNotNull('google_drive_file_id')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        if ($driveBackups->count() <= $keepCount) {
            return 0;
        }

        $deleted = 0;
        foreach ($driveBackups->slice($keepCount) as $old) {
            if ($old->google_drive_file_id) {
                $this->deleteFile($old->google_drive_file_id, $settings);
            }

            if ($old->local_exists && $old->hasLocalFileOnDisk()) {
                $old->update([
                    'google_drive_uploaded' => false,
                    'google_drive_file_id' => null,
                    'google_drive_file_url' => null,
                ]);
            } else {
                $old->delete();
            }
            $deleted++;
        }

        return $deleted;
    }
}
