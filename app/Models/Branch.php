<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/**
 * A shop of the business. One row can be marked as the installation this
 * copy of the software runs in (is_self).
 */
class Branch extends Model
{
    public const STATUSES = ['active', 'closed'];

    protected $table         = 'branches';
    protected $primaryKey    = 'id';
    protected $returnType    = 'object';
    protected $useTimestamps = true;
    protected $allowedFields = [
        'code', 'name', 'address', 'city', 'phone', 'email', 'manager', 'opening_hours', 'notes', 'status',
        'is_self', 'is_hq', 'shop_code', 'print_code', 'joined_at', 'api_key_hash', 'api_key_issued_at', 'install_id', 'last_batch', 'pending_records', 'app_version',
        'last_seen_at', 'last_sync_at',
    ];

    public function getSelf(): ?object
    {
        return $this->where('is_self', 1)->first();
    }

    public function findByCode(string $code): ?object
    {
        return $this->where('code', strtoupper($code))->first();
    }

    /**
     * @return list<object>
     */
    public function getAllOrdered(): array
    {
        return $this->orderBy('is_hq', 'DESC')->orderBy('name', 'ASC')->findAll();
    }

    /**
     * The code to put in document numbers, so that numbers issued by
     * different branches never clash. Empty at head office and on an
     * install that does not use branches.
     */
    public static function localCode(): string
    {
        $self = model(self::class)->getSelf();

        return $self !== null && ! $self->is_hq ? (string) $self->code : '';
    }
}
