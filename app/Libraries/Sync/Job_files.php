<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use finfo;

/**
 * Moves the design files of shared print jobs between this computer and the server.
 */
class Job_files
{
    private const TYPES   = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
    private const SECONDS = 20;

    /**
     * @param callable(string $to, string $sha256, int $size, int $offset, string $bytes): array{have:int,complete:bool} $put
     * @param callable(string $sha256, int $offset): ?string                                                             $get
     * @param mixed                                                                                                      $put
     * @param mixed                                                                                                      $get
     */
    public function __construct(private readonly BaseConnection $db, private $put, private $get)
    {
    }

    public function pendingCount(): int
    {
        return $this->files('send')->countAllResults();
    }

    /**
     * Works for a short while and carries on next round, so a big file never holds up the messages.
     *
     * @return int files that arrived where they had to be
     */
    public function run(): int
    {
        $until = time() + self::SECONDS;
        $done  = 0;

        foreach ($this->files('send')->where('f.uuid IS NOT NULL')->get()->getResult() as $file) {
            if (time() >= $until) {
                return $done;
            }
            $done += (int) $this->send($file, $until);
        }

        foreach ($this->files('wait')->orderBy('f.created_at', 'DESC')->get()->getResult() as $file) {
            if (time() >= $until) {
                return $done;
            }
            $done += (int) $this->fetch($file, $until);
        }

        return $done;
    }

    private function files(string $state): BaseBuilder
    {
        return $this->db->table('print_job_files AS f')->select('f.*, l.peer_code')->join('print_job_links AS l', 'l.print_job_id = f.print_job_id')->where('f.sync_state', $state);
    }

    private function send(object $file, int $until): bool
    {
        $path = PUBLIC_DATA . $file->file_path;
        if ($file->file_path === '' || ! is_file($path)) {
            $this->db->table('print_job_files')->where('id', $file->id)->update(['sync_state' => '']);

            return false;
        }
        $size   = (int) $file->file_size;
        $answer = ($this->put)($file->peer_code, $file->sha256, $size, 0, '');

        while (! $answer['complete']) {
            if (time() >= $until) {
                return false;
            }
            $have   = $answer['have'];
            $answer = ($this->put)($file->peer_code, $file->sha256, $size, $have, (string) file_get_contents($path, false, null, $have, File_store::PIECE));
            if (! $answer['complete'] && $answer['have'] <= $have) {
                return false; // No progress: try again next round.
            }
        }
        $this->db->table('print_job_files')->where('id', $file->id)->update(['sync_state' => '']);

        return true;
    }

    private function fetch(object $file, int $until): bool
    {
        $folder = WRITEPATH . 'sync_files/';
        if (! is_dir($folder)) {
            mkdir($folder, 0o770, true);
        }
        $part = $folder . 'in-' . $file->sha256;
        $size = (int) $file->file_size;

        while (($have = is_file($part) ? (int) filesize($part) : 0) < $size) {
            $bytes = time() < $until ? ($this->get)($file->sha256, $have) : null;
            if ($bytes === null || $bytes === '') {
                return false;
            }
            file_put_contents($part, $bytes, FILE_APPEND);
            clearstatcache(true, $part);
        }

        $type = self::TYPES[(string) (new finfo(FILEINFO_MIME_TYPE))->file($part)] ?? null;
        if (hash_file('sha256', $part) !== $file->sha256 || $type === null) {
            unlink($part);
            // The right bytes but not a picture or PDF will never become one.
            if ($type === null) {
                $this->db->table('print_job_files')->where('id', $file->id)->update(['sync_state' => 'refused']);
            }

            return false;
        }
        $target = PUBLIC_DATA . 'uploads/print_jobs/';
        if (! is_dir($target)) {
            mkdir($target, 0o755, true);
        }
        $name = $file->print_job_id . '_' . bin2hex(random_bytes(6)) . '.' . $type;
        copy($part, $target . $name);
        unlink($part);
        $this->db->table('print_job_files')->where('id', $file->id)->update(['file_path' => 'uploads/print_jobs/' . $name, 'file_type' => $type, 'sync_state' => '']);

        return true;
    }
}
