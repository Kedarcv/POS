<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use App\Models\Branch;
use CodeIgniter\Database\BaseConnection;
use Config\Services;
use DomainException;
use RuntimeException;
use Throwable;

/**
 * How this computer gets into the server by itself: it makes a key, shows it
 * to the server and keeps asking until it is let in. The worker does the asking.
 */
class Join_request
{
    private const ASK_SECONDS   = 10;
    private const RETRY_SECONDS = 60;

    private Sync_settings $settings;

    public function __construct(private readonly BaseConnection $db)
    {
        $this->settings = new Sync_settings($db);
    }

    /**
     * A computer that is connected already keeps its key and code: it is
     * moving to another server.
     */
    public function begin(string $address): void
    {
        $address = Sync_settings::cleanAddress($address);
        $moving  = $this->settings->role() === Sync_settings::BRANCH;
        $this->settings->saveSecret('sync_join_key', $moving ? $this->settings->key() : 'PC-' . bin2hex(random_bytes(32)));
        $this->settings->set(['sync_join_url' => $address, 'sync_join_state' => Devices::WAITING, 'sync_join_error' => '', 'sync_join_next' => 0, 'sync_join_answered' => 0]);
    }

    /**
     * The desktop app knows the server's address, so a fresh install starts by
     * itself. Someone who disconnected on purpose is left alone.
     */
    public function beginByItself(string $address): void
    {
        if ($address !== '' && $this->settings->role() === Sync_settings::OFF && $this->settings->get('sync_join_state') === '' && $this->settings->get('sync_auto', '1') === '1') {
            $this->begin($address);
        }
    }

    public function cancel(): void
    {
        $this->settings->set(['sync_join_state' => '', 'sync_join_key' => '', 'sync_join_url' => '', 'sync_join_error' => '']);
    }

    /**
     * @return array{state:string,address:string,check:string,error:string,answered:bool}|null
     */
    public function status(): ?array
    {
        $state = $this->settings->get('sync_join_state');
        if ($state === '') {
            return null;
        }

        return [
            'state' => $state, 'address' => $this->settings->get('sync_join_url'), 'check' => Devices::checkCode(hash('sha256', $this->settings->secret('sync_join_key'))),
            'error' => $this->settings->get('sync_join_error'), 'answered' => $this->settings->get('sync_join_answered') === '1',
        ];
    }

    /**
     * Ask once, when it is time. Returns true at the moment it gets in.
     */
    public function work(): bool
    {
        if ($this->settings->get('sync_join_state') !== Devices::WAITING || time() < (int) $this->settings->get('sync_join_next', '0')) {
            return false;
        }
        $address = $this->settings->get('sync_join_url');

        try {
            $key   = $this->settings->secret('sync_join_key');
            $state = $this->ask($address, $key);
            if ($state === Devices::JOINED) {
                (new Branch_sync($this->db))->connect($address, $key);
                $this->cancel();

                return true;
            }
            $this->settings->set(['sync_join_state' => $state, 'sync_join_error' => '', 'sync_join_answered' => 1, 'sync_join_next' => time() + self::ASK_SECONDS]);
        } catch (Throwable $e) {
            $this->settings->set(['sync_join_error' => mb_substr($e->getMessage(), 0, 300), 'sync_join_next' => time() + self::RETRY_SECONDS]);
        }

        return false;
    }

    private function ask(string $address, string $key): string
    {
        $moving = $this->settings->role() === Sync_settings::BRANCH ? model(Branch::class)->getSelf() : null;

        try {
            $response = Services::curlrequest([], null, null, false)->request('POST', $address . '/api/sync/register', [
                'timeout' => 20, 'connect_timeout' => 8, 'http_errors' => false, 'allow_redirects' => false,
                'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json', 'X-Branch-Key' => $key, 'X-Install-Id' => $this->settings->installId()],
                'body'    => json_encode(['name' => $moving->name ?? (string) gethostname(), 'code' => $moving->code ?? '', 'app_version' => config('App')->application_version], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            ]);
        } catch (Throwable $e) {
            throw new RuntimeException('The server cannot be reached: ' . $e->getMessage(), 0, $e);
        }
        $reply = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || ! is_array($reply) || ! in_array($reply['state'] ?? '', [Devices::WAITING, Devices::JOINED, Devices::REFUSED], true)) {
            throw new DomainException(is_array($reply) && is_string($reply['error'] ?? null) ? 'The server answered: ' . $reply['error'] : "There is no BeamLink POS server at {$address} (HTTP {$response->getStatusCode()}).");
        }

        return $reply['state'];
    }
}
