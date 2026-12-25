<?php

namespace App\Services;

use App\Support\Settings;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Off-site copies of the backups (Admin → Backups → Off-site copy), on any storage that
 * speaks the S3 language: Cloudflare R2, Backblaze B2, Wasabi, Amazon S3, iDrive e2…
 * The main admin enters the storage details there; the secret key and the lock password
 * are kept encrypted and never shown again. A copy can be locked with a password
 * (AES-256 zip, opened with 7-Zip or WinRAR) so the storage company cannot read it.
 * A failed upload never breaks the backup on the server; the error shows on the page.
 */
class OffsiteBackup
{
    public const KEEP = [7, 14, 30, 60, 90];

    public const PROVIDERS = [
        'r2' => ['Cloudflare R2', 'https://<account-id>.r2.cloudflarestorage.com', 'auto'],
        'b2' => ['Backblaze B2', 'https://s3.us-west-004.backblazeb2.com', 'us-west-004'],
        'wasabi' => ['Wasabi', 'https://s3.eu-central-1.wasabisys.com', 'eu-central-1'],
        's3' => ['Amazon S3', 'https://s3.eu-central-1.amazonaws.com', 'eu-central-1'],
        'other' => ['Other (S3 compatible)', 'https://', ''],
    ];

    private const EMPTY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    public static function on(): bool
    {
        return Settings::raw('offsite.on') === '1' && self::ready();
    }

    /** All details are filled in (it may still be switched off). */
    public static function ready(): bool
    {
        return Settings::raw('offsite.endpoint') !== '' && Settings::raw('offsite.bucket') !== ''
            && Settings::raw('offsite.key_id') !== '' && self::secret() !== '';
    }

    /** @return array{on: bool, provider: string, endpoint: string, region: string, bucket: string, key_id: string, prefix: string, keep: int, has_secret: bool, has_password: bool} */
    public static function config(): array
    {
        $keep = (int) Settings::raw('offsite.keep');

        return [
            'on' => Settings::raw('offsite.on') === '1',
            'provider' => isset(self::PROVIDERS[Settings::raw('offsite.provider')]) ? Settings::raw('offsite.provider') : 'r2',
            'endpoint' => Settings::raw('offsite.endpoint'),
            'region' => Settings::raw('offsite.region'),
            'bucket' => Settings::raw('offsite.bucket'),
            'key_id' => Settings::raw('offsite.key_id'),
            'prefix' => Settings::raw('offsite.prefix') ?: 'deepshot-backups',
            'keep' => in_array($keep, self::KEEP, true) ? $keep : 30,
            'has_secret' => self::secret() !== '',
            'has_password' => self::password() !== '',
        ];
    }

    public static function secret(): string
    {
        return self::decrypt('offsite.secret');
    }

    /** Password that locks off-site copies and files backups ('' = not locked). */
    public static function password(): string
    {
        return self::decrypt('offsite.password');
    }

    public static function canLock(): bool
    {
        return class_exists(ZipArchive::class) && defined('ZipArchive::EM_AES_256');
    }

    /**
     * Save the details from the form. Empty secret / password fields keep the stored ones.
     *
     * @param  array<string, mixed>  $data
     */
    public static function save(array $data): void
    {
        $values = [
            'offsite.on' => ! empty($data['on']) ? '1' : '0',
            'offsite.provider' => (string) $data['provider'],
            'offsite.endpoint' => rtrim((string) $data['endpoint'], '/'),
            'offsite.region' => trim((string) ($data['region'] ?? '')),
            'offsite.bucket' => trim((string) $data['bucket']),
            'offsite.key_id' => trim((string) $data['key_id']),
            'offsite.prefix' => self::cleanPrefix((string) ($data['prefix'] ?? '')),
            'offsite.keep' => (string) $data['keep'],
        ];
        if (filled($data['secret'] ?? null)) {
            $values['offsite.secret'] = Crypt::encryptString(trim((string) $data['secret']));
        }
        if (! empty($data['remove_password'])) {
            $values['offsite.password'] = '';
        } elseif (filled($data['password'] ?? null)) {
            $values['offsite.password'] = Crypt::encryptString((string) $data['password']);
        }
        Settings::save($values);
    }

    public static function cleanPrefix(string $prefix): string
    {
        $prefix = trim(preg_replace('#[^A-Za-z0-9/_-]+#', '-', $prefix) ?? '', '/-');
        $prefix = preg_replace('#/{2,}#', '/', $prefix) ?? '';

        return mb_substr($prefix, 0, 60) ?: 'deepshot-backups';
    }

