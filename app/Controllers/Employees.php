<?php

namespace App\Controllers;

use App\Models\Module;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * @property Module module
 */
class Employees extends Persons
{
    public function __construct()
    {
        parent::__construct('employees');

        $this->module = model('Module');
    }

    /**
     * Returns employee table data rows. This will be called with AJAX.
     *
     * @return void
     */
    public function getSearch(): ResponseInterface
    {
        // Absent search param -> null, but Employee::search() requires a string.
        $search = $this->request->getGet('search') ?? '';
        $limit  = $this->request->getGet('limit', FILTER_SANITIZE_NUMBER_INT);
        $offset = $this->request->getGet('offset', FILTER_SANITIZE_NUMBER_INT);
        $sort   = $this->sanitizeSortColumn(person_headers(), $this->request->getGet('sort', FILTER_SANITIZE_FULL_SPECIAL_CHARS), 'people.person_id');
        $order  = $this->request->getGet('order', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $employees  = $this->employee->search($search, $limit, $offset, $sort, $order);
        $total_rows = $this->employee->get_found_rows($search);

        $data_rows = [];

        foreach ($employees->getResult() as $person) {
            $data_rows[] = get_person_data_row($person);
        }

        return $this->response->setJSON(['total' => $total_rows, 'rows' => $data_rows]);
    }

    /**
     * AJAX called function gives search suggestions based on what is being searched for.
     */
    public function getSuggest(): ResponseInterface
    {
        $search      = $this->request->getGet('term');
        $suggestions = $this->employee->get_search_suggestions($search, 25, true);

        return $this->response->setJSON($suggestions);
    }

    public function suggest_search(): ResponseInterface
    {
        $search      = $this->request->getPost('term');
        $suggestions = $this->employee->get_search_suggestions($search);

        return $this->response->setJSON($suggestions);
    }

    /**
     * Loads the employee edit form
     */
    public function getView(int $employee_id = NEW_ENTRY): string
    {
        $person_info  = $this->employee->get_info($employee_id);
        $current_user = $this->employee->get_logged_in_employee_info();

        if ($employee_id !== NEW_ENTRY && ! $this->employee->canModifyEmployee($person_info->person_id, $current_user->person_id)) {
            throw new RedirectException(redirect()->to(base_url('no_access/employees/employees')));
        }

        foreach (get_object_vars($person_info) as $property => $value) {
            $person_info->{$property} = $value;
        }
        $data['person_info'] = $person_info;
        $data['employee_id'] = $employee_id;

        $modules = [];

        foreach ($this->module->get_all_modules()->getResult() as $module) {
            $module->grant      = $this->employee->has_grant($module->module_id, $person_info->person_id);
            $module->menu_group = $this->employee->get_menu_group($module->module_id, $person_info->person_id);

            $modules[] = $module;
        }
        $data['all_modules'] = $modules;

        $permissions = [];

        foreach ($this->module->get_all_subpermissions()->getResult() as $permission) {    // TODO: subpermissions does not follow naming standards.
            $permission->permission_id = str_replace(' ', '_', $permission->permission_id);
            $permission->grant         = $this->employee->has_grant($permission->permission_id, $person_info->person_id);

            $permissions[] = $permission;
        }
        $data['all_subpermissions'] = $permissions;
        $data['all_roles']          = model(\App\Models\Role::class)->getActive();

        return view('employees/form', $data);
    }

    /**
     * Inserts/updates an employee
     */
    public function postSave(int $employee_id = NEW_ENTRY): ResponseInterface
    {
        $current_user = $this->employee->get_logged_in_employee_info();

        if ($employee_id !== NEW_ENTRY) {
            $target_employee = $this->employee->get_info($employee_id);
            if (! $this->employee->canModifyEmployee($target_employee->person_id, $current_user->person_id)) {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => lang('Employees.error_updating_admin'),
                    'id'      => NEW_ENTRY,
                ]);
            }
        }

