<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use CodeIgniter\Database\BaseConnection;
use DomainException;

/**
 * Design files on their way through the server. They travel in small pieces,
 * so a poor line carries on where it stopped instead of starting again. They are
 * kept in the database: the web server and the worker may not share a disk.
 */
class File_store
{
    public const PIECE      = 262_144;
    private const LARGEST   = 26_214_400; // Printjobfile::MAX_MB
    private const KEEP_DAYS = 30;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Add a piece. An empty one asks how far the file got.
     *
     * @return array{have:int,complete:bool}
     */
    public function append(int $forBranch, string $sha256, int $size, int $offset, string $bytes): array
    {
        if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1 || $size < 1 || $size > self::LARGEST || strlen($bytes) > self::PIECE) {
            throw new DomainException('This file cannot be passed on.');
        }
        $this->db->table('sync_files')->ignore(true)->insert(['sha256' => $sha256, 'branch_id' => $forBranch, 'size' => $size, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->transStart();
        // One request at a time adds to a file.
        $this->db->query("SELECT sha256 FROM {$this->db->prefixTable('sync_files')} WHERE sha256 = ? FOR UPDATE", [$sha256]);
        $answer = $this->add($sha256, $size, $offset, $bytes);
        $this->db->transComplete();

        return $answer;
    }

    /**
     * @return string|null the next piece, or null while the file is not here
     */
    public function read(int $forBranch, string $sha256, int $offset): ?string
    {
        if ($offset < 0 || preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1 || $this->db->table('sync_files')->where(['sha256' => $sha256, 'branch_id' => $forBranch, 'complete' => 1])->countAllResults() === 0) {
            return null;
        }
        $bytes = '';

        while (strlen($bytes) < self::PIECE) {
            $at    = $offset + strlen($bytes);
            $piece = $this->db->table('sync_file_pieces')->where(['sha256' => $sha256, 'start <=' => $at])->orderBy('start', 'DESC')->get(1)->getRow();
            $more  = $piece === null ? '' : substr($piece->bytes, $at - (int) $piece->start);
            if ($more === '') {
                break;
            }
            $bytes .= $more;
        }

        return substr($bytes, 0, self::PIECE);
    }

    public function cleanUp(): void
    {
        $this->db->table('sync_files')->where('created_at <', date('Y-m-d H:i:s', strtotime('-' . self::KEEP_DAYS . ' days')))->delete();
        $files = $this->db->prefixTable('sync_files');
        $this->db->query("DELETE p FROM {$this->db->prefixTable('sync_file_pieces')} p LEFT JOIN {$files} f ON f.sha256 = p.sha256 WHERE f.sha256 IS NULL");
    }

    /**
     * @return array{have:int,complete:bool}
     */
    private function add(string $sha256, int $size, int $offset, string $bytes): array
    {
        $pieces = $this->db->table('sync_file_pieces');
        $have   = (int) $pieces->select('COALESCE(SUM(LENGTH(bytes)), 0) AS total', false)->where('sha256', $sha256)->get()->getRow()->total;
        if ($bytes !== '' && $offset === $have && $have + strlen($bytes) <= $size) {
            $pieces->insert(['sha256' => $sha256, 'start' => $have, 'bytes' => $bytes]);
            $have += strlen($bytes);
        }
        if ($have < $size) {
            return ['have' => $have, 'complete' => false];
        }
        if ($this->db->table('sync_files')->where(['sha256' => $sha256, 'complete' => 1])->countAllResults() === 0) {
            $hash = hash_init('sha256');

            foreach ($pieces->select('start')->where('sha256', $sha256)->orderBy('start')->get()->getResult() as $piece) {
                hash_update($hash, $pieces->select('bytes')->where(['sha256' => $sha256, 'start' => $piece->start])->get()->getRow()->bytes);
            }
            if ($have !== $size || hash_final($hash) !== $sha256) {
                // Damaged on the way: start this file again.
                $pieces->where('sha256', $sha256)->delete();

                return ['have' => 0, 'complete' => false];
            }
        }
        $this->db->table('sync_files')->where('sha256', $sha256)->update(['complete' => 1]);

        return ['have' => $size, 'complete' => true];
    }
}
