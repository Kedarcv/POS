<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Background_queue;
use App\Libraries\BeamlinkSync;
use App\Libraries\Print_shop;
use App\Libraries\Sync\Job_links;
use App\Libraries\Sync\Relay;
use App\Libraries\Sync\Sync_settings;
use App\Libraries\Till_payments;
use App\Libraries\Whatsapp;
use App\Libraries\Whatsapp_bot;
use App\Models\Branch;
use App\Models\Externalpayment;
use App\Models\Printjob;
use App\Models\Sale;
use App\Models\Webhooklog;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;
use Config\OSPOS;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Webhook Router — BeamLink ERP Webhook Hub.
 *
 * This controller acts as the central incoming webhook handler.
 * It receives webhooks from:
 *   - WhatsApp Cloud API        /webhook/whatsapp
 *   - Pesepay payments          /webhook/pesepay
 *   - EcoCash payments          /webhook/ecocash
 *   - Paynow payments           /webhook/paynow
 *   - BeamLink ERP itself       /webhook/beamlink
 *   - Fusertech clone (Vercel)  /webhook/fusertech
 *
 * Each endpoint normalises the payload, logs it, triggers the
 * appropriate action, and forwards data to other connected systems.
 */
class Webhook extends BaseController
{
    protected Webhooklog $webhookLog;
    protected Externalpayment $externalPayment;
    protected Printjob $printJob;
    protected Sale $sale;
    protected OSPOS $ospos;

    public function initController(RequestInterface $request, ResponseInterface $response, LoggerInterface $logger): void
    {
        parent::initController($request, $response, $logger);
        $this->webhookLog      = model(Webhooklog::class);
        $this->externalPayment = model(Externalpayment::class);
        $this->printJob        = model(Printjob::class);
        $this->sale            = model(Sale::class);
        $this->ospos           = config('OSPOS');
    }

    /**
     * ═══════════════════════════════════════════════
     * 1. WhatsApp Cloud API Webhook
     * ═══════════════════════════════════════════════
     */

    /**
     * GET /webhook/whatsapp
     * Meta verification handshake.
     */
    public function whatsappVerify()
    {
        $mode      = $this->request->getGet('hub_mode') ?? '';
        $token     = $this->request->getGet('hub_verify_token') ?? '';
        $challenge = $this->request->getGet('hub_challenge') ?? '';

        $expectedToken = (string) Whatsapp::setting('WHATSAPP_VERIFY_TOKEN');

        if ($expectedToken !== '' && $mode === 'subscribe' && hash_equals($expectedToken, (string) $token) && $challenge !== '') {
            return $this->response->setStatusCode(200)->setBody($challenge);
        }

        return $this->response->setStatusCode(403)->setBody('Verification failed');
    }

    /**
     * POST /webhook/whatsapp
     * Receive incoming WhatsApp messages.
     */
    public function whatsappCallback()
    {
        if (! $this->isSignedByMeta()) {
            return $this->response->setJSON(['status' => 'error'])->setStatusCode(403);
        }

        try {
            $body = $this->request->getJSON(true);

            if (($body['object'] ?? '') !== 'whatsapp_business_account') {
                return $this->response->setJSON(['status' => 'ignored']);
            }

            // Log the webhook
            $this->webhookLog->logInbound('whatsapp', 'message', json_encode($body, JSON_THROW_ON_ERROR));

            // Process entries
            $entries = $body['entry'] ?? [];

            foreach ($entries as $entry) {
                foreach ($entry['changes'] ?? [] as $change) {
                    if (($change['field'] ?? '') !== 'messages') {
                        continue;
                    }

                    foreach ($change['value']['statuses'] ?? [] as $status) {
                        if (($status['status'] ?? '') === 'failed') {
                            log_message('error', '[WhatsApp] Not delivered: ' . ($status['errors'][0]['title'] ?? 'no reason given'));
                        }
                    }
                    $messages = $change['value']['messages'] ?? [];

                    foreach ($messages as $msg) {
                        $this->processWhatsAppMessage($msg);
                    }
                }
            }

            return $this->response->setJSON(['status' => 'ok']);
        } catch (Throwable $e) {
            log_message('error', '[WhatsApp Webhook] ' . $e->getMessage());

            return $this->response->setJSON(['status' => 'error'])->setStatusCode(200); // Always 200 to Meta
        }
    }

