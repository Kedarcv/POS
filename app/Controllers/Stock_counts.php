<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Stock_counter;
use App\Models\Item;
use App\Models\Stock_location;
use App\Models\Supplier;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;

/**
 * Stock taking with a barcode scanner.
 */
class Stock_counts extends Secure_Controller
{
    private Stock_counter $counter;
    private Stock_location $places;

    public function __construct()
    {
        parent::__construct('items');
        $this->counter = new Stock_counter();
        $this->places  = model(Stock_location::class);
    }

    public function getIndex(): string
    {
        return view('stock_counts/index', ['counts' => $this->counter->recent(), 'places' => $this->places->get_allowed_locations('items')]);
    }

    public function postStart(): RedirectResponse
    {
        $from = (int) $this->request->getPost('location_id');
        $to   = (int) $this->request->getPost('to_location_id');

        try {
            $this->assertAllowed($from);
            if ($this->request->getPost('mode') === Stock_counter::MOVE) {
                $this->assertAllowed($to);
            }
            $id = $this->counter->start((string) $this->request->getPost('mode'), $from, $to ?: null, (string) $this->request->getPost('note'), $this->personId());
        } catch (DomainException $e) {
            return redirect()->to('/stock_counts')->with('error', $e->getMessage());
        }

        return redirect()->to('/stock_counts/list/' . $id);
    }

    public function getList(int $id = 0): string
    {
        $count = $this->load($id);

        return view('stock_counts/list', [
            'count'       => $count,
            'lines'       => $this->counter->lines($id),
            'not_scanned' => $count->status === 'open' && $count->mode === Stock_counter::COUNT ? $this->counter->notScanned($count) : [],
            'categories'  => array_column(model(Item::class)->get_categories()->getResultArray(), 'category'),
            'suppliers'   => model(Supplier::class)->get_all()->getResult(),
        ]);
    }

    public function getFind(int $id = 0): ResponseInterface
    {
        $count = $this->load($id);

        return $this->response->setJSON($this->counter->lookUp((string) $this->request->getGet('text'), (int) $count->location_id));
    }

    public function postScan(int $id = 0): ResponseInterface
    {
        return $this->change($id, fn (): object => $this->counter->scan($id, (int) $this->request->getPost('item_id'), 1, $this->personId()));
    }

    public function postQuantity(int $id = 0): ResponseInterface
    {
        return $this->change($id, function () use ($id): object {
            $quantity = parse_quantity((string) $this->request->getPost('quantity'));
            if (! is_numeric($quantity)) {
                throw new DomainException('Enter a number.');
            }

            return $this->counter->setQuantity($id, (int) $this->request->getPost('item_id'), (float) $quantity, $this->personId());
        });
    }

    public function postRemove(int $id = 0): ResponseInterface
    {
        return $this->change($id, function () use ($id): null {
            $this->counter->removeLine($id, (int) $this->request->getPost('item_id'));

            return null;
        });
    }

    /**
     * Save a product nobody had entered yet, and put it on the list.
     */
    public function postItem(int $id = 0): ResponseInterface
    {
        return $this->change($id, function () use ($id): object {
            $data = $this->request->getPost(['item_number', 'name', 'category', 'supplier_id', 'cost_price', 'unit_price', 'reorder_level', 'description']);

            foreach (['cost_price', 'unit_price'] as $key) {
                $data[$key] = trim((string) $data[$key]) === '' ? '' : parse_decimals((string) $data[$key]);
            }
            $data['reorder_level'] = trim((string) $data['reorder_level']) === '' ? '' : parse_quantity((string) $data['reorder_level']);
            $quantity              = parse_quantity((string) $this->request->getPost('quantity'));
            if (! is_numeric($quantity) || $quantity < 0) {
                throw new DomainException('Enter how many there are.');
            }

            return $this->counter->setQuantity($id, $this->counter->createItem($data), (float) $quantity, $this->personId());
        });
    }

    public function postFinish(int $id = 0): RedirectResponse
    {
        $count = $this->load($id);

        try {
            $result = $this->counter->finish($id, $this->request->getPost('empty_the_rest') !== null, $this->personId());
        } catch (DomainException $e) {
            return redirect()->to('/stock_counts/list/' . $id)->with('error', $e->getMessage());
        }
        $message = "Done. Stock changed for {$result['items']} " . ($result['items'] === 1 ? 'item' : 'items') . '.';
        if ($count->mode !== Stock_counter::MOVE && $result['change'] !== 0.0) {
            $message .= ' Value at cost: ' . ($result['change'] > 0 ? '+' : '') . to_currency((string) $result['change']) . '.';
        }

        return redirect()->to('/stock_counts/list/' . $id)->with('message', $message);
    }

    public function postCancel(int $id = 0): RedirectResponse
    {
        $this->load($id);

        try {
            $this->counter->cancel($id, $this->personId());
        } catch (DomainException $e) {
            return redirect()->to('/stock_counts')->with('error', $e->getMessage());
        }

        return redirect()->to('/stock_counts')->with('message', 'The list was thrown away. Stock did not change.');
    }

    private function change(int $id, callable $work): ResponseInterface
    {
        $this->load($id);

        try {
            return $this->response->setJSON(['success' => true, 'line' => $work()]);
        } catch (DomainException $e) {
            return $this->response->setJSON(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    private function load(int $id): object
    {
        $count = $this->counter->find($id);
        if ($count === null || ! $this->places->is_allowed_location((int) $count->location_id, 'items')
                            || ($count->to_location_id !== null && ! $this->places->is_allowed_location((int) $count->to_location_id, 'items'))) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $count;
    }

    private function assertAllowed(int $placeId): void
    {
        if (! $this->places->is_allowed_location($placeId, 'items')) {
            throw new DomainException('Choose a place you have access to.');
        }
    }

    private function personId(): int
    {
        return (int) $this->session->get('person_id');
    }
}
