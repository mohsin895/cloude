<?php

declare(strict_types=1);

namespace App\Modules\Support\Services;

use App\Core\Database\AuthModel;
use App\Core\Exceptions\ApiException;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use App\Modules\Security\Services\SecurityLog;
use App\Modules\Support\Models\TicketAttachment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

/**
 * Everything an uploaded support file goes through before anyone can download it.
 *
 *  1. Size, count and a per-sender daily quota.
 *  2. Allow-list of extensions, and the real content must match: the type is read from the bytes, never
 *     from the filename or the browser's Content-Type.
 *  3. Executable and script signatures are refused whatever the extension says.
 *  4. Images are decoded and re-encoded (metadata, trailing data and polyglot payloads are dropped).
 *     PDFs with scripting, launch or embedded-file actions are refused. Zips are inspected without being
 *     extracted: encrypted entries, path traversal, executables, nested archives and compression bombs are refused.
 *  5. Optional ClamAV (clamd). Infected files are never stored. If a scan is required but cannot run, the file is
 *     kept as "pending" and cannot be downloaded.
 *  6. Stored under a random name on a private disk; downloads are authorised per request and forced to
 *     download with nosniff and a sandboxing CSP.
 *
 * Honest limits: the PDF check is a byte scan (objects inside compressed streams are not seen) and without
 * clamd there is no antivirus engine. The scan_result/scanner columns say which checks actually ran.
 */
final class AttachmentVault
{
    private const EXECUTABLE_EXT = ['exe', 'dll', 'bat', 'cmd', 'com', 'scr', 'pif', 'js', 'jse', 'vbs', 'vbe', 'wsf', 'ps1', 'psm1', 'sh', 'bash', 'php', 'phar', 'phtml', 'jar', 'msi', 'apk', 'lnk', 'hta', 'reg', 'cpl', 'inf', 'sys', 'app', 'dmg', 'iso', 'img', 'docm', 'xlsm', 'pptm', 'html', 'htm', 'svg', 'xhtml', 'swf'];

    private const NESTED_ARCHIVE_EXT = ['zip', 'gz', 'tgz', '7z', 'rar', 'tar', 'bz2', 'xz', 'jar', 'war'];

    private const PDF_DENY = ['/JavaScript', '/JS ', '/JS(', '/Launch', '/EmbeddedFile', '/RichMedia', '/XFA', '/SubmitForm', '/ImportData'];

    /**
     * @param  list<UploadedFile>  $files
     * @return list<TicketAttachment>
     */
    public function storeMany(array $files, AuthModel $uploader, ?string $ticketMessageId, ?string $chatMessageId): array
    {
        $max = (int) config('nelsis.support.attachments.max_files_per_message');
        if (count($files) > $max) {
            throw ApiException::make('attachment.too_many', "Attach at most {$max} files per message.", 422);
        }
        $out = [];
        foreach ($files as $file) {
            $out[] = $this->store($file, $uploader, $ticketMessageId, $chatMessageId);
        }

        return $out;
    }

    public function store(UploadedFile $file, AuthModel $uploader, ?string $ticketMessageId, ?string $chatMessageId): TicketAttachment
    {
        $cfg = config('nelsis.support.attachments');
        if (! $file->isValid()) {
            $this->reject('The upload did not complete. Please try again.');
        }
        $size = (int) $file->getSize();
        if ($size <= 0) {
            $this->reject('The file is empty.');
        }
        if ($size > (int) $cfg['max_bytes']) {
            $this->reject('The file is larger than '.round($cfg['max_bytes'] / 1048576).' MB.', 413);
        }
        $name = $this->cleanName((string) $file->getClientOriginalName());
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (! in_array($ext, $cfg['allowed'], true)) {
            $this->reject('This file type is not accepted. Allowed: '.implode(', ', $cfg['allowed']).'.');
        }
        // A file named invoice.exe.png is judged by its content below; names that contain a dangerous
        // extension anywhere are refused outright because some viewers hide the last extension.
        foreach (array_slice(explode('.', $name), 1, -1) as $inner) {
            if (in_array(strtolower($inner), self::EXECUTABLE_EXT, true)) {
                $this->reject('The file name looks like an executable or script.');
            }
        }
        $this->checkQuota($uploader, $size);

        $bytes = (string) file_get_contents($file->getRealPath());
        if ($this->looksExecutable($bytes)) {
            $this->reject('Executable files are not accepted.');
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        [$bytes, $mime] = $this->verify($ext, $bytes, $mime, $file->getRealPath());

        $sha = hash('sha256', $bytes);
        [$verdict, $scanner, $note] = $this->scan($bytes);
        if ($verdict === 'infected') {
            app(SecurityLog::class)->event('support.attachment_infected', ($uploader instanceof User || $uploader instanceof StaffUser) ? $uploader : null, request(), 'warning', ['sha256' => $sha, 'signature' => mb_substr((string) $note, 0, 120)]);
            $this->reject('This file was blocked by the virus scanner.');
        }

        $disk = (string) $cfg['disk'];
        $path = 'support/attachments/'.now()->format('Y/m').'/'.Str::lower((string) Str::ulid());
        Storage::disk($disk)->put($path, $bytes);

        return TicketAttachment::query()->create([
            'ticket_message_id' => $ticketMessageId, 'chat_message_id' => $chatMessageId, 'disk' => $disk, 'path' => $path,
            'original_name' => $name, 'mime' => $this->servedMime($mime), 'detected_mime' => $mime, 'size' => strlen($bytes), 'sha256' => $sha,
            'uploader_type' => $uploader->getMorphClass(), 'uploader_id' => (string) $uploader->getKey(),
            'scan_result' => $verdict, 'scanner' => $scanner, 'scan_note' => $note ? mb_substr($note, 0, 300) : null, 'scanned_at' => $verdict === 'pending' ? null : now(),
        ]);
    }

    /** Streams the file, only if it has been cleared. The caller has already authorised this user. */
    public function download(TicketAttachment $a): StreamedResponse
    {
        if ($a->scan_result !== 'clean') {
            throw ApiException::make('attachment.not_cleared', $a->scan_result === 'pending' ? 'This file is waiting for its security scan and cannot be downloaded yet.' : 'This file was blocked.', 423);
        }
        $disk = Storage::disk($a->disk);
        if (! $disk->exists($a->path)) {
            throw ApiException::make('attachment.missing', 'The file is no longer available.', 410);
        }
        $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $a->original_name) ?: 'download';

        return response()->streamDownload(function () use ($disk, $a) {
            $in = $disk->readStream($a->path);
            fpassthru($in);
            fclose($in);
        }, $ascii, [
            'Content-Type' => $a->mime, 'Content-Length' => (string) $a->size,
            'Content-Disposition' => 'attachment; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($a->original_name),
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store', 'Cross-Origin-Resource-Policy' => 'same-site',
        ]);
    }