        $first_name = $this->request->getPost('first_name', FILTER_SANITIZE_FULL_SPECIAL_CHARS);    // TODO: duplicated code
        $last_name  = $this->request->getPost('last_name', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $email      = strtolower($this->request->getPost('email', FILTER_SANITIZE_EMAIL));

        // format first and last name properly
        $first_name = $this->nameize($first_name);
        $last_name  = $this->nameize($last_name);

        $person_data = [
            'first_name'   => $first_name,
            'last_name'    => $last_name,
            'gender'       => $this->request->getPost('gender', FILTER_SANITIZE_NUMBER_INT),
            'email'        => $email,
            'phone_number' => $this->request->getPost('phone_number', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'address_1'    => $this->request->getPost('address_1', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'address_2'    => $this->request->getPost('address_2', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'city'         => $this->request->getPost('city', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'state'        => $this->request->getPost('state', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'zip'          => $this->request->getPost('zip', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'country'      => $this->request->getPost('country', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'comments'     => $this->request->getPost('comments', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
        ];

        $grants_array = [];
        $isAdmin      = $this->employee->isAdmin($current_user->person_id);

        foreach ($this->module->get_all_permissions()->getResult() as $permission) {
            $grants = [];
            $grant  = $this->request->getPost('grant_' . $permission->permission_id) !== null ? $this->request->getPost('grant_' . $permission->permission_id, FILTER_SANITIZE_FULL_SPECIAL_CHARS) : '';

            if ($grant === $permission->permission_id) {
                if (! $isAdmin && ! $this->employee->has_grant($permission->permission_id, $current_user->person_id)) {
                    continue;
                }
                $grants['permission_id'] = $permission->permission_id;
                $grants['menu_group']    = $this->request->getPost('menu_group_' . $permission->permission_id) !== null ? $this->request->getPost('menu_group_' . $permission->permission_id, FILTER_SANITIZE_FULL_SPECIAL_CHARS) : '--';
                $grants_array[]          = $grants;
            }
        }

        // Password has been changed OR first time password set
        if (! empty($this->request->getPost('password')) && ENVIRONMENT !== 'testing') {
            $exploded      = array_pad(explode(':', (string) $this->request->getPost('language', FILTER_SANITIZE_FULL_SPECIAL_CHARS)), 2, '');
            $employee_data = [
                'username'          => $this->request->getPost('username', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'password'          => password_hash($this->request->getPost('password'), PASSWORD_DEFAULT),
                'hash_version'      => 2,
                'language_code'     => $exploded[0],
                'language'          => $exploded[1],
                // employees.employee_id has a UNIQUE index; the empty
                // string getPost() returns when the field is left blank is
                // still a real value there (unlike NULL), so a second
                // employee with it left blank hit a duplicate-key error and
                // couldn't be saved at all.
                'employee_id'       => $this->request->getPost('employee_id', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null,
                'department'        => $this->request->getPost('department', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'job_title'         => $this->request->getPost('job_title', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'employment_date'   => $this->request->getPost('employment_date') ?: null,
                'employment_status' => $this->request->getPost('employment_status', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: 'active',
                'salary'            => $this->request->getPost('salary', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION) ?: null,
                'pay_frequency'     => $this->request->getPost('pay_frequency', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: 'monthly',
                'bank_name'         => $this->request->getPost('bank_name', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'bank_branch'       => $this->request->getPost('bank_branch', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'account_number'           => $this->request->getPost('account_number', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'account_name'             => $this->request->getPost('account_name', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'payment_method'           => $this->request->getPost('payment_method', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: 'bank_transfer',
                'national_id'              => $this->request->getPost('national_id', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null,
                'next_of_kin_name'         => $this->request->getPost('next_of_kin_name', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null,
                'next_of_kin_phone'        => $this->request->getPost('next_of_kin_phone', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null,
                'next_of_kin_relationship' => $this->request->getPost('next_of_kin_relationship', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null,
                'next_of_kin_address'      => $this->request->getPost('next_of_kin_address', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null,
                'role_id'                  => $this->request->getPost('role_id') ?: null,
            ];
        } else { // Password not changed
            $exploded      = array_pad(explode(':', (string) $this->request->getPost('language', FILTER_SANITIZE_FULL_SPECIAL_CHARS)), 2, '');
            $employee_data = [
                'username'          => $this->request->getPost('username', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'language_code'     => $exploded[0],
                'language'          => $exploded[1],
                // employees.employee_id has a UNIQUE index; the empty
                // string getPost() returns when the field is left blank is
                // still a real value there (unlike NULL), so a second
                // employee with it left blank hit a duplicate-key error and
                // couldn't be saved at all.
                'employee_id'       => $this->request->getPost('employee_id', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null,
                'department'        => $this->request->getPost('department', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'job_title'         => $this->request->getPost('job_title', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'employment_date'   => $this->request->getPost('employment_date') ?: null,
                'employment_status' => $this->request->getPost('employment_status', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: 'active',
                'salary'            => $this->request->getPost('salary', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION) ?: null,
                'pay_frequency'     => $this->request->getPost('pay_frequency', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: 'monthly',
                'bank_name'         => $this->request->getPost('bank_name', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'bank_branch'       => $this->request->getPost('bank_branch', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'account_number'           => $this->request->getPost('account_number', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'account_name'             => $this->request->getPost('account_name', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'payment_method'           => $this->request->getPost('payment_method', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: 'bank_transfer',
                'national_id'              => $this->request->getPost('national_id', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null,
                'next_of_kin_name'         => $this->request->getPost('next_of_kin_name', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null,
                'next_of_kin_phone'        => $this->request->getPost('next_of_kin_phone', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null,
                'next_of_kin_relationship' => $this->request->getPost('next_of_kin_relationship', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null,
                'next_of_kin_address'      => $this->request->getPost('next_of_kin_address', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null,
                'role_id'                  => $this->request->getPost('role_id') ?: null,
            ];
        }

        // A role carries permissions, so only an administrator may hand one out.
        if (! $isAdmin) {
            unset($employee_data['role_id']);
        }

        if ($this->employee->save_employee($person_data, $employee_data, $grants_array, $employee_id)) {
            // New employee
            if ($employee_id === NEW_ENTRY) {
                return $this->response->setJSON([
                    'success' => true,
                    'message' => lang('Employees.successful_adding') . ' ' . $first_name . ' ' . $last_name,
                    'id'      => $employee_data['person_id'],
                ]);
            }   // Existing employee
            $logged_in_employee_id = session()->get('person_id');
            if ($employee_id === $logged_in_employee_id) {
                session()->set('language_code', $employee_data['language_code']);
                session()->set('language', $employee_data['language']);
            }

            return $this->response->setJSON([
                'success' => true,
                'message' => lang('Employees.successful_updating') . ' ' . $first_name . ' ' . $last_name,
                'id'      => $employee_id,
            ]);
        }   // Failure

        return $this->response->setJSON([
            'success' => false,
            'message' => lang('Employees.error_adding_updating') . ' ' . $first_name . ' ' . $last_name,
            'id'      => NEW_ENTRY,
        ]);
    }

    /**
     * This deletes employees from the employees table
     */
    public function postDelete(): ResponseInterface
    {
        $employees_to_delete = $this->request->getPost('ids', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $current_user        = $this->employee->get_logged_in_employee_info();

        if (! $this->employee->isAdmin($current_user->person_id)) {
            foreach ($employees_to_delete as $emp_id) {
                if ($this->employee->isAdmin((int) $emp_id)) {
                    return $this->response->setJSON(['success' => false, 'message' => lang('Employees.error_deleting_admin')]);
                }
            }
        }

        if ($this->employee->delete_list($employees_to_delete)) {    // TODO: this is passing a string, but delete_list expects an array
            return $this->response->setJSON([
                'success' => true,
                'message' => lang('Employees.successful_deleted') . ' ' . count($employees_to_delete) . ' ' . lang('Employees.one_or_multiple'),
            ]);
        }

        return $this->response->setJSON(['success' => false, 'message' => lang('Employees.cannot_be_deleted')]);
    }

    /**
     * Checks an employee username against the database. Used in app\Views\employees\form.php
     *
     * @noinspection PhpUnused
     */
    public function getCheckUsername($employee_id): ResponseInterface
    {
        $exists = $this->employee->username_exists($employee_id, $this->request->getGet('username'));

        return $this->response->setJSON(! $exists ? 'true' : 'false');
    }
}