    /**
     * The storage address must be a public https address (never this server or a private network).
     * Returns an error message, or null when it is fine.
     */
    public static function endpointProblem(string $endpoint): ?string
    {
        $parts = parse_url($endpoint);
        if (! $parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['query']) || (isset($parts['path']) && trim($parts['path'], '/') !== '')) {
            return 'Use the storage address that starts with https://, without a folder after it.';
        }
        $host = strtolower($parts['host']);
        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return 'This address points to a private network.';
        }
        $ips = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) ? [trim($host, '[]')] : (gethostbynamel($host) ?: []);
        if ($ips === []) {
            return 'This storage address could not be found. Check it for typing mistakes.';
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return 'This address points to a private network.';
            }
        }

        return null;
    }

    /** Upload and delete a tiny file to prove the details work. Throws with a readable reason. */
    public static function test(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'dsoff');
        file_put_contents($tmp, 'Deep Shot off-site backup test '.now()->toIso8601String());
        try {
            $key = self::config()['prefix'].'/.deepshot-test';
            self::put($tmp, $key);
            self::delete($key);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Send a finished backup off-site (when switched on). Never throws: the result is saved
     * for the Backups page. A database backup is wrapped in a locked zip when a password is set.
     */
    public static function send(string $path, string $kind): bool
    {
        if (! self::on()) {
            return false;
        }
        @set_time_limit(900);
        $upload = $path;
        $name = basename($path);

        try {
            if ($kind === 'db' && self::password() !== '') {
                $upload = self::lockedCopy($path);
                $name .= '.zip';
            }
            $key = self::config()['prefix'].'/'.$name;
            self::put($upload, $key);
            self::remember($key, $kind);
            Settings::save(['offsite.last_at' => (string) now()->timestamp, 'offsite.last_error' => '', 'offsite.last_name' => $name]);
            self::prune();

            return true;
        } catch (Throwable $e) {
            Log::error('Off-site backup upload failed', ['error' => $e->getMessage()]);
            Settings::save(['offsite.last_error' => mb_substr($e instanceof RuntimeException ? $e->getMessage() : 'Upload failed.', 0, 250), 'offsite.last_error_at' => (string) now()->timestamp]);

            return false;
        } finally {
            if ($upload !== $path) {
                @unlink($upload);
            }
        }
    }

    /** A zip holding the file, locked with the password (AES-256). */
    public static function lockedCopy(string $path): string
    {
        if (! self::canLock()) {
            throw new RuntimeException('This server cannot make password-locked zip files.');
        }
        $zipPath = tempnam(sys_get_temp_dir(), 'dslock');
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not make the locked copy.');
        }
        $inner = basename($path);
        $zip->addFile($path, $inner);
        $zip->setCompressionName($inner, ZipArchive::CM_STORE); // already compressed
        $zip->setEncryptionName($inner, ZipArchive::EM_AES_256, self::password());
        if (! $zip->close()) {
            throw new RuntimeException('Could not make the locked copy.');
        }

        return $zipPath;
    }

    /** Keep only the newest copies of each kind off-site. */
    public static function prune(): int
    {
        $keep = self::config()['keep'];
        $list = self::uploaded();
        $deleted = 0;
        foreach (['db', 'files'] as $kind) {
            $mine = array_values(array_filter($list, fn ($row) => $row['kind'] === $kind));
            usort($mine, fn ($a, $b) => $b['t'] <=> $a['t']);
            foreach (array_slice($mine, $kind === 'files' ? max(2, intdiv($keep, 7)) : $keep) as $old) {
                try {
                    self::delete($old['k']);
                    $deleted++;
                } catch (Throwable) {
                    continue; // try again next time
                }
                $list = array_values(array_filter($list, fn ($row) => $row['k'] !== $old['k']));
            }
        }
        Settings::save(['offsite.uploaded' => json_encode($list)]);

        return $deleted;
    }

    /** @return list<array{k: string, t: int, kind: string}> copies this site has put off-site */
    public static function uploaded(): array
    {
        $list = json_decode(Settings::raw('offsite.uploaded') ?: '[]', true);

        return is_array($list) ? array_values(array_filter($list, fn ($row) => is_array($row) && isset($row['k'], $row['t'], $row['kind']))) : [];
    }

    private static function remember(string $key, string $kind): void
    {
        $list = array_values(array_filter(self::uploaded(), fn ($row) => $row['k'] !== $key));
        $list[] = ['k' => $key, 't' => now()->timestamp, 'kind' => $kind];
        Settings::save(['offsite.uploaded' => json_encode(array_slice($list, -300))]);
    }

    public static function put(string $file, string $key): void
    {
        $hash = hash_file('sha256', $file);
        $stream = Utils::streamFor(fopen($file, 'rb'));
        $response = self::request('PUT', $key, $hash)
            ->withBody($stream, 'application/octet-stream')
            ->put(self::url($key));
        self::check($response, 'upload');
    }

    public static function delete(string $key): void
    {
        $response = self::request('DELETE', $key, self::EMPTY_HASH)->delete(self::url($key));
        if ($response->status() !== 404) {
            self::check($response, 'delete');
        }
    }

    private static function check(\Illuminate\Http\Client\Response $response, string $what): void
    {
        if ($response->successful()) {
            return;
        }
        $code = '';
        if (preg_match('#<Code>([^<]{1,60})</Code>#', $response->body(), $m)) {
            $code = $m[1];
        }
        $hint = match ($code) {
            'SignatureDoesNotMatch' => 'The secret key does not match the key ID.',
            'InvalidAccessKeyId', 'InvalidAccessKey' => 'The key ID is not known to the storage.',
            'NoSuchBucket' => 'The bucket name is wrong or the bucket does not exist.',
            'AccessDenied' => 'The key is not allowed to write to this bucket.',
            'AuthorizationHeaderMalformed' => 'The region is wrong for this storage.',
            default => '',
        };

        throw new RuntimeException(trim("The storage refused the {$what} (HTTP {$response->status()}".($code ? ", {$code}" : '').'). '.$hint));
    }

    /** Path-style address (R2, B2, Wasabi…); Amazon S3 uses the bucket as part of the host. */
    public static function url(string $key): string
    {
        $c = self::config();
        $encoded = implode('/', array_map('rawurlencode', explode('/', $key)));
        $parts = parse_url($c['endpoint']);
        $host = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        return str_ends_with($parts['host'], 'amazonaws.com')
            ? 'https://'.$c['bucket'].'.'.$host.'/'.$encoded
            : 'https://'.$host.'/'.rawurlencode($c['bucket']).'/'.$encoded;
    }

    /** Region: as typed, or read from a Backblaze / Wasabi / AWS address, else "auto" (R2). */
    public static function region(): string
    {
        $c = self::config();
        if ($c['region'] !== '') {
            return $c['region'];
        }
        $host = (string) parse_url($c['endpoint'], PHP_URL_HOST);
        if (preg_match('#^s3[.-]([a-z0-9-]+)\.(backblazeb2|wasabisys|amazonaws)\.com$#', $host, $m)) {
            return $m[1];
        }

        return str_ends_with($host, 'wasabisys.com') || str_ends_with($host, 'amazonaws.com') ? 'us-east-1' : 'auto';
    }

    /** An HTTP request signed with AWS Signature Version 4. */
    private static function request(string $method, string $key, string $payloadHash): \Illuminate\Http\Client\PendingRequest
    {
        $c = self::config();
        $url = parse_url(self::url($key));
        $host = $url['host'].(isset($url['port']) ? ':'.$url['port'] : '');
        $path = $url['path'] ?? '/';
        $time = gmdate('Ymd\THis\Z');
        $date = substr($time, 0, 8);
        $region = self::region();
        $scope = "{$date}/{$region}/s3/aws4_request";

        $canonical = implode("\n", [
            $method,
            $path,
            '',
            'host:'.$host,
            'x-amz-content-sha256:'.$payloadHash,
            'x-amz-date:'.$time,
            '',
            'host;x-amz-content-sha256;x-amz-date',
            $payloadHash,
        ]);
        $toSign = "AWS4-HMAC-SHA256\n{$time}\n{$scope}\n".hash('sha256', $canonical);
        $signingKey = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 's3', hash_hmac('sha256', $region, hash_hmac('sha256', $date, 'AWS4'.self::secret(), true), true), true), true);
        $signature = hash_hmac('sha256', $toSign, $signingKey);

        return Http::withHeaders([
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $time,
            'Authorization' => "AWS4-HMAC-SHA256 Credential={$c['key_id']}/{$scope}, SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature={$signature}",
        ])->connectTimeout(15)->timeout(900)->withoutRedirecting();
    }

    private static function decrypt(string $key): string
    {
        $stored = Settings::raw($key);
        if ($stored === '') {
            return '';
        }
        try {
            return Crypt::decryptString($stored);
        } catch (Throwable) {
            return ''; // app key changed: enter it again
        }
    }
}