    /** Re-scans files that were stored while the scanner was unreachable. @return int files cleared */
    public function scanPending(): int
    {
        $n = 0;
        foreach (TicketAttachment::query()->where('scan_result', 'pending')->limit(100)->get() as $a) {
            $bytes = (string) Storage::disk($a->disk)->get($a->path);
            [$verdict, $scanner, $note] = $this->scan($bytes);
            if ($verdict === 'pending') {
                continue;
            }
            $a->forceFill(['scan_result' => $verdict === 'infected' ? 'quarantined' : 'clean', 'scanner' => $scanner, 'scan_note' => $note, 'scanned_at' => now()])->save();
            if ($verdict === 'infected') {
                Storage::disk($a->disk)->delete($a->path);
            }
            $n++;
        }

        return $n;
    }

    // ---- checks ----------------------------------------------------------------------------------

    /** @return array{0:string,1:string} bytes to store and the verified mime type */
    private function verify(string $ext, string $bytes, string $mime, string $realPath): array
    {
        switch ($ext) {
            case 'png': case 'jpg': case 'jpeg': case 'webp':
                $want = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][$ext];
                if ($mime !== $want) {
                    $this->reject('The file content does not match its type.');
                }

                return [$this->reencode($bytes, $want), $want];
            case 'pdf':
                if ($mime !== 'application/pdf' || ! str_starts_with($bytes, '%PDF-')) {
                    $this->reject('The file content does not match its type.');
                }
                foreach (self::PDF_DENY as $token) {
                    if (str_contains($bytes, $token)) {
                        $this->reject('PDFs with scripts, launch actions or embedded files are not accepted. Export a plain PDF or a screenshot instead.');
                    }
                }

                return [$bytes, 'application/pdf'];
            case 'zip':
                if ($mime !== 'application/zip') {
                    $this->reject('The file content does not match its type.');
                }
                $this->inspectZip($realPath);

                return [$bytes, 'application/zip'];
            default: // txt, log, csv, json
                if (str_contains(substr($bytes, 0, 8192), "\0") || (! str_starts_with($mime, 'text/') && ! in_array($mime, ['application/json', 'application/x-ndjson'], true))) {
                    $this->reject('The file does not look like a text file.');
                }

                return [$bytes, 'text/plain'];
        }
    }

    private function reencode(string $bytes, string $mime): string
    {
        $info = @getimagesizefromstring($bytes);
        if (! $info || $info[0] < 1 || $info[1] < 1 || $info[0] > 8000 || $info[1] > 8000 || $info[0] * $info[1] > 40_000_000) {
            $this->reject('The image is damaged or too large (maximum 8000 × 8000 pixels).');
        }
        $img = @imagecreatefromstring($bytes);
        if (! $img) {
            $this->reject('The image is damaged.');
        }
        imagesavealpha($img, true);
        ob_start();
        match ($mime) {
            'image/png' => imagepng($img, null, 6),
            'image/webp' => imagewebp($img, null, 88),
            default => imagejpeg($img, null, 88),
        };
        $out = (string) ob_get_clean();
        imagedestroy($img);

        return $out !== '' ? $out : $this->reject('The image could not be processed.');
    }

    private function inspectZip(string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            $this->reject('The zip file is damaged.');
        }
        if ($zip->numFiles > 200) {
            $zip->close();
            $this->reject('The zip contains too many files (maximum 200).');
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            $entry = (string) ($st['name'] ?? '');
            $parts = preg_split('#[/\\\\]#', $entry) ?: [];
            if ($entry === '' || str_starts_with($entry, '/') || str_contains($entry, '\\') || in_array('..', $parts, true) || preg_match('/^[A-Za-z]:/', $entry)) {
                $zip->close();
                $this->reject('The zip contains unsafe file paths.');
            }
            if (($st['encryption_method'] ?? 0) !== 0) {
                $zip->close();
                $this->reject('Password-protected zips cannot be scanned. Send the files unprotected.');
            }
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (in_array($ext, self::EXECUTABLE_EXT, true) || in_array($ext, self::NESTED_ARCHIVE_EXT, true)) {
                $zip->close();
                $this->reject('The zip contains a file type that is not accepted (.'.$ext.').');
            }
            $size = (int) ($st['size'] ?? 0);
            $comp = max(1, (int) ($st['comp_size'] ?? 1));
            $total += $size;
            if ($size > 50 * 1048576 || ($size > 1048576 && $size / $comp > 100) || $total > 100 * 1048576) {
                $zip->close();
                $this->reject('The zip expands to an unreasonable size.');
            }
        }
        $zip->close();
    }

    private function looksExecutable(string $b): bool
    {
        return str_starts_with($b, 'MZ') || str_starts_with($b, "\x7FELF") || str_starts_with($b, '#!') || str_starts_with($b, "\xCA\xFE\xBA\xBE")
            || str_starts_with($b, "\xFE\xED\xFA") || str_starts_with($b, "\xCF\xFA\xED\xFE") || str_starts_with($b, 'Rar!') || str_starts_with($b, "7z\xBC\xAF")
            || (bool) preg_match('/^\s*<\?php/i', substr($b, 0, 64)) || (bool) preg_match('/^\s*<(script|html|!doctype html|svg)/i', substr($b, 0, 64));
    }

    /** @return array{0:string,1:string,2:?string} verdict (clean|pending|infected), scanner name, note */
    private function scan(string $bytes): array
    {
        $host = config('nelsis.support.attachments.clamd.host');
        if (blank($host)) {
            // No antivirus engine configured. Production deployments can refuse to serve files in that state.
            $must = (bool) config('nelsis.support.attachments.require_scan');

            return $must ? ['pending', 'none', 'No virus scanner is configured; scan required.'] : ['clean', 'builtin-checks', 'Type, content and archive checks only (no antivirus engine).'];
        }
        $sock = @stream_socket_client('tcp://'.$host.':'.(int) config('nelsis.support.attachments.clamd.port'), $errno, $err, 3);
        if (! $sock) {
            return ['pending', 'clamd', 'The virus scanner could not be reached.'];
        }
        stream_set_timeout($sock, 20);
        fwrite($sock, "zINSTREAM\0");
        foreach (str_split($bytes, 65536) as $chunk) {
            fwrite($sock, pack('N', strlen($chunk)).$chunk);
        }
        fwrite($sock, pack('N', 0));
        $reply = trim((string) stream_get_contents($sock));
        fclose($sock);

        return match (true) {
            str_ends_with($reply, 'OK') => ['clean', 'clamd', null],
            str_contains($reply, 'FOUND') => ['infected', 'clamd', $reply],
            default => ['pending', 'clamd', 'Scanner answered: '.mb_substr($reply, 0, 120)],
        };
    }

    private function checkQuota(AuthModel $uploader, int $size): void
    {
        $used = (int) DB::table('ticket_attachments')->where(['uploader_type' => $uploader->getMorphClass(), 'uploader_id' => (string) $uploader->getKey()])
            ->where('created_at', '>=', now()->subDay())->sum('size');
        if ($used + $size > (int) config('nelsis.support.attachments.daily_bytes_per_sender')) {
            throw ApiException::make('attachment.quota', 'You have reached the daily upload limit. Try again tomorrow or describe the problem in text.', 429);
        }
    }

    private function cleanName(string $raw): string
    {
        $name = basename(str_replace('\\', '/', $raw));
        $name = preg_replace('/[\x00-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name) ?? '';
        $name = trim(preg_replace('/[<>:"|?*]+/', '_', $name) ?? '', " .\t");

        return mb_substr($name !== '' ? $name : 'file', -120);
    }

    private function servedMime(string $detected): string
    {
        return in_array($detected, ['image/png', 'image/jpeg', 'image/webp', 'application/pdf', 'application/zip'], true) ? $detected : 'application/octet-stream';
    }

    private function reject(string $why, int $status = 422): never
    {
        throw ApiException::make('attachment.rejected', $why, $status);
    }
}
