<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Role;
use CodeIgniter\Database\Config;
use CodeIgniter\Database\ConnectionInterface;

class Dashboard extends Secure_Controller
{
    protected ConnectionInterface $db;

    public function __construct()
    {
        parent::__construct('home', null, 'home');
        $this->db = Config::connect();
    }

    public function index()
    {
        // The takings are not for the print shop, and it has nothing to do here.
        if ($this->isPrintOperator) {
            return redirect()->to(base_url('printjobs'));
        }
        $today      = date('Y-m-d');
        $monthStart = date('Y-m-01');
        $weekStart  = date('Y-m-d', strtotime('-6 days'));

        $todayRevenue      = $this->revenueSince($today);
        $todaySalesCount   = $this->salesSince($today);
        $monthlyRevenue    = $this->revenueSince($monthStart);
        $monthlySalesCount = $this->salesSince($monthStart);

        // Active laybys
        $activeLaybys = $this->db->table('layby_plans')
            ->selectCount('id', 'count')
            ->selectSum('balance', 'outstanding')
            ->where('status', 'active')
            ->get()
            ->getRow();

        // Overdue laybys
        $overdueLaybys = $this->db->table('layby_plans')
            ->selectCount('id', 'count')
            ->where('status', 'overdue')
            ->get()
            ->getRow();

        // Print jobs in pipeline
        $printJobs = $this->db->table('print_jobs')
            ->selectCount('id', 'count')
            ->selectSum('total_cost', 'value')
            ->whereNotIn('status', ['collected', 'cancelled'])
            ->get()
            ->getRow();

        // Items that ran out: counted once each, over every location of this branch
        $lowStock = $this->db->query(
            'SELECT COUNT(*) AS count FROM (
                SELECT i.item_id FROM ' . $this->db->prefixTable('items') . ' i
                JOIN ' . $this->db->prefixTable('item_quantities') . ' q ON q.item_id = i.item_id
                WHERE i.deleted = 0 AND i.stock_type = ? GROUP BY i.item_id HAVING SUM(q.quantity) <= 0
            ) AS empty_items',
            [HAS_STOCK],
        )->getRow();

        // Top 5 selling items this month
        $topItems = $this->db->query('
            SELECT si.item_id, i.name,
                   SUM(si.quantity_purchased) as qty_sold,
                   SUM(si.quantity_purchased * si.item_unit_price) as revenue
            FROM ' . $this->db->prefixTable('sales_items') . ' si
            JOIN ' . $this->db->prefixTable('sales') . ' s ON s.sale_id = si.sale_id
            JOIN ' . $this->db->prefixTable('items') . ' i ON i.item_id = si.item_id
            WHERE s.sale_time >= ? AND s.sale_status = ' . COMPLETED . '
            GROUP BY si.item_id, i.name
            ORDER BY qty_sold DESC
            LIMIT 5
        ', [$monthStart])->getResult();

        // Last 7 days daily revenue
        $dailySales = $this->takings()
            ->select('DATE(p.payment_time) AS pay_date, SUM(p.payment_amount - p.cash_refund) AS revenue', false)
            ->where('p.payment_time >=', $weekStart . ' 00:00:00')
            ->groupBy('DATE(p.payment_time)')
            ->orderBy('pay_date', 'ASC')
            ->get()
            ->getResult();

        // Build 7-day array with zero-filling
        $dailyChart = [];

        for ($i = 6; $i >= 0; $i--) {
            $date              = date('Y-m-d', strtotime("-{$i} days"));
            $dailyChart[$date] = ['date' => $date, 'revenue' => 0];
        }

        foreach ($dailySales as $row) {
            $d = $row->pay_date;
            if (isset($dailyChart[$d])) {
                $dailyChart[$d]['revenue'] = (float) $row->revenue;
            }
        }

        // Monthly expenses
        $monthlyExpenses = $this->db->table('expenses')
            ->selectSum('amount', 'total')
            ->where('date >=', $monthStart)
            ->where('deleted', 0)
            ->get()
            ->getRow();

        $maxDailyRevenue = 0;

        foreach ($dailyChart as $day) {
            if ($day['revenue'] > $maxDailyRevenue) {
                $maxDailyRevenue = $day['revenue'];
            }
        }

        $data = [
            'today_count'       => (int) ($todaySalesCount->count ?? 0),
            'today_revenue'     => $todayRevenue->revenue ?? '0.00',
            'monthly_count'     => (int) ($monthlySalesCount->count ?? 0),
            'monthly_revenue'   => $monthlyRevenue->revenue ?? '0.00',
            'layby_count'       => (int) ($activeLaybys->count ?? 0),
            'layby_outstanding' => $activeLaybys->outstanding ?? '0.00',
            'overdue_count'     => (int) ($overdueLaybys->count ?? 0),
            'printjob_count'    => (int) ($printJobs->count ?? 0),
            'printjob_value'    => $printJobs->value ?? '0.00',
            'low_stock_count'   => (int) ($lowStock->count ?? 0),
            'top_items'         => $topItems,
            'daily_chart'       => array_values($dailyChart),
            'max_daily_revenue' => $maxDailyRevenue,
            'monthly_expenses'  => $monthlyExpenses->total ?? '0.00',
        ];

        // Takings, laybys owed and expenses are for the people allowed to see management figures.
        $data['sees_money'] = $this->employee->has_grant(Role::MANAGEMENT, (int) $this->session->get('person_id'));

        return view('dashboard/index', $data);
    }

    /**
     * Money that stayed in the till: change is taken off, and quotes, cancelled
     * sales and amounts still owed ("Due", layby balance) do not count.
     */
    private function takings(): \CodeIgniter\Database\BaseBuilder
    {
        return $this->db->table('sales_payments AS p')
            ->join('sales AS s', 's.sale_id = p.sale_id')
            ->where('s.sale_status', COMPLETED)
            ->whereNotIn('p.payment_type', [lang('Sales.due'), lang('Sales.layby'), lang('Sales.tab')]);
    }

    private function revenueSince(string $date): object
    {
        return $this->takings()->select('SUM(p.payment_amount - p.cash_refund) AS revenue', false)->where('p.payment_time >=', $date)->get()->getRow();
    }

    private function salesSince(string $date): object
    {
        return $this->db->table('sales')->selectCount('sale_id', 'count')->where('sale_time >=', $date)
            ->where('sale_status', COMPLETED)->where('sale_type !=', SALE_TYPE_RETURN)->get()->getRow();
    }
}