    /**
     * Meta signs every call with the app secret. Without it anyone could pretend to be a customer.
     */
    private function isSignedByMeta(): bool
    {
        $secret = Whatsapp::setting('WHATSAPP_APP_SECRET');

        return $secret !== '' && hash_equals('sha256=' . hash_hmac('sha256', (string) $this->request->getBody(), $secret), $this->request->getHeaderLine('X-Hub-Signature-256'));
    }

    /**
     * Events from our own systems: from this computer, or carrying the shared
     * secret in X-Beamlink-Secret.
     */
    private function isTrustedSystem(): bool
    {
        if (in_array($this->request->getIPAddress(), ['127.0.0.1', '::1'], true)) {
            return true;
        }
        $secret = (string) env('BEAMLINK_SYNC_SECRET', '');

        return $secret !== '' && hash_equals($secret, $this->request->getHeaderLine('X-Beamlink-Secret'));
    }

    private function refuse(string $from): ResponseInterface
    {
        log_message('warning', "[Webhook] Refused an unverified {$from} call from " . $this->request->getIPAddress());

        return $this->response->setJSON(['status' => 'error', 'message' => 'Not authorised'])->setStatusCode(403);
    }

    /**
     * Answer one message. Meta sends some of them twice.
     *
     * @param array<string, mixed> $msg
     */
    private function processWhatsAppMessage(array $msg): void
    {
        $db    = Database::connect();
        $phone = Whatsapp::phone((string) ($msg['from'] ?? ''));
        $id    = mb_substr((string) ($msg['id'] ?? ''), 0, 100);
        if ($phone === '' || $id === '') {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $db->query('INSERT IGNORE INTO ' . $db->prefixTable('whatsapp_processed_messages') . ' (message_id, processed_at) VALUES (?, ?)', [$id, $now]);
        if ($db->affectedRows() !== 1) {
            return;
        }
        // Remembers when they last wrote: for 24 hours we may answer freely.
        $db->query('INSERT INTO ' . $db->prefixTable('whatsapp_conversations') . " (phone, state, updated_at) VALUES (?, 'menu', ?) ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)", [$phone, $now]);

        $bot    = new Whatsapp_bot();
        $answer = match ($msg['type'] ?? '') {
            'text'     => $bot->answer($phone, (string) ($msg['text']['body'] ?? '')),
            'reaction' => '',
            default    => $bot->noFiles(),
        };
        if ($answer !== '') {
            (new Background_queue())->dispatch('whatsapp', ['phone' => $phone, 'message' => $answer, 'until' => time() + 600]);
        }
    }

    /**
     * ═══════════════════════════════════════════════
     * 2. Payment Webhook Handlers
     * ═══════════════════════════════════════════════
     */

    /**
     * POST /webhook/pesepay
     * Pesepay callback (update from payment gateway).
     */
    public function pesepayCallback()
    {
        $raw = $this->request->getBody();
        $this->webhookLog->logInbound('pesepay', 'payment', $raw);

        try {
            $data      = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            $reference = $data['referenceNumber'] ?? '';

            $payment = $this->externalPayment->getByReference($reference);
            if ($payment === null) {
                log_message('error', '[Pesepay] Unknown reference: ' . $reference);

                return $this->response->setJSON(['status' => 'ok']);
            }

            // Anyone can post here, so this is noted for checking against the
            // Pesepay statement and never marks a payment as received by itself.
            $this->externalPayment->update($payment->id, [
                'gateway_payload' => json_encode(['unverified_callback' => $data], JSON_THROW_ON_ERROR),
            ]);

            // Forward to BeamLink ERP
            $this->forwardToBeamLink($data, 'pesepay');

            return $this->response->setJSON(['status' => 'ok']);
        } catch (Throwable $e) {
            log_message('error', '[Pesepay Webhook] ' . $e->getMessage());

            return $this->response->setJSON(['status' => 'error'])->setStatusCode(200);
        }
    }

    /**
     * POST /webhook/ecocash
     * EcoCash callback.
     */
    public function ecocashCallback()
    {
        $raw = $this->request->getBody();
        $this->webhookLog->logInbound('ecocash', 'payment', $raw);

        // Same pattern as Pesepay
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            // The call only says "look again": the answer comes from EcoCash itself.
            foreach (['clientCorrelator', 'referenceCode', 'reference'] as $key) {
                if (is_string($data[$key] ?? null) && $this->externalPayment->where('gateway', 'ecocash')->where('reference', $data[$key])->first()) {
                    (new Till_payments())->refreshEcocash($data[$key]);
                    break;
                }
                if ($this->askBranches($data[$key] ?? null)) {
                    break;
                }
            }
            $this->forwardToBeamLink($data, 'ecocash');

            return $this->response->setJSON(['status' => 'ok']);
        } catch (Throwable $e) {
            log_message('error', '[EcoCash Webhook] ' . $e->getMessage());

            return $this->response->setJSON(['status' => 'error'])->setStatusCode(200);
        }
    }

