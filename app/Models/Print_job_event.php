<?php

declare(strict_types=1);

namespace App\Models;

use App\Libraries\Sync\Job_links;
use App\Libraries\Sync\Sync_settings;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;

/**
 * Who did what to a print job, and when. Rows are only ever added.
 */
class Print_job_event extends Model
{
    protected $table         = 'print_job_events';
    protected $primaryKey    = 'id';
    protected $returnType    = 'object';
    protected $useTimestamps = false;
    protected $allowedFields = [
        'print_job_id', 'job_number', 'event', 'from_status', 'to_status', 'note', 'person_id', 'created_at', 'uuid', 'person_name',
    ];

    public function record(object $job, string $event, ?int $personId, ?string $from = null, ?string $to = null, string $note = ''): void
    {
        $this->insert([
            'print_job_id' => (int) $job->id,
            'job_number'   => (string) $job->job_number,
            'event'        => $event,
            'from_status'  => $from,
            'to_status'    => $to,
            'note'         => $note === '' ? null : mb_substr($note, 0, 500),
            'person_id'    => $personId,
            'created_at'   => date('Y-m-d H:i:s'),
            'uuid'         => Sync_settings::uuid(),
        ]);
        // If another computer works on this job too, it has to hear about it.
        (new Job_links($this->db))->touch((int) $job->id);
    }

    /**
     * @return list<object>
     */
    public function getForJob(int $printJobId): array
    {
        return $this->withPeople()->where('e.print_job_id', $printJobId)->orderBy('e.id', 'ASC')->get()->getResult();
    }

    /**
     * @return list<object>
     */
    public function search(string $from, string $to, string $event = '', string $term = '', int $limit = 500): array
    {
        $builder = $this->withPeople()
            ->where('e.created_at >=', $from . ' 00:00:00')
            ->where('e.created_at <=', $to . ' 23:59:59');

        if ($event !== '') {
            $builder->where('e.event', $event);
        }
        if ($term !== '') {
            $builder->groupStart()->like('e.job_number', $term)->orLike('e.note', $term)->groupEnd();
        }

        return $builder->orderBy('e.id', 'DESC')->limit($limit)->get()->getResult();
    }

    private function withPeople(): BaseBuilder
    {
        return $this->db->table('print_job_events AS e')
            ->select("e.*, COALESCE(CONCAT(people.first_name, ' ', people.last_name), e.person_name) AS person_name")
            ->join('people AS people', 'people.person_id = e.person_id', 'left');
    }
}
