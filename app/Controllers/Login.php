<?php

namespace App\Controllers;

use App\Libraries\MY_Migration;
use App\Libraries\Password_reset;
use App\Models\Employee;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Model;
use Config\OSPOS;
use Config\Services;
use Exception;

/**
 * @property Employee employee
 */
class Login extends BaseController
{
    public Model $employee;

    public function index(): RedirectResponse|string
    {
        $this->employee = model(Employee::class);
        if (! $this->employee->is_logged_in()) {
            $migration = new MY_Migration(config('Migrations'));
            $config    = config(OSPOS::class)->settings;

            $gcaptchaEnabled = array_key_exists('gcaptcha_enable', $config)
                ? $config['gcaptcha_enable']
                : false;

            $migration->migrateToCI4();

            $validation = Services::validation();

            $data = [
                'hasErrors'       => false,
                'isNewInstall'    => ! (MY_Migration::getCurrentVersion()),
                'isLatest'        => $migration->isLatest(),
                'latestVersion'   => $migration->getLatestMigration(),
                'gcaptchaEnabled' => $gcaptchaEnabled,
                'config'          => $config,
                'validation'      => $validation,
            ];

            if ($this->request->getMethod() !== 'POST') {
                return view('login', $data);
            }

            if (! $data['isLatest'] || $data['isNewInstall']) {
                set_time_limit(3600);

                $migration->setNamespace('App')->latest();

                return redirect()->to('login');
            }

            $rules    = ['username' => 'required|login_check[data]'];
            $messages = [
                'username' => [
                    'required'    => lang('Login.required_username'),
                    'login_check' => lang('Login.invalid_username_and_password'),
                ],
            ];

            if (! $this->validate($rules, $messages)) {
                $data['hasErrors'] = ! empty($validation->getErrors());

                return view('login', $data);
            }
        }

        return redirect()->to('dashboard');
    }

    /**
     * "Forgot password?" on the login screen.
     */
    public function forgot(): RedirectResponse|string
    {
        if (model(Employee::class)->is_logged_in() || ! (new MY_Migration(config('Migrations')))->isLatest()) {
            return redirect()->to('login');
        }

        return $this->forgotPage();
    }

    public function sendCode(): RedirectResponse|string
    {
        $username = trim((string) $this->request->getPost('username'));
        if ($username === '') {
            return $this->forgotPage(['error' => lang('Login.required_username')]);
        }
        if (! Password_reset::canEmail()) {
            return $this->forgotPage(['error' => lang('Login.reset_no_email'), 'username' => $username]);
        }
        if ($this->tooMany('code', $username, 3)) {
            return $this->forgotPage(['error' => lang('Login.reset_too_many'), 'username' => $username]);
        }
        (new Password_reset($this->request->getIPAddress()))->sendCode($username);

        return $this->forgotPage(['step' => 'code', 'username' => $username, 'notice' => lang('Login.reset_code_sent')]);
    }

    public function resetPassword(): RedirectResponse|string
    {
        $byManager = $this->request->getPost('method') === 'manager';
        $username  = trim((string) $this->request->getPost('username'));
        $password  = (string) $this->request->getPost('password');
        $page      = ['step' => $byManager ? 'manager' : 'code', 'username' => $username];

        if ($username === '') {
            return $this->forgotPage($page + ['error' => lang('Login.required_username')]);
        }
        if (strlen(trim($password)) < Password_reset::MIN_LENGTH) {
            return $this->forgotPage($page + ['error' => lang('Login.reset_too_short', [Password_reset::MIN_LENGTH])]);
        }
        if ($password !== (string) $this->request->getPost('repeat_password')) {
            return $this->forgotPage($page + ['error' => lang('Login.reset_not_same')]);
        }

        $reset = new Password_reset($this->request->getIPAddress());
        if ($byManager) {
            $manager = trim((string) $this->request->getPost('manager'));
            if ($this->tooMany('manager', $manager, 5)) {
                return $this->forgotPage($page + ['error' => lang('Login.reset_too_many')]);
            }
            $problem = $reset->resetWithManager($username, $manager, (string) $this->request->getPost('manager_password'), $password);
        } else {
            if ($this->tooMany('try', $username, 10)) {
                return $this->forgotPage($page + ['error' => lang('Login.reset_too_many')]);
            }
            $problem = $reset->resetWithCode($username, (string) $this->request->getPost('code'), $password) ? null : 'Login.reset_code_wrong';
        }

        return $problem === null
            ? redirect()->to('login')->with('password_reset', true)
            : $this->forgotPage($page + ['error' => lang($problem)]);
    }

    private function forgotPage(array $data = []): string
    {
        return view('login_forgot', $data + [
            'step'      => Password_reset::canEmail() ? 'ask' : 'manager',
            'can_email' => Password_reset::canEmail(),
            'username'  => '',
            'config'    => config(OSPOS::class)->settings,
        ]);
    }

    /**
     * So many tries in a quarter of an hour for one name, and a few more for one computer.
     */
    private function tooMany(string $what, string $name, int $tries): bool
    {
        $throttler = Services::throttler();

        return ! $throttler->check(md5("reset-{$what}-" . mb_strtolower($name)), $tries, 900)
            || ! $throttler->check(md5("reset-{$what}-ip-" . $this->request->getIPAddress()), $tries * 4, 900);
    }

    public function migrate(): ResponseInterface
    {
        $rules    = ['username' => 'required|login_check[data]'];
        $messages = [
            'username' => [
                'required'    => lang('Login.required_username'),
                'login_check' => lang('Login.invalid_username_and_password'),
            ],
        ];

        if (! $this->validate($rules, $messages)) {
            return $this->response->setJSON([
                'success' => false,
                'message' => lang('Login.invalid_username_and_password'),
            ])->setStatusCode(401);
        }

        try {
            $migration = new MY_Migration(config('Migrations'));
            $migration->migrateToCI4();

            set_time_limit(3600);
            $migration->setNamespace('App')->latest();

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Migration completed successfully',
            ]);
        } catch (Exception $e) {
            log_message('error', 'Migration failed: ' . $e->getMessage());

            return $this->response->setJSON([
                'success' => false,
                'message' => 'Migration failed: ' . $e->getMessage(),
            ])->setStatusCode(500);
        }
    }
}
