<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Printjobfile;
use CodeIgniter\HTTP\Files\UploadedFile;

/**
 * Keeps the pictures and PDFs people add to a print job, at the till or in the print shop.
 */
class Print_job_files
{
    private const TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    /**
     * @param list<UploadedFile> $files
     *
     * @return array{added: int, problems: list<string>}
     */
    public function store(int $jobId, array $files, string $kind, int $personId): array
    {
        $uploadDir = PUBLIC_DATA . 'uploads/print_jobs/';
        $added     = 0;
        $problems  = [];
        if (! is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        foreach ($files as $file) {
            if ($file->getError() === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $name   = mb_substr($file->getClientName(), 0, 255);
            $tooBig = in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file->getSize() > Printjobfile::MAX_MB * 1024 * 1024;
            // Decided by what is in the file, not by what it is called.
            $type    = ! $tooBig && $file->isValid() ? self::TYPES[$file->getMimeType()] ?? null : null;
            $problem = match (true) {
                $tooBig            => "{$name} is larger than " . Printjobfile::MAX_MB . ' MB.',
                ! $file->isValid() => "{$name} did not arrive completely. Try again.",
                $type === null     => "{$name} is not a picture or a PDF.",
                default            => null,
            };
            if ($problem !== null) {
                $problems[] = $problem;

                continue;
            }
            $size   = $file->getSize();
            $stored = $jobId . '_' . bin2hex(random_bytes(6)) . '.' . $type;
            $file->move($uploadDir, $stored, true);
            model(Printjobfile::class)->insert([
                'print_job_id' => $jobId, 'file_name' => $name, 'file_path' => 'uploads/print_jobs/' . $stored, 'file_type' => $type, 'kind' => $kind, 'file_size' => $size,
                'created_at'   => date('Y-m-d H:i:s'),
            ]);
            (new Print_shop())->record($jobId, 'file_added', $personId, ($kind === Printjobfile::READY ? 'Ready to print: ' : 'Raw: ') . $name);
            $added++;
        }

        return ['added' => $added, 'problems' => $problems];
    }
}