    /**
     * POST /webhook/paynow
     * Paynow callback.
     */
    public function paynowCallback()
    {
        $raw = $this->request->getBody();
        $this->webhookLog->logInbound('paynow', 'payment', $raw);

        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            $this->forwardToBeamLink($data, 'paynow');

            return $this->response->setJSON(['status' => 'ok']);
        } catch (Throwable $e) {
            log_message('error', '[Paynow Webhook] ' . $e->getMessage());

            return $this->response->setJSON(['status' => 'error'])->setStatusCode(200);
        }
    }

    /**
     * ═══════════════════════════════════════════════
     * 3. BeamLink ERP Webhook (bidirectional sync)
     * ═══════════════════════════════════════════════
     */

    /**
     * POST /webhook/beamlink
     * Receive events from BeamLink ERP (print job updates, stock changes, etc).
     */
    public function beamlinkCallback()
    {
        if (! $this->isTrustedSystem()) {
            return $this->refuse('BeamLink');
        }
        $raw = $this->request->getBody();
        $this->webhookLog->logInbound('beamlink-erp', 'sync', $raw);

        try {
            $data  = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            $event = $data['event'] ?? '';

            switch ($event) {
                case 'print_job_created':
                    $this->handleBeamLinkPrintJobCreated($data);
                    break;

                case 'print_job_update':
                    $this->handleBeamLinkPrintJobUpdate($data);
                    break;

                case 'sale_sync':
                    // Sale created on BeamLink — reflect in OSPOS if needed
                    break;

                case 'stock_adjustment':
                    // BeamLink changed stock — sync to OSPOS
                    break;

                default:
                    log_message('info', '[BeamLink] Unknown event: ' . $event);
            }

            return $this->response->setJSON(['status' => 'ok']);
        } catch (Throwable $e) {
            log_message('error', '[BeamLink Webhook] ' . $e->getMessage());

            return $this->response->setJSON(['status' => 'error'])->setStatusCode(200);
        }
    }

    /**
     * GET /webhook/beamlink/pull-jobs
     *
     * Unauthenticated on purpose — the PHP built-in server only ever binds
     * to 127.0.0.1 (see electron/main.cjs), so nothing off this machine can
     * reach it anyway. This is what the Electron main process calls on a
     * timer to pull new/updated print jobs from the ERP without needing a
     * logged-in browser session (Printjobs::sync is the same action but
     * gated behind login, for the manual "Sync" button).
     */
    public function pullPrintJobs()
    {
        if (! in_array($this->request->getIPAddress(), ['127.0.0.1', '::1'], true)) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'local only'])->setStatusCode(403);
        }

        $counts = $this->printJob->pullAndUpsertFromErp(new BeamlinkSync());

        if ($counts === null) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'could not reach BeamLink ERP']);
        }

        return $this->response->setJSON(['status' => 'ok'] + $counts);
    }

    /**
     * POST /webhook/fusertech
     * Receive events from Fusertech clone on Vercel.
     */
    public function fusertechCallback()
    {
        if (! $this->isTrustedSystem()) {
            return $this->refuse('Fusertech');
        }
        $raw = $this->request->getBody();
        $this->webhookLog->logInbound('fusertech', 'sync', $raw);

        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            // Fusertech events can trigger local print jobs or stock updates
            if (($data['type'] ?? '') === 'print_order') {
                $orderId = (string) ($data['order_id'] ?? '');
                if ($orderId === '' || ! $this->printJob->where('external_ref', $orderId)->where('source', 'fusertech')->first()) {
                    $dimensions = (string) ($data['dimensions'] ?? '');
                    (new Print_shop())->create([
                        'job_type'     => $data['job_type'] ?? 'other',
                        'notes'        => trim(($data['description'] ?? '') . ($dimensions !== '' ? " ({$dimensions})" : '') . "\n" . ($data['customer_notes'] ?? '')),
                        'quantity'     => (int) ($data['quantity'] ?? 1),
                        'total_cost'   => max(0, (float) ($data['total'] ?? 0)),
                        'source'       => 'fusertech',
                        'external_ref' => $orderId,
                    ], null);
                }
            }

            return $this->response->setJSON(['status' => 'ok']);
        } catch (Throwable $e) {
            log_message('error', '[Fusertech Webhook] ' . $e->getMessage());

            return $this->response->setJSON(['status' => 'error'])->setStatusCode(200);
        }
    }

    /**
     * ═══════════════════════════════════════════════
     * Helpers: Forward / Sync / Dispatch
     * ═══════════════════════════════════════════════
     */

    /**
     * EcoCash can only reach the server, but the payment was started at one of
     * the tills. Tell the tills to look again; whichever knows it asks EcoCash.
     */
    private function askBranches(mixed $reference): bool
    {
        $db = db_connect();
        if (! is_string($reference) || preg_match('/^[A-Za-z0-9_-]{8,64}$/', $reference) !== 1 || (new Sync_settings($db))->role() !== Sync_settings::HQ
            || ! service('throttler')->check('askbranches' . md5($this->request->getIPAddress()), 60, MINUTE)) {
            return false;
        }
        $branches = array_filter(model(Branch::class)->getAllOrdered(), static fn (object $b): bool => $b->status === 'active' && ! $b->is_self && $b->install_id !== null);
        (new Relay($db))->push(Sync_settings::uuid(), 'HQ', array_values(array_map(static fn (object $b): int => (int) $b->id, $branches)), 'payment.check', ['reference' => $reference]);

        return true;
    }

    /**
     * Forward a payment/print event to BeamLink ERP.
     */
    private function forwardToBeamLink(array $payload, string $source): void
    {
        $endpoint = getenv('BEAMLINK_WEBHOOK_URL') ?: '';
        if ($endpoint === '') {
            return; // Not configured
        }

        try {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL        => $endpoint,
                CURLOPT_POST       => true,
                CURLOPT_POSTFIELDS => json_encode([
                    'source'    => 'ospos',
                    'timestamp' => date('c'),
                    'data'      => $payload,
                ]),
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 5,
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);

            $this->webhookLog->logOutbound('beamlink-erp', $source, json_encode($payload));
        } catch (Throwable $e) {
            log_message('error', '[Forward BeamLink] ' . $e->getMessage());
        }
    }

    /**
     * Handle a new print job created on BeamLink ERP (sync down).
     */
    private function handleBeamLinkPrintJobCreated(array $data): void
    {
        $jobData = $data['job'] ?? $data;

        // Check if job already exists by external_ref
        $externalRef = (string) ($jobData['id'] ?? $jobData['external_ref'] ?? $jobData['ticket_ref'] ?? '');
        if ($externalRef) {
            $existing = $this->printJob->where('external_ref', $externalRef)->first();
            if ($existing) {
                return;
            }
        }

        // Find or create customer by phone
        $customerName  = $jobData['customer_name'] ?? '';
        $customerPhone = $jobData['customer_phone'] ?? '';
        $customerId    = null;

        if ($customerPhone) {
            $db = db_connect();
            $builder = $db->table('people');
            $builder->where('phone_number', $customerPhone);
            $person = $builder->get()->getRow();
            if ($person) {
                $custBuilder = $db->table('customers');
                $custBuilder->where('person_id', $person->person_id);
                $cust = $custBuilder->get()->getRow();
                if ($cust) {
                    $customerId = $cust->person_id;
                }
            }

            if (! $customerId && $customerPhone) {
                // Create minimal person + customer record
                $personData = [
                    'first_name'   => $customerName ?: 'WhatsApp Client',
                    'last_name'    => '',
                    'phone_number' => $customerPhone,
                    'email'        => '',
                    'address_1'    => '',
                    'address_2'    => '',
                    'city'         => '',
                    'state'        => '',
                    'zip'          => '',
                    'country'      => '',
                    'comments'     => 'Auto-created from WhatsApp',
                ];
                $builder = $db->table('people');
                $builder->insert($personData);
                $personId = $db->insertID();

                if ($personId) {
                    $db->table('customers')->insert([
                        'person_id'      => $personId,
                        'company_name'   => '',
                        'account_number' => '',
                        'taxable'        => 1,
                        'discount'       => 0,
                        'points'         => 0,
                        'deleted'        => 0,
                    ]);
                    $customerId = $personId;
                }
            }
        }

        $jobNumber = (string) ($jobData['job_number'] ?? '') ?: $this->printJob->generateJobNumber();
        if ($this->printJob->where('job_number', $jobNumber)->first()) {
            return; // Our own job, already known here.
        }

        $newJobId = $this->printJob->insert([
            'job_number'      => $jobNumber,
            'customer_id'     => $customerId,
            'client_phone'    => $customerPhone ?: null,
            'ticket_ref'      => $jobData['ticket_ref'] ?? '',
            'job_type'        => in_array($jobData['job_type'] ?? '', Printjob::JOB_TYPES, true) ? $jobData['job_type'] : 'other',
            'quantity'        => (int) ($jobData['quantity'] ?? 1),
            'width_mm'        => $jobData['width_mm'] ?? null,
            'height_mm'       => $jobData['height_mm'] ?? null,
            'material'        => $jobData['material'] ?? null,
            'machine'         => $jobData['machine'] ?? null,
            'design_file_url' => $jobData['design_file_url'] ?? null,
            'notes'           => $jobData['notes'] ?? ($jobData['description'] ?? ''),
            'whatsapp_images' => ! empty($jobData['whatsapp_images']) ? json_encode($jobData['whatsapp_images']) : null,
            'source'          => $jobData['source'] ?? 'erp',
            'external_ref'    => $externalRef,
            'status'          => 'pending',
        ]);

        (new Job_links(db_connect()))->link((int) $newJobId);
        log_message('info', '[BeamLink] New print job created: ' . $jobNumber . ' (ref: ' . $externalRef . ')');

        // Create notification for all employees
        $notification = model(\App\Models\Notification::class);
        $customerName = $jobData['customer_name'] ?? '';
        $notifTitle   = 'New Print Job: ' . $jobNumber;
        $notifMsg     = ucfirst($jobData['job_type'] ?? 'job') . ' — Qty: ' . ($jobData['quantity'] ?? 1);
        if ($customerName) {
            $notifMsg .= ' — ' . $customerName;
        }
        $notification->broadcastToGrant('printjobs', $notifTitle, $notifMsg, 'job_new', '/printjobs/view/' . $newJobId);
    }

    /**
     * Handle a BeamLink print job update (sync down).
     */
    private function handleBeamLinkPrintJobUpdate(array $data): void
    {
        $ref = (string) ($data['external_ref'] ?? ($data['id'] ?? ''));
        if ($ref === '') {
            return;
        }

        $job = $this->printJob->where('external_ref', $ref)->first();
        if (! $job) {
            return;
        }

        $this->printJob->upsertFromRemote(['id' => $ref] + array_intersect_key($data, array_flip(['status', 'total_cost', 'notes'])));
    }
}
